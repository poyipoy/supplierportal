<?php

namespace App\Providers;

use App\Events\AuthSecurityEvent;
use App\Http\Middleware\ValidateCsrfToken;
use App\Listeners\ApplyNotificationPreferences;
use App\Listeners\LogNegotiationRelayDuration;
use App\Listeners\LogQueueJobLifecycle;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaintenanceRecord;
use App\Models\MaintenanceRecordModule;
use App\Models\MaterialReferencePrice;
use App\Models\Passport\Client;
use App\Models\ReferencePriceRule;
use App\Models\SupplierAudit;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserPreference;
use App\Notifications\SystemNotification;
use App\Queue\ClassifyingFailedJobProvider;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Ga\GaApprovalService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\LocalInvoice\Contracts\LocalPoProviderInterface;
use App\Services\LocalInvoice\Providers\DatabaseLocalPoProvider;
use App\Services\Maintenance\MaintenanceResolver;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\NotificationPreferenceService;
use App\Services\NotificationSummaryService;
use App\Services\Pricing\AnnualExchangeRateResolver;
use App\Services\Pricing\ExchangeRateResolver;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\Pricing\ReferencePriceBenchmarkResolver;
use App\Services\Pricing\ReferencePriceResolver;
use App\Services\Pricing\ReferencePriceRuleResolver;
use App\Services\QuickAccessService;
use App\Services\RegionalDisplayFormatter;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Services\UserPreferenceService;
use App\Support\BusinessCalendar;
use App\Support\Console\ProcessSafeSchedule;
use App\Support\FinanceConfigurationGuard;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\PortalPath;
use App\Support\Pricing\EvaluationContext;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Queue\QueuePayloadMeta;
use App\Support\Security\CspNonce;
use App\Support\Ui\ShellChrome;
use App\Support\View\CompiledViewFilesystem;
use App\Support\WorkspaceShell;
use DateInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\DynamicComponent;
use Laravel\Passport\Passport;
use UnitEnum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Disable package routes before any provider boots; register only our OAuth surface.
        Passport::ignoreRoutes();

        $this->app->scoped(NotificationPreferenceService::class);
        $this->app->scoped(FileInspectionService::class);
        $this->app->singleton(
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            ValidateCsrfToken::class,
        );

        $this->app->scoped(RegionalDisplayFormatter::class, function (): RegionalDisplayFormatter {
            $user = auth()->user();

            if (! $user instanceof User) {
                return new RegionalDisplayFormatter([]);
            }

            $service = app(UserPreferenceService::class);
            $preferences = $service->for($user);

            // Supplier Import may show timestamps in its work-location zone; other audiences keep the global one.
            return new RegionalDisplayFormatter([...$preferences, 'display_timezone' => $service->displayTimezone($user, $preferences)]);
        });

        $this->app->bind(
            LocalPoProviderInterface::class,
            DatabaseLocalPoProvider::class
        );

        $this->app->scoped(SupplierAuditInvoiceGate::class);

        // Holidays are read at most once per year per request.
        $this->app->scoped(BusinessCalendar::class);

        // One evaluation date and one rate memo per request (Q9, I-14); reset
        // between queue jobs like every other scoped instance.
        $this->app->scoped(EvaluationContext::class, fn (): EvaluationContext => EvaluationContext::forBusinessToday());
        $this->app->scoped(ExchangeRateResolver::class);
        $this->app->scoped(AnnualExchangeRateResolver::class);
        $this->app->scoped(ReferencePriceResolver::class);
        $this->app->scoped(ReferencePriceRuleResolver::class);
        $this->app->scoped(HistoricalReferencePriceService::class);
        $this->app->scoped(ReferencePriceBenchmarkResolver::class);
        $this->app->scoped(CspNonce::class);
        $this->app->scoped(MaintenanceResolver::class, fn (): MaintenanceResolver => new MaintenanceResolver);
        $this->app->scoped(MenuAccessService::class);

        // Same construction as Illuminate\View\ViewServiceProvider::registerBladeCompiler(),
        // except that compiled views are published through a Filesystem that survives
        // the Windows "rename ... Access is denied (code: 5)" race between concurrent
        // processes. Keep the arguments in step with the vendor binding on upgrades.
        $this->app->singleton('blade.compiler', function ($app) {
            return tap(new BladeCompiler(
                new CompiledViewFilesystem,
                $app['config']['view.compiled'],
                $app['config']->get('view.relative_hash', false) ? $app->basePath() : '',
                $app['config']->get('view.cache', true),
                $app['config']->get('view.compiled_extension', 'php'),
                $app['config']->get('view.check_cache_timestamps', true),
            ), function ($blade) {
                $blade->component('dynamic-component', DynamicComponent::class);
            });
        });

        // Same singleton contract as FoundationServiceProvider::registerConsoleSchedule(),
        // except Schedule::command() uses ProcessSafeCommandEvent so shared hosts
        // that disable proc_open (e.g. cPanel) execute scheduled Artisan commands
        // in-process instead of throwing Symfony Process LogicException.
        $this->app->singleton(Schedule::class, function ($app) {
            $timezone = $app['config']->get('app.schedule_timezone', $app['config']->get('app.timezone'));
            $schedule = new ProcessSafeSchedule($timezone);
            $cacheStore = $app['config']->get('cache.schedule_store');

            if ($cacheStore instanceof UnitEnum || (is_string($cacheStore) && $cacheStore !== '')) {
                $schedule->useCache($cacheStore);
            }

            return $schedule;
        });

        // failed_jobs is the dead letter queue: after the framework writes a failed
        // row, the decorator adds kind/reason/fingerprint/entity (dlq:inspect, dlq:replay).
        $this->app->extend('queue.failer', function (FailedJobProviderInterface $failer, $app) {
            if ($app['config']->get('queue.failed.driver') !== 'database-uuids') {
                return $failer;
            }

            return new ClassifyingFailedJobProvider(
                $failer,
                $app['db'],
                $app['config']->get('queue.failed.database'),
                (string) $app['config']->get('queue.failed.table', 'failed_jobs'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::useClientModel(Client::class);
        // SSO issuance/revocation must be atomic on the portal's own connection.
        config(['passport.connection' => null]);
        Passport::authorizationView('auth.sso-authorize');
        Passport::tokensCan(['openid' => 'Sign in to ADASI Portal']);
        Passport::tokensExpireIn(new DateInterval('PT10M'));
        Passport::refreshTokensExpireIn(new DateInterval('PT10M'));

        app(FinanceConfigurationGuard::class)->assertProductionConfiguration();
        PortalPath::assertValid();

        $hashLength = (int) config('portal_urls.long_hashids.length', 24);
        if ($hashLength < 16 || $hashLength > 40) {
            throw new \RuntimeException('PORTAL_LONG_HASHIDS_LENGTH must be between 16 and 40.');
        }

        if ($this->app->environment('production')) {
            $salt = strtolower(trim((string) config('hashids.connections.main.salt')));
            if ($salt === '' || in_array($salt, ['adasiportalsupplier2026_secure', 'adasi-isolated-test-salt-never-use-in-production'], true)
                || preg_match('/^(?:change[ _-]?me|your[ _-])/', $salt)) {
                throw new \RuntimeException('Set HASHIDS_SALT to a unique, stable secret before starting production.');
            }
            if (strlen($salt) < 32) {
                Log::warning('HASHIDS_SALT is shorter than 32 characters. Preserve the existing salt; changing it invalidates published URLs.');
            }
            if (! NegotiationFeatures::hasValidAuditConfiguration()) {
                Log::warning('NEGOTIATION_AUDIT_KEY and NEGOTIATION_AUDIT_KEY_ID must be configured in production; binding negotiation actions will fail closed until set.');
            }
        }

        Blade::directive('bizdt', fn ($expr) => "<?php echo e(\\App\\Support\\BusinessTime::format($expr)); ?>");
        Blade::directive('nonce', fn () => 'nonce="<?php echo e(app(\\App\\Support\\Security\\CspNonce::class)->get()); ?>"');
        Blade::precompiler(function (string $value): string {
            return (string) preg_replace_callback(
                '/<script\b([^>]*)>/i',
                static function (array $matches): string {
                    $attributes = $matches[1];
                    if (
                        preg_match('/\b(?:src|nonce)\s*=/i', $attributes)
                        || str_contains($attributes, '@nonce')
                        || preg_match('/\btype\s*=\s*["\'](?:application\/(?:ld\+)?json|text\/template)["\']/i', $attributes)
                    ) {
                        return $matches[0];
                    }

                    return '<script nonce="<?php echo e(app(\\App\\Support\\Security\\CspNonce::class)->get()); ?>"'.$attributes.'>';
                },
                $value
            );
        });

        Event::listen(NotificationSending::class, ApplyNotificationPreferences::class);
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->notifiable instanceof User) {
                NotificationSummaryService::forgetForUser((int) $event->notifiable->getKey());
            }
        });
        Event::listen(BroadcastNotificationCreated::class, function (BroadcastNotificationCreated $event): void {
            if ($event->notifiable instanceof User) {
                NotificationSummaryService::forgetForUser((int) $event->notifiable->getKey());
            }
        });
        DatabaseNotification::saved(function (DatabaseNotification $notification): void {
            if ($notification->notifiable_type === User::class) {
                NotificationSummaryService::forgetForUser((int) $notification->notifiable_id);
            }
        });
        DatabaseNotification::deleted(function (DatabaseNotification $notification): void {
            if ($notification->notifiable_type === User::class) {
                NotificationSummaryService::forgetForUser((int) $notification->notifiable_id);
            }
        });
        // Supplier scope memos live for one request or job only.
        Event::listen(RouteMatched::class, function (): void {
            User::resetSupplierScopeMemos();
            WorkspaceShell::resetCaches();
            ShellChrome::resetCaches();
            app()->forgetInstance(MaintenanceResolver::class);
            app()->forgetInstance(MenuAccessService::class);
            app()->forgetInstance(ReferencePriceResolver::class);
            app()->forgetInstance(ReferencePriceRuleResolver::class);
            app()->forgetInstance(HistoricalReferencePriceService::class);
            app()->forgetInstance(ReferencePriceBenchmarkResolver::class);
        });
        Event::listen(JobProcessing::class, function (): void {
            User::resetSupplierScopeMemos();
            WorkspaceShell::resetCaches();
            ShellChrome::resetCaches();
            app()->forgetInstance(MaintenanceResolver::class);
            app()->forgetInstance(MenuAccessService::class);
            app()->forgetInstance(ReferencePriceResolver::class);
            app()->forgetInstance(ReferencePriceRuleResolver::class);
            app()->forgetInstance(HistoricalReferencePriceService::class);
            app()->forgetInstance(ReferencePriceBenchmarkResolver::class);
        });
        MaterialReferencePrice::saved(fn () => app()->forgetInstance(ReferencePriceResolver::class));
        MaterialReferencePrice::deleted(fn () => app()->forgetInstance(ReferencePriceResolver::class));
        UserPreference::saved(static fn (UserPreference $preference) => UserPreferenceService::forgetForUser((int) $preference->user_id));
        UserPreference::deleted(static fn (UserPreference $preference) => UserPreferenceService::forgetForUser((int) $preference->user_id));
        SupplierScope::saved(static function (SupplierScope $scope): void {
            $supplierId = (int) $scope->supplier_id;
            UserPreferenceService::forgetForUser($supplierId);
            DB::afterCommit(static fn () => MenuAccessService::bumpUserCacheVersion($supplierId));
        });
        SupplierScope::deleted(static function (SupplierScope $scope): void {
            $supplierId = (int) $scope->supplier_id;
            UserPreferenceService::forgetForUser($supplierId);
            DB::afterCommit(static fn () => MenuAccessService::bumpUserCacheVersion($supplierId));
        });
        User::saved(static function (User $user): void {
            if ($user->wasChanged(['role', 'is_active', 'account_status'])) {
                $userId = (int) $user->id;
                DB::afterCommit(static fn () => MenuAccessService::bumpUserCacheVersion($userId));
            }
        });
        Event::listen(AuthSecurityEvent::class, static function (AuthSecurityEvent $event): void {
            if ($event->event === 'supplier_scopes_changed' && $event->user instanceof User) {
                $userId = (int) $event->user->id;
                DB::afterCommit(static fn () => MenuAccessService::bumpUserCacheVersion($userId));
            }
        });
        MaintenanceRecord::saved(static fn () => MaintenanceResolver::forgetCache());
        MaintenanceRecord::deleted(static fn () => MaintenanceResolver::forgetCache());
        MaintenanceRecord::restored(static fn () => MaintenanceResolver::forgetCache());
        MaintenanceRecordModule::saved(static fn () => MaintenanceResolver::forgetCache());
        MaintenanceRecordModule::deleted(static fn () => MaintenanceResolver::forgetCache());
        $resetRuleBenchmarks = static function (): void {
            if (app()->resolved(ReferencePriceRuleResolver::class)) {
                app(ReferencePriceRuleResolver::class)->reset();
            }
            if (app()->resolved(HistoricalReferencePriceService::class)) {
                app(HistoricalReferencePriceService::class)->clearMemo();
            }
            HistoricalBenchmarkLine::bumpCacheVersion();
            app()->forgetInstance(ReferencePriceRuleResolver::class);
            app()->forgetInstance(HistoricalReferencePriceService::class);
            app()->forgetInstance(ReferencePriceBenchmarkResolver::class);
        };
        ReferencePriceRule::saved($resetRuleBenchmarks);
        ReferencePriceRule::deleted($resetRuleBenchmarks);
        HistoricalBenchmarkLine::saved($resetRuleBenchmarks);
        HistoricalBenchmarkLine::deleted($resetRuleBenchmarks);

        // Enforce safety: testing environment (--env=testing or APP_ENV=testing) MUST NEVER touch adasi_portal
        if ($this->app->environment('testing') || (isset($_SERVER['argv']) && in_array('--env=testing', $_SERVER['argv'], true))) {
            if ((string) config('database.connections.mysql.database') === 'adasi_portal') {
                config(['database.connections.mysql.database' => 'adasi_portal_test']);
            }
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            $command = $event->command;
            if (in_array($command, ['migrate', 'migrate:fresh', 'migrate:reset', 'migrate:rollback', 'db:wipe', 'db:seed'], true)) {
                $isTestingEnv = app()->environment('testing') || (isset($_SERVER['argv']) && in_array('--env=testing', $_SERVER['argv'], true));
                $activeDb = (string) config('database.connections.mysql.database');
                // Accepts *_test / *_testing and the per-process copies created by
                // `php artisan test --parallel` (e.g. adasi_portal_test_test_3).
                if ($isTestingEnv && ($activeDb === 'adasi_portal' || ! preg_match('/_(test|testing)(_test_\d+)?$/', $activeDb))) {
                    throw new \RuntimeException("CRITICAL SAFETY GUARD: Command '{$command}' was invoked under testing mode (--env=testing or APP_ENV=testing), but active database is '{$activeDb}'. Testing migrations MUST target a test database (e.g. 'adasi_portal_test'). Aborting immediately to prevent data loss on local database.");
                }
            }
        });
        View::composer([
            'admin.dashboard', 'purchasing.dashboard', 'finance.dashboard', 'accounting.dashboard',
            'qc.dashboard', 'ga.dashboard', 'supplier.dashboard', 'local-supplier.dashboard',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer([
            'purchasing.shipments.index', 'supplier.shipments.index',
            'supplier.goods-locations.index',
            'purchasing.quotations.index', 'local-invoices.table',
            'purchasing.outstanding-materials.index', 'supplier.outstanding-materials.index',
            'shared.outstanding-materials._table',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer([
            'purchasing.po.show', 'supplier.po.show',
            'purchasing.quotations.show', 'purchasing.quotations.sealed', 'supplier.quotations.show',
            'purchasing.shipments.show', 'supplier.shipments.show',
            'employee.claims.index', 'employee.claims.create', 'employee.claims.show',
            'dept-head.approvals.index', 'dept-head.approvals._content', 'dept-head.approvals.show',
            'ga.approvals.index', 'ga.approvals._tabs', 'ga.approvals._content', 'ga.approvals.show',
            'finance.ga-claims.show',
            'finance.ga-claims.advances.index', 'finance.ga-claims.advances._tabs', 'finance.ga-claims.advances._content',
            'ga.settlements.form',
            'purchasing.comparison.inter-supplier',
            'purchasing.comparison.historical',
            'purchasing.comparison.vs-best',
            'purchasing.po.consolidate-awards',
            'supplier.requests.show',
            'conversations.workspace',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer(['purchasing.claims.show', 'supplier.claims.show', 'admin.import-health.index'], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer([
            'local-invoices.detail', 'finance.invoices.show', 'purchasing.local-vendors.invoice-show',
            'supplier-registrations.index', 'supplier-registrations._status_nav', 'supplier-registrations._attempts_content', 'supplier-registrations.show',
            'finance.master-invoices.index', 'finance.master-invoices._status_nav',
            'supplier.company-profile.show', 'purchasing.import-suppliers.show', 'supplier-contact._history',
            'scorecard.index', 'scorecard.show',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        // PO generation controls are rendered disabled while the kill switch is
        // off. Presentation only: the service refuses regardless (I-20).
        View::composer([
            'purchasing.comparison._inter_supplier_content',
            'purchasing.quotations.show',
            'purchasing.po.consolidate-awards',
        ], function ($view): void {
            $view->with('poGenerationEnabled', ProcurementFeatures::poGenerationEnabled());
        });

        View::composer(['exports.index', 'profile.edit', 'profile.security'], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer('partials.sidebar', function ($view): void {
            $user = auth()->user();
            $canSee = $user instanceof User && $user->canAccessDeptHeadApprovals();
            $view->with('canAccessDeptHeadApprovals', $canSee);
            $view->with(
                'deptHeadPendingCount',
                $canSee ? app(GaDeptHeadApprovalService::class)->pendingCountFor($user) : 0
            );

            $gaApprovals = app(GaApprovalService::class);
            $canSeeGa = $user instanceof User && $gaApprovals->isGaApprover($user);
            $view->with('canAccessGaApprovals', $canSeeGa);
            $view->with('gaApprovalPendingCount', $canSeeGa ? $gaApprovals->pendingCountFor($user) : 0);

            $sidebarNodes = [];
            $sidebarFlatHeading = null;
            if ($user instanceof User) {
                $menuAccess = app(MenuAccessService::class);
                $sidebarNodes = $menuAccess->sidebarNodesFor($user);
                $sidebarFlatHeading = match ($user->role) {
                    'ga' => __('navigation.general_affairs'),
                    'qc' => __('navigation.quality_control'),
                    'employee' => __('navigation.claim_vouchers'),
                    default => null,
                };
            }
            $view->with('sidebarNodes', $sidebarNodes);
            $view->with('sidebarFlatHeading', $sidebarFlatHeading);
        });

        View::composer([
            'admin.announcements.edit', 'admin.announcements.index', 'admin.exchange-rates.index',
            'admin.requisitions.show', 'admin.users.edit',
            'departments.index', 'departments.show',
            'finance.drp._paid_table_content', 'finance.drp.ga', 'finance.drp.line-show', 'finance.drp.paid', 'finance.drp.show', 'finance.drp.supplier',
            'finance.local-procurement.form', 'finance.local-procurement.gr-show', 'finance.local-procurement.index', 'finance.local-procurement.show', 'finance.overpayments.index',
            'finance.vouchers.print', 'finance.vouchers.show', 'finance.vendors.index', 'finance.vendors.show',
            'local-invoices.gr-history-show', 'local-invoices.transfer-show',
            'payment-vouchers.create', 'payment-vouchers.index', 'payment-vouchers.show', 'payment-vouchers._content',
            'ga.claims.receipt', 'ga.drp.draft',
            'local-supplier.purchase-orders.index',
            'local-supplier.purchase-orders.show', 'local-supplier.vendor-profile.show',
            'purchasing.comparison._historical_content',
            'purchasing.comparison._inter_supplier_content', 'purchasing.comparison._vs_best_content',
            'purchasing.drp._paid_table_content', 'purchasing.drp.ga', 'purchasing.drp.paid', 'purchasing.drp.show', 'purchasing.drp.supplier',
            'purchasing.import-suppliers.history-show',
            'purchasing.local-vendors.index', 'purchasing.local-vendors.show', 'purchasing.po.line-show', 'purchasing.pr.line-show', 'purchasing.pr.show',
            'purchasing.reference-prices.index', 'purchasing.reference-prices._content',
            'qc.inspections.create', 'qc.inspections.show',
            'shipments.line-show',
            'supplier.announcements.index', 'supplier.announcements.show', 'local-supplier.information-show', 'supplier.claims.show',
            'vendors.bank-account-show',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        View::composer([
            'purchasing.supplier-audits.index', 'purchasing.supplier-audits._queue_content',
            'purchasing.supplier-audits.create', 'purchasing.supplier-audits.show',
            'local-supplier.supplier-audits.index', 'local-supplier.supplier-audits.show', 'local-supplier.supplier-audits.edit',
        ], function ($view): void {
            $view->with('regionalFormatter', app(RegionalDisplayFormatter::class));
        });

        // D13: menu/tombol Kirim Invoice nonaktif selama Supplier Audit melewati deadline.
        View::composer([
            'partials.sidebar', 'local-supplier.dashboard', 'local-supplier.invoices.index',
            'local-supplier.purchase-orders.index', 'local-supplier.purchase-orders.show',
        ], function ($view): void {
            $user = auth()->user();
            $block = $user instanceof User
                ? app(SupplierAuditInvoiceGate::class)->blockingAudit($user)
                : null;
            $view->with('supplierAuditInvoiceBlock', $block);
            // Full reason shown on the disabled create buttons.
            $view->with('supplierAuditInvoiceBlockReason', $block === null ? null : __('supplier_audit.invoice_block.message', [
                'period' => $block->period_label,
                'date' => app(RegionalDisplayFormatter::class)->date($block->due_date),
            ]));
        });

        // U8: badge menu Supplier Audit selama ada audit yang perlu diisi supplier.
        View::composer('partials.sidebar', function ($view): void {
            $user = auth()->user();
            $pending = $user instanceof User && $user->isSupplier() && $user->hasSupplierScope('local')
                ? SupplierAudit::query()->ownedBy($user)->whereIn('status', SupplierAudit::SUPPLIER_EDITABLE_STATUSES)->first(['id', 'status', 'due_date'])
                : null;
            $view->with('supplierAuditPending', $pending);
        });

        View::composer('layouts.app', function ($view): void {
            $user = auth()->user();
            if (! $user instanceof User) {
                return;
            }

            $preferenceService = app(UserPreferenceService::class);
            $preferences = $preferenceService->for($user);
            $isEmbedded = (View::shared('isWorkspaceEmbed') === true) && ! isset($view->getData()['exception']);
            $quickAccessItems = [];
            $shellChromePayload = null;
            if (! $isEmbedded) {
                $quickAccess = app(QuickAccessService::class);
                $quickAccessItems = $quickAccess->selectedFor(
                    $user,
                    $preferences['quick_access'],
                    $quickAccess->contextFor($user),
                );
                if (ShellChrome::enabled()) {
                    $shellChromePayload = ShellChrome::payloadFor($user, request(), $preferences);
                }
            }

            $view->with('userPreferences', $preferences)
                ->with('preferenceFrontendPayload', $preferenceService->frontendPayload($user, $preferences))
                ->with('quickAccessItems', $quickAccessItems)
                ->with('currentSessionMeta', ShellChrome::resolveSessionMeta(request()->route(), request()->path()))
                ->with('shellChromePayload', $shellChromePayload);
        });

        View::composer(['accounting.invoices.index', 'accounting.reports.index'], function ($view) {
            $view->with('suppliers', User::where('role', 'supplier')
                ->where(function ($query) {
                    $query->whereHas('supplierScopes', fn ($q) => $q->where('scope', 'local'))
                        ->orWhereExists(function ($sub) {
                            $sub->selectRaw(1)
                                ->from('local_invoices')
                                ->whereColumn('local_invoices.supplier_id', 'users.id');
                        });
                })
                ->with('supplier')
                ->orderBy('name')
                ->get());
        });
        Event::listen(NotificationFailed::class, function (NotificationFailed $event): void {
            $notification = $event->notification;

            Log::warning('Notification channel failed.', [
                'event_key' => $notification instanceof SystemNotification ? $notification->eventKey() : null,
                'recipient_id' => $event->notifiable?->getKey(),
                'recipient_role' => $event->notifiable?->role,
                'channel' => $event->channel,
                'queue' => config('queue.default'),
                'exception_class' => isset($event->data['exception']) && $event->data['exception'] instanceof \Throwable
                    ? $event->data['exception']::class
                    : null,
            ]);
        });

        // Every queued payload carries "adasi" metadata (domain entity, idempotency
        // key, realtime event key) for failure logs and dlq:* without unserializing.
        Queue::createPayloadUsing(fn ($connection, $queue, array $payload): array => QueuePayloadMeta::forPayload($payload));

        // Structured queue lifecycle logging (storage/logs/queue-*.log). This also
        // keeps the "Queued notification broadcast failed." line for realtime pushes.
        Event::listen(JobExceptionOccurred::class, [LogQueueJobLifecycle::class, 'handleException']);
        Event::listen(JobFailed::class, [LogQueueJobLifecycle::class, 'handleFailed']);
        Event::listen(JobRetryRequested::class, [LogQueueJobLifecycle::class, 'handleRetryRequested']);

        // NEG-31: duration / queue wait of every negotiation relay run (no message content).
        Event::listen(JobProcessing::class, [LogNegotiationRelayDuration::class, 'processing']);
        Event::listen(JobProcessed::class, [LogNegotiationRelayDuration::class, 'processed']);
        Event::listen(JobExceptionOccurred::class, [LogNegotiationRelayDuration::class, 'exception']);

        RateLimiter::for('print-list-report', static fn (Request $request): Limit => Limit::perMinute(15)->by((string) ($request->user()?->id ?: $request->ip())));
    }
}

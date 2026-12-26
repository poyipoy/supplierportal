<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ExportJob;
use App\Models\GaClaim;
use App\Models\GaClaimDocument;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceDocument;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Support\NotificationDomain;
use App\Support\PortalContext;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class NotificationUrlResolver
{
    public function resolve(DatabaseNotification $notification, User $user): string
    {
        // Domain authorization: if the notification's domain is not allowed for this user,
        // fall back to their dashboard immediately.
        if (! NotificationDomain::isNotificationAllowed($notification, $user)) {
            return PortalContext::dashboard($user);
        }

        if (isset($notification->data['local_invoice_id'])) {
            $invoice = LocalInvoice::find($notification->data['local_invoice_id']);

            if (! $invoice || ! $user->can('view', $invoice)) {
                return PortalContext::dashboard($user);
            }

            $route = match (true) {
                $user->isSupplier() => 'local-supplier.invoices.show',
                $user->isPurchasing() => 'purchasing.local-invoices.show',
                $user->role === 'accounting' => 'accounting.invoices.show',
                $user->isFinance(), $user->isAdmin() => 'finance.invoices.show',
                default => null,
            };

            return $route && Route::has($route)
                ? route($route, $invoice, absolute: false)
                : PortalContext::dashboard($user);
        }

        $storedUrl = $this->normalize((string) ($notification->data['url'] ?? ''));

        if ($storedUrl !== null) {
            $legacyUrl = $this->resolveLegacyRequirementUrl($storedUrl, $user)
                ?? $this->resolveLegacyRequirementUrl(PortalPath::strip($storedUrl), $user);
            if ($legacyUrl !== null) {
                return $legacyUrl;
            }

            $parts = parse_url($storedUrl);
            $suffix = (isset($parts['query']) ? '?'.$parts['query'] : '')
                .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
            $paths = [$parts['path'], PortalPath::path($parts['path']), PortalPath::path(PortalPath::strip($parts['path']))];
            foreach (array_unique($paths) as $path) {
                $candidate = $path.$suffix;
                if ($this->isAllowedRoute($candidate, $notification->id, $user)) {
                    $canonicalUrl = $this->canonicalizeAllowedUrl($candidate, $user);
                    if ($canonicalUrl !== null) {
                        return $canonicalUrl;
                    }
                }
            }
        }

        return $this->fallback($notification, $user) ?? $this->dashboard($user);
    }

    private function normalize(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || $url === '#' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        if (Str::startsWith(Str::lower($url), ['//', 'javascript:', 'data:', 'mailto:', 'tel:'])) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        if (isset($parts['scheme']) && ! in_array(Str::lower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = PortalPath::stripBaseUrl($parts['path'] ?? '/');
        if (! Str::startsWith($path, '/')) {
            return null;
        }

        return $path
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    private function isAllowedRoute(string $url, string $notificationId, User $user): bool
    {
        if (Str::contains(parse_url($url, PHP_URL_PATH) ?: '', "/notifications/{$notificationId}/read")) {
            return false;
        }

        try {
            $matched = Route::getRoutes()->match(Request::create($url, 'GET'));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return false;
        }

        $name = (string) $matched->getName();
        $parameters = $matched->parameters();

        if ($name === 'exports.index') {
            return true;
        }

        if ($name === 'exports.download') {
            $exportJob = $this->resolveModel(ExportJob::class, $parameters['exportJob'] ?? null);

            return $exportJob !== null && (int) $exportJob->user_id === (int) $user->id;
        }

        if (in_array($name, ['notifications.index', 'profile.edit', 'profile.security'], true)) {
            return true;
        }

        if ($name === 'local-invoice-documents.show') {
            $document = $this->resolveModel(LocalInvoiceDocument::class, $parameters['document'] ?? null);

            return $document !== null && $user->can('view', $document);
        }

        if ($name === 'ga-claim-documents.show') {
            $document = $this->resolveModel(GaClaimDocument::class, $parameters['document'] ?? null);

            return $document !== null && $user->can('view', $document);
        }

        if ($name === 'dept-head.approvals.index') {
            return $user->can('viewDeptHeadQueue', GaClaim::class);
        }

        if ($name === 'dept-head.approvals.show') {
            $claim = $this->resolveModel(GaClaim::class, $parameters['claim'] ?? null);

            return $claim !== null && $user->can('viewAsDeptHead', $claim);
        }

        if ($name === 'ga.approvals.index') {
            return $user->can('viewGaApprovalQueue', GaClaim::class);
        }

        if ($name === 'ga.approvals.show') {
            $claim = $this->resolveModel(GaClaim::class, $parameters['claim'] ?? null);

            return $claim !== null && $user->can('viewGaApproval', $claim);
        }

        $allowedPrefixes = match ($user->role) {
            'admin' => ['admin.', 'finance.ga-claims.'],
            'finance', 'accounting' => ['finance.', 'accounting.'],
            'ga' => ['ga.'],
            'supplier' => array_values(array_filter([
                $user->hasSupplierScope('import') ? 'supplier.' : null,
                $user->hasSupplierScope('local') ? 'local-supplier.' : null,
            ])),
            default => [$user->role.'.'],
        };

        if ($name === '' || ! Str::startsWith($name, $allowedPrefixes)) {
            return false;
        }

        if (in_array($name, ['employee.claims.show', 'purchasing.payment-vouchers.claims.show', 'ga.payment-vouchers.claims.show'], true)) {
            $claim = $this->resolveModel(GaClaim::class, $parameters['claim'] ?? null);

            return $claim !== null && $user->can('view', $claim);
        }

        if ($user->role !== 'supplier') {
            return true;
        }

        // The list has no invoice to check: its page only shows the supplier's own rows.
        if ($name === 'local-supplier.invoices.index') {
            return true;
        }

        if (Str::startsWith($name, 'local-supplier.invoices.')) {
            $invoice = $this->resolveModel(LocalInvoice::class, $parameters['invoice'] ?? $parameters['id'] ?? null);

            return $invoice !== null && (int) $invoice->supplier_id === (int) $user->id;
        }

        if (Str::startsWith($name, 'supplier.quotations.')) {
            if ($name === 'supplier.quotations.availability') {
                return false;
            }

            if (isset($parameters['pr_id'])) {
                $pr = $this->resolveModel(PurchaseRequisition::class, $parameters['pr_id']);

                return $pr?->isAccessibleBySupplier($user->id) ?? false;
            }

            $quotation = $this->resolveModel(Quotation::class, $parameters['quotation'] ?? $parameters['id'] ?? null);

            return $quotation !== null && (int) $quotation->supplier_id === (int) $user->id;
        }

        if ($name === 'supplier.requests.show') {
            $pr = $this->resolveModel(PurchaseRequisition::class, $parameters['pr_id'] ?? null);

            return $pr?->isAccessibleBySupplier($user->id) ?? false;
        }

        if (Str::startsWith($name, 'supplier.purchase-orders.')) {
            $po = $this->resolveModel(PurchaseOrder::class, $parameters['id'] ?? null);

            return $po !== null && (int) $po->supplier_id === (int) $user->id;
        }

        if (Str::startsWith($name, 'supplier.claims.')) {
            $claim = $this->resolveModel(MaterialClaim::class, $parameters['claim'] ?? $parameters['id'] ?? null);

            return $claim !== null && (int) $claim->supplier_id === (int) $user->id;
        }

        if (Str::startsWith($name, 'supplier.conversations.')) {
            $conversation = $this->resolveModel(Conversation::class, $parameters['id'] ?? null);

            return $conversation !== null && (int) $conversation->supplier_user_id === (int) $user->id;
        }

        if (Str::startsWith($name, 'supplier.shipments.')) {
            $shipment = $this->resolveModel(Shipment::class, $parameters['shipment'] ?? $parameters['id'] ?? null);

            return $shipment !== null && (int) $shipment->supplier_id === (int) $user->id;
        }

        return true;
    }

    private function resolveLegacyRequirementUrl(string $url, User $user): ?string
    {
        if (! preg_match('~^/purchasing/requirements/([^/?#]+)~', $url, $matches)) {
            return null;
        }

        $pr = $this->resolveModel(PurchaseRequisition::class, $matches[1]);

        $canonicalUrl = $this->purchaseRequisitionUrl($pr, $user);

        return $canonicalUrl ? $this->appendCanonicalQueryAndFragment($canonicalUrl, $url, $user) : null;
    }

    private function canonicalizeAllowedUrl(string $url, User $user): ?string
    {
        try {
            $matched = Route::getRoutes()->match(Request::create($url, 'GET'));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return null;
        }

        $name = (string) $matched->getName();
        $parameters = $matched->parameters();
        $binding = $this->canonicalRouteBinding($name);
        $canonicalPath = (string) (parse_url($url, PHP_URL_PATH) ?: '/');

        if ($binding !== null) {
            [$parameter, $modelClass] = $binding;
            $model = $this->resolveModel($modelClass, $parameters[$parameter] ?? null);

            if (! $model) {
                return null;
            }

            $targetRoute = $name;
            if (
                $user->role === 'supplier'
                && in_array($name, ['supplier.quotations.create', 'supplier.quotations.import-template'], true)
                && $model instanceof PurchaseRequisition
                && $model->isCancelledForSupplier($user->id)
            ) {
                $targetRoute = 'supplier.requests.show';
            }

            $canonicalPath = $this->route($targetRoute, $model);
            if ($canonicalPath === null) {
                return null;
            }
        }

        return $this->appendCanonicalQueryAndFragment($canonicalPath, $url, $user);
    }

    /** @return array{0: string, 1: class-string<Model>}|null */
    private function canonicalRouteBinding(string $name): ?array
    {
        return match ($name) {
            'exports.download' => ['exportJob', ExportJob::class],

            'admin.requisitions.show',
            'purchasing.requisitions.show',
            'purchasing.requisitions.edit' => ['requisition', PurchaseRequisition::class],

            'purchasing.export.requisitions.detail' => ['purchaseRequisition', PurchaseRequisition::class],

            'purchasing.quotations.show' => ['id', Quotation::class],
            'supplier.quotations.show' => ['quotation', Quotation::class],
            'purchasing.purchase-orders.create' => ['quotation_id', Quotation::class],
            'purchasing.export.quotations.detail',
            'supplier.export.quotations.detail' => ['quotation', Quotation::class],

            'supplier.quotations.create',
            'supplier.quotations.import-template',
            'supplier.requests.show' => ['pr_id', PurchaseRequisition::class],
            'purchasing.comparison.show' => ['pr_id', PurchaseRequisition::class],

            'purchasing.purchase-orders.show',
            'supplier.purchase-orders.show' => ['id', PurchaseOrder::class],
            'purchasing.export.purchase-orders.detail',
            'supplier.export.purchase-orders.detail' => ['purchaseOrder', PurchaseOrder::class],
            'qc.inspections.create' => ['po_id', PurchaseOrder::class],

            'purchasing.claims.create' => ['inspection_id', QcInspection::class],
            'purchasing.claims.show' => ['claim', MaterialClaim::class],
            'supplier.claims.show' => ['id', MaterialClaim::class],
            'qc.inspections.show' => ['id', QcInspection::class],

            'purchasing.conversations.show',
            'supplier.conversations.show' => ['id', Conversation::class],

            'purchasing.shipments.show',
            'supplier.shipments.show' => ['shipment', Shipment::class],

            'admin.users.show',
            'admin.users.edit' => ['user', User::class],

            'purchasing.local-invoices.show',
            'accounting.invoices.show',
            'accounting.invoices.receipt',
            'finance.invoices.show',
            'finance.invoices.receipt',
            'local-supplier.invoices.show',
            'local-supplier.invoices.revision',
            'local-supplier.invoices.receipt' => ['invoice', LocalInvoice::class],
            'ga.claims.receipt',
            'finance.ga-claims.show',
            'employee.claims.show',
            'purchasing.payment-vouchers.claims.show',
            'ga.payment-vouchers.claims.show',
            'dept-head.approvals.show',
            'ga.approvals.show' => ['claim', GaClaim::class],
            default => null,
        };
    }

    private function appendCanonicalQueryAndFragment(string $path, string $sourceUrl, User $user): ?string
    {
        $parts = parse_url($sourceUrl);
        if ($parts === false) {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $queryModels = [
            'pr_id' => PurchaseRequisition::class,
            'supplier_id' => User::class,
            'supplier' => User::class,
            'user_id' => User::class,
        ];

        foreach ($queryModels as $key => $modelClass) {
            if (! array_key_exists($key, $query) || $query[$key] === '') {
                continue;
            }

            if (! is_scalar($query[$key])) {
                return null;
            }

            $model = $this->resolveModel($modelClass, $query[$key]);
            if (! $model) {
                return null;
            }

            if (in_array($key, ['supplier_id', 'supplier'], true)
                && (! $model instanceof User || $model->role !== 'supplier')) {
                return null;
            }

            if ($user->role === 'supplier') {
                if ($model instanceof PurchaseRequisition && ! $model->isAccessibleBySupplier($user->id)) {
                    return null;
                }

                if ($model instanceof User && (int) $model->id !== (int) $user->id) {
                    return null;
                }
            }

            $query[$key] = $model->getRouteKey();
        }

        $canonical = $path;
        if ($query !== []) {
            $canonical .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $canonical .= '#'.$parts['fragment'];
        }

        return $canonical;
    }

    private function fallback(DatabaseNotification $notification, User $user): ?string
    {
        $data = $notification->data ?? [];
        $text = implode(' ', [
            (string) ($data['title'] ?? ''),
            (string) ($data['message'] ?? ''),
            (string) ($data['po_number'] ?? ''),
            (string) ($data['pr_number'] ?? ''),
        ]);

        if ($url = $this->conversationUrl($data['conversation_id'] ?? null, $user)) {
            return $url;
        }
        if ($url = $this->exportJobUrl($data['export_job_id'] ?? null, $user)) {
            return $url;
        }
        if ($url = $this->quotationUrl($data['quotation_id'] ?? null, $user)) {
            return $url;
        }
        if (($data['category'] ?? null) === 'ga_claim') {
            return $this->gaClaimUrl($data['claim_id'] ?? null, $user);
        }
        if ($url = $this->claimUrl($data['claim_id'] ?? null, $user)) {
            return $url;
        }

        $po = $this->resolveModel(PurchaseOrder::class, $data['po_id'] ?? null);
        if (! $po && preg_match('/po\/\d{2}\/\d{4}\/\d{3}/i', $text, $matches)) {
            $po = PurchaseOrder::where('po_number', strtoupper($matches[0]))->first();
        }

        if ($po && Str::contains(Str::lower($text), 'claim')) {
            $claim = MaterialClaim::where('po_id', $po->id)->latest()->first();
            if ($url = $this->claimUrl($claim?->id, $user)) {
                return $url;
            }
        }

        if ($url = $this->purchaseOrderUrl($po, $user)) {
            return $url;
        }

        $pr = $this->resolveModel(PurchaseRequisition::class, $data['pr_id'] ?? null);
        if (! $pr && preg_match('/req\/\d{2}\/\d{4}\/\d{3}/i', $text, $matches)) {
            $pr = PurchaseRequisition::where('pr_number', strtoupper($matches[0]))->first();
        }

        return $this->purchaseRequisitionUrl($pr, $user);
    }

    private function purchaseOrderUrl(?PurchaseOrder $po, User $user): ?string
    {
        if (! $po || ($user->role === 'supplier' && (int) $po->supplier_id !== (int) $user->id)) {
            return null;
        }

        return match ($user->role) {
            'supplier' => $this->route('supplier.purchase-orders.show', $po),
            'purchasing' => $this->route('purchasing.purchase-orders.show', $po),
            'qc' => $this->route('qc.inspections.create', $po),
            default => null,
        };
    }

    private function purchaseRequisitionUrl(?PurchaseRequisition $pr, User $user): ?string
    {
        if (! $pr) {
            return null;
        }

        return match ($user->role) {
            'admin' => $this->route('admin.requisitions.show', $pr),
            'purchasing' => $this->route('purchasing.requisitions.show', $pr),
            'supplier' => $pr->isCancelledForSupplier($user->id) && $pr->isAccessibleBySupplier($user->id)
                ? $this->route('supplier.requests.show', $pr)
                : (in_array($pr->status, [PurchaseRequisition::STATUS_SUBMITTED, PurchaseRequisition::STATUS_BIDDING], true) && $pr->isVisibleToSupplier($user->id)
                    ? $this->route('supplier.quotations.create', $pr)
                    : ($pr->isAccessibleBySupplier($user->id)
                        ? $this->route('supplier.requests.show', $pr)
                        : null)),
            default => null,
        };
    }

    private function quotationUrl(mixed $id, User $user): ?string
    {
        $quotation = $this->resolveModel(Quotation::class, $id);
        if (! $quotation || ($user->role === 'supplier' && (int) $quotation->supplier_id !== (int) $user->id)) {
            return null;
        }

        return match ($user->role) {
            'supplier' => $this->route('supplier.quotations.show', $quotation),
            'purchasing' => $this->route('purchasing.quotations.show', $quotation),
            default => null,
        };
    }

    private function claimUrl(mixed $id, User $user): ?string
    {
        $claim = $this->resolveModel(MaterialClaim::class, $id);
        if (! $claim || ($user->role === 'supplier' && (int) $claim->supplier_id !== (int) $user->id)) {
            return null;
        }

        return match ($user->role) {
            'supplier' => $this->route('supplier.claims.show', $claim),
            'purchasing' => $this->route('purchasing.claims.show', $claim),
            default => null,
        };
    }

    private function gaClaimUrl(mixed $id, User $user): ?string
    {
        $claim = $this->resolveModel(GaClaim::class, $id);
        if (! $claim || ! $user->can('view', $claim)) {
            return null;
        }

        return match ($user->role) {
            'employee' => $this->route('employee.claims.show', $claim),
            'purchasing' => $this->route('purchasing.payment-vouchers.claims.show', $claim),
            'ga' => $this->route('ga.payment-vouchers.claims.show', $claim),
            'finance', 'admin' => $this->route('finance.ga-claims.show', $claim),
            default => null,
        };
    }

    private function conversationUrl(mixed $id, User $user): ?string
    {
        $conversation = $this->resolveModel(Conversation::class, $id);
        if (! $conversation || ! $conversation->isMember($user->id)) {
            return null;
        }

        return match ($user->role) {
            'supplier' => $this->route('supplier.conversations.show', $conversation),
            'purchasing' => $this->route('purchasing.conversations.show', $conversation),
            default => null,
        };
    }

    private function exportJobUrl(mixed $id, User $user): ?string
    {
        $exportJob = $this->resolveModel(ExportJob::class, $id);

        if (! $exportJob || (int) $exportJob->user_id !== (int) $user->id) {
            return null;
        }

        if ($exportJob->isDownloadable()) {
            return $this->route('exports.download', $exportJob);
        }

        return Route::has('exports.index') ? route('exports.index', absolute: false) : null;
    }

    /** @template TModel of Model */
    private function resolveModel(string $modelClass, mixed $value): ?Model
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (ctype_digit((string) $value)) {
                return $modelClass::find((int) $value);
            }

            return (new $modelClass)->resolveRouteBinding((string) $value);
        } catch (Throwable) {
            return null;
        }
    }

    private function route(string $name, Model $model): ?string
    {
        if (! Route::has($name)) {
            return null;
        }

        try {
            return route($name, $model, absolute: false);
        } catch (UrlGenerationException) {
            return null;
        }
    }

    private function dashboard(User $user): string
    {
        return PortalContext::dashboard($user);
    }
}

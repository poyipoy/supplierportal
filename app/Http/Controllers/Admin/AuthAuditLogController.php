<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuthAuditLog;
use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class AuthAuditLogController extends Controller
{
    public function index(Request $request, UserPreferenceService $preferences): View
    {
        $userFilter = $this->resolveUserFilter($request->query('user_id'));

        $validated = $request->validate([
            'user_id' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'in:'.implode(',', AuthAuditLog::EVENTS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $initialSearch = trim((string) ($validated['search'] ?? $validated['email'] ?? ''));
        $initialFilters = [];
        if (! empty($validated['event'])) {
            $initialFilters['event'] = ['op' => GridFilterCriterion::OP_EQ, 'val' => (string) $validated['event']];
        }

        $scopeChips = [];
        if ($userFilter instanceof User) {
            $scopeChips[] = [
                'name' => 'user_id',
                'value' => (string) $userFilter->getRouteKey(),
                'label' => __('admin.copy.actor'),
                'valueLabel' => $userFilter->name.' ('.$userFilter->email.')',
            ];
        }
        if (! empty($validated['date_from'])) {
            $scopeChips[] = [
                'name' => 'date_from',
                'value' => (string) $validated['date_from'],
                'label' => __('admin.copy.from_date'),
                'valueLabel' => (string) $validated['date_from'],
            ];
        }
        if (! empty($validated['date_to'])) {
            $scopeChips[] = [
                'name' => 'date_to',
                'value' => (string) $validated['date_to'],
                'label' => __('admin.copy.to_date'),
                'valueLabel' => (string) $validated['date_to'],
            ];
        }

        return view('admin.auth-audit-logs.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.auth_audit_logs', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint (opt-in InfiniteRowModel) for Auth Audit Logs.
     */
    public function gridData(Request $request): GridResponse
    {
        $userFilter = $this->resolveUserFilter($request->query('user_id'));

        $validated = $request->validate([
            'user_id' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'in:'.implode(',', AuthAuditLog::EVENTS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = AuthAuditLog::query()
            ->with('user:id,name,email')
            ->when($userFilter, static fn (Builder $q, User $user) => $q->where('auth_audit_logs.user_id', $user->getKey()))
            ->when($validated['email'] ?? null, static function (Builder $q, string $email): void {
                GridQueryApplier::applyLike($q, 'auth_audit_logs.email_attempted', trim($email));
            })
            ->when($validated['event'] ?? null, static fn (Builder $q, string $event) => $q->where('auth_audit_logs.event', $event))
            ->when($validated['date_from'] ?? null, static fn (Builder $q, string $date) => $q->where('auth_audit_logs.created_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($validated['date_to'] ?? null, static fn (Builder $q, string $date) => $q->where('auth_audit_logs.created_at', '<=', Carbon::parse($date)->endOfDay()));

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('auth_audit_logs.created_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('auth_audit_logs.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (AuthAuditLog $log): array {
                $eventLabel = __(in_array($log->event, AuthAuditLog::EVENTS, true)
                    ? 'security.audit_events.'.$log->event
                    : 'security.audit_events.unknown');
                $eventTone = $this->auditEventTone((string) $log->event);
                $metadataText = $log->metadata ? json_encode($log->metadata, JSON_UNESCAPED_SLASHES) : '—';
                $userAgent = $log->user_agent ?: '—';

                return GridResponse::row(
                    id: (string) $log->id,
                    cells: [
                        'created_at' => GridCells::datetime(
                            $log->created_at,
                            $log->created_at ? BusinessTime::format($log->created_at, 'd M Y H:i:s') : '—',
                        ),
                        'event' => GridCells::status($log->event, $eventLabel, $eventTone),
                        'user_name' => GridCells::text(
                            $log->user?->name,
                            $log->user?->name ?? __('admin.copy.unknown_deleted_user'),
                        ),
                        'email_attempted' => GridCells::text($log->email_attempted, $log->email_attempted ?: '—'),
                        'ip_address' => GridCells::text($log->ip_address, $log->ip_address ?: '—'),
                        'user_agent' => GridCells::text($log->user_agent, $userAgent, $log->user_agent ?: null),
                        'metadata' => GridCells::text(
                            $log->metadata ? $metadataText : null,
                            $metadataText,
                            $log->metadata ? $metadataText : null,
                        ),
                    ],
                );
            },
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        $eventOptions = array_map(
            static fn (string $event): array => ['value' => $event, 'label' => __('security.audit_events.'.$event)],
            AuthAuditLog::EVENTS,
        );

        return [
            [
                'field' => 'created_at',
                'headerName' => __('admin.copy.date_time'),
                'type' => 'datetime',
                'filter' => 'date',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 195,
                'minWidth' => 165,
            ],
            [
                'field' => 'event',
                'headerName' => __('admin.copy.event'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $eventOptions,
                'sortable' => true,
                'width' => 235,
                'minWidth' => 170,
            ],
            [
                'field' => 'user_name',
                'headerName' => __('admin.copy.actor'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 190,
                'minWidth' => 140,
            ],
            [
                'field' => 'email_attempted',
                'headerName' => __('admin.copy.attempted_email'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 225,
                'minWidth' => 165,
            ],
            [
                'field' => 'ip_address',
                'headerName' => __('admin.copy.ip_address'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 150,
                'minWidth' => 125,
            ],
            [
                'field' => 'user_agent',
                'headerName' => __('admin.copy.user_agent'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 240,
                'minWidth' => 160,
            ],
            [
                'field' => 'metadata',
                'headerName' => __('admin.copy.context'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 260,
                'minWidth' => 160,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::datetime('created_at', 'auth_audit_logs.created_at', filterable: true, sortable: true),
            GridColumn::enum('event', 'auth_audit_logs.event', AuthAuditLog::EVENTS, searchable: false, filterable: true, sortable: true),
            GridColumn::text(
                key: 'user_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('user', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'user', 'users.name', $criterion);
                },
            ),
            GridColumn::text('email_attempted', 'auth_audit_logs.email_attempted', searchable: true, filterable: true, sortable: true),
            GridColumn::text('ip_address', 'auth_audit_logs.ip_address', searchable: true, filterable: true, sortable: true),
            GridColumn::text('user_agent', 'auth_audit_logs.user_agent', searchable: false, filterable: true, sortable: false),
            GridColumn::text(
                key: 'metadata',
                searchable: false,
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        "COALESCE(CAST(auth_audit_logs.metadata AS CHAR), '')",
                        $criterion,
                    );
                },
            ),
        ]);
    }

    private function auditEventTone(string $event): string
    {
        if (str_contains($event, 'failed') || str_contains($event, 'lockout') || str_contains($event, 'rejected') || str_contains($event, 'anomaly') || str_contains($event, 'blocked') || str_contains($event, 'mismatch') || str_contains($event, 'invalid')) {
            return 'error';
        }
        if (str_contains($event, 'revoked') || str_contains($event, 'deactivated') || str_contains($event, 'disabled') || str_contains($event, 'timeout') || str_contains($event, 'limit')) {
            return 'warning';
        }
        if (str_contains($event, 'success') || str_contains($event, 'succeeded') || str_contains($event, 'enabled') || str_contains($event, 'completed')) {
            return 'success';
        }

        return 'info';
    }

    private function resolveUserFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        abort_unless(is_string($value) && ! ctype_digit($value), 404);

        $user = (new User)->resolveRouteBinding($value);
        abort_unless($user instanceof User, 404);

        return $user;
    }
}

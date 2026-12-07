<?php

namespace App\Support\Grid;

use App\Models\User;
use App\Models\UserTableView;
use App\Support\PortalPath;
use Illuminate\Http\Request;

/**
 * Explicit default-deny registry mapping every personalizable `table_key` to its
 * authorized roles/supplier scopes, column allowlists, locked/required columns,
 * and team-view sharing eligibility.
 *
 * Security invariants:
 * - Unknown table keys are always denied (404).
 * - Suppliers are NEVER eligible to create, share, or view `scope=team` views.
 * - Team views are strictly partitioned by `audience` (role-scoped) so one role
 *   can never see another role's team views.
 */
final class TableViewRegistry
{
    /**
     * @var array<string, array{
     *     roles: list<string>,
     *     supplier_scopes: list<string>,
     *     team_eligible: bool,
     *     columns: list<string>,
     *     required_columns: list<string>,
     *     locked_left: list<string>,
     *     locked_right: list<string>,
     *     sortable_columns: list<string>,
     *     filterable_columns: list<string>,
     *     filter_specs: array<string, array{type: string, allowed_values?: list<string>}>,
     * }>
     */
    private const DEFINITIONS = [
        'purchasing.purchase_orders' => [
            'roles' => ['purchasing'],
            'supplier_scopes' => [],
            'team_eligible' => true,
            'columns' => [
                'po_number',
                'supplier_name',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'estimated_arrival',
                'actions',
            ],
            'required_columns' => ['po_number', 'actions'],
            'locked_left' => ['po_number'],
            'locked_right' => ['actions'],
            'sortable_columns' => [
                'po_number',
                'supplier_name',
                'total_idr',
                'status',
                'estimated_arrival',
                'created_at',
            ],
            'filterable_columns' => [
                'po_number',
                'supplier_name',
                'period_name',
                'pr_reference',
                'remark',
                'total_idr',
                'status',
                'estimated_arrival',
            ],
            'filter_specs' => [
                'po_number' => ['type' => GridColumn::TYPE_TEXT],
                'supplier_name' => ['type' => GridColumn::TYPE_TEXT],
                'period_name' => ['type' => GridColumn::TYPE_TEXT],
                'pr_reference' => ['type' => GridColumn::TYPE_TEXT],
                'remark' => ['type' => GridColumn::TYPE_TEXT],
                'total_idr' => ['type' => GridColumn::TYPE_NUMBER],
                'status' => [
                    'type' => GridColumn::TYPE_ENUM,
                    'allowed_values' => ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'],
                ],
                'estimated_arrival' => ['type' => GridColumn::TYPE_DATE],
            ],
        ],
    ];

    public static function exists(string $tableKey): bool
    {
        return isset(self::DEFINITIONS[$tableKey]);
    }

    /**
     * @return array{
     *     roles: list<string>,
     *     supplier_scopes: list<string>,
     *     team_eligible: bool,
     *     columns: list<string>,
     *     required_columns: list<string>,
     *     locked_left: list<string>,
     *     locked_right: list<string>,
     *     sortable_columns: list<string>,
     *     filterable_columns: list<string>,
     *     filter_specs: array<string, array{type: string, allowed_values?: list<string>}>,
     * }|null
     */
    public static function definition(string $tableKey): ?array
    {
        return self::DEFINITIONS[$tableKey] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function canAccess(User $user, string $tableKey): bool
    {
        $definition = self::definition($tableKey);
        if ($definition === null) {
            return false;
        }

        if (! $user->isAuthenticationEligible()) {
            return false;
        }

        if (! in_array((string) $user->role, $definition['roles'], true)) {
            return false;
        }

        // Fail closed for supplier actors: any supplier-accessible table MUST explicitly declare
        // at least one supplier_scope and the actor must hold a matching scope.
        if ($user->isSupplier()) {
            if ($definition['supplier_scopes'] === []) {
                return false;
            }
            foreach ($definition['supplier_scopes'] as $scope) {
                if ($user->hasSupplierScope($scope)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    public static function canShareTeam(User $user, string $tableKey): bool
    {
        if ($user->isSupplier() || str_starts_with($tableKey, 'supplier.')) {
            return false;
        }

        $definition = self::definition($tableKey);
        if ($definition === null || ! $definition['team_eligible']) {
            return false;
        }

        return self::canAccess($user, $tableKey);
    }

    public static function audienceFor(User $user, string $tableKey): ?string
    {
        if (! self::canShareTeam($user, $tableKey)) {
            return null;
        }

        $role = strtolower(trim((string) $user->role));
        if ($role === '' || preg_match('/\A[a-z0-9_]{1,32}\z/', $role) !== 1) {
            return null;
        }

        return 'role:'.$role;
    }

    /**
     * Defensively strip any stale column keys when presenting stored state to the frontend.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function sanitizeStateForRead(array $state, string $tableKey): array
    {
        $definition = self::definition($tableKey);
        if ($definition === null) {
            return [];
        }

        $allowedColumns = $definition['columns'];
        $requiredColumns = $definition['required_columns'];
        $lockedRight = $definition['locked_right'];
        $sortableColumns = $definition['sortable_columns'];
        $filterableColumns = $definition['filterable_columns'];
        $filterSpecs = $definition['filter_specs'];
        $clean = [];

        if (isset($state['columns_order']) && is_array($state['columns_order'])) {
            $order = array_values(array_unique(array_filter(
                $state['columns_order'],
                static fn (mixed $col): bool => is_string($col) && in_array($col, $allowedColumns, true),
            )));
            if ($order !== []) {
                $clean['columns_order'] = $order;
            }
        }

        if (isset($state['columns_visible']) && is_array($state['columns_visible'])) {
            $visible = array_values(array_unique(array_filter(
                $state['columns_visible'],
                static fn (mixed $col): bool => is_string($col) && in_array($col, $allowedColumns, true),
            )));
            foreach ($requiredColumns as $req) {
                if (! in_array($req, $visible, true)) {
                    $visible[] = $req;
                }
            }
            if ($visible !== []) {
                $clean['columns_visible'] = $visible;
            }
        }

        if (isset($state['columns_widths']) && is_array($state['columns_widths'])) {
            $widths = [];
            foreach ($state['columns_widths'] as $col => $width) {
                if (
                    is_string($col)
                    && in_array($col, $allowedColumns, true)
                    && is_int($width)
                    && $width >= UserTableView::MIN_COLUMN_WIDTH
                    && $width <= UserTableView::MAX_COLUMN_WIDTH
                ) {
                    $widths[$col] = $width;
                }
            }
            if ($widths !== []) {
                $clean['columns_widths'] = $widths;
            }
        }

        if (isset($state['pinned_left']) && is_array($state['pinned_left'])) {
            $pinned = array_values(array_unique(array_filter(
                $state['pinned_left'],
                static fn (mixed $col): bool => is_string($col)
                    && in_array($col, $allowedColumns, true)
                    && ! in_array($col, $lockedRight, true),
            )));
            $clean['pinned_left'] = array_slice($pinned, 0, UserTableView::MAX_PINNED_LEFT);
        }

        if (isset($state['page_length']) && is_int($state['page_length']) && in_array($state['page_length'], GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $clean['page_length'] = $state['page_length'];
        }

        if (isset($state['sort']) && is_array($state['sort'])) {
            $sort = [];
            $seen = [];
            foreach ($state['sort'] as $entry) {
                if (! is_array($entry) || ! isset($entry['col'], $entry['dir'])) {
                    continue;
                }
                if (! is_string($entry['col']) || ! in_array($entry['col'], $sortableColumns, true)) {
                    continue;
                }
                if (! in_array($entry['dir'], ['asc', 'desc'], true) || isset($seen[$entry['col']])) {
                    continue;
                }
                $seen[$entry['col']] = true;
                $sort[] = ['col' => $entry['col'], 'dir' => $entry['dir']];
                if (count($sort) >= GridRequest::MAX_SORT_COLUMNS) {
                    break;
                }
            }
            $clean['sort'] = $sort;
        }

        if (isset($state['qbe_filters']) && is_array($state['qbe_filters'])) {
            $filters = [];
            foreach ($state['qbe_filters'] as $col => $criterion) {
                if (! is_string($col) || ! in_array($col, $filterableColumns, true) || ! is_array($criterion)) {
                    continue;
                }
                $spec = $filterSpecs[$col] ?? ['type' => GridColumn::TYPE_TEXT];
                $sanitized = TableViewStateValidator::sanitizeCriterionForSpec($criterion, $spec);
                if ($sanitized === null) {
                    continue;
                }
                $filters[$col] = $sanitized;
                if (count($filters) >= GridRequest::MAX_FILTERS) {
                    break;
                }
            }
            $clean['qbe_filters'] = $filters;
        }

        if (
            isset($state['mmt_split_ratio'])
            && is_int($state['mmt_split_ratio'])
            && $state['mmt_split_ratio'] >= UserTableView::MIN_MMT_SPLIT_RATIO
            && $state['mmt_split_ratio'] <= UserTableView::MAX_MMT_SPLIT_RATIO
        ) {
            $clean['mmt_split_ratio'] = $state['mmt_split_ratio'];
        }

        if (isset($state['mmt_orientation']) && is_string($state['mmt_orientation']) && in_array($state['mmt_orientation'], UserTableView::MMT_ORIENTATIONS, true)) {
            $clean['mmt_orientation'] = $state['mmt_orientation'];
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(UserTableView $view, User $actor, ?Request $request = null): array
    {
        $isOwner = $view->isOwnedBy($actor);
        $updateUrl = PortalPath::routePath('table-views.update', ['tableView' => $view], $request);
        $deleteUrl = PortalPath::routePath('table-views.destroy', ['tableView' => $view], $request);

        $state = self::sanitizeStateForRead(is_array($view->state) ? $view->state : [], $view->table_key);
        if (array_key_exists('qbe_filters', $state) && $state['qbe_filters'] === []) {
            // Preserve JSON object `{}` (never JSON array `[]`) on the wire for empty filter maps.
            $state['qbe_filters'] = new \stdClass;
        }

        return [
            'id' => $view->getRouteKey(),
            'table_key' => $view->table_key,
            'scope' => $view->scope,
            'name' => $view->name,
            'is_default' => $isOwner ? (bool) $view->is_default : false,
            'is_owner' => $isOwner,
            'can_edit' => $isOwner,
            'can_delete' => $isOwner,
            'state' => $state,
            'update_url' => $isOwner ? $updateUrl : null,
            'delete_url' => $isOwner ? $deleteUrl : null,
            'updated_at' => $view->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Build the SSR view personalization payload injected into `<x-ui.ag-grid>` on page render.
     *
     * @return array{
     *     views_endpoint: string|null,
     *     initial_view: array<string, mixed>|null,
     *     saved_views: list<array<string, mixed>>,
     *     can_share_team_views: bool,
     * }
     */
    public static function ssrPayload(?User $user, string $tableKey, ?Request $request = null): array
    {
        if ($user === null || ! self::canAccess($user, $tableKey)) {
            return [
                'views_endpoint' => null,
                'initial_view' => null,
                'saved_views' => [],
                'can_share_team_views' => false,
            ];
        }

        $audience = self::audienceFor($user, $tableKey);
        $views = UserTableView::query()
            ->visibleTo($user, $tableKey, $audience)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $presented = $views
            ->map(static fn (UserTableView $view): array => self::present($view, $user, $request))
            ->values()
            ->all();

        $defaultView = $views->first(
            static fn (UserTableView $view): bool => $view->isOwnedBy($user) && (bool) $view->is_default
        );

        return [
            'views_endpoint' => PortalPath::routePath('table-views.index', ['tableKey' => $tableKey], $request),
            'initial_view' => $defaultView !== null ? self::present($defaultView, $user, $request) : null,
            'saved_views' => $presented,
            'can_share_team_views' => self::canShareTeam($user, $tableKey),
        ];
    }
}

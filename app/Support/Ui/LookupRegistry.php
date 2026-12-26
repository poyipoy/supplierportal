<?php

namespace App\Support\Ui;

use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\HsCodeRule;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\QuotationItem;
use App\Models\SupplierAudit;
use App\Models\User;
use App\Services\Ga\EmployeeAccountService;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\Pricing\HistoricalPriceQueryService;
use App\Services\Pricing\VsBestPriceQueryService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BankList;
use App\Support\BusinessTime;
use App\Support\Grid\GridCriterionNormalizer;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\HashidCodec;
use App\Support\Materials\UnitCatalog;
use App\Support\Money;
use App\Support\PortalContext;
use App\Support\PortalPath;
use App\Support\Pricing\HistoricalSupplierFilter;
use App\Support\Procurement\ComparisonEligiblePrs;
use App\Support\Procurement\SealedOffers;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Allowlisted, role-authorized registry for Infor LN Browse / Zoom Lookup modals (`tccom4512m000` parity).
 *
 * Security invariants:
 * - Strict entity allowlist; unknown entity returns null (404).
 * - Explicit role check per entity before running any query (403 on unauthorized).
 * - Strict column sort allowlist and escaped LIKE queries (`GridQueryApplier::escapeLike`).
 * - Strict portal scope / supplier ownership isolation (supplier_materials locked to auth()->id()).
 * - Zero raw HTML in payloads; all returned values are plain text strings.
 */
final class LookupRegistry
{
    public const MAX_PER_PAGE = 50;

    public const DEFAULT_PER_PAGE = 20;

    /** @var array<string, list<string>> */
    private const ROLE_ALLOWLIST = [
        'suppliers' => ['admin', 'purchasing', 'finance', 'ga', 'qc'],
        'source_documents' => ['admin', 'finance'],
        'periods' => ['admin', 'purchasing', 'finance', 'qc'],
        'materials' => ['admin', 'purchasing', 'qc'],
        'hs_code_rules' => ['admin', 'purchasing', 'qc'],
        'local_prs' => ['admin', 'finance', 'purchasing'],
        'local_pos' => ['admin', 'finance', 'purchasing'],
        'departments' => ['admin', 'ga', 'finance', 'purchasing'],
        'employees' => ['admin', 'ga', 'finance', 'purchasing'],
        'banks' => ['admin', 'ga', 'finance', 'purchasing'],
        'users' => ['admin', 'ga', 'finance'],
        'supplier_materials' => ['supplier', 'admin', 'purchasing'],
        'units' => ['admin', 'purchasing', 'finance', 'qc'],
        // Price Comparison zooms; the comparison pages themselves are role:purchasing only.
        'comparison_prs' => ['purchasing'],
        'historical_suppliers' => ['purchasing'],
        'historical_materials' => ['purchasing'],
        'comparison_pr_materials' => ['purchasing'],
        'historical_pr_materials' => ['purchasing'],
        'vs_best_materials' => ['purchasing'],
        'currencies' => ['purchasing'],
        // Assign Supplier Audit (SupplierAuditPolicy::create is purchasing only).
        'audit_suppliers' => ['purchasing'],
    ];

    /**
     * Menu slugs per profile that legitimately consume each lookup entity.
     * Prevents data exfiltration through `/ui/lookups/{entity}` after an admin revokes
     * the corresponding module menu(s).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const MENU_SLUG_ALLOWLIST = [
        'comparison_prs' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'historical_suppliers' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'historical_materials' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'comparison_pr_materials' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'historical_pr_materials' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'vs_best_materials' => [
            'purchasing' => ['purchasing.comparison'],
        ],
        'currencies' => [
            'purchasing' => ['purchasing.comparison', 'purchasing.exchange-rates', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.purchase-orders'],
        ],
        'audit_suppliers' => [
            'purchasing' => ['purchasing.supplier-audits'],
        ],
        'source_documents' => [
            'admin' => ['admin.dashboard'],
            'finance' => ['finance.local-procurement', 'finance.invoices', 'finance.master-invoices', 'finance.payment-vouchers', 'finance.drp-supplier', 'finance.drp-ga', 'finance.drp-paid'],
        ],
        'local_prs' => [
            'admin' => ['admin.dashboard'],
            'finance' => ['finance.local-procurement', 'finance.invoices', 'finance.master-invoices', 'finance.drp-supplier', 'finance.payment-vouchers'],
            'purchasing' => ['purchasing.local-procurement', 'purchasing.local-vendors', 'purchasing.drp-supplier', 'purchasing.payment-vouchers'],
        ],
        'local_pos' => [
            'admin' => ['admin.dashboard'],
            'finance' => ['finance.local-procurement', 'finance.invoices', 'finance.master-invoices', 'finance.drp-supplier', 'finance.payment-vouchers'],
            'purchasing' => ['purchasing.local-procurement', 'purchasing.local-vendors', 'purchasing.drp-supplier', 'purchasing.payment-vouchers'],
        ],
        'supplier_materials' => [
            'admin' => ['admin.materials', 'admin.reference-prices'],
            'purchasing' => ['purchasing.materials', 'purchasing.reference-prices', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.outstanding-materials', 'purchasing.shipments', 'purchasing.claims'],
            'supplier:import' => ['supplier-import.price-history', 'supplier-import.quotations', 'supplier-import.requests', 'supplier-import.purchase-orders', 'supplier-import.outstanding-materials', 'supplier-import.shipments', 'supplier-import.claims'],
        ],
        'materials' => [
            'admin' => ['admin.materials', 'admin.reference-prices'],
            'purchasing' => ['purchasing.materials', 'purchasing.reference-prices', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.outstanding-materials', 'purchasing.shipments', 'purchasing.claims'],
            'qc' => ['qc.inspections', 'qc.dashboard'],
        ],
        'hs_code_rules' => [
            'admin' => ['admin.materials', 'admin.reference-prices'],
            'purchasing' => ['purchasing.materials', 'purchasing.reference-prices', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.outstanding-materials', 'purchasing.shipments', 'purchasing.claims'],
            'qc' => ['qc.inspections', 'qc.dashboard'],
        ],
        'periods' => [
            'admin' => ['admin.dashboard'],
            'purchasing' => ['purchasing.periods', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.outstanding-materials', 'purchasing.shipments', 'purchasing.reports', 'purchasing.dashboard'],
            'finance' => ['finance.dashboard', 'finance.invoices', 'finance.master-invoices'],
            'qc' => ['qc.dashboard', 'qc.inspections'],
        ],
        'departments' => [
            'admin' => ['admin.departments', 'admin.users', 'admin.approval-settings', 'admin.dept-head-approvals', 'admin.ga-approvals'],
            'ga' => ['ga.employees', 'ga.payment-vouchers', 'ga.approvals', 'ga.dept-head-approvals', 'ga.dashboard'],
            'finance' => ['finance.departments', 'finance.employees', 'finance.approval-settings', 'finance.payment-vouchers', 'finance.advance-monitoring', 'finance.drp-ga', 'finance.drp-paid'],
            'purchasing' => ['purchasing.departments', 'purchasing.payment-vouchers', 'purchasing.drp-ga', 'purchasing.drp-paid'],
        ],
        'employees' => [
            'admin' => ['admin.users', 'admin.approval-settings', 'admin.departments', 'admin.ga-approvals', 'admin.dept-head-approvals'],
            'ga' => ['ga.employees', 'ga.payment-vouchers', 'ga.approvals', 'ga.dept-head-approvals', 'ga.dashboard'],
            'finance' => ['finance.employees', 'finance.approval-settings', 'finance.payment-vouchers', 'finance.advance-monitoring', 'finance.drp-ga', 'finance.drp-paid'],
            'purchasing' => ['purchasing.payment-vouchers', 'purchasing.drp-ga', 'purchasing.drp-paid'],
        ],
        'banks' => [
            'admin' => ['admin.users', 'admin.supplier-registrations'],
            'ga' => ['ga.employees', 'ga.payment-vouchers'],
            'finance' => ['finance.vendor-master', 'finance.employees', 'finance.invoices', 'finance.drp-supplier', 'finance.drp-ga', 'finance.drp-paid', 'finance.payment-vouchers', 'finance.overpayments'],
            'purchasing' => ['purchasing.import-suppliers', 'purchasing.local-vendors', 'purchasing.supplier-registrations', 'purchasing.payment-vouchers'],
        ],
        'users' => [
            'admin' => ['admin.users', 'admin.auth-audit-logs', 'admin.approval-settings', 'admin.menu-access'],
            'ga' => ['ga.employees', 'ga.approvals', 'ga.payment-vouchers'],
            'finance' => ['finance.approval-settings', 'finance.employees', 'finance.invoices', 'finance.payment-vouchers', 'finance.advance-monitoring'],
        ],
        'suppliers' => [
            'admin' => ['admin.users', 'admin.supplier-registrations', 'admin.dashboard'],
            'purchasing' => ['purchasing.import-suppliers', 'purchasing.local-vendors', 'purchasing.supplier-registrations', 'purchasing.supplier-audits', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.outstanding-materials', 'purchasing.shipments', 'purchasing.claims', 'purchasing.local-procurement', 'purchasing.drp-supplier', 'purchasing.drp-paid', 'purchasing.payment-vouchers', 'purchasing.reports', 'purchasing.arrival-schedule'],
            'finance' => ['finance.vendor-master', 'finance.supplier-registrations', 'finance.invoices', 'finance.master-invoices', 'finance.local-procurement', 'finance.drp-supplier', 'finance.drp-paid', 'finance.payment-vouchers', 'finance.overpayments', 'finance.dashboard'],
            'ga' => ['ga.payment-vouchers', 'ga.approvals', 'ga.dashboard'],
            'qc' => ['qc.inspections', 'qc.dashboard'],
        ],
        'units' => [
            'admin' => ['admin.materials', 'admin.reference-prices'],
            'purchasing' => ['purchasing.materials', 'purchasing.reference-prices', 'purchasing.requisitions', 'purchasing.quotations', 'purchasing.comparison', 'purchasing.purchase-orders', 'purchasing.local-procurement'],
            'finance' => ['finance.local-procurement', 'finance.invoices', 'finance.master-invoices'],
            'qc' => ['qc.inspections'],
        ],
    ];

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
    ) {}

    public function exists(string $entity): bool
    {
        return array_key_exists($entity, self::ROLE_ALLOWLIST);
    }

    public function allows(User $user, string $entity): bool
    {
        $roles = self::ROLE_ALLOWLIST[$entity] ?? null;
        if ($roles === null || ! in_array((string) $user->role, $roles, true)) {
            return false;
        }

        $menuAccess = app(MenuAccessService::class);
        if (! $menuAccess->isEnforcementEnabled() || ! $menuAccess->isStorageReady()) {
            return true;
        }

        $scope = $user->isSupplier() && $entity === 'supplier_materials'
            ? PortalContext::SCOPE_IMPORT
            : null;
        $profileKey = $menuAccess->resolveProfileForUser($user, $scope);
        if ($profileKey === null) {
            return false;
        }

        $allowedSlugs = self::MENU_SLUG_ALLOWLIST[$entity][$profileKey] ?? null;
        if ($allowedSlugs === null) {
            return false;
        }

        return $menuAccess->canAccessAnySlug($user, $allowedSlugs, $scope);
    }

    /**
     * @param  array{
     *     search?: string,
     *     filters?: array<string, mixed>,
     *     sort_col?: string,
     *     sort_dir?: string,
     *     page?: int,
     *     per_page?: int,
     *     context?: string,
     *     value_key?: string,
     * }  $params
     * @return array<string, mixed>
     */
    public function query(User $user, string $entity, array $params): array
    {
        $search = mb_substr(trim((string) ($params['search'] ?? '')), 0, 120);
        $sortCol = trim((string) ($params['sort_col'] ?? ''));
        $sortDir = strtolower((string) ($params['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(10, (int) ($params['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $context = strtolower(trim((string) ($params['context'] ?? 'all')));
        $valueKey = strtolower(trim((string) ($params['value_key'] ?? 'hash')));
        $exclude = trim((string) ($params['exclude'] ?? ''));
        $filters = $this->criteria($params);

        $result = match ($entity) {
            'suppliers' => $this->querySuppliers($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $context, $valueKey),
            'source_documents' => $this->querySourceDocuments($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'periods' => $this->queryPeriods($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'materials' => $this->queryMaterials($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $valueKey),
            'hs_code_rules' => $this->queryHsCodeRules($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'local_prs' => $this->queryLocalPrs($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'local_pos' => $this->queryLocalPos($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $context, $valueKey),
            'departments' => $this->queryDepartments($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $valueKey, $exclude),
            'employees' => $this->queryEmployees($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $context, $valueKey, $exclude),
            'banks' => $this->queryBanks($search, $filters, $sortCol, $sortDir, $page, $perPage),
            'users' => $this->queryUsers($user, $search, $filters, $sortCol, $sortDir, $page, $perPage, $context),
            'supplier_materials' => $this->querySupplierMaterials($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'units' => $this->queryUnits($search, $filters, $sortCol, $sortDir, $page, $perPage),
            'comparison_prs' => $this->queryComparisonPrs($user, $search, $filters, $sortCol, $sortDir, $page, $perPage),
            'historical_suppliers' => $this->queryHistoricalSuppliers($search, $filters, $sortCol, $sortDir, $page, $perPage),
            'historical_materials' => $this->queryHistoricalMaterials($search, $filters, $sortCol, $sortDir, $page, $perPage, $params['supplier'] ?? null, $params['shape'] ?? null),
            'comparison_pr_materials' => $this->queryComparisonPrMaterials($search, $filters, $sortCol, $sortDir, $page, $perPage, $params['pr'] ?? null, false, 'comparison_pr_materials'),
            'historical_pr_materials' => $this->queryComparisonPrMaterials($search, $filters, $sortCol, $sortDir, $page, $perPage, $params['pr'] ?? null, hashValue: true, entity: 'historical_pr_materials'),
            'vs_best_materials' => $this->queryVsBestMaterials($search, $filters, $sortCol, $sortDir, $page, $perPage),
            'currencies' => $this->queryCurrencies($search, $filters, $sortCol, $sortDir, $page, $perPage),
            'audit_suppliers' => $this->queryAuditSuppliers($search, $filters, $sortCol, $sortDir, $page, $perPage),
        };

        $result['columns'] = $this->withColumnSources($user, $entity, $context, $result['columns'] ?? []);

        return $result;
    }

    /**
     * Infor LN zoom headers: a column that refers to a master record links to that
     * master's session instead of sorting. Resolved per role; a route the actor's role
     * cannot open is never emitted (the route's own role middleware still applies).
     *
     * @param  list<array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    private function withColumnSources(User $actor, string $entity, string $context, array $columns): array
    {
        $role = (string) $actor->role;
        $finance = in_array($role, ['admin', 'finance'], true);
        $vendorList = match (true) {
            $finance => 'finance.vendor-master.index',
            $role === 'purchasing' && $context === 'import' => 'purchasing.import-suppliers.index',
            $role === 'purchasing' && $context === 'local' => 'purchasing.local-vendors.index',
            default => null,
        };
        $materialList = match ($role) {
            'admin' => 'admin.material-hs-code.index',
            'purchasing' => 'purchasing.master-data.material-hs-code.index',
            default => null,
        };

        $routes = match ($entity) {
            'suppliers' => ['code' => $vendorList, 'name' => $vendorList],
            'source_documents' => [
                'doc_number' => $finance ? 'finance.local-procurement.index' : null,
                'supplier_name' => $finance ? 'finance.vendor-master.index' : null,
            ],
            'periods' => ['name' => $role === 'purchasing' ? 'purchasing.periods.index' : null],
            'materials' => ['material_code' => $materialList],
            'hs_code_rules' => ['hs_code' => $materialList],
            'local_prs' => [
                'pr_number' => match ($role) {
                    'purchasing' => 'purchasing.local-procurement.index',
                    'finance', 'admin' => 'finance.local-procurement.index',
                    default => null,
                },
                'po_number' => match ($role) {
                    'purchasing' => 'purchasing.local-procurement.index',
                    'finance', 'admin' => 'finance.local-procurement.index',
                    default => null,
                },
            ],
            'local_pos' => [
                'po_number' => match ($role) {
                    'purchasing' => 'purchasing.local-procurement.index',
                    'finance', 'admin' => 'finance.local-procurement.index',
                    default => null,
                },
                'pr_number' => match ($role) {
                    'purchasing' => 'purchasing.local-procurement.index',
                    'finance', 'admin' => 'finance.local-procurement.index',
                    default => null,
                },
                'supplier_name' => $vendorList,
            ],
            'departments' => ['name' => match ($role) {
                'admin' => 'admin.departments.index',
                'finance' => 'finance.departments.index',
                'purchasing' => 'purchasing.master-data.departments.index',
                default => null,
            }],
            'employees' => [
                'name' => match ($role) {
                    'finance' => 'finance.employees.index',
                    'ga', 'admin' => 'ga.employees.index',
                    default => null,
                },
                'department' => match ($role) {
                    'admin' => 'admin.departments.index',
                    'finance' => 'finance.departments.index',
                    'purchasing' => 'purchasing.master-data.departments.index',
                    default => null,
                },
            ],
            'users' => ['name' => $role === 'admin' ? 'admin.users.index' : null],
            'supplier_materials' => ['material_name' => $role === 'supplier' ? 'supplier.price-history.index' : null],
            default => [],
        };

        $menuAccess = app(MenuAccessService::class);

        return array_map(function (array $column) use ($actor, $routes, $menuAccess): array {
            $routeName = $routes[$column['key'] ?? ''] ?? null;
            $column['source_url'] = ($routeName !== null && $menuAccess->canAccessRoute($actor, $routeName))
                ? $this->safeRoutePath($routeName)
                : null;

            return $column;
        }, $columns);
    }

    private function safeRoutePath(string $routeName, mixed $parameters = []): ?string
    {
        try {
            return PortalPath::routePath($routeName, $parameters);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveSupplierShowUrl(User $actor, User $supplier, string $context): ?string
    {
        $role = (string) $actor->role;
        if (in_array($role, ['admin', 'finance'], true)) {
            return $this->safeRoutePath('finance.vendor-master.show', $supplier);
        }
        if ($role === 'purchasing') {
            $scopes = $supplier->relationLoaded('supplierScopes')
                ? $supplier->supplierScopes->pluck('scope')->all()
                : [];
            $isLocal = $context === 'local' || ($context !== 'import' && in_array('local', $scopes, true));

            return $this->safeRoutePath(
                $isLocal ? 'purchasing.local-vendors.show' : 'purchasing.import-suppliers.show',
                $supplier,
            );
        }

        return null;
    }

    /**
     * Server-authorized toolbar actions for the current entity and actor role.
     *
     * @return array{create_url: string|null}
     */
    private function resolveEntityActions(User $actor, string $entity, string $context = 'all'): array
    {
        $role = (string) $actor->role;
        $createUrl = match ($entity) {
            'suppliers' => ($role === 'purchasing' && $context === 'import')
                ? $this->safeRoutePath('purchasing.import-suppliers.create')
                : null,
            'source_documents' => $role === 'finance'
                ? $this->safeRoutePath('finance.local-procurement.create')
                : null,
            'periods' => $role === 'purchasing'
                ? $this->safeRoutePath('purchasing.periods.index')
                : null,
            'materials', 'hs_code_rules' => in_array($role, ['purchasing', 'admin'], true)
                ? $this->safeRoutePath($role === 'admin' ? 'admin.material-hs-code.index' : 'purchasing.master-data.material-hs-code.index')
                : null,
            'local_prs' => null,
            'local_pos' => match ($role) {
                'purchasing' => $this->safeRoutePath('purchasing.local-procurement.create'),
                'finance' => $this->safeRoutePath('finance.local-procurement.create'),
                default => null,
            },
            'departments' => in_array($role, ['admin', 'finance', 'purchasing'], true)
                ? $this->safeRoutePath("{$role}.departments.index")
                : null,
            'employees' => match ($role) {
                'finance' => $this->safeRoutePath('finance.employees.index'),
                'ga', 'admin' => $this->safeRoutePath('ga.employees.index'),
                default => null,
            },
            'users' => $role === 'admin'
                ? $this->safeRoutePath('admin.users.create')
                : null,
            default => null,
        };

        return ['create_url' => $createUrl];
    }

    /**
     * Column filters of a zoom request (`filters`, `exact`, `exact_cols`) as criteria.
     *
     * @param  array<string, mixed>  $params  validated by LookupController::queryRules()
     * @return array<string, GridFilterCriterion>
     */
    public function criteria(array $params): array
    {
        $exactCols = [];
        if (filter_var($params['exact'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $exactCols['*'] = true;
        }
        if (is_array($params['exact_cols'] ?? null)) {
            foreach ($params['exact_cols'] as $colKey) {
                if (is_string($colKey) && $colKey !== '') {
                    $exactCols[$colKey] = true;
                }
            }
        }

        return $this->parseFilters(is_array($params['filters'] ?? null) ? $params['filters'] : [], $exactCols);
    }

    /**
     * @param  array<string, mixed>  $rawFilters
     * @param  array<string, bool>  $exactCols
     * @return array<string, GridFilterCriterion>
     */
    private function parseFilters(array $rawFilters, array $exactCols): array
    {
        $filters = [];
        foreach ($rawFilters as $k => $v) {
            if (! is_string($k) || preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $k) !== 1) {
                continue;
            }

            if (is_scalar($v)) {
                $trimmed = mb_substr(trim((string) $v), 0, 120);
                if ($trimmed === '') {
                    continue;
                }
                $op = $this->isExactColumn($exactCols, $k)
                    ? GridFilterCriterion::OP_EQ
                    : GridFilterCriterion::OP_CONTAINS;
                $filters[$k] = new GridFilterCriterion(col: $k, op: $op, val: $trimmed);

                continue;
            }

            if (! is_array($v)) {
                continue;
            }

            $op = strtolower(trim((string) ($v['op'] ?? '')));
            if (! in_array($op, GridFilterCriterion::OPERATORS, true)) {
                continue;
            }

            if ($op === GridFilterCriterion::OP_EMPTY || $op === GridFilterCriterion::OP_NOT_EMPTY) {
                $filters[$k] = new GridFilterCriterion(col: $k, op: $op);

                continue;
            }

            if ($op === GridFilterCriterion::OP_IN) {
                $values = [];
                foreach ((array) ($v['values'] ?? []) as $entry) {
                    if (! is_scalar($entry)) {
                        continue;
                    }
                    $clean = mb_substr(trim((string) $entry), 0, 120);
                    if ($clean !== '') {
                        $values[] = $clean;
                    }
                }
                if ($values !== []) {
                    $filters[$k] = new GridFilterCriterion(col: $k, op: $op, values: $values);
                }

                continue;
            }

            $val = isset($v['val']) && is_scalar($v['val']) ? mb_substr(trim((string) $v['val']), 0, 120) : '';
            if ($op === GridFilterCriterion::OP_BETWEEN) {
                $valTo = isset($v['val_to']) && is_scalar($v['val_to']) ? mb_substr(trim((string) $v['val_to']), 0, 120) : '';
                if ($val === '' && $valTo === '') {
                    continue;
                }
                $filters[$k] = new GridFilterCriterion(
                    col: $k,
                    op: $op,
                    val: $val !== '' ? $val : null,
                    valTo: $valTo !== '' ? $valTo : null,
                );

                continue;
            }

            if ($val !== '') {
                $filters[$k] = new GridFilterCriterion(col: $k, op: $op, val: $val);
            }
        }

        return $filters;
    }

    /**
     * @param  array<string, bool>  $exactCols
     */
    private function isExactColumn(array $exactCols, string $column): bool
    {
        return isset($exactCols['*']) || isset($exactCols[$column]);
    }

    public function applySqlCriterion(
        Builder $query,
        string $dbColumn,
        GridFilterCriterion $criterion,
        string $colType = 'text',
        string $boolean = 'and',
    ): void {
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->where(static function (Builder $sub) use ($dbColumn, $colType): void {
                $sub->whereNull($dbColumn);
                if ($colType === 'text') {
                    $sub->orWhere($dbColumn, '=', '');
                }
            }, null, null, $boolean);

            return;
        }

        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->where(static function (Builder $sub) use ($dbColumn, $colType): void {
                $sub->whereNotNull($dbColumn);
                if ($colType === 'text') {
                    $sub->where($dbColumn, '!=', '');
                }
            }, null, null, $boolean);

            return;
        }

        if ($colType === 'number') {
            $effOp = $op === GridFilterCriterion::OP_CONTAINS ? GridFilterCriterion::OP_EQ : $op;
            if ($effOp === GridFilterCriterion::OP_BETWEEN) {
                $from = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
                $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->valTo) : null;
                if ($from === null && $to === null) {
                    return;
                }
                $query->where(static function (Builder $sub) use ($dbColumn, $from, $to): void {
                    if ($from !== null) {
                        $sub->where($dbColumn, '>=', $from);
                    }
                    if ($to !== null) {
                        $sub->where($dbColumn, '<=', $to);
                    }
                }, null, null, $boolean);

                return;
            }
            if ($effOp === GridFilterCriterion::OP_IN) {
                $nums = array_values(array_filter(array_map(
                    static fn (string $v): ?string => GridCriterionNormalizer::parseStrictDecimal($v),
                    $criterion->values,
                ), static fn (?string $v): bool => $v !== null));
                if ($nums !== []) {
                    $query->whereIn($dbColumn, $nums, $boolean);
                }

                return;
            }
            $num = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
            if ($num === null) {
                return;
            }
            $sqlOp = match ($effOp) {
                GridFilterCriterion::OP_EQ => '=',
                GridFilterCriterion::OP_NEQ => '!=',
                GridFilterCriterion::OP_GT => '>',
                GridFilterCriterion::OP_GTE => '>=',
                GridFilterCriterion::OP_LT => '<',
                GridFilterCriterion::OP_LTE => '<=',
                default => null,
            };
            if ($sqlOp === '!=') {
                $query->where(static fn (Builder $sub) => $sub->whereNull($dbColumn)->orWhere($dbColumn, '!=', $num), null, null, $boolean);
            } elseif ($sqlOp !== null) {
                $query->where($dbColumn, $sqlOp, $num, $boolean);
            }

            return;
        }

        $val = (string) ($criterion->val ?? '');
        switch ($op) {
            case GridFilterCriterion::OP_CONTAINS:
            case GridFilterCriterion::OP_STARTS:
            case GridFilterCriterion::OP_ENDS:
                GridQueryApplier::applyLike(
                    query: $query,
                    dbColumn: $dbColumn,
                    value: $val,
                    mode: $op,
                    not: false,
                    boolean: $boolean,
                );
                break;
            case GridFilterCriterion::OP_NOT_CONTAINS:
                $query->where(static function (Builder $sub) use ($dbColumn, $val): void {
                    $sub->whereNull($dbColumn)->orWhere(static function (Builder $inner) use ($dbColumn, $val): void {
                        GridQueryApplier::applyLike($inner, $dbColumn, $val, GridFilterCriterion::OP_CONTAINS, true);
                    });
                }, null, null, $boolean);
                break;
            case GridFilterCriterion::OP_EQ:
                $query->where($dbColumn, '=', $val, $boolean);
                break;
            case GridFilterCriterion::OP_NEQ:
                $query->where(static fn (Builder $sub) => $sub->whereNull($dbColumn)->orWhere($dbColumn, '!=', $val), null, null, $boolean);
                break;
            case GridFilterCriterion::OP_IN:
                if ($criterion->values !== []) {
                    $query->whereIn($dbColumn, $criterion->values, $boolean);
                }
                break;
        }
    }

    /**
     * Apply a composite OR / relation filter safely, inverting positive predicates for negative operators.
     *
     * @param  callable(Builder, GridFilterCriterion): void  $applyPositive
     */
    public function applySqlOrNegatable(
        Builder $query,
        GridFilterCriterion $criterion,
        callable $applyPositive,
    ): void {
        $negatedOp = match ($criterion->op) {
            GridFilterCriterion::OP_NOT_CONTAINS => GridFilterCriterion::OP_CONTAINS,
            GridFilterCriterion::OP_NEQ => GridFilterCriterion::OP_EQ,
            GridFilterCriterion::OP_EMPTY => GridFilterCriterion::OP_NOT_EMPTY,
            default => null,
        };

        if ($negatedOp !== null) {
            $positive = new GridFilterCriterion(
                col: $criterion->col,
                op: $negatedOp,
                val: $criterion->val,
                valTo: $criterion->valTo,
                values: $criterion->values,
            );
            $query->whereNot(static fn (Builder $sub) => $applyPositive($sub, $positive));

            return;
        }

        $query->where(static fn (Builder $sub) => $applyPositive($sub, $criterion));
    }

    private function applyRawTextExpressionCriterion(
        Builder $query,
        string $sqlExpression,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$sqlExpression} IS NULL OR {$sqlExpression} = '')");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$sqlExpression} IS NOT NULL AND {$sqlExpression} != '')");

            return;
        }

        $val = (string) ($criterion->val ?? '');
        $escaped = GridQueryApplier::escapeLike($val, '!');
        match ($op) {
            GridFilterCriterion::OP_CONTAINS => $query->whereRaw("{$sqlExpression} LIKE ? ESCAPE '!'", ['%'.$escaped.'%']),
            GridFilterCriterion::OP_NOT_CONTAINS => $query->whereRaw("({$sqlExpression} IS NULL OR {$sqlExpression} NOT LIKE ? ESCAPE '!')", ['%'.$escaped.'%']),
            GridFilterCriterion::OP_STARTS => $query->whereRaw("{$sqlExpression} LIKE ? ESCAPE '!'", [$escaped.'%']),
            GridFilterCriterion::OP_ENDS => $query->whereRaw("{$sqlExpression} LIKE ? ESCAPE '!'", ['%'.$escaped]),
            GridFilterCriterion::OP_EQ => $query->whereRaw("LOWER({$sqlExpression}) = ?", [mb_strtolower(trim($val))]),
            GridFilterCriterion::OP_NEQ => $query->whereRaw("({$sqlExpression} IS NULL OR LOWER({$sqlExpression}) != ?)", [mb_strtolower(trim($val))]),
            default => null,
        };
    }

    private function matchesInMemoryCriterion(mixed $cellValue, GridFilterCriterion $criterion, string $colType = 'text'): bool
    {
        $raw = trim((string) ($cellValue ?? ''));
        $isBlank = $raw === '' || $raw === '-';
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            return $isBlank;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return ! $isBlank;
        }

        if ($colType === 'number') {
            $effOp = $op === GridFilterCriterion::OP_CONTAINS ? GridFilterCriterion::OP_EQ : $op;
            $cellDec = GridCriterionNormalizer::parseStrictDecimal($raw);
            if ($effOp === GridFilterCriterion::OP_BETWEEN) {
                $from = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
                $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->valTo) : null;
                if ($from === null && $to === null) {
                    return true;
                }
                if ($cellDec === null) {
                    return false;
                }
                if ($from !== null && bccomp($cellDec, $from, 6) < 0) {
                    return false;
                }
                if ($to !== null && bccomp($cellDec, $to, 6) > 0) {
                    return false;
                }

                return true;
            }
            $target = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
            if ($target === null) {
                return true;
            }
            if ($cellDec === null) {
                return $effOp === GridFilterCriterion::OP_NEQ;
            }
            $cmp = bccomp($cellDec, $target, 6);

            return match ($effOp) {
                GridFilterCriterion::OP_EQ => $cmp === 0,
                GridFilterCriterion::OP_NEQ => $cmp !== 0,
                GridFilterCriterion::OP_GT => $cmp > 0,
                GridFilterCriterion::OP_GTE => $cmp >= 0,
                GridFilterCriterion::OP_LT => $cmp < 0,
                GridFilterCriterion::OP_LTE => $cmp <= 0,
                default => true,
            };
        }

        $hay = mb_strtolower($raw);
        $needle = mb_strtolower(trim((string) ($criterion->val ?? '')));

        return match ($op) {
            GridFilterCriterion::OP_CONTAINS => str_contains($hay, $needle),
            GridFilterCriterion::OP_NOT_CONTAINS => ! str_contains($hay, $needle),
            GridFilterCriterion::OP_STARTS => str_starts_with($hay, $needle),
            GridFilterCriterion::OP_ENDS => str_ends_with($hay, $needle),
            GridFilterCriterion::OP_EQ => $hay === $needle,
            GridFilterCriterion::OP_NEQ => $hay !== $needle,
            GridFilterCriterion::OP_IN => in_array($hay, array_map(static fn (string $v): string => mb_strtolower(trim($v)), $criterion->values), true),
            default => true,
        };
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function querySuppliers(
        User $actor,
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
        string $context,
        string $valueKey,
    ): array {
        $effectiveContext = match (true) {
            $actor->isQc() => 'import',
            $actor->isLocalOperator() || $actor->isGa() => 'local',
            default => $context,
        };

        $q = match ($effectiveContext) {
            'local' => User::localEligible()->with(['supplier', 'supplierScopes']),
            'import' => User::importEligible()->with(['supplier', 'supplierScopes']),
            default => User::query()
                ->where('role', 'supplier')
                ->where('is_active', true)
                ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
                ->with(['supplier', 'supplierScopes']),
        };

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('users.name', 'like', $like)
                    ->orWhere('users.email', 'like', $like)
                    ->orWhereHas('supplier', function (Builder $s) use ($like): void {
                        $s->where('company_name', 'like', $like)
                            ->orWhere('address', 'like', $like)
                            ->orWhere('vendor_category', 'like', $like);
                    });
            });
        }

        if (isset($filters['name'])) {
            $this->applySqlOrNegatable($q, $filters['name'], function (Builder $sub, GridFilterCriterion $crit): void {
                $this->applySqlCriterion($sub, 'users.name', $crit);
                $sub->orWhereHas('supplier', fn (Builder $s) => $this->applySqlCriterion($s, 'company_name', $crit));
            });
        }
        if (isset($filters['email'])) {
            $this->applySqlCriterion($q, 'users.email', $filters['email']);
        }
        if (isset($filters['category'])) {
            $this->applySqlOrNegatable($q, $filters['category'], function (Builder $sub, GridFilterCriterion $crit): void {
                $sub->whereHas('supplier', function (Builder $s) use ($crit): void {
                    $this->applySqlCriterion($s, 'vendor_category', $crit);
                    $this->applySqlCriterion($s, 'category', $crit, 'text', 'or');
                });
            });
        }
        if (isset($filters['address'])) {
            $this->applySqlOrNegatable($q, $filters['address'], function (Builder $sub, GridFilterCriterion $crit): void {
                $sub->whereHas('supplier', fn (Builder $s) => $this->applySqlCriterion($s, 'address', $crit));
            });
        }

        $resolvedSort = in_array($sortCol, ['name', 'email', 'id'], true) ? $sortCol : 'name';
        $q->orderBy('users.'.$resolvedSort, $sortDir)->orderBy('users.id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);

        $rows = [];
        foreach ($paginator->items() as $u) {
            /** @var User $u */
            $company = trim((string) ($u->supplier?->company_name ?: $u->name));
            $catRaw = (string) ($u->supplier?->vendor_category ?: $u->supplier?->category ?: '');
            $catLabel = $u->supplier?->vendor_category
                ? StatusHelper::vendorCategoryLabel($u->supplier->vendor_category)
                : ($catRaw !== '' ? $catRaw : '-');
            $code = strtoupper(substr((string) $u->hash, 0, 8));
            $val = $valueKey === 'id' ? (string) $u->id : (string) $u->hash;

            $rows[] = [
                'value' => $val,
                'label' => $company,
                'code' => $code,
                'cells' => [
                    'code' => $code,
                    'name' => $company,
                    'category' => $catLabel,
                    'address' => (string) ($u->supplier?->address ?: '-'),
                    'email' => (string) ($u->email ?: '-'),
                ],
                'meta' => [
                    'id' => $u->id,
                    'hash' => $u->hash,
                    'url' => $this->resolveSupplierShowUrl($actor, $u, $context),
                ],
            ];
        }

        return $this->payload(
            entity: 'suppliers',
            title: __('table.lookup.titles.suppliers'),
            columns: [
                ['key' => 'code', 'label' => __('table.lookup.columns.code'), 'sortable' => false, 'filterable' => false, 'width' => '110px'],
                ['key' => 'name', 'label' => __('table.lookup.columns.supplier_name'), 'sortable' => true, 'filterable' => true, 'width' => '230px', 'grow' => true],
                ['key' => 'category', 'label' => __('table.lookup.columns.category'), 'sortable' => false, 'filterable' => true, 'width' => '140px'],
                ['key' => 'address', 'label' => __('table.lookup.columns.address'), 'sortable' => false, 'filterable' => true, 'width' => '260px', 'grow' => true],
                ['key' => 'email', 'label' => __('table.lookup.columns.email'), 'sortable' => true, 'filterable' => true, 'width' => '210px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'suppliers', $context),
            context: $context,
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function querySourceDocuments(
        User $actor,
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
    ): array {
        $docTypeCrit = $filters['doc_type'] ?? null;
        $docNumCrit = $filters['doc_number'] ?? null;
        $matchesDocType = fn (string $label, string $alias): bool => $docTypeCrit === null
            || $this->matchesInMemoryCriterion($label, $docTypeCrit)
            || ($alias !== '' && $this->matchesInMemoryCriterion($alias, $docTypeCrit));

        $combined = [];

        $includePo = $matchesDocType('PO', 'Purchase Order');
        $includeGr = $matchesDocType('GR', 'Goods Receipt');
        $includeInv = $matchesDocType('Invoice', 'INV');

        if ($includePo) {
            $poQ = LocalPurchaseOrder::query()->with(['supplier.supplier'])->latest('id');
            if ($search !== '') {
                $like = '%'.GridQueryApplier::escapeLike($search).'%';
                $poQ->where(function (Builder $sub) use ($like): void {
                    $sub->where('po_number', 'like', $like)
                        ->orWhere('pr_number', 'like', $like)
                        ->orWhereHas('supplier', fn (Builder $u) => $u->where('name', 'like', $like));
                });
            }
            if ($docNumCrit !== null) {
                $this->applySqlCriterion($poQ, 'po_number', $docNumCrit);
            }
            foreach ($poQ->limit(60)->get() as $po) {
                $supName = (string) ($po->supplier?->supplier?->company_name ?: $po->supplier?->name ?: '-');
                $combined[] = [
                    'value' => (string) $po->po_number,
                    'label' => (string) $po->po_number,
                    'code' => 'PO',
                    'cells' => [
                        'doc_type' => 'PO',
                        'doc_number' => (string) $po->po_number,
                        'supplier_name' => $supName,
                        'doc_date' => $po->po_date ? BusinessTime::format($po->po_date, 'd/m/Y') : '-',
                        'amount' => $this->formatIdr((string) ($po->total_amount ?? '0')),
                        'status' => StatusHelper::localFinanceLabel($po->status),
                    ],
                    'meta' => [
                        'doc_type' => 'PO',
                        'sort_ts' => $po->po_date?->timestamp ?? 0,
                        'url' => $actor->role === 'finance' ? $this->safeRoutePath('finance.local-procurement.show', $po) : null,
                    ],
                ];
            }
        }

        if ($includeGr) {
            $grQ = LocalGoodsReceipt::query()->with(['purchaseOrder.supplier.supplier'])->latest('id');
            if ($search !== '') {
                $like = '%'.GridQueryApplier::escapeLike($search).'%';
                $grQ->where(function (Builder $sub) use ($like): void {
                    $sub->where('gr_number', 'like', $like)
                        ->orWhereHas('purchaseOrder', fn (Builder $p) => $p->where('po_number', 'like', $like));
                });
            }
            if ($docNumCrit !== null) {
                $this->applySqlCriterion($grQ, 'gr_number', $docNumCrit);
            }
            foreach ($grQ->limit(60)->get() as $gr) {
                $sup = $gr->purchaseOrder?->supplier;
                $supName = (string) ($sup?->supplier?->company_name ?: $sup?->name ?: '-');
                $combined[] = [
                    'value' => (string) $gr->gr_number,
                    'label' => (string) $gr->gr_number,
                    'code' => 'GR',
                    'cells' => [
                        'doc_type' => 'GR',
                        'doc_number' => (string) $gr->gr_number,
                        'supplier_name' => $supName,
                        'doc_date' => $gr->gr_date ? BusinessTime::format($gr->gr_date, 'd/m/Y') : '-',
                        'amount' => $this->formatIdr((string) ($gr->receipt_amount ?? '0')),
                        'status' => $gr->status !== null ? StatusHelper::localFinanceLabel($gr->status) : '-',
                    ],
                    'meta' => [
                        'doc_type' => 'GR',
                        'sort_ts' => $gr->gr_date?->timestamp ?? 0,
                        'url' => ($actor->role === 'finance' && $gr->purchaseOrder)
                            ? $this->safeRoutePath('finance.local-procurement.show', $gr->purchaseOrder)
                            : null,
                    ],
                ];
            }
        }

        if ($includeInv) {
            $invQ = LocalInvoice::query()->with(['supplier.supplier'])->latest('id');
            if ($search !== '') {
                $like = '%'.GridQueryApplier::escapeLike($search).'%';
                $invQ->where(function (Builder $sub) use ($like): void {
                    $sub->where('invoice_number', 'like', $like)
                        ->orWhere('submission_number', 'like', $like)
                        ->orWhere('po_number', 'like', $like)
                        ->orWhereHas('supplier', fn (Builder $u) => $u->where('name', 'like', $like));
                });
            }
            if ($docNumCrit !== null) {
                $this->applySqlCriterion($invQ, 'invoice_number', $docNumCrit);
            }
            foreach ($invQ->limit(60)->get() as $inv) {
                $supName = (string) ($inv->supplier?->supplier?->company_name ?: $inv->supplier?->name ?: '-');
                $combined[] = [
                    'value' => (string) $inv->invoice_number,
                    'label' => (string) $inv->invoice_number,
                    'code' => 'INV',
                    'cells' => [
                        'doc_type' => 'Invoice',
                        'doc_number' => (string) $inv->invoice_number,
                        'supplier_name' => $supName,
                        'doc_date' => $inv->invoice_date ? BusinessTime::format($inv->invoice_date, 'd/m/Y') : '-',
                        'amount' => $this->formatIdr((string) ($inv->invoice_amount ?? '0')),
                        'status' => StatusHelper::localInvoiceLabel($inv->status),
                    ],
                    'meta' => [
                        'doc_type' => 'Invoice',
                        'sort_ts' => $inv->invoice_date?->timestamp ?? 0,
                        'url' => $actor->role === 'finance' ? $this->safeRoutePath('finance.invoices.show', $inv) : null,
                    ],
                ];
            }
        }

        foreach (['supplier_name', 'status'] as $colKey) {
            if (isset($filters[$colKey])) {
                $crit = $filters[$colKey];
                $combined = array_values(array_filter(
                    $combined,
                    fn (array $r): bool => $this->matchesInMemoryCriterion($r['cells'][$colKey] ?? '', $crit),
                ));
            }
        }

        $resolvedSort = in_array($sortCol, ['doc_type', 'doc_number', 'supplier_name', 'status'], true) ? $sortCol : 'doc_number';
        usort($combined, static function (array $a, array $b) use ($resolvedSort, $sortDir): int {
            $cmp = strcasecmp((string) ($a['cells'][$resolvedSort] ?? ''), (string) ($b['cells'][$resolvedSort] ?? ''));

            return $sortDir === 'desc' ? -$cmp : $cmp;
        });

        $total = count($combined);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);
        $slice = array_slice($combined, ($clampedPage - 1) * $perPage, $perPage);

        return $this->payload(
            entity: 'source_documents',
            title: __('table.lookup.titles.source_documents'),
            columns: [
                ['key' => 'doc_type', 'label' => __('table.lookup.columns.type'), 'sortable' => true, 'filterable' => true, 'width' => '120px'],
                ['key' => 'doc_number', 'label' => __('table.lookup.columns.document_number'), 'sortable' => true, 'filterable' => true, 'width' => '175px'],
                ['key' => 'supplier_name', 'label' => __('table.lookup.columns.supplier_name'), 'sortable' => true, 'filterable' => true, 'width' => '230px', 'grow' => true],
                ['key' => 'doc_date', 'label' => __('table.lookup.columns.date'), 'sortable' => false, 'filterable' => false, 'width' => '118px'],
                ['key' => 'amount', 'label' => __('table.lookup.columns.amount'), 'sortable' => false, 'filterable' => false, 'align' => 'right', 'width' => '145px'],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => true, 'filterable' => true, 'width' => '150px'],
            ],
            rows: $slice,
            total: $total,
            page: $clampedPage,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'source_documents'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryPeriods(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $q = Period::query();
        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('name', 'like', $like)
                    ->orWhereRaw('CAST(year AS CHAR) LIKE ?', [$like]);
            });
        }
        if (isset($filters['name'])) {
            $this->applySqlCriterion($q, 'name', $filters['name']);
        }
        if (isset($filters['year'])) {
            $this->applySqlCriterion($q, 'year', $filters['year'], 'number');
        }
        if (isset($filters['status'])) {
            $statusCrit = $filters['status'];
            $openTokens = ['open', 'active', 'aktif', 'buka', '1', 'true', (string) __('table.lookup.active')];
            $closedTokens = ['closed', 'inactive', 'nonaktif', 'tutup', '0', 'false', (string) __('table.lookup.inactive')];
            $matchesAny = fn (array $tokens): bool => match ($statusCrit->op) {
                GridFilterCriterion::OP_EMPTY => false,
                GridFilterCriterion::OP_NOT_EMPTY => true,
                GridFilterCriterion::OP_NOT_CONTAINS => ! collect($tokens)->contains(fn (string $t) => $this->matchesInMemoryCriterion($t, new GridFilterCriterion('status', GridFilterCriterion::OP_CONTAINS, val: $statusCrit->val))),
                GridFilterCriterion::OP_NEQ => ! collect($tokens)->contains(fn (string $t) => $this->matchesInMemoryCriterion($t, new GridFilterCriterion('status', GridFilterCriterion::OP_EQ, val: $statusCrit->val))),
                default => collect($tokens)->contains(fn (string $t) => $this->matchesInMemoryCriterion($t, $statusCrit)),
            };
            $matchOpen = $matchesAny($openTokens);
            $matchClosed = $matchesAny($closedTokens);
            if ($matchOpen && ! $matchClosed) {
                $q->where('status', 'open');
            } elseif (! $matchOpen && $matchClosed) {
                $q->where('status', '!=', 'open');
            } elseif (! $matchOpen && ! $matchClosed) {
                $q->whereRaw('1 = 0');
            }
        }

        $resolvedSort = in_array($sortCol, ['year', 'month', 'name'], true) ? $sortCol : 'year';
        $dir = $sortCol === '' ? 'desc' : $sortDir;
        $q->orderBy($resolvedSort, $dir)->orderBy('month', 'desc')->orderBy('id', 'desc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $p) {
            /** @var Period $p */
            $label = (string) $p->display_label;
            $rows[] = [
                'value' => (string) $p->id,
                'label' => $label,
                'code' => (string) $p->year,
                'cells' => [
                    'name' => $label,
                    'year' => (string) $p->year,
                    'month' => $p->is_annual ? __('purchasing.copy.annual') : str_pad((string) ($p->month ?? ''), 2, '0', STR_PAD_LEFT),
                    'status' => $p->status === 'open' ? __('table.lookup.active') : __('table.lookup.inactive'),
                ],
                // year/month let a page turn picked periods into a month range (vs Best period zoom).
                'meta' => ['id' => $p->id, 'status' => (string) $p->status, 'year' => (int) $p->year, 'month' => $p->is_annual ? null : (int) $p->month],
            ];
        }

        return $this->payload(
            entity: 'periods',
            title: __('table.lookup.titles.periods'),
            columns: [
                ['key' => 'name', 'label' => __('table.lookup.columns.period'), 'sortable' => true, 'filterable' => true, 'width' => '220px', 'grow' => true],
                ['key' => 'year', 'label' => __('table.lookup.columns.year'), 'type' => 'number', 'sortable' => true, 'filterable' => true, 'width' => '108px'],
                ['key' => 'month', 'label' => __('table.lookup.columns.month'), 'sortable' => true, 'filterable' => false, 'width' => '96px'],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => false, 'filterable' => true, 'width' => '140px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $dir,
            actions: $this->resolveEntityActions($actor, 'periods'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryMaterials(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage, string $valueKey = 'hash'): array
    {
        $q = MaterialMaster::query()->where('is_active', true);
        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('material_code', 'like', $like)
                    ->orWhere('raw_category', 'like', $like)
                    ->orWhere('hs_category', 'like', $like);
            });
        }
        foreach (['material_code', 'raw_category', 'hs_category', 'density_profile'] as $col) {
            if (isset($filters[$col])) {
                $this->applySqlCriterion($q, $col, $filters[$col]);
            }
        }

        $resolvedSort = in_array($sortCol, ['material_code', 'raw_category', 'hs_category', 'density_profile'], true) ? $sortCol : 'material_code';
        $q->orderBy($resolvedSort, $sortDir)->orderBy('id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $m) {
            /** @var MaterialMaster $m */
            $rows[] = [
                'value' => $valueKey === 'code'
                    ? (string) ($m->normalized_code ?: $m->material_code)
                    : (string) $m->material_code,
                'label' => (string) $m->material_code,
                'code' => (string) $m->material_code,
                'cells' => [
                    'material_code' => (string) $m->material_code,
                    'raw_category' => (string) ($m->raw_category ?: '-'),
                    'hs_category' => (string) ($m->hs_category ?: '-'),
                    'density_profile' => (string) ($m->density_profile ?: '-'),
                ],
                'meta' => [
                    'material_master_id' => $m->id,
                    'hs_category' => $m->hs_category,
                    'density_profile' => $m->density_profile,
                ],
            ];
        }

        return $this->payload(
            entity: 'materials',
            title: __('table.lookup.titles.materials'),
            columns: [
                ['key' => 'material_code', 'label' => __('table.lookup.columns.material_code'), 'sortable' => true, 'filterable' => true, 'width' => '220px', 'grow' => true],
                ['key' => 'raw_category', 'label' => __('table.lookup.columns.category'), 'sortable' => true, 'filterable' => true, 'width' => '170px', 'grow' => true],
                ['key' => 'hs_category', 'label' => __('table.lookup.columns.hs_category'), 'sortable' => true, 'filterable' => true, 'width' => '170px'],
                ['key' => 'density_profile', 'label' => __('table.lookup.columns.density'), 'sortable' => true, 'filterable' => true, 'width' => '170px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'materials'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryHsCodeRules(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $q = HsCodeRule::query()->where('status', HsCodeRule::STATUS_ACTIVE);
        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('hs_code', 'like', $like)
                    ->orWhere('material_category', 'like', $like)
                    ->orWhere('shape', 'like', $like);
            });
        }
        foreach (['hs_code', 'material_category', 'shape'] as $col) {
            if (isset($filters[$col])) {
                $this->applySqlCriterion($q, $col, $filters[$col]);
            }
        }

        $resolvedSort = in_array($sortCol, ['hs_code', 'material_category', 'shape', 'priority'], true) ? $sortCol : 'hs_code';
        $q->orderBy($resolvedSort, $sortDir)->orderBy('priority', 'asc')->orderBy('id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $r) {
            /** @var HsCodeRule $r */
            $conds = is_array($r->conditions) && $r->conditions !== []
                ? json_encode($r->conditions, JSON_UNESCAPED_UNICODE)
                : '-';
            $rows[] = [
                'value' => (string) $r->hs_code,
                'label' => (string) $r->hs_code,
                'code' => (string) $r->hs_code,
                'cells' => [
                    'hs_code' => (string) $r->hs_code,
                    'material_category' => (string) ($r->material_category ?: '-'),
                    'shape' => (string) ($r->shape ?: '-'),
                    'conditions' => (string) $conds,
                    'priority' => (string) ($r->priority ?? ''),
                ],
                'meta' => ['rule_id' => $r->id, 'material_category' => $r->material_category, 'shape' => $r->shape],
            ];
        }

        return $this->payload(
            entity: 'hs_code_rules',
            title: __('table.lookup.titles.hs_code_rules'),
            columns: [
                ['key' => 'hs_code', 'label' => __('table.lookup.columns.hs_code'), 'sortable' => true, 'filterable' => true, 'width' => '140px'],
                ['key' => 'material_category', 'label' => __('table.lookup.columns.category'), 'sortable' => true, 'filterable' => true, 'width' => '170px'],
                ['key' => 'shape', 'label' => __('table.lookup.columns.shape'), 'sortable' => true, 'filterable' => true, 'width' => '120px'],
                ['key' => 'conditions', 'label' => __('table.lookup.columns.conditions'), 'sortable' => false, 'filterable' => false, 'width' => '280px', 'grow' => true],
                ['key' => 'priority', 'label' => __('table.lookup.columns.priority'), 'sortable' => true, 'filterable' => false, 'align' => 'right', 'width' => '104px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'hs_code_rules'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryLocalPrs(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $latestPerPr = LocalPurchaseOrder::query()
            ->selectRaw('MAX(id) as latest_id')
            ->whereNotNull('pr_number')
            ->where('pr_number', '!=', '')
            ->where('status', '!=', LocalPurchaseOrder::STATUS_CANCELLED)
            ->groupByRaw('LOWER(TRIM(pr_number))');

        $q = LocalPurchaseOrder::query()
            ->joinSub($latestPerPr, 'latest_local_prs', static function ($join): void {
                $join->on('latest_local_prs.latest_id', '=', 'local_purchase_orders.id');
            })
            ->select([
                'local_purchase_orders.id',
                'local_purchase_orders.pr_number',
                'local_purchase_orders.po_number',
                'local_purchase_orders.status',
                'local_purchase_orders.po_date',
            ]);

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search, '!').'%';
            $q->where(static function (Builder $sub) use ($like): void {
                $sub->whereRaw("local_purchase_orders.pr_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("local_purchase_orders.po_number LIKE ? ESCAPE '!'", [$like]);
            });
        }

        if (isset($filters['pr_number'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.pr_number', $filters['pr_number']);
        }
        if (isset($filters['po_number'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.po_number', $filters['po_number']);
        }
        if (isset($filters['status'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.status', $filters['status']);
        }

        $sortMap = [
            'pr_number' => 'local_purchase_orders.pr_number',
            'po_number' => 'local_purchase_orders.po_number',
            'status' => 'local_purchase_orders.status',
            'po_date' => 'local_purchase_orders.po_date',
        ];
        $resolvedSort = array_key_exists($sortCol, $sortMap) ? $sortCol : 'pr_number';
        $resolvedDir = $sortCol === '' ? 'asc' : $sortDir;
        $q->orderBy($sortMap[$resolvedSort], $resolvedDir)->orderByDesc('local_purchase_orders.id');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $showRoute = $actor->role === 'purchasing'
            ? 'purchasing.local-procurement.show'
            : 'finance.local-procurement.show';
        $canOpenShow = in_array((string) $actor->role, ['admin', 'finance', 'purchasing'], true)
            && app(MenuAccessService::class)->canAccessRoute($actor, $showRoute);

        $rows = [];
        foreach ($paginator->items() as $po) {
            /** @var LocalPurchaseOrder $po */
            $num = trim((string) $po->pr_number);
            if ($num === '') {
                continue;
            }
            $rows[] = [
                'value' => $num,
                'label' => $num,
                'code' => $num,
                'cells' => [
                    'pr_number' => $num,
                    'po_number' => (string) $po->po_number,
                    'status' => StatusHelper::localFinanceLabel($po->status),
                    'po_date' => $po->po_date?->format('d/m/Y') ?? '-',
                ],
                'meta' => [
                    'id' => $po->id,
                    'hash' => $po->hash,
                    'url' => $canOpenShow ? $this->safeRoutePath($showRoute, $po) : null,
                ],
            ];
        }

        return $this->payload(
            entity: 'local_prs',
            title: __('table.lookup.titles.local_prs'),
            columns: [
                ['key' => 'pr_number', 'label' => __('table.lookup.columns.pr_number'), 'sortable' => true, 'filterable' => true, 'width' => '210px', 'grow' => true],
                ['key' => 'po_number', 'label' => __('table.lookup.columns.po_number'), 'sortable' => true, 'filterable' => true, 'width' => '170px'],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => true, 'filterable' => true, 'width' => '145px'],
                ['key' => 'po_date', 'label' => __('table.lookup.columns.date'), 'sortable' => true, 'filterable' => false, 'width' => '125px'],
            ],
            rows: $rows,
            total: (int) $paginator->total(),
            page: (int) $paginator->currentPage(),
            perPage: (int) $paginator->perPage(),
            lastPage: (int) $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $resolvedDir,
            actions: $this->resolveEntityActions($actor, 'local_prs'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryLocalPos(
        User $actor,
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
        string $context,
        string $valueKey,
    ): array {
        $q = LocalPurchaseOrder::query()->with(['supplier.supplier']);
        if ($context === 'local') {
            $q->where('local_purchase_orders.status', '!=', LocalPurchaseOrder::STATUS_CANCELLED)
                ->whereHas('supplier', static fn (Builder $s) => $s->localEligible());
        }

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search, '!').'%';
            $q->where(static function (Builder $sub) use ($like): void {
                $sub->whereRaw("local_purchase_orders.po_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("local_purchase_orders.pr_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('supplier', static fn (Builder $u) => $u
                        ->whereRaw("users.name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereHas('supplier', static fn (Builder $p) => $p->whereRaw("suppliers.company_name LIKE ? ESCAPE '!'", [$like])));
            });
        }

        if (isset($filters['po_number'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.po_number', $filters['po_number']);
        }
        if (isset($filters['pr_number'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.pr_number', $filters['pr_number']);
        }
        if (isset($filters['supplier_name'])) {
            $this->applySqlOrNegatable($q, $filters['supplier_name'], function (Builder $sub, GridFilterCriterion $crit): void {
                $sub->whereHas('supplier', function (Builder $u) use ($crit): void {
                    $this->applySqlCriterion($u, 'users.name', $crit);
                    $u->orWhereHas('supplier', fn (Builder $p) => $this->applySqlCriterion($p, 'suppliers.company_name', $crit));
                });
            });
        }
        if (isset($filters['status'])) {
            $this->applySqlCriterion($q, 'local_purchase_orders.status', $filters['status']);
        }

        $sortMap = [
            'po_number' => 'local_purchase_orders.po_number',
            'pr_number' => 'local_purchase_orders.pr_number',
            'po_date' => 'local_purchase_orders.po_date',
            'total_amount' => 'local_purchase_orders.total_amount',
            'status' => 'local_purchase_orders.status',
        ];
        $resolvedSort = array_key_exists($sortCol, $sortMap) ? $sortCol : 'po_date';
        $resolvedDir = $sortCol === '' ? 'desc' : $sortDir;
        $q->orderBy($sortMap[$resolvedSort], $resolvedDir)->orderByDesc('local_purchase_orders.id');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $showRoute = $actor->role === 'purchasing' ? 'purchasing.local-procurement.show' : 'finance.local-procurement.show';

        $rows = [];
        foreach ($paginator->items() as $po) {
            /** @var LocalPurchaseOrder $po */
            $supName = trim((string) ($po->supplier?->supplier?->company_name ?: $po->supplier?->name ?: '-'));
            $val = $valueKey === 'id' ? (string) $po->id : (string) $po->hash;
            $prNumber = trim((string) ($po->pr_number ?? ''));

            $rows[] = [
                'value' => $val,
                'label' => (string) $po->po_number,
                'code' => (string) $po->po_number,
                'cells' => [
                    'po_number' => (string) $po->po_number,
                    'pr_number' => $prNumber !== '' ? $prNumber : '-',
                    'supplier_name' => $supName,
                    'po_date' => $po->po_date ? BusinessTime::format($po->po_date, 'd/m/Y') : '-',
                    'total_amount' => $this->formatIdr((string) ($po->total_amount ?? '0')),
                    'status' => StatusHelper::localFinanceLabel($po->status),
                ],
                'meta' => [
                    'id' => $po->id,
                    'hash' => $po->hash,
                    'url' => in_array((string) $actor->role, ['finance', 'purchasing'], true)
                        ? $this->safeRoutePath($showRoute, $po)
                        : null,
                ],
            ];
        }

        return $this->payload(
            entity: 'local_pos',
            title: __('table.lookup.titles.local_pos'),
            columns: [
                ['key' => 'po_number', 'label' => __('table.lookup.columns.po_number'), 'sortable' => true, 'filterable' => true, 'width' => '165px'],
                ['key' => 'pr_number', 'label' => __('table.lookup.columns.pr_number'), 'sortable' => true, 'filterable' => true, 'width' => '165px'],
                ['key' => 'supplier_name', 'label' => __('table.lookup.columns.supplier_name'), 'sortable' => false, 'filterable' => true, 'width' => '230px', 'grow' => true],
                ['key' => 'po_date', 'label' => __('table.lookup.columns.date'), 'sortable' => true, 'filterable' => false, 'width' => '118px'],
                ['key' => 'total_amount', 'label' => __('table.lookup.columns.amount'), 'sortable' => true, 'filterable' => false, 'align' => 'right', 'width' => '150px'],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => true, 'filterable' => true, 'width' => '145px'],
            ],
            rows: $rows,
            total: (int) $paginator->total(),
            page: (int) $paginator->currentPage(),
            perPage: (int) $paginator->perPage(),
            lastPage: (int) $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $resolvedDir,
            actions: $this->resolveEntityActions($actor, 'local_pos'),
            context: $context,
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryDepartments(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage, string $valueKey, string $exclude = ''): array
    {
        $q = Department::active();
        if ($exclude !== '') {
            $excludedId = HashidCodec::decode($exclude);
            if ($excludedId !== null) {
                $q->where('departments.id', '!=', $excludedId);
            }
        }
        if ($search !== '') {
            $q->where('name', 'like', '%'.GridQueryApplier::escapeLike($search).'%');
        }
        if (isset($filters['name'])) {
            $this->applySqlCriterion($q, 'name', $filters['name']);
        }

        $resolvedSort = in_array($sortCol, ['name', 'dept_head_approval_mode'], true) ? $sortCol : 'name';
        $q->orderBy($resolvedSort, $sortDir)->orderBy('id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $d) {
            /** @var Department $d */
            $val = $valueKey === 'id' ? (string) $d->id : (string) $d->hash;
            $rows[] = [
                'value' => $val,
                'label' => (string) $d->name,
                'code' => strtoupper(substr((string) $d->hash, 0, 6)),
                'cells' => [
                    'name' => (string) $d->name,
                    'dept_head_approval_mode' => (string) ($d->dept_head_approval_mode ?: '-'),
                    'status' => $d->is_active ? __('table.lookup.active') : __('table.lookup.inactive'),
                ],
                'meta' => [
                    'id' => $d->id,
                    'hash' => $d->hash,
                    'url' => in_array((string) $actor->role, ['admin', 'finance', 'purchasing'], true)
                        ? $this->safeRoutePath("{$actor->role}.departments.show", $d)
                        : null,
                ],
            ];
        }

        return $this->payload(
            entity: 'departments',
            title: __('table.lookup.titles.departments'),
            columns: [
                ['key' => 'name', 'label' => __('table.lookup.columns.department'), 'sortable' => true, 'filterable' => true, 'width' => '260px', 'grow' => true],
                ['key' => 'dept_head_approval_mode', 'label' => __('table.lookup.columns.approval_mode'), 'sortable' => true, 'filterable' => false, 'width' => '190px'],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => false, 'filterable' => false, 'width' => '140px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'departments'),
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryEmployees(
        User $actor,
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
        string $context,
        string $valueKey,
        string $exclude = '',
    ): array {
        $q = Employee::query()->with([
            'departmentRef:id,name',
            'user:id,name,email,role,is_active,account_status',
        ]);

        if ($context === 'local') {
            $q->where('employees.is_active', true)
                ->whereNotNull('employees.user_id')
                ->whereHas('user', static fn (Builder $u) => $u
                    ->where('users.is_active', true)
                    ->where('users.account_status', User::ACCOUNT_STATUS_ACTIVE));
        }

        if ($exclude !== '') {
            $excludedDepartmentId = HashidCodec::decode($exclude);
            if ($excludedDepartmentId !== null) {
                $q->where(static function (Builder $sub) use ($excludedDepartmentId): void {
                    $sub->whereNull('employees.department_id')
                        ->orWhere('employees.department_id', '!=', $excludedDepartmentId);
                });
            }
        }

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search, '!').'%';
            $q->where(static function (Builder $sub) use ($like): void {
                $sub->whereRaw("employees.name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("employees.npk LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("employees.department LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('departmentRef', static fn (Builder $d) => $d->whereRaw("departments.name LIKE ? ESCAPE '!'", [$like]));
            });
        }

        if (isset($filters['name'])) {
            $this->applySqlCriterion($q, 'employees.name', $filters['name']);
        }
        if (isset($filters['npk'])) {
            $this->applySqlCriterion($q, 'employees.npk', $filters['npk']);
        }
        if (isset($filters['department'])) {
            $this->applySqlOrNegatable($q, $filters['department'], function (Builder $sub, GridFilterCriterion $crit): void {
                $this->applySqlCriterion($sub, 'employees.department', $crit);
                $sub->orWhereHas('departmentRef', fn (Builder $d) => $this->applySqlCriterion($d, 'departments.name', $crit));
            });
        }

        $sortMap = [
            'name' => 'employees.name',
            'npk' => 'employees.npk',
            'department' => 'employees.department',
        ];
        $resolvedSort = array_key_exists($sortCol, $sortMap) ? $sortCol : 'name';
        $q->orderBy($sortMap[$resolvedSort], $sortDir)->orderBy('employees.id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $showRoute = match ((string) $actor->role) {
            'finance' => 'finance.employees.show',
            'ga', 'admin' => 'ga.employees.show',
            default => null,
        };

        $rows = [];
        foreach ($paginator->items() as $emp) {
            /** @var Employee $emp */
            $deptName = trim((string) ($emp->departmentRef?->name ?: $emp->department ?: '-'));
            $val = $valueKey === 'id' ? (string) $emp->id : (string) $emp->hash;
            $npk = trim((string) ($emp->npk ?? ''));

            $rows[] = [
                'value' => $val,
                'label' => (string) $emp->name,
                'code' => $npk !== '' ? $npk : strtoupper(substr((string) $emp->hash, 0, 6)),
                'cells' => [
                    'name' => (string) $emp->name,
                    'npk' => $npk !== '' ? $npk : '-',
                    'department' => $deptName !== '' ? $deptName : '-',
                    'status' => $emp->is_active ? __('table.lookup.active') : __('table.lookup.inactive'),
                ],
                'meta' => [
                    'id' => $emp->id,
                    'hash' => $emp->hash,
                    'url' => $showRoute !== null ? $this->safeRoutePath($showRoute, $emp) : null,
                ],
            ];
        }

        return $this->payload(
            entity: 'employees',
            title: __('table.lookup.titles.employees'),
            columns: [
                ['key' => 'name', 'label' => __('table.lookup.columns.name'), 'sortable' => true, 'filterable' => true, 'width' => '240px', 'grow' => true],
                ['key' => 'npk', 'label' => __('table.lookup.columns.npk'), 'sortable' => true, 'filterable' => true, 'width' => '130px'],
                ['key' => 'department', 'label' => __('table.lookup.columns.department'), 'sortable' => true, 'filterable' => true, 'width' => '210px', 'grow' => true],
                ['key' => 'status', 'label' => __('table.lookup.columns.status'), 'sortable' => false, 'filterable' => false, 'width' => '135px'],
            ],
            rows: $rows,
            total: (int) $paginator->total(),
            page: (int) $paginator->currentPage(),
            perPage: (int) $paginator->perPage(),
            lastPage: (int) $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'employees'),
            context: $context,
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryBanks(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $items = [];
        $seen = [];
        foreach (BankList::all() as $key => $rawName) {
            $name = is_string($rawName) ? trim($rawName) : trim((string) $key);
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $items[] = $name;
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $items = array_values(array_filter($items, static fn (string $name): bool => str_contains(mb_strtolower($name), $needle)));
        }
        if (isset($filters['name'])) {
            $crit = $filters['name'];
            $items = array_values(array_filter($items, fn (string $name): bool => $this->matchesInMemoryCriterion($name, $crit)));
        }

        $resolvedSort = $sortCol === 'name' ? 'name' : 'name';
        usort($items, static function (string $a, string $b) use ($sortDir): int {
            $cmp = strcasecmp($a, $b);

            return $sortDir === 'desc' ? -$cmp : $cmp;
        });

        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);
        $slice = array_slice($items, ($clampedPage - 1) * $perPage, $perPage);

        $rows = array_map(static fn (string $name): array => [
            'value' => $name,
            'label' => $name,
            'code' => $name,
            'cells' => [
                'name' => $name,
            ],
            'meta' => [],
        ], $slice);

        return $this->payload(
            entity: 'banks',
            title: __('table.lookup.titles.banks'),
            columns: [
                ['key' => 'name', 'label' => __('table.lookup.columns.bank_name'), 'sortable' => true, 'filterable' => true, 'width' => '320px', 'grow' => true],
            ],
            rows: $rows,
            total: $total,
            page: $clampedPage,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryUsers(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage, string $context): array
    {
        $q = User::query()
            ->whereIn('role', EmployeeAccountService::linkableRolesFor($actor))
            ->where('is_active', true)
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE);

        if ($context === 'unlinked') {
            $q->whereDoesntHave('employee');
        }

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('role', 'like', $like);
            });
        }
        foreach (['name', 'email', 'role'] as $col) {
            if (isset($filters[$col])) {
                $this->applySqlCriterion($q, $col, $filters[$col]);
            }
        }

        $resolvedSort = in_array($sortCol, ['name', 'email', 'role'], true) ? $sortCol : 'name';
        $q->orderBy($resolvedSort, $sortDir)->orderBy('id', 'asc');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $u) {
            /** @var User $u */
            $rows[] = [
                'value' => (string) $u->id,
                'label' => $u->name.' ('.$u->email.')',
                'code' => (string) $u->id,
                'cells' => [
                    'name' => (string) $u->name,
                    'email' => (string) $u->email,
                    'role' => strtoupper((string) $u->role),
                ],
                'meta' => [
                    'id' => $u->id,
                    'email' => $u->email,
                    'url' => $actor->role === 'admin' ? $this->safeRoutePath('admin.users.edit', $u) : null,
                ],
            ];
        }

        return $this->payload(
            entity: 'users',
            title: __('table.lookup.titles.users'),
            columns: [
                ['key' => 'name', 'label' => __('table.lookup.columns.name'), 'sortable' => true, 'filterable' => true, 'width' => '240px', 'grow' => true],
                ['key' => 'email', 'label' => __('table.lookup.columns.email'), 'sortable' => true, 'filterable' => true, 'width' => '260px', 'grow' => true],
                ['key' => 'role', 'label' => __('table.lookup.columns.role'), 'sortable' => true, 'filterable' => true, 'width' => '140px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            actions: $this->resolveEntityActions($actor, 'users', $context),
            context: $context,
        );
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function querySupplierMaterials(User $user, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $q = QuotationItem::query()
            ->join('quotations', 'quotations.id', '=', 'quotation_items.quotation_id')
            ->join('pr_items', 'pr_items.id', '=', 'quotation_items.pr_item_id')
            ->select([
                'pr_items.material_name',
                'pr_items.shape',
                DB::raw('MAX(quotations.currency) as latest_currency'),
                DB::raw('COUNT(*) as quotes_count'),
            ])
            ->whereNotNull('pr_items.material_name')
            ->where('pr_items.material_name', '!=', '')
            ->groupBy('pr_items.material_name', 'pr_items.shape');

        if ($user->isSupplier()) {
            $q->where('quotations.supplier_id', $user->id);
        } else {
            SealedOffers::whereUnsealed($q, 'pr_items.pr_id');
        }

        if ($search !== '') {
            $like = '%'.GridQueryApplier::escapeLike($search).'%';
            $q->where(function (Builder $sub) use ($like): void {
                $sub->where('pr_items.material_name', 'like', $like)
                    ->orWhere('pr_items.shape', 'like', $like);
            });
        }
        if (isset($filters['material_name'])) {
            $this->applySqlCriterion($q, 'pr_items.material_name', $filters['material_name']);
        }
        if (isset($filters['shape'])) {
            $this->applySqlCriterion($q, 'pr_items.shape', $filters['shape']);
        }

        $all = $q->limit(250)->get()->map(static fn ($row): array => [
            'value' => (string) $row->material_name,
            'label' => (string) $row->material_name,
            'code' => (string) $row->material_name,
            'cells' => [
                'material_name' => (string) $row->material_name,
                'shape' => (string) ($row->shape ?: '-'),
                'currency' => (string) ($row->latest_currency ?: '-'),
                'quotes_count' => (string) ((int) $row->quotes_count),
            ],
            'meta' => ['shape' => (string) ($row->shape ?? '')],
        ])->all();

        $resolvedSort = in_array($sortCol, ['material_name', 'shape', 'currency'], true) ? $sortCol : 'material_name';
        usort($all, static function (array $a, array $b) use ($resolvedSort, $sortDir): int {
            $cmp = strcasecmp((string) ($a['cells'][$resolvedSort] ?? ''), (string) ($b['cells'][$resolvedSort] ?? ''));

            return $sortDir === 'desc' ? -$cmp : $cmp;
        });

        $total = count($all);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);
        $slice = array_slice($all, ($clampedPage - 1) * $perPage, $perPage);

        return $this->payload(
            entity: 'supplier_materials',
            title: __('table.lookup.titles.supplier_materials'),
            columns: [
                ['key' => 'material_name', 'label' => __('table.lookup.columns.material_name'), 'sortable' => true, 'filterable' => true, 'width' => '240px', 'grow' => true],
                ['key' => 'shape', 'label' => __('table.lookup.columns.shape'), 'sortable' => true, 'filterable' => true, 'width' => '124px'],
                ['key' => 'currency', 'label' => __('table.lookup.columns.currency'), 'sortable' => true, 'filterable' => false, 'width' => '112px'],
                ['key' => 'quotes_count', 'label' => __('table.lookup.columns.records'), 'sortable' => false, 'filterable' => false, 'align' => 'right', 'width' => '110px'],
            ],
            rows: $slice,
            total: $total,
            page: $clampedPage,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * Infor LN "Units by Unit Set" lookup (`tcmcs0101m000` / `001 Standard Unit Set` parity).
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryUnits(
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
    ): array {
        $yesLabel = __('table.lookup.yes');
        $noLabel = __('table.lookup.no');
        $boolKeys = ['inventory', 'order_management', 'manufacturing', 'price', 'storage'];

        $matchesBool = function (string $raw, GridFilterCriterion $crit) use ($yesLabel, $noLabel): bool {
            $expected = strtolower($raw) === 'yes';
            $canonical = $expected ? 'Yes' : 'No';
            $display = $expected ? $yesLabel : $noLabel;
            if (in_array($crit->op, [GridFilterCriterion::OP_NOT_CONTAINS, GridFilterCriterion::OP_NEQ], true)) {
                return $this->matchesInMemoryCriterion($canonical, $crit) && $this->matchesInMemoryCriterion($display, $crit);
            }

            return $this->matchesInMemoryCriterion($canonical, $crit) || $this->matchesInMemoryCriterion($display, $crit);
        };

        $searchLower = mb_strtolower(trim($search));
        $filtered = array_values(array_filter(UnitCatalog::all(), function (array $row) use ($searchLower, $filters, $boolKeys, $matchesBool): bool {
            if ($searchLower !== '') {
                $hit = str_contains(mb_strtolower($row['code']), $searchLower)
                    || str_contains(mb_strtolower($row['description']), $searchLower);
                if (! $hit) {
                    return false;
                }
            }

            foreach ($filters as $col => $crit) {
                if ($col === 'code' && ! $this->matchesInMemoryCriterion($row['code'], $crit)) {
                    return false;
                }
                if ($col === 'description' && ! $this->matchesInMemoryCriterion($row['description'], $crit)) {
                    return false;
                }
                if (in_array($col, $boolKeys, true) && ! $matchesBool((string) $row[$col], $crit)) {
                    return false;
                }
            }

            return true;
        }));

        $sortable = ['code', 'description', ...$boolKeys];
        $resolvedSort = in_array($sortCol, $sortable, true) ? $sortCol : 'code';
        usort($filtered, static function (array $a, array $b) use ($resolvedSort, $sortDir): int {
            $cmp = strcasecmp((string) ($a[$resolvedSort] ?? ''), (string) ($b[$resolvedSort] ?? ''));
            if ($cmp === 0) {
                $cmp = strcasecmp($a['code'], $b['code']);
            }

            return $sortDir === 'desc' ? -$cmp : $cmp;
        });

        $rows = array_map(static function (array $row) use ($yesLabel, $noLabel): array {
            $fmtBool = static fn (string $v): string => strtolower($v) === 'yes' ? $yesLabel : $noLabel;

            return [
                'value' => $row['code'],
                'label' => $row['code'],
                'code' => $row['code'],
                'cells' => [
                    'code' => $row['code'],
                    'description' => $row['description'],
                    'inventory' => $fmtBool($row['inventory']),
                    'order_management' => $fmtBool($row['order_management']),
                    'manufacturing' => $fmtBool($row['manufacturing']),
                    'price' => $fmtBool($row['price']),
                    'storage' => $fmtBool($row['storage']),
                ],
                'meta' => [
                    'code' => $row['code'],
                    'description' => $row['description'],
                ],
            ];
        }, $filtered);

        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);
        $slice = array_slice($rows, ($clampedPage - 1) * $perPage, $perPage);

        $boolFilterOptions = [
            ['value' => 'Yes', 'label' => $yesLabel],
            ['value' => 'No', 'label' => $noLabel],
        ];

        return $this->payload(
            entity: 'units',
            title: __('table.lookup.titles.units'),
            columns: [
                ['key' => 'code', 'label' => __('table.lookup.columns.unit'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'text', 'width' => '108px'],
                ['key' => 'description', 'label' => '', 'aria_label' => __('table.lookup.columns.description'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'text', 'width' => '180px', 'grow' => true],
                ['key' => 'inventory', 'label' => __('table.lookup.columns.inventory'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'select', 'filter_options' => $boolFilterOptions, 'width' => '115px'],
                ['key' => 'order_management', 'label' => __('table.lookup.columns.order_management'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'select', 'filter_options' => $boolFilterOptions, 'width' => '155px'],
                ['key' => 'manufacturing', 'label' => __('table.lookup.columns.manufacturing'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'select', 'filter_options' => $boolFilterOptions, 'width' => '135px'],
                ['key' => 'price', 'label' => __('table.lookup.columns.price'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'select', 'filter_options' => $boolFilterOptions, 'width' => '105px'],
                ['key' => 'storage', 'label' => __('table.lookup.columns.storage'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'select', 'filter_options' => $boolFilterOptions, 'width' => '110px'],
            ],
            rows: $slice,
            total: $total,
            page: $clampedPage,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
            contextBar: [
                'label' => __('table.lookup.unit_set'),
                'code' => '001',
                'name' => __('table.lookup.standard_unit_set'),
            ],
        );
    }

    private function formatIdr(string $amount): string
    {
        $normalized = Money::normalize($amount, 0);

        return 'Rp '.$this->formatter->number($normalized, 'indonesian');
    }

    /**
     * PRs eligible for Inter-Supplier comparison (same rule as the PR picker). The value is the
     * PR hash that `comparison.inter-supplier?pr_id=` already accepts.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryComparisonPrs(User $actor, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $q = ComparisonEligiblePrs::query($search);
        if (isset($filters['pr_number'])) {
            $this->applySqlCriterion($q, 'purchase_requisitions.pr_number', $filters['pr_number']);
        }
        if (isset($filters['period'])) {
            $this->applySqlOrNegatable($q, $filters['period'], function (Builder $sub, GridFilterCriterion $crit): void {
                $sub->whereHas('period', fn (Builder $p) => $this->applySqlCriterion($p, 'name', $crit));
            });
        }
        if (isset($filters['materials'])) {
            $this->applySqlOrNegatable($q, $filters['materials'], function (Builder $sub, GridFilterCriterion $crit): void {
                $sub->whereHas('items', fn (Builder $i) => $this->applySqlCriterion($i, 'material_name', $crit));
            });
        }

        $sortMap = [
            'pr_number' => 'purchase_requisitions.pr_number',
            'quotations' => 'eligible_quotations.quotation_count',
            'date' => 'purchase_requisitions.created_at',
        ];
        $resolvedSort = array_key_exists($sortCol, $sortMap) ? $sortCol : 'date';
        $dir = $sortCol === '' ? 'desc' : $sortDir;
        $q->orderBy($sortMap[$resolvedSort], $dir)->orderByDesc('purchase_requisitions.id');

        $paginator = $q->paginate($perPage, ['*'], 'page', $page);
        $formatter = app(RegionalDisplayFormatter::class);
        $rows = [];
        foreach ($paginator->items() as $pr) {
            /** @var PurchaseRequisition $pr */
            $option = ComparisonEligiblePrs::option($pr);
            $rows[] = [
                'value' => $option['id'],
                'label' => $option['prNumber'],
                'code' => $option['prNumber'],
                'cells' => [
                    'pr_number' => $option['prNumber'],
                    'period' => $option['period'],
                    'quotations' => $option['quotationCountLabel'],
                    'materials' => $option['previewMaterials'],
                    'date' => $pr->created_at ? $formatter->date($pr->created_at) : '',
                ],
                'meta' => [
                    'url' => $this->safeRoutePath('purchasing.requisitions.show', $pr),
                    'search_label' => $option['label'],
                ],
            ];
        }

        return $this->payload(
            entity: 'comparison_prs',
            title: __('table.lookup.titles.comparison_prs'),
            columns: [
                ['key' => 'pr_number', 'label' => __('table.lookup.columns.pr_number'), 'sortable' => true, 'filterable' => true, 'width' => '175px'],
                ['key' => 'period', 'label' => __('table.lookup.columns.period'), 'sortable' => false, 'filterable' => true, 'width' => '160px'],
                ['key' => 'quotations', 'label' => __('table.lookup.columns.quotations'), 'sortable' => true, 'filterable' => false, 'width' => '120px'],
                ['key' => 'materials', 'label' => __('table.lookup.columns.materials'), 'sortable' => false, 'filterable' => true, 'width' => '280px', 'grow' => true],
                ['key' => 'date', 'label' => __('table.lookup.columns.date'), 'sortable' => true, 'filterable' => false, 'width' => '125px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $dir,
            actions: $this->resolveEntityActions($actor, 'comparison_prs'),
        );
    }

    /**
     * Unified Historical Comparison suppliers: portal suppliers plus unlinked external
     * vendors present in historical_benchmark_lines. The value matches `#historicalSupplierSelect`.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryHistoricalSuppliers(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $needle = static fn (string $value): string => mb_strtolower(trim($value));
        $suppliers = app(HistoricalPriceQueryService::class)->historicalSuppliers()
            ->map(static fn (array $s): array => [
                'value' => (string) $s['value'],
                'label' => (string) $s['label'],
                'supplier_name' => (string) $s['name'],
                'source' => (string) ($s['sublabel'] ?? ''),
                'code' => (string) ($s['code'] ?? '-'),
            ]);

        if ($search !== '') {
            $term = $needle($search);
            $suppliers = $suppliers->filter(static fn (array $s): bool => str_contains($needle($s['supplier_name']), $term)
                || str_contains($needle($s['source']), $term)
                || str_contains($needle($s['code']), $term));
        }

        foreach (['supplier_name', 'source', 'code'] as $field) {
            if (isset($filters[$field])) {
                $crit = $filters[$field];
                $suppliers = $suppliers->filter(fn (array $s): bool => $this->matchesInMemoryCriterion($s[$field], $crit));
            }
        }

        $resolvedSort = in_array($sortCol, ['supplier_name', 'source', 'code'], true) ? $sortCol : 'supplier_name';
        $suppliers = $suppliers->sort(static function (array $a, array $b) use ($resolvedSort, $sortDir): int {
            $cmp = strnatcasecmp($a[$resolvedSort], $b[$resolvedSort]) ?: strnatcasecmp($a['supplier_name'], $b['supplier_name']);

            return $sortDir === 'desc' ? -$cmp : $cmp;
        })->values();

        $total = $suppliers->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $rows = $suppliers->slice(($page - 1) * $perPage, $perPage)->map(static fn (array $s): array => [
            'value' => $s['value'],
            'label' => $s['label'],
            'code' => $s['code'] !== '-' ? $s['code'] : $s['supplier_name'],
            'cells' => [
                'supplier_name' => $s['supplier_name'],
                'source' => $s['source'],
                'code' => $s['code'],
            ],
            'meta' => [],
        ])->values()->all();

        return $this->payload(
            entity: 'historical_suppliers',
            title: __('table.lookup.titles.historical_suppliers'),
            columns: [
                ['key' => 'supplier_name', 'label' => __('table.lookup.columns.supplier_name'), 'sortable' => true, 'filterable' => true, 'width' => '260px', 'grow' => true],
                ['key' => 'source', 'label' => __('table.lookup.columns.source'), 'sortable' => true, 'filterable' => true, 'width' => '170px'],
                ['key' => 'code', 'label' => __('table.lookup.columns.email'), 'sortable' => true, 'filterable' => true, 'width' => '220px', 'grow' => true],
            ],
            rows: $rows,
            total: $total,
            page: $page,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    private function matchesShapeCriterion(string $rawShape, GridFilterCriterion $criterion): bool
    {
        $label = $rawShape !== '' ? PrItem::shapeLabel($rawShape) : '';
        if (in_array($criterion->op, [GridFilterCriterion::OP_NOT_CONTAINS, GridFilterCriterion::OP_NEQ, GridFilterCriterion::OP_EMPTY], true)) {
            return $this->matchesInMemoryCriterion($rawShape, $criterion)
                && ($label === '' || $this->matchesInMemoryCriterion($label, $criterion));
        }

        return $this->matchesInMemoryCriterion($rawShape, $criterion)
            || ($label !== '' && $this->matchesInMemoryCriterion($label, $criterion));
    }

    /**
     * Materials with purchase history, optionally narrowed to one supplier (User hash or ext_<20hex>).
     * The value is the `name|shape` key used by the Historical material select (`materials[]`).
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryHistoricalMaterials(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage, mixed $supplierHash, mixed $shape = null): array
    {
        $supplierFilter = null;
        if (is_string($supplierHash) && $supplierHash !== '') {
            abort_if(ctype_digit($supplierHash), 404);
            if (HistoricalSupplierFilter::isExternalToken($supplierHash)) {
                $extName = app(HistoricalPriceQueryService::class)->resolveExternalBenchmarkSupplierByToken($supplierHash);
                abort_if($extName === null, 404);
                $supplierFilter = HistoricalSupplierFilter::external($extName);
            } else {
                try {
                    $supplier = (new User)->resolveRouteBinding($supplierHash);
                } catch (\Throwable) {
                    $supplier = null;
                }
                abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);
                $supplierFilter = HistoricalSupplierFilter::portal($supplier);
            }
        }

        $needle = static fn (string $value): string => mb_strtolower($value);
        $materials = app(HistoricalPriceQueryService::class)->historicalMaterialsForSupplier($supplierFilter)
            ->map(static fn (array $m): array => [
                'key' => (string) $m['key'],
                'name' => (string) $m['name'],
                'shape' => (string) ($m['shape'] ?? ''),
                'label' => (string) $m['label'],
                'key_dimensions' => implode(', ', $m['key_options'] ?? []),
            ]);

        // The page's Shape filter narrows the material options; keep the zoom in step so a pick is never dropped.
        if (is_string($shape) && in_array($shape, PrItem::SHAPES, true)) {
            $materials = $materials->filter(static fn (array $m): bool => $m['shape'] === $shape);
        }
        if ($search !== '') {
            $term = $needle($search);
            $materials = $materials->filter(static fn (array $m): bool => str_contains($needle($m['name']), $term) || str_contains($needle($m['shape']), $term));
        }
        foreach (['material_name' => 'name', 'shape' => 'shape'] as $filterKey => $field) {
            if (isset($filters[$filterKey])) {
                $crit = $filters[$filterKey];
                $materials = $materials->filter(function (array $m) use ($crit, $field): bool {
                    if ($field === 'shape') {
                        return $this->matchesShapeCriterion((string) $m['shape'], $crit);
                    }

                    return $this->matchesInMemoryCriterion((string) $m[$field], $crit);
                });
            }
        }

        $resolvedSort = in_array($sortCol, ['material_name', 'shape'], true) ? $sortCol : 'material_name';
        $field = $resolvedSort === 'shape' ? 'shape' : 'name';
        $materials = $materials->sort(static function (array $a, array $b) use ($field, $sortDir): int {
            $cmp = strnatcasecmp($a[$field], $b[$field]) ?: strnatcasecmp($a['key'], $b['key']);

            return $sortDir === 'desc' ? -$cmp : $cmp;
        })->values();

        $total = $materials->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $rows = $materials->slice(($page - 1) * $perPage, $perPage)->map(static fn (array $m): array => [
            'value' => $m['key'],
            'label' => $m['label'],
            'code' => $m['name'],
            'cells' => [
                'material_name' => $m['name'],
                'shape' => $m['shape'] !== '' ? PrItem::shapeLabel($m['shape']) : '',
                'key_dimensions' => $m['key_dimensions'],
            ],
            'meta' => [],
        ])->values()->all();

        return $this->payload(
            entity: 'historical_materials',
            title: __('table.lookup.titles.historical_materials'),
            columns: [
                ['key' => 'material_name', 'label' => __('table.lookup.columns.material_name'), 'sortable' => true, 'filterable' => true, 'width' => '240px', 'grow' => true],
                ['key' => 'shape', 'label' => __('table.lookup.columns.shape'), 'sortable' => true, 'filterable' => true, 'width' => '130px'],
                ['key' => 'key_dimensions', 'label' => __('table.lookup.columns.key_dimensions'), 'sortable' => false, 'filterable' => false, 'width' => '260px', 'grow' => true],
            ],
            rows: $rows,
            total: $total,
            page: $page,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * Items of one PR (hash) for Inter-Supplier (`comparison_pr_materials`, item id) or Historical
     * PR chart (`historical_pr_materials`, item hash). Missing or empty PR returns an empty table.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryComparisonPrMaterials(
        string $search,
        array $filters,
        string $sortCol,
        string $sortDir,
        int $page,
        int $perPage,
        mixed $prHash,
        bool $hashValue = false,
        string $entity = 'comparison_pr_materials',
    ): array {
        $items = collect();
        if (is_string($prHash) && $prHash !== '') {
            abort_if(ctype_digit($prHash), 404);
            try {
                $pr = (new PurchaseRequisition)->resolveRouteBinding($prHash);
            } catch (\Throwable) {
                $pr = null;
            }
            abort_unless($pr instanceof PurchaseRequisition, 404);
            $items = $pr->items()->orderBy('id')->get()->map(static function (PrItem $item) use ($hashValue): array {
                $row = [
                    'value' => $hashValue ? HashidCodec::encode($item->id) : (string) $item->id,
                    'name' => (string) $item->material_name,
                    'shape' => (string) ($item->shape ?? ''),
                    'dimensions' => $item->dimension_label,
                    'quantity' => (string) $item->quantity_value,
                ];
                if ($hashValue) {
                    $row['label'] = trim($item->material_name.' '.($item->shape ? '('.$item->shape.')' : '').' '.$item->dimension_label);
                }

                return $row;
            });
        }

        return $this->materialOptionsPayload($entity, $items, $search, $filters, $sortCol, $sortDir, $page, $perPage, [
            ['key' => 'dimensions', 'label' => __('table.lookup.columns.dimensions'), 'sortable' => false, 'filterable' => true, 'width' => '240px', 'grow' => true],
            ['key' => 'quantity', 'label' => __('table.lookup.columns.quantity'), 'sortable' => false, 'filterable' => false, 'width' => '108px'],
        ]);
    }

    /**
     * Materials with a current submitted/accepted offer (the vs Best material filter source). The
     * value is the `name|shape` key that `#vsBestMaterialSelect` options already carry.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryVsBestMaterials(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $materials = app(VsBestPriceQueryService::class)->vsBestMaterialOptions()->map(static fn (array $m): array => [
            'value' => $m['name'].'|'.($m['shape'] ?? ''),
            'name' => (string) $m['name'],
            'shape' => (string) ($m['shape'] ?? ''),
        ]);

        return $this->materialOptionsPayload('vs_best_materials', $materials, $search, $filters, $sortCol, $sortDir, $page, $perPage, []);
    }

    /**
     * Benchmark currencies of the Price Comparison pages (`ExchangeRate::CURRENCIES`): the zoom behind
     * "Comparison currency" and the Historical "Source Currency" filter. The value is the ISO code the
     * pages already submit as `currency` / `source_currencies[]`.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryCurrencies(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $needle = static fn (string $value): string => mb_strtolower(trim($value));
        $currencies = collect(ExchangeRate::CURRENCIES)->map(static fn (string $code): array => [
            'code' => $code,
            'name' => __('terms.currency_'.strtolower($code)),
        ]);

        if ($search !== '') {
            $term = $needle($search);
            $currencies = $currencies->filter(static fn (array $c): bool => str_contains($needle($c['code']), $term) || str_contains($needle($c['name']), $term));
        }
        foreach (['code', 'name'] as $field) {
            if (isset($filters[$field])) {
                $crit = $filters[$field];
                $currencies = $currencies->filter(fn (array $c): bool => $this->matchesInMemoryCriterion($c[$field], $crit));
            }
        }

        $resolvedSort = in_array($sortCol, ['code', 'name'], true) ? $sortCol : 'code';
        $currencies = $currencies->sort(static function (array $a, array $b) use ($resolvedSort, $sortDir): int {
            $cmp = strcasecmp($a[$resolvedSort], $b[$resolvedSort]) ?: strcasecmp($a['code'], $b['code']);

            return $sortDir === 'desc' ? -$cmp : $cmp;
        })->values();

        $total = $currencies->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $rows = $currencies->slice(($page - 1) * $perPage, $perPage)->map(static fn (array $c): array => [
            'value' => $c['code'],
            'label' => $c['code'],
            'code' => $c['code'],
            'cells' => ['code' => $c['code'], 'name' => $c['name']],
            'meta' => [],
        ])->values()->all();

        return $this->payload(
            entity: 'currencies',
            title: __('table.lookup.titles.currencies'),
            columns: [
                ['key' => 'code', 'label' => __('table.lookup.columns.code'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'text', 'width' => '108px'],
                ['key' => 'name', 'label' => __('table.lookup.columns.name'), 'sortable' => true, 'filterable' => true, 'filter_type' => 'text', 'width' => '280px', 'grow' => true],
            ],
            rows: $rows,
            total: $total,
            page: $page,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * Local suppliers that can get a new audit: eligible and without an active one (D7). The value is
     * the supplier hash `supplier_ids[]` posts.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    private function queryAuditSuppliers(string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage): array
    {
        $nameSql = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), ''), users.name)";
        $like = static fn (string $value): string => '%'.GridQueryApplier::escapeLike($value, '!').'%';

        $q = User::localEligible()
            ->with('supplier')
            ->whereNotIn('users.id', SupplierAudit::query()->active()->select('supplier_id'));
        if ($search !== '') {
            $term = $like($search);
            $q->where(static fn (Builder $w) => $w->whereRaw("{$nameSql} LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$term]));
        }
        if (isset($filters['supplier_name'])) {
            $this->applyRawTextExpressionCriterion($q, $nameSql, $filters['supplier_name']);
        }
        if (isset($filters['email'])) {
            $this->applySqlCriterion($q, 'users.email', $filters['email']);
        }

        $resolvedSort = in_array($sortCol, ['supplier_name', 'email'], true) ? $sortCol : 'supplier_name';
        $direction = $sortDir === 'desc' ? 'DESC' : 'ASC';
        $q->orderByRaw(($resolvedSort === 'email' ? 'users.email' : $nameSql).' '.$direction)->orderBy('users.id');

        $paginator = $q->paginate($perPage, ['users.*'], 'page', $page);
        $users = collect($paginator->items());
        $lastAudits = SupplierAudit::query()
            ->whereIn('id', SupplierAudit::query()->selectRaw('max(id)')->whereIn('supplier_id', $users->pluck('id'))->groupBy('supplier_id'))
            ->get(['supplier_id', 'period_label', 'status'])
            ->keyBy('supplier_id');

        $rows = $users->map(static function (User $user) use ($lastAudits): array {
            $name = (string) ($user->supplier?->company_name ?: $user->name);
            $last = $lastAudits->get($user->id);

            return [
                'value' => (string) $user->hash,
                'label' => $name,
                'code' => $name,
                'cells' => [
                    'supplier_name' => $name,
                    'email' => (string) $user->email,
                    'last_audit' => $last
                        ? $last->period_label.' · '.StatusHelper::supplierAuditLabel((string) $last->status)
                        : __('supplier_audit.create_extra.never_audited'),
                ],
                'meta' => [],
            ];
        })->values()->all();

        return $this->payload(
            entity: 'audit_suppliers',
            title: __('table.lookup.titles.audit_suppliers'),
            columns: [
                ['key' => 'supplier_name', 'label' => __('table.lookup.columns.supplier_name'), 'sortable' => true, 'filterable' => true, 'width' => '260px', 'grow' => true],
                ['key' => 'email', 'label' => __('table.lookup.columns.email'), 'sortable' => true, 'filterable' => true, 'width' => '240px', 'grow' => true],
                ['key' => 'last_audit', 'label' => __('table.lookup.columns.last_audit'), 'sortable' => false, 'filterable' => false, 'width' => '165px'],
            ],
            rows: $rows,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            lastPage: $paginator->lastPage(),
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * Shared in-memory search/filter/sort/page for the small comparison material zooms.
     *
     * @param  Collection<int, array<string, string>>  $materials  value, name, shape (+ extra cells)
     * @param  array<string, GridFilterCriterion>  $filters
     * @param  list<array<string, mixed>>  $extraColumns
     * @return array<string, mixed>
     */
    private function materialOptionsPayload(string $entity, Collection $materials, string $search, array $filters, string $sortCol, string $sortDir, int $page, int $perPage, array $extraColumns = []): array
    {
        $needle = static fn (string $value): string => mb_strtolower($value);
        if ($search !== '') {
            $term = $needle($search);
            $materials = $materials->filter(static fn (array $m): bool => str_contains($needle($m['name']), $term) || str_contains($needle($m['shape']), $term));
        }
        $filterFields = ['material_name' => 'name', 'shape' => 'shape'];
        foreach ($extraColumns as $column) {
            if ($column['filterable'] ?? false) {
                $filterFields[$column['key']] = $column['key'];
            }
        }
        foreach ($filterFields as $filterKey => $field) {
            if (isset($filters[$filterKey])) {
                $crit = $filters[$filterKey];
                $materials = $materials->filter(function (array $m) use ($crit, $field): bool {
                    if ($field === 'shape') {
                        return $this->matchesShapeCriterion((string) ($m['shape'] ?? ''), $crit);
                    }

                    return $this->matchesInMemoryCriterion((string) ($m[$field] ?? ''), $crit);
                });
            }
        }

        // Unsorted keeps the source order (PR line order / material name); a header click sorts.
        $resolvedSort = in_array($sortCol, ['material_name', 'shape'], true) ? $sortCol : '';
        if ($resolvedSort !== '') {
            $field = $resolvedSort === 'shape' ? 'shape' : 'name';
            $materials = $materials->sort(static function (array $a, array $b) use ($field, $sortDir): int {
                $cmp = strnatcasecmp($a[$field], $b[$field]) ?: strnatcasecmp($a['value'], $b['value']);

                return $sortDir === 'desc' ? -$cmp : $cmp;
            });
        }
        $materials = $materials->values();

        $nameCounts = $materials->countBy('name');
        $total = $materials->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $extraKeys = array_column($extraColumns, 'key');
        $rows = $materials->slice(($page - 1) * $perPage, $perPage)->map(static fn (array $m): array => [
            'value' => $m['value'],
            'label' => $m['label'] ?? ($m['name'].(($nameCounts[$m['name']] ?? 0) > 1 && $m['shape'] !== '' ? ' ('.$m['shape'].')' : '')),
            'code' => $m['name'],
            'cells' => [
                'material_name' => $m['name'],
                'shape' => $m['shape'] !== '' ? PrItem::shapeLabel($m['shape']) : '',
                ...array_intersect_key($m, array_flip($extraKeys)),
            ],
            'meta' => [],
        ])->values()->all();

        return $this->payload(
            entity: $entity,
            title: __('table.lookup.titles.'.$entity),
            columns: [
                ['key' => 'material_name', 'label' => __('table.lookup.columns.material_name'), 'sortable' => true, 'filterable' => true, 'width' => '230px', 'grow' => true],
                ['key' => 'shape', 'label' => __('table.lookup.columns.shape'), 'sortable' => true, 'filterable' => true, 'width' => '130px'],
                ...$extraColumns,
            ],
            rows: $rows,
            total: $total,
            page: $page,
            perPage: $perPage,
            lastPage: $lastPage,
            sortCol: $resolvedSort,
            sortDir: $sortDir,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string|null>  $actions
     * @param  array<string, string>|null  $contextBar
     * @return array<string, mixed>
     */
    public function payload(
        string $entity,
        string $title,
        array $columns,
        array $rows,
        int $total,
        int $page,
        int $perPage,
        int $lastPage,
        string $sortCol,
        string $sortDir,
        array $actions = [],
        string $context = 'all',
        ?array $contextBar = null,
    ): array {
        $from = $total > 0 ? (($page - 1) * $perPage) + 1 : 0;
        $to = $total > 0 ? min($total, $from + count($rows) - 1) : 0;

        $result = [
            'entity' => $entity,
            'title' => $title,
            'context' => $context,
            'columns' => $columns,
            'rows' => $rows,
            'actions' => array_merge(['create_url' => null], $actions),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, $lastPage),
                'from' => $from,
                'to' => $to,
            ],
            'sort' => [
                'col' => $sortCol,
                'dir' => $sortDir,
            ],
        ];

        if ($contextBar !== null) {
            $result['context_bar'] = $contextBar;
        }

        return $result;
    }
}

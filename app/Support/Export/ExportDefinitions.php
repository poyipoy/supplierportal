<?php

namespace App\Support\Export;

use App\Exports\Advanced\Definitions\AdvanceMonitoringDefinition;
use App\Exports\Advanced\Definitions\InspectionDefinition;
use App\Exports\Advanced\Definitions\LocalInvoiceDefinition;
use App\Exports\Advanced\Definitions\PaymentVoucherDefinition;
use App\Exports\Advanced\Definitions\PriceHistoryDefinition;
use App\Exports\Advanced\Definitions\PurchaseOrderDefinition;
use App\Exports\Advanced\Definitions\PurchasingPriceHistoryDefinition;
use App\Exports\Advanced\Definitions\QuotationDefinition;
use App\Exports\Advanced\Definitions\RequisitionDefinition;
use App\Exports\Advanced\Definitions\ShipmentDefinition;
use App\Exports\Advanced\ExportDefinition;
use App\Exports\AdvanceMonitoringExport;
use App\Exports\GaEntertainmentNominativeExport;
use App\Exports\ImportSupplierScorecardExport;
use App\Exports\InspectionsExport;
use App\Exports\LocalInvoicesExport;
use App\Exports\PaymentBatchDrpExport;
use App\Exports\PaymentBatchTransferExport;
use App\Exports\PaymentVouchersExport;
use App\Exports\PurchaseOrderDetailExport;
use App\Exports\PurchaseOrdersExport;
use App\Exports\PurchaseRequisitionDetailExport;
use App\Exports\PurchasingHistoricalPriceExport;
use App\Exports\QuotationDetailExport;
use App\Exports\QuotationsExport;
use App\Exports\RequisitionsExport;
use App\Exports\ShipmentsExport;
use App\Exports\SupplierAuditExport;
use App\Exports\SupplierPriceHistoryExport;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PortalContext;
use InvalidArgumentException;

final class ExportDefinitions
{
    private const DEFINITIONS = [
        'purchasing.quotations' => QuotationDefinition::class,
        'supplier.quotations' => QuotationDefinition::class,
        'purchasing.pr' => RequisitionDefinition::class,
        'purchasing.shipments' => ShipmentDefinition::class,
        'supplier.shipments' => ShipmentDefinition::class,
        'purchasing.po' => PurchaseOrderDefinition::class,
        'supplier.po' => PurchaseOrderDefinition::class,
        'purchasing.price-history' => PurchasingPriceHistoryDefinition::class,
        'supplier.price-history' => PriceHistoryDefinition::class,
        'qc.inspections' => InspectionDefinition::class,
        'finance.local-invoices' => LocalInvoiceDefinition::class,
        'accounting.local-invoices' => LocalInvoiceDefinition::class,
        'finance.payment-vouchers' => PaymentVoucherDefinition::class,
        'purchasing.payment-vouchers' => PaymentVoucherDefinition::class,
        'ga.payment-vouchers' => PaymentVoucherDefinition::class,
        'finance.ga-advances' => AdvanceMonitoringDefinition::class,
    ];

    /**
     * Owning menu slugs per export key so revoked module menus also block
     * preview counts, search suggestions, definitions, presets, and reruns.
     *
     * @var array<string, list<string>>
     */
    private const EXPORT_KEY_MENU_SLUGS = [
        'purchasing.quotations' => ['purchasing.quotations'],
        'supplier.quotations' => ['supplier-import.quotations'],
        'purchasing.pr' => ['purchasing.requisitions'],
        'purchasing.shipments' => ['purchasing.shipments'],
        'supplier.shipments' => ['supplier-import.shipments'],
        'purchasing.po' => ['purchasing.purchase-orders'],
        'supplier.po' => ['supplier-import.purchase-orders'],
        'purchasing.price-history' => ['purchasing.comparison'],
        'supplier.price-history' => ['supplier-import.price-history'],
        'qc.inspections' => ['qc.inspections'],
        'finance.local-invoices' => ['finance.invoices', 'finance.master-invoices'],
        'accounting.local-invoices' => ['finance.invoices', 'finance.master-invoices'],
        'finance.payment-vouchers' => ['finance.payment-vouchers'],
        'purchasing.payment-vouchers' => ['purchasing.payment-vouchers'],
        'ga.payment-vouchers' => ['ga.payment-vouchers'],
        'finance.ga-advances' => ['finance.advance-monitoring'],
    ];

    /**
     * Owning menu slugs per export class and operational profile for Export Center
     * download & rerun guards.
     *
     * @var array<class-string, array<string, list<string>>>
     */
    private const EXPORT_CLASS_MENU_SLUGS = [
        LocalInvoicesExport::class => [
            'finance' => ['finance.invoices', 'finance.master-invoices'],
        ],
        PaymentBatchDrpExport::class => [
            'finance' => ['finance.drp-supplier', 'finance.drp-paid'],
        ],
        PaymentBatchTransferExport::class => [
            'finance' => ['finance.drp-supplier', 'finance.drp-ga', 'finance.drp-paid'],
        ],
        RequisitionsExport::class => [
            'purchasing' => ['purchasing.requisitions'],
        ],
        PurchaseRequisitionDetailExport::class => [
            'purchasing' => ['purchasing.requisitions'],
        ],
        PurchaseOrdersExport::class => [
            'purchasing' => ['purchasing.purchase-orders'],
            'supplier:import' => ['supplier-import.purchase-orders'],
        ],
        PurchaseOrderDetailExport::class => [
            'purchasing' => ['purchasing.purchase-orders'],
            'supplier:import' => ['supplier-import.purchase-orders'],
        ],
        QuotationsExport::class => [
            'purchasing' => ['purchasing.quotations'],
            'supplier:import' => ['supplier-import.quotations'],
        ],
        QuotationDetailExport::class => [
            'purchasing' => ['purchasing.quotations'],
            'supplier:import' => ['supplier-import.quotations'],
        ],
        InspectionsExport::class => [
            'qc' => ['qc.inspections'],
        ],
        PurchasingHistoricalPriceExport::class => [
            'purchasing' => ['purchasing.comparison'],
        ],
        SupplierPriceHistoryExport::class => [
            'supplier:import' => ['supplier-import.price-history'],
        ],
        ShipmentsExport::class => [
            'purchasing' => ['purchasing.shipments'],
            'supplier:import' => ['supplier-import.shipments'],
        ],
        SupplierAuditExport::class => [
            'purchasing' => ['purchasing.supplier-audits'],
        ],
        ImportSupplierScorecardExport::class => [
            'purchasing' => ['purchasing.supplier-scorecards'],
        ],
        GaEntertainmentNominativeExport::class => [
            'finance' => ['finance.payment-vouchers'],
            'ga' => ['ga.payment-vouchers'],
            'purchasing' => ['purchasing.payment-vouchers'],
            'employee' => ['employee.claims-history'],
        ],
        PaymentVouchersExport::class => [
            'finance' => ['finance.payment-vouchers'],
            'purchasing' => ['purchasing.payment-vouchers'],
            'ga' => ['ga.payment-vouchers'],
        ],
        AdvanceMonitoringExport::class => [
            'finance' => ['finance.advance-monitoring'],
        ],
    ];

    public static function get(string $key): ExportDefinition
    {
        $class = self::DEFINITIONS[$key] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException('Unknown export definition.');
        }

        return new $class($key);
    }

    /**
     * Authorize an export definition against both its role/domain ceiling and active menu access.
     */
    public static function authorizeForUser(ExportDefinition $definition, User $user): bool
    {
        if (! $definition->authorize($user)) {
            return false;
        }

        return self::menuAllows($definition->key(), $user);
    }

    /**
     * Check whether the user holds active menu access for an export definition key.
     */
    public static function menuAllows(string $exportKey, User $user): bool
    {
        $menuAccess = app(MenuAccessService::class);
        if (! $menuAccess->isEnforcementEnabled() || ! $menuAccess->isStorageReady()) {
            return true;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $slugs = self::EXPORT_KEY_MENU_SLUGS[$exportKey] ?? null;
        if ($slugs === null) {
            return false;
        }

        $scope = str_starts_with($exportKey, 'supplier.') ? PortalContext::SCOPE_IMPORT : null;

        return $menuAccess->canAccessAnySlug($user, $slugs, $scope);
    }

    /**
     * Check whether the user holds active menu access for an exported job class (download/rerun).
     */
    public static function menuAllowsClass(string $exportClass, User $user): bool
    {
        $menuAccess = app(MenuAccessService::class);
        if (! $menuAccess->isEnforcementEnabled() || ! $menuAccess->isStorageReady()) {
            return true;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $byProfile = self::EXPORT_CLASS_MENU_SLUGS[$exportClass] ?? null;
        if ($byProfile === null) {
            return true;
        }

        $scope = $user->isSupplier() ? PortalContext::SCOPE_IMPORT : null;
        $profileKey = $menuAccess->resolveProfileForUser($user, $scope);
        if ($profileKey === null) {
            return false;
        }

        $slugs = $byProfile[$profileKey] ?? null;
        if ($slugs === null) {
            return false;
        }

        return $menuAccess->canAccessAnySlug($user, $slugs, $scope);
    }

    public static function forClass(string $class, string $audience): ExportDefinition
    {
        foreach (array_keys(self::DEFINITIONS) as $key) {
            $definition = self::get($key);
            if (str_starts_with($key, $audience.'.') && $definition->exportClass() === $class) {
                return $definition;
            }
        }

        throw new InvalidArgumentException('Export audience is not supported.');
    }

    public static function allowedColumns(ExportDefinition $definition): array
    {
        $audience = explode('.', $definition->key(), 2)[0];

        return array_values(array_filter($definition::columns(), fn ($column) => $column->visibleTo($audience)));
    }

    public static function defaultKeys(ExportDefinition $definition): array
    {
        return array_values(array_map(fn ($column) => $column->key, array_filter(self::allowedColumns($definition), fn ($column) => $column->default)));
    }

    public static function sanitizeKeys(ExportDefinition $definition, array $keys): array
    {
        if (! self::supportsColumns($definition)) {
            if ($keys !== []) {
                throw new InvalidArgumentException('This export supports formats only.');
            }

            return [];
        }
        $allowed = self::allowedColumns($definition);
        $allowedKeys = array_map(fn ($column) => $column->key, $allowed);
        $required = array_map(fn ($column) => $column->key, array_filter($allowed, fn ($column) => $column->required));
        if ($keys === [] || array_diff($keys, $allowedKeys) !== [] || array_diff($required, $keys) !== [] || count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Invalid or unauthorized export columns.');
        }

        return array_values($keys);
    }

    public static function supportsColumns(ExportDefinition $definition): bool
    {
        return $definition::columns() !== [];
    }

    /**
     * Build the localized client catalog payload shared by the SSR modal and JSON endpoint.
     *
     * @return array<string, mixed>
     */
    public static function toClientCatalog(ExportDefinition $definition): array
    {
        $fields = $definition->filterSchema();
        foreach ($fields as &$field) {
            $field['label'] = __($field['label'] ?? 'exports.advanced.filters.'.$field['name']);
            if (isset($field['placeholder'])) {
                $field['placeholder'] = __($field['placeholder']);
            }
            if (isset($field['hint'])) {
                $field['hint'] = __($field['hint']);
            }
        }
        unset($field);

        $supportsColumns = self::supportsColumns($definition);

        return [
            'export_key' => $definition->key(),
            'formats' => ['xlsx', 'csv'],
            'supports_columns' => $supportsColumns,
            'supports_presets' => $supportsColumns,
            'columns' => array_map(
                static fn ($c): array => [
                    'key' => $c->key,
                    'label' => __('exports.headings.'.$c->headingKey).($c->headingSuffix ? ($c->headingSuffix)() : ''),
                    'default' => $c->default,
                    'required' => $c->required,
                ],
                self::allowedColumns($definition),
            ),
            'filters' => $fields,
        ];
    }
}

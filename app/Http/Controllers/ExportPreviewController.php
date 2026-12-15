<?php

namespace App\Http\Controllers;

use App\Exports\AdvanceMonitoringExport;
use App\Exports\InspectionsExport;
use App\Exports\LocalInvoicesExport;
use App\Exports\PaymentVouchersExport;
use App\Exports\PurchaseOrdersExport;
use App\Exports\PurchasingHistoricalPriceExport;
use App\Exports\QuotationsExport;
use App\Exports\RequisitionsExport;
use App\Exports\ShipmentsExport;
use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Http\Requests\Export\Filters\InspectionExportFilters;
use App\Http\Requests\Export\Filters\LocalInvoiceExportFilters;
use App\Http\Requests\Export\Filters\PaymentVoucherExportFilters;
use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Http\Requests\Export\Filters\PurchasingPriceHistoryExportFilters;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Http\Requests\Export\Filters\RequisitionExportFilters;
use App\Http\Requests\Export\Filters\ShipmentExportFilters;
use App\Models\User;
use App\Support\Export\ExportDefinitions;
use App\Support\Export\ExportOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class ExportPreviewController extends Controller
{
    public function count(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'export_key' => ['required', 'string', 'max:64'],
        ]);

        $exportKey = $validated['export_key'];

        try {
            $definition = ExportDefinitions::get($exportKey);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();
        abort_unless(ExportDefinitions::authorizeForUser($definition, $user), 403);
        abort_unless(ExportDefinitions::supportsColumns($definition), 422);

        $filterPayload = $request->except(['export_key', '_token', 'options']);
        if ($exportKey === 'accounting.local-invoices' && empty($filterPayload['report'])) {
            $filterPayload['report'] = 'register';
        }
        // Pass an empty options array so filter validators enforce the strict
        // advanced date rules identical to the POST export endpoints.
        $filterRequest = Request::create('/', 'POST', [...$filterPayload, 'options' => []]);

        $isSupplier = str_starts_with($exportKey, 'supplier.');
        [$export, $validatedFilters] = match ($definition->exportClass()) {
            PurchaseOrdersExport::class => $this->buildPurchaseOrdersExport($filterRequest, $user, $isSupplier),
            QuotationsExport::class => $this->buildQuotationsExport($filterRequest, $user, $isSupplier),
            RequisitionsExport::class => $this->buildRequisitionsExport($filterRequest),
            ShipmentsExport::class => $this->buildShipmentsExport($filterRequest, $user, $isSupplier),
            InspectionsExport::class => $this->buildInspectionsExport($filterRequest),
            LocalInvoicesExport::class => $this->buildLocalInvoicesExport($filterRequest, $user, str_starts_with($exportKey, 'accounting.')),
            PaymentVouchersExport::class => $this->buildPaymentVouchersExport($filterRequest, $user),
            AdvanceMonitoringExport::class => $this->buildAdvanceMonitoringExport($filterRequest, $user),
            PurchasingHistoricalPriceExport::class => $this->buildPurchasingPriceHistoryExport($filterRequest),
            default => abort(422),
        };

        $audience = explode('.', $exportKey, 2)[0];
        $export->applyOptions(new ExportOptions(ExportDefinitions::defaultKeys($definition), 'xlsx', $audience));

        $ttl = max(0, (int) config('exports.preview_cache_ttl', 15));
        if ($ttl > 0) {
            $cacheKey = 'exports:preview-count:v1:'.hash('sha256', json_encode([
                'u' => (int) $user->getKey(),
                'r' => (string) $user->role,
                'k' => $exportKey,
                'f' => $this->canonicalize($validatedFilters),
            ], JSON_THROW_ON_ERROR));

            $totalRows = (int) Cache::remember($cacheKey, $ttl, static fn (): int => max(0, $export->progressTotalRows()));
        } else {
            $totalRows = max(0, $export->progressTotalRows());
        }

        $maxRows = (int) config('exports.max_rows');

        return response()->json([
            'total_rows' => $totalRows,
            'max_rows' => $maxRows,
            'exceeds_limit' => $totalRows > $maxRows,
            'is_empty' => $totalRows === 0,
        ]);
    }

    /**
     * @return array{0: PurchaseOrdersExport, 1: array<string, mixed>}
     */
    private function buildPurchaseOrdersExport(Request $filterRequest, User $user, bool $isSupplier): array
    {
        $filters = PurchaseOrderExportFilters::validated($filterRequest, supplier: $isSupplier);

        return [
            new PurchaseOrdersExport(
                $isSupplier ? (int) $user->getKey() : ($filters['supplier_id'] ?? null),
                $filters['start_date'] ?? null,
                $filters['end_date'] ?? null,
                $filters['po_number'] ?? null,
                $filters['status'] ?? null,
                $filters['search'] ?? null,
            ),
            $filters,
        ];
    }

    /**
     * @return array{0: QuotationsExport, 1: array<string, mixed>}
     */
    private function buildQuotationsExport(Request $filterRequest, User $user, bool $isSupplier): array
    {
        $filters = QuotationExportFilters::validated($filterRequest, supplier: $isSupplier);

        return [
            $isSupplier
                ? new QuotationsExport($filters, (int) $user->getKey(), true)
                : new QuotationsExport($filters),
            $filters,
        ];
    }

    /**
     * @return array{0: RequisitionsExport, 1: array<string, mixed>}
     */
    private function buildRequisitionsExport(Request $filterRequest): array
    {
        $filters = RequisitionExportFilters::validated($filterRequest);

        return [
            new RequisitionsExport(
                $filters['period_id'] ?? null,
                $filters['status'] ?? null,
                $filters['search'] ?? null,
            ),
            $filters,
        ];
    }

    /**
     * @return array{0: ShipmentsExport, 1: array<string, mixed>}
     */
    private function buildShipmentsExport(Request $filterRequest, User $user, bool $isSupplier): array
    {
        $filters = ShipmentExportFilters::validated($filterRequest, supplier: $isSupplier);

        return [
            new ShipmentsExport(
                $isSupplier ? (int) $user->getKey() : ($filters['supplier_id'] ?? null),
                $filters['status'] ?? null,
                $filters['search'] ?? null,
                $filters['start_date'] ?? null,
                $filters['end_date'] ?? null,
                $filters['shipment_number'] ?? null,
            ),
            $filters,
        ];
    }

    /**
     * @return array{0: InspectionsExport, 1: array<string, mixed>}
     */
    private function buildInspectionsExport(Request $filterRequest): array
    {
        $filters = InspectionExportFilters::validated($filterRequest);

        return [
            new InspectionsExport(
                $filters['start_date'] ?? null,
                $filters['end_date'] ?? null,
                $filters['status'] ?? null,
            ),
            $filters,
        ];
    }

    /**
     * @return array{0: LocalInvoicesExport, 1: array<string, mixed>}
     */
    private function buildLocalInvoicesExport(Request $filterRequest, User $user, bool $accounting): array
    {
        $filters = LocalInvoiceExportFilters::validated($filterRequest, accounting: $accounting);
        $payments = $accounting && ($filters['report'] ?? 'register') === 'payments';
        $cacheFilters = [...$filters, '_payments' => $payments];
        unset($filters['report']);

        return [
            new LocalInvoicesExport((int) $user->getKey(), $filters, $payments),
            $cacheFilters,
        ];
    }

    /**
     * @return array{0: PaymentVouchersExport, 1: array<string, mixed>}
     */
    private function buildPaymentVouchersExport(Request $filterRequest, User $user): array
    {
        $filters = PaymentVoucherExportFilters::validated($filterRequest);

        return [
            new PaymentVouchersExport((int) $user->getKey(), $filters),
            $filters,
        ];
    }

    /**
     * @return array{0: AdvanceMonitoringExport, 1: array<string, mixed>}
     */
    private function buildAdvanceMonitoringExport(Request $filterRequest, User $user): array
    {
        $filters = AdvanceMonitoringFilters::validated($filterRequest);

        return [
            new AdvanceMonitoringExport((int) $user->getKey(), $filters),
            $filters,
        ];
    }

    /**
     * @return array{0: PurchasingHistoricalPriceExport, 1: array<string, mixed>}
     */
    private function buildPurchasingPriceHistoryExport(Request $filterRequest): array
    {
        $filters = PurchasingPriceHistoryExportFilters::validated($filterRequest);

        return [
            new PurchasingHistoricalPriceExport($filters),
            $filters,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function canonicalize(array $values): array
    {
        ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = array_is_list($value) ? $value : $this->canonicalize($value);
            }
        }

        return $values;
    }
}

<?php

namespace App\Exports;

use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Procurement\LogisticsTerms;
use App\Support\SpreadsheetCellSanitizer;
use App\Support\StatusHelper;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;

class PurchaseOrderDetailExport implements FromCollection, HasLocalePreference, TracksExportProgress, WithColumnWidths, WithHeadings
{
    use InteractsWithExportProgress;

    public function __construct(
        private readonly int $purchaseOrderId,
        private readonly ?int $forcedSupplierId = null,
    ) {}

    public function authorizeUser(User $user): void
    {
        abort_unless($user->isAuthenticationEligible(), 403);

        if ($user->isSupplier()) {
            abort_unless(
                $user->hasSupplierScope('import')
                && $this->forcedSupplierId !== null
                && (int) $this->forcedSupplierId === (int) $user->id,
                403
            );

            return;
        }

        abort_unless(in_array($user->role, ['admin', 'purchasing', 'qc'], true), 403);
    }

    public function collection(): Collection
    {
        $claimRelation = function ($query) {
            if ($this->forcedSupplierId !== null) {
                $query->where('supplier_id', $this->forcedSupplierId);
            }
        };

        $query = PurchaseOrder::with([
            'supplier.supplier',
            'exchangeRate',
            'quotations.purchaseRequisition.period',
            'quotations.exchange_rate',
            'quotations.items.prItem',
            'awards',
            'documents',
            'qcInspections',
            'materialClaims' => $claimRelation,
        ])->whereKey($this->purchaseOrderId);

        if ($this->forcedSupplierId !== null) {
            $query->where('supplier_id', $this->forcedSupplierId);
        }

        $po = $query->firstOrFail();
        $supplierName = $po->supplier?->supplier?->company_name ?: $po->supplier?->name;
        $latestInspection = $po->qcInspections->sortByDesc('inspected_at')->first();
        $latestClaim = $po->materialClaims->sortByDesc('created_at')->first();
        $documents = $po->documents
            ->groupBy('doc_type')
            ->map(fn (Collection $docs) => $docs->sortByDesc('updated_at')->first());

        $documentStatus = function (string $type) use ($documents): string {
            $document = $documents->get($type);

            return $document
                ? SpreadsheetCellSanitizer::text(StatusHelper::docLabel((string) $document->status))
                : '-';
        };

        // I-15: line amounts from the single ordered resolver.
        $orderedLines = $po->orderedLines()->keyBy(fn ($line) => $line->quotationItem->id);
        $orderedAmounts = $orderedLines->map(fn ($line) => (float) $line->amount);
        // Q7: the PO logistics snapshot (NULL on legacy POs).
        $port = LogisticsTerms::portLabel($po->port_of_discharge);
        $incoterm = LogisticsTerms::incotermLabel($po->incoterm);

        return $po->commercialQuotations()->flatMap(function ($quotation) use (
            $po,
            $supplierName,
            $latestInspection,
            $latestClaim,
            $documentStatus,
            $orderedAmounts,
            $orderedLines,
            $port,
            $incoterm
        ) {
            // Q4C: IDR is the identity rate; a missing foreign snapshot rate is
            // an unavailable (blank) IDR value, never 0.
            $snapshotRate = $quotation->exchange_rate?->rate_to_idr ?? $po->exchangeRate?->rate_to_idr;
            $rate = strtoupper((string) ($quotation->currency ?: $po->currency)) === 'IDR'
                ? 1.0
                : ($snapshotRate !== null && (float) $snapshotRate > 0 ? (float) $snapshotRate : null);
            $poStatus = SpreadsheetCellSanitizer::text(
                StatusHelper::poLabel($po->status, $po->is_overdue)
            );
            $qcStatus = $latestInspection
                ? SpreadsheetCellSanitizer::text(StatusHelper::qcLabel((string) $latestInspection->status))
                : '-';
            $claimStatus = $latestClaim
                ? SpreadsheetCellSanitizer::text(StatusHelper::claimLabel((string) $latestClaim->status))
                : '-';

            return $quotation->items->map(function ($item) use (
                $quotation,
                $po,
                $supplierName,
                $rate,
                $poStatus,
                $qcStatus,
                $claimStatus,
                $latestInspection,
                $latestClaim,
                $documentStatus,
                $orderedAmounts,
                $orderedLines,
                $port,
                $incoterm
            ) {
                $prItem = $item->prItem;
                $amount = $orderedAmounts->get($item->id, $item->resolved_amount);
                $requestedAmount = $item->requested_amount;
                $offerAmount = $item->offer_amount;
                $pricePerKg = $item->price_per_kg === null ? null : (float) $item->price_per_kg;

                return [
                    SpreadsheetCellSanitizer::text($po->po_number),
                    SpreadsheetCellSanitizer::text($quotation->purchaseRequisition?->pr_number),
                    SpreadsheetCellSanitizer::text($supplierName),
                    SpreadsheetCellSanitizer::text(strtoupper((string) ($quotation->currency ?: $po->currency))),
                    SpreadsheetCellSanitizer::text($prItem?->material_name),
                    SpreadsheetCellSanitizer::text($prItem?->hs_code),
                    $prItem?->quantity_value,
                    (float) ($prItem?->weight_needed ?? 0),
                    (float) ($prItem?->total_weight ?? 0),
                    $pricePerKg,
                    $amount,
                    $rate,
                    $rate === null ? null : $amount * $rate,
                    $poStatus,
                    $po->created_at ? BusinessTime::format($po->created_at, 'Y-m-d H:i:s', false) : '-',
                    $po->estimated_arrival?->format('Y-m-d') ?? '-',
                    $po->actual_arrival?->format('Y-m-d') ?? '-',
                    SpreadsheetCellSanitizer::text($po->notes),
                    $documentStatus('invoice'),
                    $documentStatus('bl'),
                    $documentStatus('packing_list'),
                    $documentStatus('form_e'),
                    $qcStatus,
                    $latestInspection?->inspected_at ? BusinessTime::format($latestInspection->inspected_at, 'Y-m-d H:i:s', false) : '-',
                    $claimStatus,
                    $latestClaim?->updated_at ? BusinessTime::format($latestClaim->updated_at, 'Y-m-d H:i:s', false) : '-',
                    $item->is_available ? __('status.availability.available') : __('status.availability.not_available'),
                    $item->offered_quantity,
                    SpreadsheetCellSanitizer::text($item->offered_dimension_label !== '-' ? $item->offered_dimension_label : null),
                    $item->available_length_display !== '-' ? $item->available_length_display : null,
                    $item->offered_weight_per_unit === null ? null : (float) $item->offered_weight_per_unit,
                    SpreadsheetCellSanitizer::text($item->offered_weight_source),
                    $item->offered_total_weight,
                    $requestedAmount,
                    $offerAmount,
                    // Appended (Mission 04-W): ordered values from the single resolver + logistics.
                    $orderedLines->get($item->id)?->qty,
                    $orderedLines->has($item->id) ? (float) $orderedLines->get($item->id)->kg : null,
                    SpreadsheetCellSanitizer::text($port),
                    SpreadsheetCellSanitizer::text($incoterm),
                ];
            });
        });
    }

    public function headings(): array
    {
        return [
            __('exports.headings.po_number'),
            __('exports.headings.pr_number'),
            __('exports.headings.supplier'),
            __('exports.headings.currency'),
            __('exports.headings.material'),
            __('exports.headings.hs_code'),
            __('exports.headings.requested_quantity'),
            __('exports.headings.weight_unit'),
            __('exports.headings.total_weight'),
            __('exports.headings.price_per_kg'),
            __('exports.headings.amount'),
            __('exports.headings.exchange_rate'),
            __('exports.headings.total_idr'),
            __('exports.headings.po_status'),
            __('exports.headings.created_at').' ('.BusinessTime::label().')',
            __('exports.headings.estimated_arrival'),
            __('exports.headings.actual_arrival'),
            __('exports.headings.remark'),
            __('exports.headings.invoice_status'),
            __('exports.headings.bl_status'),
            __('exports.headings.packing_list_status'),
            __('exports.headings.form_e_status'),
            __('exports.headings.qc_status'),
            __('exports.headings.qc_inspected_at').' ('.BusinessTime::label().')',
            __('exports.headings.claim_status'),
            __('exports.headings.claim_updated_at').' ('.BusinessTime::label().')',
            __('exports.headings.availability'),
            __('exports.headings.offered_quantity'),
            __('exports.headings.offered_dimensions'),
            __('exports.headings.offered_length'),
            __('exports.headings.offer_weight_unit'),
            __('exports.headings.offer_weight_source'),
            __('exports.headings.offer_total_weight'),
            __('exports.headings.requested_amount'),
            __('exports.headings.offer_amount'),
            __('exports.headings.ordered_quantity'),
            __('exports.headings.ordered_weight'),
            __('exports.headings.port_of_discharge'),
            __('exports.headings.incoterm'),
        ];
    }

    public function progressTotalRows(): int
    {
        $query = PurchaseOrder::query()
            ->select(['id', 'supplier_id'])
            ->whereKey($this->purchaseOrderId);

        if ($this->forcedSupplierId !== null) {
            $query->where('supplier_id', $this->forcedSupplierId);
        }

        $purchaseOrder = $query->firstOrFail();

        return $purchaseOrder->commercialQuotationItems()->count();
    }

    public function columnWidths(): array
    {
        return [
            'A' => 22,
            'B' => 22,
            'C' => 25,
            'D' => 12,
            'E' => 30,
            'F' => 16,
            'G' => 19,
            'H' => 15,
            'I' => 15,
            'J' => 16,
            'K' => 16,
            'L' => 16,
            'M' => 18,
            'N' => 17,
            'O' => 21,
            'P' => 18,
            'Q' => 18,
            'R' => 30,
            'S' => 17,
            'T' => 17,
            'U' => 20,
            'V' => 17,
            'W' => 17,
            'X' => 21,
            'Y' => 17,
            'Z' => 21,
            'AA' => 18,
            'AB' => 18,
            'AC' => 18,
            'AD' => 18,
            'AE' => 18,
            'AF' => 18,
            'AG' => 18,
            'AH' => 18,
            'AI' => 18,
            'AJ' => 14,
            'AK' => 16,
            'AL' => 20,
            'AM' => 26,
        ];
    }
}

<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class LocalGrImportService
{
    public function __construct(
        private LocalProcurementMasterService $masters,
        private LocalFinanceAuditService $audit
    ) {}

    public function recordPreview(User $actor, string $filename, array $result): void
    {
        $this->audit->record($actor, 'gr_import_previewed', $actor, null, null, [
            'original_filename' => $filename,
            'checksum' => $result['checksum'] ?? null,
            'previewed_at' => now()->toIso8601String(),
            'source_row_count' => $result['source_row_count'] ?? count($result['rows'] ?? []),
            'consolidated_gr_count' => $result['summary']['consolidated_gr'] ?? count($result['rows'] ?? []),
            'valid' => (bool) ($result['success'] ?? false),
            'error_count' => $result['summary']['invalid'] ?? count($result['errors'] ?? []),
        ]);
    }

    public function validate(array $rows, bool $fieldsOnly = false): array
    {
        $errors = [];
        $reported = [];
        $parsedRows = [];

        // 1. Validate individual raw row fields
        foreach ($rows as $row) {
            $number = (int) ($row['_row'] ?? 0);
            $rowErrors = [];

            foreach ($row['_formula_columns'] ?? [] as $column) {
                $rowErrors[] = [$column, __('local_procurement.import.formula')];
            }

            foreach (['gr_number', 'po_number', 'qty', 'uom', 'gr_date'] as $field) {
                if (! isset($row[$field]) || $row[$field] === null || $row[$field] === '') {
                    $rowErrors[] = [$field, __('local_procurement.import.field_required')];
                }
            }

            $grDate = $this->date($row['gr_date'] ?? null);
            if (! empty($row['gr_date']) && ! $grDate) {
                $rowErrors[] = ['gr_date', __('local_procurement.import.date_invalid')];
            }

            $qty = $this->decimal($row['qty'] ?? null);
            if (filled($row['qty'] ?? null) && ! LocalGoodsReceipt::validQuantity($qty)) {
                $rowErrors[] = ['qty', __('local_procurement.validation.quantity_precision')];
            }

            $uom = LocalGoodsReceipt::normalizeUom($row['uom'] ?? null);
            if (! LocalGoodsReceipt::isSupportedUom($uom)) {
                $rowErrors[] = ['uom', __('local_procurement.validation.uom_required')];
            }

            foreach ($rowErrors as [$field, $message]) {
                $reported[$number."\0".$field."\0".$message] = true;
                $errors[] = ['row' => $number, 'column' => $field, 'message' => $message];
            }

            $desc = isset($row['description']) && $row['description'] !== null ? trim((string) $row['description']) : null;
            if ($desc === '') {
                $desc = null;
            }

            $unitPrice = null;
            if (isset($row['unit_price']) && $row['unit_price'] !== null && trim((string) $row['unit_price']) !== '') {
                $rawPrice = $this->decimal($row['unit_price']);
                if ($rawPrice === null || bccomp($rawPrice, '0', 2) < 0) {
                    $rowErrors[] = ['unit_price', __('local_procurement.validation.amount_positive')];
                } else {
                    $unitPrice = Money::normalize($rawPrice);
                }
            }

            $receiptAmount = null;
            if (isset($row['receipt_amount']) && $row['receipt_amount'] !== null && trim((string) $row['receipt_amount']) !== '') {
                $rawAmount = $this->decimal($row['receipt_amount']);
                if ($rawAmount === null || bccomp($rawAmount, '0', 2) < 0) {
                    $rowErrors[] = ['receipt_amount', __('local_procurement.validation.amount_positive')];
                } else {
                    $receiptAmount = Money::normalize($rawAmount);
                }
            } elseif ($unitPrice !== null && $qty !== null && LocalGoodsReceipt::validQuantity($qty)) {
                $receiptAmount = Money::multiply($qty, $unitPrice);
            }

            $poLineReference = isset($row['po_line_reference']) && $row['po_line_reference'] !== null
                ? mb_substr(trim((string) $row['po_line_reference']), 0, 64)
                : null;
            if ($poLineReference === '') {
                $poLineReference = null;
            }

            if ($rowErrors !== []) {
                foreach ($rowErrors as [$field, $message]) {
                    if (! isset($reported[$number."\0".$field."\0".$message])) {
                        $reported[$number."\0".$field."\0".$message] = true;
                        $errors[] = ['row' => $number, 'column' => $field, 'message' => $message];
                    }
                }
            }

            if ($rowErrors === []) {
                $parsedRows[] = [
                    '_row' => $number,
                    'gr_number' => trim((string) $row['gr_number']),
                    'po_number' => trim((string) $row['po_number']),
                    'description' => $desc,
                    'qty' => $qty,
                    'uom' => $uom,
                    'unit_price' => $unitPrice,
                    'receipt_amount' => $receiptAmount,
                    'po_line_reference' => $poLineReference,
                    'gr_date' => $grDate,
                ];
            }
        }

        if ($fieldsOnly) {
            return ['success' => $errors === [], 'rows' => $parsedRows, 'errors' => $errors];
        }

        // 2. Cross-row conflict validation per GR Number
        $grGroups = collect($parsedRows)->groupBy(fn ($r) => mb_strtolower($r['gr_number']));
        foreach ($grGroups as $grKey => $groupRows) {
            $distinctPos = $groupRows->pluck('po_number')->map(fn ($p) => mb_strtolower($p))->unique();
            if ($distinctPos->count() > 1) {
                $originalPos = $groupRows->pluck('po_number')->unique()->implode(', ');
                $firstRow = $groupRows->first()['_row'];
                $errors[] = [
                    'row' => $firstRow,
                    'column' => 'po_number',
                    'message' => __('local_procurement.import.gr_po_conflict', ['gr' => $groupRows->first()['gr_number'], 'pos' => $originalPos]),
                ];
            }

            $distinctDates = $groupRows->pluck('gr_date')->unique();
            if ($distinctDates->count() > 1) {
                $firstRow = $groupRows->first()['_row'];
                $errors[] = [
                    'row' => $firstRow,
                    'column' => 'gr_date',
                    'message' => __('local_procurement.import.gr_date_conflict', ['gr' => $groupRows->first()['gr_number'], 'dates' => $distinctDates->implode(', ')]),
                ];
            }
        }

        // 3. Consolidate ERP lines into single GR master records
        $consolidated = [];
        $uniquePoKeys = [];

        foreach ($grGroups as $grKey => $groupRows) {
            $first = $groupRows->first();
            if ($groupRows->pluck('uom')->unique()->count() !== 1) {
                $errors[] = ['row' => $first['_row'], 'column' => 'uom', 'message' => __('local_procurement.import.mixed_uom', ['gr' => $first['gr_number']])];

                continue;
            }
            $totalQty = $groupRows->reduce(fn ($sum, $r) => bcadd($sum, (string) $r['qty'], 4), '0.0000');

            if (! LocalGoodsReceipt::validQuantity(rtrim(rtrim($totalQty, '0'), '.'))) {
                $errors[] = [
                    'row' => $first['_row'],
                    'column' => 'qty',
                    'message' => __('local_procurement.import.gr_qty_positive', ['gr' => $first['gr_number']]),
                ];
            }

            $descriptions = $groupRows->pluck('description')
                ->filter(fn ($d) => $d !== null && trim((string) $d) !== '')
                ->map(fn ($d) => trim((string) $d))
                ->unique()
                ->values();
            $combinedDescription = $descriptions->isNotEmpty() ? $descriptions->implode(', ') : null;
            if ($combinedDescription !== null && mb_strlen($combinedDescription) > 2000) {
                $combinedDescription = mb_substr($combinedDescription, 0, 1997).'...';
            }

            $poKey = mb_strtolower($first['po_number']);
            $uniquePoKeys[] = $poKey;

            $allHaveReceiptAmount = $groupRows->every(fn ($r) => ($r['receipt_amount'] ?? null) !== null);
            $consolidatedReceiptAmount = $allHaveReceiptAmount
                ? Money::sum($groupRows->pluck('receipt_amount')->all())
                : null;
            $distinctPrices = $groupRows->pluck('unit_price')->filter(fn ($p) => $p !== null)->unique();
            $consolidatedUnitPrice = ($allHaveReceiptAmount && $distinctPrices->count() === 1)
                ? $distinctPrices->first()
                : null;
            $lineRefs = $groupRows->pluck('po_line_reference')->filter(fn ($ref) => filled($ref))->unique()->values();
            $consolidatedLineRef = $lineRefs->isNotEmpty()
                ? mb_substr($lineRefs->implode(', '), 0, 64)
                : null;

            $consolidated[] = [
                '_row' => $first['_row'],
                'gr_number' => $first['gr_number'],
                'po_number' => $first['po_number'],
                'description' => $combinedDescription,
                'po_key' => $poKey,
                'po_id' => null,
                'po_status' => null,
                'gr_date' => $first['gr_date'],
                'qty' => rtrim(rtrim($totalQty, '0'), '.'),
                'uom' => $first['uom'],
                'unit_price' => $consolidatedUnitPrice,
                'receipt_amount' => $consolidatedReceiptAmount,
                'po_line_reference' => $consolidatedLineRef,
                'source_rows_count' => $groupRows->count(),
                'contributing_rows' => $groupRows->pluck('_row')->all(),
                'action' => 'NEW',
            ];
        }

        // 4. Validate exact PO existence and status
        $poMap = LocalPurchaseOrder::forceIndex('local_purchase_orders_po_number_unique')->whereIn('po_number', array_unique($uniquePoKeys))
            ->get()
            ->keyBy(fn ($po) => mb_strtolower($po->po_number));

        $unmatchedPoCount = 0;
        foreach ($consolidated as &$group) {
            $poKey = $group['po_key'];
            if (! isset($poMap[$poKey])) {
                $unmatchedPoCount++;
                $errors[] = [
                    'row' => $group['_row'],
                    'column' => 'po_number',
                    'message' => __('local_procurement.import.gr_po_missing', ['gr' => $group['gr_number'], 'po' => $group['po_number']]),
                    'code' => 'PO_NOT_FOUND', 'context' => ['po_number' => $group['po_number'], 'gr_number' => $group['gr_number']],
                ];
                $group['action'] = 'UNMATCHED_PO';

                continue;
            }

            $po = $poMap[$poKey];
            $group['po_id'] = $po->id;
            $group['po_status'] = $po->status;

            if ($po->status !== LocalPurchaseOrder::STATUS_OPEN) {
                $errors[] = [
                    'row' => $group['_row'],
                    'column' => 'po_number',
                    'message' => $po->status === LocalPurchaseOrder::STATUS_CANCELLED
                        ? __('local_procurement.import.gr_cancelled_po', ['po' => $group['po_number'], 'row' => $group['_row']])
                        : __('local_procurement.import.gr_closed_po', ['po' => $group['po_number']]),
                    'code' => $po->status === LocalPurchaseOrder::STATUS_CANCELLED ? 'PO_CANCELLED' : 'PO_CLOSED',
                    'context' => ['po_number' => $group['po_number'], 'gr_number' => $group['gr_number']],
                ];
                $group['action'] = $po->status === LocalPurchaseOrder::STATUS_CANCELLED ? 'CONFLICT' : 'PO_CLOSED';
            }
        }
        unset($group);

        // 5. Database duplicate/conflict checks against existing LocalGoodsReceipt
        $uniqueGrKeys = collect($consolidated)->pluck('gr_number')->map(fn ($g) => mb_strtolower($g))->unique();
        $existingGrMap = LocalGoodsReceipt::whereIn('gr_number', $uniqueGrKeys->all())
            ->get()
            ->keyBy(fn ($gr) => mb_strtolower($gr->gr_number));

        foreach ($consolidated as &$group) {
            $grKey = mb_strtolower($group['gr_number']);
            $existing = $existingGrMap[$grKey] ?? null;
            if ($existing?->status === LocalGoodsReceipt::STATUS_CANCELLED) {
                $errors[] = [
                    'row' => $group['_row'],
                    'column' => 'gr_number',
                    'message' => __('local_procurement.import.gr_cancelled', ['gr' => $group['gr_number'], 'row' => $group['_row']]),
                    'code' => 'GR_CANCELLED', 'context' => ['po_number' => $group['po_number'], 'gr_number' => $group['gr_number']],
                ];
                $group['action'] = 'CONFLICT';

                continue;
            }
            if (in_array($group['action'], ['UNMATCHED_PO', 'PO_CLOSED', 'CONFLICT'], true)) {
                continue;
            }
            if (! isset($existingGrMap[$grKey])) {
                continue;
            }

            $existing = $existingGrMap[$grKey];
            $poMatch = (int) $existing->local_purchase_order_id === (int) $group['po_id'];
            $dateMatch = $existing->gr_date?->format('Y-m-d') === $group['gr_date'];
            $qtyMatch = bccomp((string) ($existing->qty ?? '0'), (string) $group['qty'], 4) === 0;

            if ($poMatch && $dateMatch && $qtyMatch && $existing->uom === $group['uom']) {
                $group['action'] = 'EXISTING';
            } else {
                $errors[] = [
                    'row' => $group['_row'],
                    'column' => 'gr_number',
                    'message' => __('local_procurement.import.gr_existing_conflict', ['gr' => $group['gr_number']]),
                    'code' => 'IDENTITY_CONFLICT', 'context' => ['po_number' => $group['po_number'], 'gr_number' => $group['gr_number']],
                ];
                $group['action'] = 'CONFLICT';
            }
        }
        unset($group);

        return [
            'success' => $errors === [],
            'rows' => $consolidated,
            'source_row_count' => count($rows),
            'errors' => $errors,
            'summary' => $this->summary($rows, $consolidated, $errors, $unmatchedPoCount),
        ];
    }

    public function import(User $actor, array $rows, array $metadata = []): array
    {
        return DB::transaction(function () use ($actor, $rows, $metadata) {
            $result = $this->validate($rows);

            if (! $result['success']) {
                throw ValidationException::withMessages([
                    'import_file' => collect($result['errors'])->map(fn ($e) => __('local_procurement.import.row_error', ['row' => $e['row'], 'column' => $e['column'], 'message' => $e['message']]))->all(),
                ]);
            }

            $newGr = 0;
            $existingGr = 0;

            $poMap = LocalPurchaseOrder::whereIn('id', array_unique(array_column($result['rows'], 'po_id')))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $grMap = LocalGoodsReceipt::whereIn('gr_number', array_column($result['rows'], 'gr_number'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy(fn ($gr) => mb_strtolower($gr->gr_number));

            foreach ($result['rows'] as $group) {
                $po = $poMap->get($group['po_id']);
                if ($po?->status === LocalPurchaseOrder::STATUS_CANCELLED) {
                    throw ValidationException::withMessages(['import_file' => __('local_procurement.import.gr_cancelled_po', ['po' => $group['po_number'], 'row' => $group['_row']])]);
                }
                if (! $po || $po->status !== LocalPurchaseOrder::STATUS_OPEN) {
                    throw ValidationException::withMessages(['import_file' => __('local_procurement.import.gr_closed_po', ['po' => $group['po_number']])]);
                }
                $existing = $grMap->get(mb_strtolower($group['gr_number']));
                if ($existing?->status === LocalGoodsReceipt::STATUS_CANCELLED) {
                    throw ValidationException::withMessages(['import_file' => __('local_procurement.import.gr_cancelled', ['gr' => $group['gr_number'], 'row' => $group['_row']])]);
                }
                if ($existing) {
                    if ((int) $existing->local_purchase_order_id !== (int) $po->id
                        || $existing->gr_date?->format('Y-m-d') !== $group['gr_date']
                        || bccomp((string) $existing->qty, $group['qty'], 4) !== 0 || $existing->uom !== $group['uom']) {
                        throw ValidationException::withMessages(['import_file' => __('local_procurement.import.gr_existing_conflict', ['gr' => $group['gr_number']])]);
                    }
                    $existingGr++;

                    continue;
                }

                $this->masters->createGoodsReceipt($actor, $po, [
                    'gr_number' => $group['gr_number'],
                    'gr_date' => $group['gr_date'],
                    'qty' => $group['qty'],
                    'uom' => $group['uom'],
                    'unit_price' => $group['unit_price'] ?? null,
                    'receipt_amount' => $group['receipt_amount'] ?? null,
                    'po_line_reference' => $group['po_line_reference'] ?? null,
                    'description' => $group['description'] ?? null,
                    'notes' => "Imported via Infor ERP Goods Receipt ({$group['source_rows_count']} line rows)",
                ], LocalPurchaseOrder::SOURCE_IMPORT);

                $newGr++;
            }

            $this->audit->record($actor, 'gr_import_confirmed', $actor, null, null, array_merge($metadata, [
                'confirmed_at' => now()->toIso8601String(),
                'source_row_count' => count($rows),
                'consolidated_gr_count' => count($result['rows']),
                'created_gr_count' => $newGr,
                'existing_gr_count' => $existingGr,
            ]));

            return [
                'newGr' => $newGr,
                'existingGr' => $existingGr,
                'totalConsolidated' => count($result['rows']),
                'sourceRows' => count($rows),
            ];
        });
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject($value))->format('Y-m-d');
            }

            return Carbon::parse(trim((string) $value))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(?:\.\d+)?$/', $value)) {
            return null;
        }

        return $value;
    }

    private function summary(array $sourceRows, array $consolidated, array $errors, int $unmatchedPoCount): array
    {
        $invalidRows = array_unique(array_column($errors, 'row'));
        $newGr = collect($consolidated)->filter(fn ($r) => ($r['action'] ?? '') === 'NEW' && ! in_array($r['_row'], $invalidRows, true))->count();
        $existingGr = collect($consolidated)->filter(fn ($r) => ($r['action'] ?? '') === 'EXISTING')->count();
        $conflicts = collect($consolidated)->filter(fn ($r) => ($r['action'] ?? '') === 'CONFLICT')->count();

        return [
            'source_rows' => count($sourceRows),
            'consolidated_gr' => count($consolidated),
            'new_gr' => $newGr,
            'existing_gr' => $existingGr,
            'conflicts' => $conflicts,
            'unmatched_po' => $unmatchedPoCount,
            'invalid' => count($invalidRows),
        ];
    }
}

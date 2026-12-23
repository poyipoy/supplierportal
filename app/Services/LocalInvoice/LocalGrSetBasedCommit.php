<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalProcurementImport;
use App\Models\LocalPurchaseOrder;
use App\Models\User;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saves the GR of one import with INSERT ... SELECT from the typed staging
 * columns instead of building every receipt and audit row in PHP.
 *
 * It handles only an import in which nothing has changed since the preview.
 * When existingRecords() returns null the caller uses the row path, which
 * raises the normal message. The caller owns the transaction, holds the PO
 * locks and checks the time budget through the callback.
 *
 * Every statement must run on MySQL 8.0 and MariaDB 11.4. The audit JSON must
 * equal what LocalFinanceAuditService::recordCreatedBatch() writes;
 * LocalGrSetBasedCommitTest compares both paths row by row.
 */
final class LocalGrSetBasedCommit
{
    private const RECORDS = 'local_procurement_import_records';

    private const WINDOW = "r.import_id = ? AND r.attempt = ? AND r.kind = 'GR' AND r.id BETWEEN ? AND ?";

    /** The same keys, types and formats as LocalGoodsReceipt::toArray(). */
    private const AUDIT_JSON = "JSON_OBJECT('id', g.id, 'local_purchase_order_id', g.local_purchase_order_id, 'gr_number', g.gr_number,"
        ." 'gr_date', DATE_FORMAT(g.gr_date, '%Y-%m-%dT00:00:00.000000Z'), 'qty', CAST(g.qty AS CHAR), 'uom', g.uom,"
        ." 'unit_price', CAST(g.unit_price AS CHAR), 'receipt_amount', CAST(g.receipt_amount AS CHAR), 'po_line_reference', g.po_line_reference,"
        ." 'description', g.description, 'notes', g.notes, 'status', g.status, 'current_invoice_id', g.current_invoice_id, 'source', g.source,"
        ." 'created_by', g.created_by, 'updated_by', g.updated_by,"
        ." 'created_at', DATE_FORMAT(g.created_at, '%Y-%m-%dT%H:%i:%s.000000Z'), 'updated_at', DATE_FORMAT(g.updated_at, '%Y-%m-%dT%H:%i:%s.000000Z'))";

    /** Staged records from before the flag was on have no typed values. */
    public function supports(LocalProcurementImport $import): bool
    {
        return config('local_procurement_imports.set_based_commit') && $import->kind === 'GR'
            && $this->records($import)->exists()
            && ! $this->records($import)->where(fn (Builder $query) => $query->whereNull('gr_number')->orWhereNull('po_number')
                ->orWhereNull('gr_date')->orWhereNull('qty')->orWhereNull('uom'))->exists();
    }

    /** @return list<string> */
    public function poNumbers(LocalProcurementImport $import): array
    {
        return $this->records($import)->distinct()->pluck('po_number')->all();
    }

    /** The typed columns of one consolidated GR. Null values send the import to the row path. */
    public static function stagedColumns(array $values, bool $valid): array
    {
        $usable = $valid && LocalGoodsReceipt::validQuantity($values['qty'] ?? null) && LocalGoodsReceipt::isSupportedUom($values['uom'] ?? null);

        return [
            'gr_number' => $usable ? $values['gr_number'] : null,
            'po_number' => $usable ? $values['po_number'] : null,
            'gr_date' => $usable ? $values['gr_date'] : null,
            'qty' => $usable ? $values['qty'] : null,
            'uom' => $usable ? LocalGoodsReceipt::normalizeUom($values['uom']) : null,
            'description' => $usable ? ($values['description'] ?? null) : null,
        ];
    }

    /**
     * @param  Collection<string, LocalPurchaseOrder>  $lockedPos  keyed by lower-case number
     * @param  Closure(): void  $checkBudget
     * @return list<int>|null record IDs whose GR is already registered unchanged, or null when the row path must decide
     */
    public function existingRecords(LocalProcurementImport $import, Collection $lockedPos, Closure $checkBudget): ?array
    {
        foreach ($this->poNumbers($import) as $poNumber) {
            if ($lockedPos->get(mb_strtolower($poNumber))?->status !== LocalPurchaseOrder::STATUS_OPEN) {
                return null;
            }
        }
        $existing = [];
        foreach ($this->windows($import) as $window) {
            // A locking read sees the latest committed receipts at every isolation level.
            $matches = DB::select('SELECT r.id, r.gr_number, r.po_number, r.gr_date, r.qty, r.uom, g.gr_number AS master_number, g.status,'
                .' g.local_purchase_order_id, g.gr_date AS master_date, g.qty AS master_qty, g.uom AS master_uom'
                .' FROM '.self::RECORDS.' r FORCE INDEX (PRIMARY) STRAIGHT_JOIN local_goods_receipts g ON g.gr_number = r.gr_number'
                .' WHERE '.self::WINDOW.' ORDER BY r.id FOR UPDATE', $this->windowBindings($import, $window), false);
            foreach ($matches as $row) {
                $unchanged = in_array($row->status, [LocalGoodsReceipt::STATUS_AVAILABLE, LocalGoodsReceipt::STATUS_RESERVED, LocalGoodsReceipt::STATUS_INVOICED], true)
                    && mb_strtolower($row->gr_number) === mb_strtolower($row->master_number)
                    && (int) $row->local_purchase_order_id === (int) $lockedPos->get(mb_strtolower($row->po_number))->id
                    && $row->gr_date === $row->master_date
                    && bccomp((string) $row->qty, (string) $row->master_qty, 4) === 0
                    && $row->uom === $row->master_uom;
                if (! $unchanged) {
                    return null;
                }
                $existing[] = (int) $row->id;
            }
            $checkBudget();
        }

        return $existing;
    }

    /**
     * @param  list<int>  $existing  result of existingRecords() in the same transaction
     * @param  Closure(int): void  $saved  receives the number of records handled so far
     * @return array{newGr: int, existingGr: int}
     */
    public function commit(LocalProcurementImport $import, User $actor, array $existing, Closure $saved): array
    {
        $now = now()->toDateTimeString();
        $existingIds = array_fill_keys($existing, true);
        $total = $this->records($import)->count();
        $created = 0;
        $handled = 0;
        foreach ($this->windows($import) as $window) {
            $skip = array_keys(array_filter($existingIds, fn (int $id) => $id >= $window[0] && $id <= $window[1], ARRAY_FILTER_USE_KEY));
            $where = self::WINDOW.($skip === [] ? '' : ' AND r.id NOT IN ('.implode(',', $skip).')');
            $bindings = $this->windowBindings($import, $window);
            $inserted = DB::affectingStatement('INSERT INTO local_goods_receipts (gr_number, local_purchase_order_id, gr_date, qty, uom, description, notes,'
                .' status, source, created_by, updated_by, created_at, updated_at)'
                ." SELECT r.gr_number, p.id, r.gr_date, r.qty, r.uom, r.description, CONCAT('Imported via Infor ERP Goods Receipt (', r.source_count, ' line rows)'),"
                .' ?, ?, ?, ?, ?, ? FROM '.self::RECORDS.' r FORCE INDEX (PRIMARY)'
                .' STRAIGHT_JOIN local_purchase_orders p ON p.po_number = r.po_number WHERE '.$where.' ORDER BY r.id',
                [LocalGoodsReceipt::STATUS_AVAILABLE, LocalPurchaseOrder::SOURCE_IMPORT, $actor->id, $actor->id, $now, $now, ...$bindings]);
            $audited = DB::affectingStatement('INSERT INTO local_finance_audit_logs (auditable_type, auditable_id, action, actor_id, before_values, after_values, metadata, created_at)'
                .' SELECT ?, g.id, ?, ?, NULL, '.self::AUDIT_JSON.', NULL, ? FROM '.self::RECORDS.' r FORCE INDEX (PRIMARY)'
                .' STRAIGHT_JOIN local_goods_receipts g ON g.gr_number = r.gr_number WHERE '.$where.' ORDER BY r.id',
                [LocalGoodsReceipt::class, 'gr_created', $actor->id, $now, ...$bindings]);
            if ($audited !== $inserted) {
                throw new \LogicException('Imported receipts and their audit rows differ.');
            }
            $created += $inserted;
            $handled += $inserted + count($skip);
            $saved($handled);
        }
        if ($created + count($existing) !== $total) {
            throw new \LogicException('Staged and saved receipt counts differ.');
        }

        return ['newGr' => $created, 'existingGr' => count($existing)];
    }

    /** @param array{int, int} $window */
    private function windowBindings(LocalProcurementImport $import, array $window): array
    {
        return [$import->id, $import->attempt, $window[0], $window[1]];
    }

    /** @return iterable<array{int, int}> inclusive ID ranges that cover the import's records */
    private function windows(LocalProcurementImport $import): iterable
    {
        $last = (int) $this->records($import)->max('id');
        $size = max(1, (int) config('local_procurement_imports.set_based_window'));
        for ($from = (int) $this->records($import)->min('id'); $from <= $last; $from += $size) {
            yield [$from, min($last, $from + $size - 1)];
        }
    }

    private function records(LocalProcurementImport $import): Builder
    {
        return DB::table(self::RECORDS)->where('import_id', $import->id)->where('attempt', $import->attempt)->where('kind', $import->kind);
    }
}

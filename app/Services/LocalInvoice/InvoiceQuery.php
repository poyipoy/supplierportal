<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalInvoice;
use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use Illuminate\Database\Eloquent\Builder;

class InvoiceQuery
{
    public function filtered(array $filters, ?int $owner = null, bool $payments = false): Builder
    {
        $query = LocalInvoice::query()->with(['supplier.supplier', 'receipt', 'overpaymentRefund']);
        if ($owner !== null) {
            $query->where('local_invoices.supplier_id', $owner);
        }
        if ($payments) {
            $query->whereIn('local_invoices.status', ! empty($filters['history'])
                ? [LocalInvoice::STATUS_READY_TO_PAY, LocalInvoice::STATUS_PAID, 'APPROVED', 'PAYMENT_SCHEDULED', 'COMPLETED']
                : [LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']);
        }
        if (! empty($filters['overpayment_status'])) {
            $os = strtolower((string) $filters['overpayment_status']);
            if ($os === 'open') {
                $query->whereHas('overpaymentRefund', function ($q) {
                    $q->where('status', SupplierOverpaymentRefund::STATUS_OPEN);
                });
            } elseif ($os === 'settled') {
                $query->whereHas('overpaymentRefund', function ($q) {
                    $q->where('status', SupplierOverpaymentRefund::STATUS_SETTLED);
                });
            }
        }
        if ($status = $filters['status'] ?? null) {
            $query->where('local_invoices.status', $status);
        }
        if ($search = $filters['q'] ?? null) {
            $term = trim((string) $search);
            if ($term !== '') {
                self::applySearchGroup($query, $term);
            }
        }
        if ($supplier = $filters['supplier'] ?? null) {
            $user = (new User)->resolveRouteBinding($supplier);
            abort_unless($user && ($user->hasSupplierScope('local') || LocalInvoice::where('supplier_id', $user->id)->exists()), 422);
            $query->where('local_invoices.supplier_id', $user->id);
        }
        if (! empty($filters['payment_status'])) {
            $ps = strtoupper((string) $filters['payment_status']);
            if ($ps === 'PAID') {
                $query->whereIn('local_invoices.status', [LocalInvoice::STATUS_PAID, 'COMPLETED']);
            } elseif ($ps === 'UNPAID') {
                $query->whereNotIn('local_invoices.status', [LocalInvoice::STATUS_PAID, 'COMPLETED']);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('local_invoices.submitted_at', '>=', BusinessTime::toStorage(BusinessTime::parse((string) $filters['from'])->startOfDay()));
        }
        if (! empty($filters['to'])) {
            $query->where('local_invoices.submitted_at', '<=', BusinessTime::toStorage(BusinessTime::parse((string) $filters['to'])->endOfDay()));
        }
        if (! empty($filters['due_from'])) {
            $query->where('local_invoices.due_date', '>=', (string) $filters['due_from']);
        }
        if (! empty($filters['due_to'])) {
            $query->where('local_invoices.due_date', '<=', (string) $filters['due_to']);
        }
        if (! empty($filters['year'])) {
            $query->whereYear('local_invoices.invoice_date', $filters['year']);
        }
        if (! empty($filters['month'])) {
            $query->whereMonth('local_invoices.invoice_date', $filters['month']);
        }
        if (! empty($filters['overdue'])) {
            // due_date is a DATE column: a plain comparison is identical and can use its index.
            $query->where('local_invoices.due_date', '<', BusinessTime::today()->toDateString())
                ->whereIn('local_invoices.status', [LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']);
        }

        return $query;
    }

    /**
     * Parameterized parenthesized multi-column search with ESCAPE '!' shared by
     * InvoiceQuery, LocalInvoicesExport, and LocalInvoiceGridBuilder.
     */
    public static function applySearchGroup(Builder $query, string $term): void
    {
        $query->where(static function (Builder $group) use ($term): void {
            GridQueryApplier::applyLike($group, 'local_invoices.invoice_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'and');
            GridQueryApplier::applyLike($group, 'local_invoices.submission_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($group, 'local_invoices.po_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($group, 'local_invoices.manual_po_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $group->orWhereHas('receipt', static function (Builder $r) use ($term): void {
                GridQueryApplier::applyLike($r, 'local_invoice_receipts.receipt_number', $term, GridFilterCriterion::OP_CONTAINS);
            });
        });
    }

    public function dashboard(?int $owner = null): array
    {
        $query = $this->filtered([], $owner);

        return [
            'counts' => (clone $query)->select('local_invoices.status')->selectRaw('COUNT(*) as total')->groupBy('local_invoices.status')->pluck('total', 'status'),
            'overdue' => (clone $query)->whereIn('local_invoices.status', [LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED'])->where('local_invoices.due_date', '<', BusinessTime::today()->toDateString())->count(),
            'invoices' => $query->latest('local_invoices.id')->limit(5)->get(),
        ];
    }
}

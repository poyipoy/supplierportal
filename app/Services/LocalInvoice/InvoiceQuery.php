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
        if (! empty($filters['supplier'])) {
            $supplierIds = self::resolveSupplierIds($filters['supplier'], 422);
            if (count($supplierIds) === 1) {
                $query->where('local_invoices.supplier_id', $supplierIds[0]);
            } elseif (count($supplierIds) > 1) {
                $query->whereIn('local_invoices.supplier_id', $supplierIds);
            }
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
        if (! empty($filters['queue_tab'])) {
            $queueTab = strtolower((string) $filters['queue_tab']);
            if ($queueTab === 'verification') {
                $query->whereIn('local_invoices.status', [
                    LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
                    LocalInvoice::STATUS_UNDER_VERIFICATION,
                    LocalInvoice::STATUS_NEED_REVISION,
                ]);
            } elseif ($queueTab === 'ready_to_pay') {
                $query->whereIn('local_invoices.status', [
                    LocalInvoice::STATUS_READY_TO_PAY,
                    'APPROVED',
                    'PAYMENT_SCHEDULED',
                ]);
            } elseif ($queueTab === 'paid') {
                $query->whereIn('local_invoices.status', [
                    LocalInvoice::STATUS_PAID,
                    'COMPLETED',
                ]);
            }
        }
        if (! empty($filters['exception_bucket'])) {
            $bucket = strtolower((string) $filters['exception_bucket']);
            if ($bucket === 'overdue') {
                $query->where('local_invoices.due_date', '<', BusinessTime::today()->toDateString())
                    ->whereIn('local_invoices.status', [LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']);
            } elseif ($bucket === 'variance') {
                $query->where(static function (Builder $varianceQuery): void {
                    $varianceQuery->where('local_invoices.has_po_discrepancy', true)
                        ->orWhere('local_invoices.three_way_match_status', LocalInvoice::MATCH_VARIANCE_DETECTED);
                });
            } elseif ($bucket === 'need_revision') {
                $query->where('local_invoices.status', LocalInvoice::STATUS_NEED_REVISION);
            } elseif ($bucket === 'waiting_physical') {
                $query->where('local_invoices.status', LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT);
            } elseif ($bucket === 'open_refund') {
                $query->whereHas('overpaymentRefund', static function (Builder $refundQuery): void {
                    $refundQuery->where('status', SupplierOverpaymentRefund::STATUS_OPEN);
                });
            }
        }

        return $query;
    }

    /**
     * Resolve one or more supplier route hashes into verified local supplier IDs.
     *
     * @return list<int>
     */
    public static function resolveSupplierIds(mixed $rawSupplier, int $abortCode = 422, bool $rejectNumeric = false): array
    {
        if ($rawSupplier === null || $rawSupplier === '' || $rawSupplier === []) {
            return [];
        }

        $entries = is_array($rawSupplier) ? array_values($rawSupplier) : [$rawSupplier];
        $ids = [];

        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                abort($abortCode);
            }
            $hash = trim($entry);
            if ($hash === '') {
                continue;
            }
            if ($rejectNumeric && ctype_digit($hash)) {
                abort($abortCode);
            }
            $user = (new User)->resolveRouteBinding($hash);
            abort_unless(
                $user instanceof User && ($user->hasSupplierScope('local') || LocalInvoice::where('supplier_id', $user->id)->exists()),
                $abortCode
            );
            $ids[(int) $user->id] = (int) $user->id;
        }

        return array_values($ids);
    }

    /**
     * Parameterized parenthesized multi-column search with ESCAPE '!' shared by
     * InvoiceQuery, LocalInvoicesExport, and LocalInvoiceGridBuilder.
     */
    public static function applySearchGroup(Builder $query, string $term): void
    {
        $tokens = array_slice(
            array_values(array_unique(array_filter(
                array_map('trim', explode(',', $term)),
                static fn (string $token): bool => $token !== ''
            ))),
            0,
            25
        );

        if (count($tokens) <= 1) {
            self::applySingleSearchGroup($query, $tokens[0] ?? $term);

            return;
        }

        $query->where(static function (Builder $outer) use ($tokens): void {
            foreach ($tokens as $index => $token) {
                $outer->where(
                    static function (Builder $group) use ($token): void {
                        self::applySingleSearchGroup($group, $token);
                    },
                    boolean: $index === 0 ? 'and' : 'or'
                );
            }
        });
    }

    private static function applySingleSearchGroup(Builder $query, string $term): void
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

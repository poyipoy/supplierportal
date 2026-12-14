<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalInvoice;
use App\Models\SupplierOverpaymentRefund;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\StatusHelper;

/**
 * Aggregates exact BCMath financial KPIs, queue counts, and donut chart datasets
 * for the Finance Invoice Register 360 Workbench (Infor LN cisli3600m000 parity).
 *
 * Reuses InvoiceQuery::filtered() as the single query source of truth and executes
 * strictly 3 aggregate SQL queries with zero Eloquent row hydration.
 */
final class InvoiceWorkbenchSummaryService
{
    public const VERIFICATION_STATUSES = [
        LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
        LocalInvoice::STATUS_UNDER_VERIFICATION,
        LocalInvoice::STATUS_NEED_REVISION,
    ];

    public const READY_TO_PAY_STATUSES = [
        LocalInvoice::STATUS_READY_TO_PAY,
        'APPROVED',
        'PAYMENT_SCHEDULED',
    ];

    public const PAID_STATUSES = [
        LocalInvoice::STATUS_PAID,
        'COMPLETED',
    ];

    public function __construct(
        private readonly InvoiceQuery $invoiceQuery,
        private readonly RegionalDisplayFormatter $formatter,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summarize(array $filters): array
    {
        $scopeFilters = $filters;
        unset($scopeFilters['queue_tab']);

        $baseQuery = $this->invoiceQuery->filtered($scopeFilters)->setEagerLoads([]);
        $today = BusinessTime::today()->toDateString();

        // Query 1: Exact decimal financial KPI aggregates joined with active revision verification.
        $kpiRow = (clone $baseQuery)
            ->leftJoin('local_invoice_verifications as liv', static function ($join): void {
                $join->on('liv.local_invoice_id', '=', 'local_invoices.id')
                    ->on('liv.revision_number', '=', 'local_invoices.revision_number');
            })
            ->selectRaw('COUNT(DISTINCT local_invoices.id) as total_count')
            ->selectRaw('COALESCE(SUM(local_invoices.invoice_amount), 0) as dpp_total')
            ->selectRaw('COALESCE(SUM(COALESCE(liv.verified_ppn, local_invoices.submitted_ppn_amount, local_invoices.tax_amount, 0)), 0) as verified_ppn_total')
            ->selectRaw(
                'COALESCE(SUM('
                .'(CASE WHEN liv.pph_23_applicable = 1 THEN COALESCE(liv.pph_23_amount, 0) ELSE 0 END) + '
                .'(CASE WHEN liv.pph_4_2_applicable = 1 THEN COALESCE(liv.pph_4_2_amount, 0) ELSE 0 END) + '
                .'(CASE WHEN liv.pph_21_applicable = 1 THEN COALESCE(liv.pph_21_amount, 0) ELSE 0 END)'
                .'), 0) as withholding_pph_total'
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.due_date IS NOT NULL AND local_invoices.due_date < ? AND local_invoices.status IN (?, ?, ?) THEN 1 ELSE 0 END), 0) as overdue_count',
                [$today, LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.due_date IS NOT NULL AND local_invoices.due_date < ? AND local_invoices.status IN (?, ?, ?) THEN local_invoices.invoice_amount ELSE 0 END), 0) as overdue_amount',
                [$today, LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']
            )
            ->first();

        $dppTotal = Money::normalize($kpiRow->dpp_total ?? Money::ZERO);
        $ppnTotal = Money::normalize($kpiRow->verified_ppn_total ?? Money::ZERO);
        $pphTotal = Money::normalize($kpiRow->withholding_pph_total ?? Money::ZERO);
        $netPayableTotal = Money::subtract(Money::add($dppTotal, $ppnTotal), $pphTotal);
        $overdueAmount = Money::normalize($kpiRow->overdue_amount ?? Money::ZERO);
        $overdueCount = (int) ($kpiRow->overdue_count ?? 0);
        $totalCount = (int) ($kpiRow->total_count ?? 0);

        // Query 2: Status distribution donut + queue tab counts.
        $statusRows = (clone $baseQuery)
            ->select('local_invoices.status')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('COALESCE(SUM(local_invoices.invoice_amount), 0) as amount_total')
            ->groupBy('local_invoices.status')
            ->get();

        $tabCounts = [
            'all' => 0,
            'verification' => 0,
            'ready_to_pay' => 0,
            'paid' => 0,
        ];

        $statusSlices = [];
        $statusSumAmount = Money::ZERO;

        foreach ($statusRows as $row) {
            $rawValue = method_exists($row, 'getRawOriginal') ? $row->getRawOriginal('status') : $row->status;
            $rawStatus = is_object($rawValue) && property_exists($rawValue, 'value')
                ? (string) $rawValue->value
                : (string) $rawValue;
            $count = (int) ($row->invoice_count ?? 0);
            $amount = Money::normalize($row->amount_total ?? Money::ZERO);

            $tabCounts['all'] += $count;
            if (in_array($rawStatus, self::VERIFICATION_STATUSES, true)) {
                $tabCounts['verification'] += $count;
            } elseif (in_array($rawStatus, self::READY_TO_PAY_STATUSES, true)) {
                $tabCounts['ready_to_pay'] += $count;
            } elseif (in_array($rawStatus, self::PAID_STATUSES, true)) {
                $tabCounts['paid'] += $count;
            }

            if ($count > 0) {
                $statusSumAmount = Money::add($statusSumAmount, $amount);
                $statusSlices[] = [
                    'key' => $rawStatus,
                    'filter_param' => 'status',
                    'label' => StatusHelper::localInvoiceLabel($rawStatus),
                    'count' => $count,
                    'amount' => $amount,
                    'amount_formatted' => $this->formatRupiah($amount),
                    'value' => (float) $amount,
                    'tone' => StatusHelper::localInvoiceTone($rawStatus),
                ];
            }
        }

        usort($statusSlices, static fn (array $a, array $b): int => Money::compare($b['amount'], $a['amount']));

        // Query 3: Verification & Exception Origin donut (single CASE aggregate).
        $exceptionRow = (clone $baseQuery)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.due_date IS NOT NULL AND local_invoices.due_date < ? AND local_invoices.status IN (?, ?, ?) THEN 1 ELSE 0 END), 0) as overdue_count',
                [$today, LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED']
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.has_po_discrepancy = 1 OR local_invoices.three_way_match_status = ? THEN 1 ELSE 0 END), 0) as variance_count',
                [LocalInvoice::MATCH_VARIANCE_DETECTED]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.status = ? THEN 1 ELSE 0 END), 0) as need_revision_count',
                [LocalInvoice::STATUS_NEED_REVISION]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN local_invoices.status = ? THEN 1 ELSE 0 END), 0) as waiting_physical_count',
                [LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN EXISTS (SELECT 1 FROM supplier_overpayment_refunds AS sor WHERE sor.local_invoice_id = local_invoices.id AND sor.status = ?) THEN 1 ELSE 0 END), 0) as open_refund_count',
                [SupplierOverpaymentRefund::STATUS_OPEN]
            )
            ->first();

        $exceptionBuckets = [
            [
                'key' => 'overdue',
                'filter_param' => 'exception_bucket',
                'label' => __('finance.workbench.exception_overdue'),
                'count' => (int) ($exceptionRow->overdue_count ?? 0),
                'tone' => 'danger',
            ],
            [
                'key' => 'variance',
                'filter_param' => 'exception_bucket',
                'label' => __('finance.workbench.exception_variance'),
                'count' => (int) ($exceptionRow->variance_count ?? 0),
                'tone' => 'warning',
            ],
            [
                'key' => 'need_revision',
                'filter_param' => 'exception_bucket',
                'label' => __('finance.workbench.exception_revision'),
                'count' => (int) ($exceptionRow->need_revision_count ?? 0),
                'tone' => 'error',
            ],
            [
                'key' => 'waiting_physical',
                'filter_param' => 'exception_bucket',
                'label' => __('finance.workbench.exception_waiting_physical'),
                'count' => (int) ($exceptionRow->waiting_physical_count ?? 0),
                'tone' => 'info',
            ],
            [
                'key' => 'open_refund',
                'filter_param' => 'exception_bucket',
                'label' => __('finance.workbench.exception_open_refund'),
                'count' => (int) ($exceptionRow->open_refund_count ?? 0),
                'tone' => 'neutral',
            ],
        ];

        $totalExceptions = array_sum(array_column($exceptionBuckets, 'count'));

        return [
            'kpis' => [
                'total_count' => $totalCount,
                'dpp_total' => $dppTotal,
                'dpp_formatted' => $this->formatRupiah($dppTotal),
                'verified_ppn_total' => $ppnTotal,
                'verified_ppn_formatted' => $this->formatRupiah($ppnTotal),
                'withholding_pph_total' => $pphTotal,
                'withholding_pph_formatted' => $this->formatRupiah($pphTotal),
                'net_payable_total' => $netPayableTotal,
                'net_payable_formatted' => $this->formatRupiah($netPayableTotal),
                'overdue_count' => $overdueCount,
                'overdue_amount' => $overdueAmount,
                'overdue_amount_formatted' => $this->formatRupiah($overdueAmount),
            ],
            'tab_counts' => $tabCounts,
            'status_donut' => [
                'center_value' => $this->formatRupiah($statusSumAmount),
                'center_sub' => trans_choice('finance.review.invoice_count', $tabCounts['all']),
                'total_amount' => $statusSumAmount,
                'total_count' => $tabCounts['all'],
                'slices' => $statusSlices,
            ],
            'exception_donut' => [
                'center_value' => $this->formatter->number((string) $totalExceptions, 'plain'),
                'center_sub' => __('finance.workbench.open_issues'),
                'total_count' => $totalExceptions,
                'slices' => array_values(array_filter(
                    $exceptionBuckets,
                    static fn (array $slice): bool => $slice['count'] > 0
                )),
                'all_buckets' => $exceptionBuckets,
            ],
        ];
    }

    private function formatRupiah(string $amount): string
    {
        return 'Rp '.$this->formatter->money($amount, 0);
    }
}

<?php

namespace App\Services\Analytics;

use App\Models\LocalInvoice;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use App\Support\Money;

class LocalSupplierInvoiceAnalyticsService
{
    private const WINDOW_MONTHS = 6;

    /**
     * External Local Supplier own 6-month billing & payment status composition.
     * Strictly isolated to the authenticated supplier_id; zero peer or global figures.
     *
     * @return array<string, mixed>
     */
    public function ownMonthlyBilling(int $supplierId): array
    {
        return AnalyticsCacheVersion::remember(
            'local_supplier_'.$supplierId,
            [
                'kind' => 'own_billing',
                'today' => BusinessTime::today()->toDateString(),
                'locale' => app()->getLocale(),
            ],
            (int) config('analytics.cache.ttl_external_seconds', 120),
            fn (): array => $this->buildOwnMonthlyBilling($supplierId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOwnMonthlyBilling(int $supplierId): array
    {
        $todayWib = BusinessTime::today();
        $firstMonth = $todayWib->startOfMonth()->subMonthsNoOverflow(self::WINDOW_MONTHS - 1);
        $endWindow = $todayWib->endOfMonth()->endOfDay();

        $storageStart = BusinessTime::toStorage($firstMonth);
        $storageEnd = BusinessTime::toStorage($endWindow);

        $buckets = [];
        for ($i = 0; $i < self::WINDOW_MONTHS; $i++) {
            $monthCarbon = $firstMonth->addMonthsNoOverflow($i);
            $key = $monthCarbon->format('Y-m');
            $buckets[$key] = [
                'month' => $key,
                'label' => $monthCarbon->translatedFormat('M Y'),
                'invoice_count' => 0,
                'paid_exact' => '0.00',
                'ready_exact' => '0.00',
                'in_progress_exact' => '0.00',
            ];
        }

        $invoices = LocalInvoice::query()
            ->where('supplier_id', $supplierId)
            ->whereNotIn('status', [
                LocalInvoice::STATUS_REJECTED,
                LocalInvoice::STATUS_CANCELLED,
                LocalInvoice::STATUS_EXPIRED,
            ])
            ->where(function ($query) use ($storageStart, $storageEnd): void {
                $query->whereBetween('submitted_at', [$storageStart, $storageEnd])
                    ->orWhere(function ($sub) use ($storageStart, $storageEnd): void {
                        $sub->whereNull('submitted_at')
                            ->whereBetween('created_at', [$storageStart, $storageEnd]);
                    });
            })
            ->get(['id', 'status', 'invoice_amount', 'tax_amount', 'submitted_at', 'created_at']);

        $totalInvoices = 0;
        $grandTotalExact = '0.00';

        foreach ($invoices as $invoice) {
            $eventAt = $invoice->submitted_at ?? $invoice->created_at;
            if ($eventAt === null) {
                continue;
            }
            $ym = BusinessTime::toBusiness($eventAt)->format('Y-m');
            if (! isset($buckets[$ym])) {
                continue;
            }

            $gross = Money::add(
                (string) ($invoice->invoice_amount ?? '0.00'),
                (string) ($invoice->tax_amount ?? '0.00'),
            );

            $status = (string) $invoice->status;
            if (in_array($status, [LocalInvoice::STATUS_PAID, 'COMPLETED'], true)) {
                $buckets[$ym]['paid_exact'] = Money::add($buckets[$ym]['paid_exact'], $gross);
            } elseif (in_array($status, [LocalInvoice::STATUS_READY_TO_PAY, 'APPROVED', 'PAYMENT_SCHEDULED'], true)) {
                $buckets[$ym]['ready_exact'] = Money::add($buckets[$ym]['ready_exact'], $gross);
            } else {
                $buckets[$ym]['in_progress_exact'] = Money::add($buckets[$ym]['in_progress_exact'], $gross);
            }

            $buckets[$ym]['invoice_count']++;
            $totalInvoices++;
            $grandTotalExact = Money::add($grandTotalExact, $gross);
        }

        $monthlyBilling = array_values(array_map(static function (array $row): array {
            $totalExact = Money::add(
                Money::add($row['paid_exact'], $row['ready_exact']),
                $row['in_progress_exact'],
            );

            return [
                'month' => $row['month'],
                'label' => $row['label'],
                'invoice_count' => $row['invoice_count'],
                'paid_amount' => round((float) $row['paid_exact'], 2),
                'ready_amount' => round((float) $row['ready_exact'], 2),
                'in_progress_amount' => round((float) $row['in_progress_exact'], 2),
                'total_amount' => round((float) $totalExact, 2),
            ];
        }, $buckets));

        return ChartPayload::make(
            chartId: 'local-supplier-own-billing',
            title: __('charts.operations.local_supplier_billing_title'),
            meta: [
                'formula_version' => 'local-supplier-billing-v1.0',
                'currency' => 'IDR',
                'window' => [
                    'start_date' => $firstMonth->toDateString(),
                    'end_date' => $todayWib->toDateString(),
                ],
                'scope' => [
                    'invoice_count' => $totalInvoices,
                    'total_idr' => round((float) $grandTotalExact, 2),
                ],
            ],
            data: [
                'monthly_billing' => $monthlyBilling,
            ],
        );
    }
}

<?php

namespace App\Support\Grid;

use App\Models\GaClaim;
use App\Models\LocalInvoiceGoodsReceipt;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoicePaymentTransfer;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Models\SupplierBankAccount;
use App\Models\SupplierOverpaymentRefund;
use App\Services\RegionalDisplayFormatter;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Http\Request;

/**
 * Local-mode AG Grid payload builders for Finance, DRP, Local Invoice, and Vendor detail sub-tables (P4.2).
 */
final class FinanceDetailLocalGrids
{
    /**
     * @param  iterable<PaymentItem>  $items
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function purchasingDrpGroupItems(
        PaymentBatch $batch,
        iterable $items,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('item_reference'),
            GridColumn::text('description'),
            GridColumn::number('subtotal_amount'),
            GridColumn::number('tax_amount'),
            GridColumn::number('total_amount'),
            GridColumn::text('item_status'),
        ]);

        $built = LocalGridRows::make($map, $items, static function (PaymentItem $item, int $idx) use ($batch, $formatter, $request): array {
            $voucherSub = ($item->payable instanceof GaClaim && $item->payable->paymentVoucher)
                ? (string) $item->payable->paymentVoucher->voucher_number
                : null;

            if ($batch->batch_type === 'SUPPLIER' && $item->payable) {
                $desc = __('finance.drp_ui.invoice_reference', [
                    'invoice' => $item->payable->invoice_number,
                    'po' => $item->payable->po_number,
                ]);
            } elseif ($batch->batch_type === 'GA' && $item->payable) {
                $desc = __('finance.drp_ui.claim_reference', [
                    'type' => GaClaim::claimTypeLabel($item->payable->claim_type),
                    'employee' => $item->payable->employee?->name,
                ]);
            } else {
                $desc = (string) $item->item_reference;
            }

            $statusCell = self::drpItemStatusCell($item, $formatter);

            $actions = [];
            if ($item->localInvoiceVoucher) {
                $actions[] = GridAction::make(
                    key: 'print_pdf',
                    label: __('finance.voucher.print_pdf'),
                    url: PortalPath::routePath('purchasing.vouchers.print', $item->localInvoiceVoucher, $request),
                    icon: 'printer',
                    target: '_blank',
                    primary: true,
                );
            } elseif ($item->payable instanceof GaClaim && $item->payable->paymentVoucher) {
                $actions[] = GridAction::make(
                    key: 'print_pdf',
                    label: __('finance.voucher.print_pdf'),
                    url: PortalPath::routePath('purchasing.payment-vouchers.claims.voucher.print', $item->payable, $request),
                    icon: 'printer',
                    target: '_blank',
                    primary: true,
                );
            }

            return GridResponse::row(
                id: 'drp-item-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'item_reference' => GridCells::text($item->item_reference, (string) $item->item_reference, subtitle: $voucherSub),
                    'description' => GridCells::text($desc, $desc),
                    'subtotal_amount' => GridCells::money(raw: $item->subtotal_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->subtotal_amount, 0)),
                    'tax_amount' => GridCells::money(raw: $item->tax_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->tax_amount, 0)),
                    'total_amount' => GridCells::money(raw: $item->total_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->total_amount, 0)),
                    'item_status' => $statusCell,
                ],
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'item_reference', 'headerName' => __('finance.drp_surface.document_reference'), 'type' => 'text', 'width' => 170, 'minWidth' => 145, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'description', 'headerName' => __('local_procurement.labels.po_description'), 'type' => 'text', 'minWidth' => 210, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'subtotal_amount', 'headerName' => __('finance.drp_ui.dpp_amount'), 'type' => 'money', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'tax_amount', 'headerName' => __('finance.drp_ui.ppn_amount'), 'type' => 'money', 'width' => 135, 'minWidth' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'total_amount', 'headerName' => __('local_invoice.labels.total_amount'), 'type' => 'money', 'width' => 150, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'item_status', 'headerName' => __('finance.drp.item_status'), 'type' => 'status', 'width' => 175, 'minWidth' => 150, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('local_invoice.labels.actions'), 'type' => 'actions', 'width' => 120, 'minWidth' => 100, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<PaymentItem>  $items
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function financeDrpGroupItems(
        PaymentBatch $batch,
        iterable $items,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('item_reference'),
            GridColumn::text('description'),
            GridColumn::number('subtotal_amount'),
            GridColumn::number('tax_amount'),
            GridColumn::number('total_amount'),
            GridColumn::text('item_status'),
        ]);

        $built = LocalGridRows::make($map, $items, static function (PaymentItem $item, int $idx) use ($batch, $formatter, $request): array {
            $voucherSub = ($item->payable instanceof GaClaim && $item->payable->paymentVoucher)
                ? (string) $item->payable->paymentVoucher->voucher_number
                : null;

            if ($batch->batch_type === 'SUPPLIER' && $item->payable) {
                $desc = __('finance.drp_ui.invoice_reference', [
                    'invoice' => $item->payable->invoice_number,
                    'po' => $item->payable->po_number,
                ]);
            } elseif ($batch->batch_type === 'GA' && $item->payable) {
                $desc = __('finance.drp_ui.claim_reference', [
                    'type' => GaClaim::claimTypeLabel($item->payable->claim_type),
                    'employee' => $item->payable->employee?->name,
                ]);
            } else {
                $desc = (string) $item->item_reference;
            }

            $statusCell = self::drpItemStatusCell($item, $formatter);

            $actions = [];
            $extraMeta = ['item_id' => (string) $item->id];

            $removeUrl = PortalPath::routePath('finance.drp.remove-item', $item, $request);

            if ($batch->batch_type === PaymentBatch::TYPE_SUPPLIER && $item->status === PaymentItem::STATUS_ACTIVE) {
                if ($item->localInvoiceVoucher) {
                    if ($item->localInvoicePayment?->overpayment) {
                        $actions[] = GridAction::make(
                            key: 'refund',
                            label: __('terms.refund'),
                            url: PortalPath::routePath('finance.overpayments.index', ['q' => $item->payable?->invoice_number ?? $item->item_reference], $request),
                            icon: 'corner-up-left',
                        );
                    }
                    $actions[] = GridAction::make(
                        key: 'print_pdf',
                        label: __('finance.voucher.print_pdf'),
                        url: PortalPath::routePath('finance.vouchers.print', $item->localInvoiceVoucher, $request),
                        icon: 'printer',
                        target: '_blank',
                    );
                    $actions[] = GridAction::make(
                        key: 'settlement',
                        label: __('common.labels_review.settlement'),
                        url: PortalPath::routePath('finance.vouchers.show', $item->localInvoiceVoucher, $request),
                        icon: 'receipt',
                        primary: true,
                    );
                } elseif (in_array($batch->status, [PaymentBatch::STATUS_FINALIZED, PaymentBatch::STATUS_PARTIALLY_PAID], true)) {
                    $generateUrl = PortalPath::routePath('finance.vouchers.generate', $item, $request);
                    $extraMeta['generate_voucher_url'] = $generateUrl;
                    $actions[] = GridAction::make(
                        key: 'create_voucher',
                        label: __('finance.voucher.create'),
                        url: $generateUrl,
                        method: 'POST',
                        icon: 'file-text',
                        primary: true,
                    );
                }
            } elseif ($batch->batch_type === PaymentBatch::TYPE_GA && $item->status === PaymentItem::STATUS_ACTIVE) {
                if ($item->payable instanceof GaClaim && $item->payable->paymentVoucher) {
                    $actions[] = GridAction::make(
                        key: 'print_pdf',
                        label: __('finance.voucher.print_pdf'),
                        url: PortalPath::routePath('finance.ga-claims.voucher.print', $item->payable, $request),
                        icon: 'printer',
                        target: '_blank',
                        primary: true,
                    );
                }
                if ($batch->status === PaymentBatch::STATUS_DRAFT) {
                    $actions[] = GridAction::make(
                        key: 'remove_item',
                        label: __('common.actions.remove'),
                        url: $removeUrl,
                        method: 'POST',
                        tone: 'danger',
                    );
                }
            } elseif ($batch->status === PaymentBatch::STATUS_DRAFT) {
                $actions[] = GridAction::make(
                    key: 'remove_item',
                    label: __('common.actions.remove'),
                    url: $removeUrl,
                    method: 'POST',
                    tone: 'danger',
                );
            }

            if ($batch->batch_type === PaymentBatch::TYPE_SUPPLIER && $batch->status === PaymentBatch::STATUS_DRAFT && $item->status === PaymentItem::STATUS_ACTIVE && ! $item->localInvoiceVoucher) {
                $actions[] = GridAction::make(
                    key: 'remove_item',
                    label: __('common.actions.remove'),
                    url: $removeUrl,
                    method: 'POST',
                    tone: 'danger',
                );
            }

            return GridResponse::row(
                id: 'fin-drp-item-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'item_reference' => GridCells::text($item->item_reference, (string) $item->item_reference, subtitle: $voucherSub),
                    'description' => GridCells::text($desc, $desc),
                    'subtotal_amount' => GridCells::money(raw: $item->subtotal_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->subtotal_amount, 0)),
                    'tax_amount' => GridCells::money(raw: $item->tax_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->tax_amount, 0)),
                    'total_amount' => GridCells::money(raw: $item->total_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($item->total_amount, 0)),
                    'item_status' => $statusCell,
                ],
                actions: $actions,
                extraMeta: $extraMeta,
            );
        });

        return [
            'columns' => [
                ['field' => 'item_reference', 'headerName' => __('finance.drp_ui.document_reference'), 'type' => 'text', 'width' => 170, 'minWidth' => 145, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'description', 'headerName' => __('local_procurement.labels.po_description'), 'type' => 'text', 'minWidth' => 210, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'subtotal_amount', 'headerName' => __('finance.drp_ui.dpp_amount'), 'type' => 'money', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'tax_amount', 'headerName' => __('finance.drp_ui.ppn_amount'), 'type' => 'money', 'width' => 135, 'minWidth' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'total_amount', 'headerName' => __('local_invoice.labels.total_amount'), 'type' => 'money', 'width' => 150, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'item_status', 'headerName' => __('finance.drp.item_status'), 'type' => 'status', 'width' => 175, 'minWidth' => 150, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('local_invoice.labels.actions'), 'type' => 'actions', 'width' => 145, 'minWidth' => 120, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<LocalInvoiceGoodsReceipt>  $histories
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function invoiceGrHistories(
        iterable $histories,
        RegionalDisplayFormatter $formatter,
        bool $includeAmount = false,
    ): array {
        $mapColumns = [
            GridColumn::text('gr_number'),
            GridColumn::date('gr_date'),
            GridColumn::number('qty'),
            GridColumn::text('uom'),
            GridColumn::text('status'),
        ];
        if ($includeAmount) {
            $mapColumns[] = GridColumn::number('gr_amount');
        }
        $map = new GridColumnMap($mapColumns);

        $built = LocalGridRows::make($map, $histories, static function (LocalInvoiceGoodsReceipt $history, int $idx) use ($formatter, $includeAmount): array {
            $qtyRaw = $history->gr_qty_snapshot ?? $history->goodsReceipt?->qty;
            $qtyFormatted = $qtyRaw !== null
                ? rtrim(rtrim(number_format((float) $qtyRaw, 4, ',', '.'), '0'), ',')
                : '—';
            $grDate = $history->goodsReceipt?->gr_date;
            $tone = $history->state === 'CONSUMED' ? 'success' : ($history->state === 'RELEASED' ? 'neutral' : 'warning');

            $cells = [
                'gr_number' => GridCells::text($history->gr_number_snapshot, (string) $history->gr_number_snapshot),
                'gr_date' => GridCells::date($grDate, formatted: $grDate ? $formatter->date($grDate, 'human') : '—'),
                'qty' => GridCells::number($qtyRaw, formatted: $qtyFormatted),
                'uom' => GridCells::text($history->gr_uom_snapshot, $history->gr_uom_snapshot ?? '—'),
                'status' => GridCells::status(
                    raw: (string) $history->state,
                    label: StatusHelper::localFinanceLabel($history->state),
                    tone: $tone,
                ),
            ];
            if ($includeAmount) {
                $cells['gr_amount'] = $history->gr_amount_snapshot !== null
                    ? GridCells::money(raw: $history->gr_amount_snapshot, currency: 'IDR', formatted: 'Rp '.$formatter->money($history->gr_amount_snapshot))
                    : GridCells::text(null, '—');
            }

            return GridResponse::row(
                id: 'gr-hist-'.(string) ($history->id ?? ($idx + 1)),
                cells: $cells,
            );
        });

        $columns = [
            ['field' => 'gr_number', 'headerName' => __('local_invoice.detail.gr_number'), 'type' => 'text', 'minWidth' => 155, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
            ['field' => 'gr_date', 'headerName' => $includeAmount ? __('local_invoice.labels.date') : __('local_procurement.labels.gr_date'), 'type' => 'date', 'width' => 130, 'minWidth' => 115, 'sortable' => true, 'filter' => 'date'],
            ['field' => 'qty', 'headerName' => __('common.fields.qty'), 'type' => 'number', 'width' => 100, 'minWidth' => 85, 'sortable' => true, 'filter' => 'number'],
            ['field' => 'uom', 'headerName' => __('local_procurement.labels.uom'), 'type' => 'text', 'width' => 95, 'minWidth' => 80, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
        ];
        if ($includeAmount) {
            $columns[] = ['field' => 'gr_amount', 'headerName' => __('local_invoice.three_way_match.gr_amount'), 'type' => 'money', 'width' => 150, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number'];
        }
        $columns[] = ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'text', 'searchable' => true];

        return [
            'columns' => $columns,
            ...$built,
        ];
    }

    /**
     * @param  iterable<LocalInvoicePaymentTransfer>  $transfers
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function invoicePaymentTransfers(
        iterable $transfers,
        RegionalDisplayFormatter $formatter,
    ): array {
        $map = new GridColumnMap([
            GridColumn::number('sequence_no'),
            GridColumn::date('transfer_date'),
            GridColumn::text('transfer_type'),
            GridColumn::text('bank_reference'),
            GridColumn::number('amount'),
            GridColumn::text('remarks'),
        ]);

        $built = LocalGridRows::make($map, $transfers, static function (LocalInvoicePaymentTransfer $transfer, int $idx) use ($formatter): array {
            $typeLabel = $transfer->transfer_type === 'primary'
                ? __('local_invoice.labels.primary_transfer')
                : __('local_invoice.labels.correction_transfer');
            $typeTone = $transfer->transfer_type === 'primary' ? 'info' : 'warning';
            $remarks = $transfer->correction_reason ?: ($transfer->notes ?: '—');

            return GridResponse::row(
                id: 'transfer-'.(string) ($transfer->id ?? ($idx + 1)),
                cells: [
                    'sequence_no' => GridCells::number($transfer->sequence_no, formatted: (string) $transfer->sequence_no, maxDecimals: 0),
                    'transfer_date' => GridCells::date($transfer->transfer_date, formatted: $transfer->transfer_date ? $formatter->date($transfer->transfer_date, 'human') : '—'),
                    'transfer_type' => GridCells::status(raw: (string) $transfer->transfer_type, label: $typeLabel, tone: $typeTone),
                    'bank_reference' => GridCells::text($transfer->transfer_reference, $transfer->transfer_reference ?: '-'),
                    'amount' => GridCells::money(raw: $transfer->amount, currency: 'IDR', formatted: 'Rp '.$formatter->number(number_format((float) $transfer->amount, 0, ',', '.'), 'indonesian')),
                    'remarks' => GridCells::text($remarks, $remarks),
                ],
            );
        });

        return [
            'columns' => [
                ['field' => 'sequence_no', 'headerName' => '#', 'type' => 'number', 'width' => 56, 'minWidth' => 52, 'sortable' => true, 'filter' => false],
                ['field' => 'transfer_date', 'headerName' => __('finance.payment.transfer_date'), 'type' => 'date', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'transfer_type', 'headerName' => __('local_invoice.labels.transfer_type'), 'type' => 'status', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'bank_reference', 'headerName' => __('local_invoice.detail.bank_reference'), 'type' => 'text', 'minWidth' => 155, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'amount', 'headerName' => __('local_invoice.detail.received_amount'), 'type' => 'money', 'width' => 155, 'minWidth' => 135, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'remarks', 'headerName' => __('local_invoice.detail.remarks'), 'type' => 'text', 'minWidth' => 165, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * Vendor bank accounts sub-table (ONLY fields already displayed on the existing detail page).
     *
     * @param  iterable<SupplierBankAccount>  $bankAccounts
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function vendorBankAccounts(
        iterable $bankAccounts,
        RegionalDisplayFormatter $formatter,
        bool $includeVerifiedAt = false,
        bool $supplierLabels = false,
    ): array {
        $mapColumns = [
            GridColumn::text('bank_name'),
            GridColumn::text('bank_account_no'),
            GridColumn::text('account_holder'),
            GridColumn::text('verification_status'),
            GridColumn::text('active_status'),
        ];
        if ($includeVerifiedAt) {
            $mapColumns[] = GridColumn::datetime('verified_at');
        }
        $map = new GridColumnMap($mapColumns);

        $built = LocalGridRows::make($map, $bankAccounts, static function (SupplierBankAccount $account, int $idx) use ($formatter, $includeVerifiedAt, $supplierLabels): array {
            if ($account->status === 'VERIFIED') {
                $activeLabel = $supplierLabels ? __('local_procurement.vendor_ui.active_account') : __('local_invoice.labels.active');
                $activeTone = 'info';
            } elseif ($supplierLabels && $account->status === 'PENDING') {
                $activeLabel = __('local_procurement.vendor_ui.pending_verification');
                $activeTone = 'neutral';
            } else {
                $activeLabel = $supplierLabels ? __('local_procurement.vendor_ui.inactive_history') : __('local_procurement.vendor_ui.inactive');
                $activeTone = 'neutral';
            }

            $cells = [
                'bank_name' => GridCells::text($account->bank_name, (string) $account->bank_name),
                'bank_account_no' => GridCells::text($account->account_number, (string) $account->account_number),
                'account_holder' => GridCells::text($account->account_holder_name, (string) $account->account_holder_name),
                'verification_status' => GridCells::status(
                    raw: (string) $account->status,
                    label: StatusHelper::localFinanceLabel($account->status),
                    tone: StatusHelper::localFinanceTone($account->status),
                ),
                'active_status' => GridCells::status(
                    raw: $activeLabel,
                    label: $activeLabel,
                    tone: $activeTone,
                ),
            ];
            if ($includeVerifiedAt) {
                $cells['verified_at'] = GridCells::datetime(
                    $account->verified_at,
                    formatted: $account->verified_at ? $formatter->timestamp($account->verified_at, 'datetime') : '—',
                );
            }

            return GridResponse::row(
                id: 'bank-'.(string) ($account->id ?? ($idx + 1)),
                cells: $cells,
            );
        });

        $columns = [
            ['field' => 'bank_name', 'headerName' => $includeVerifiedAt ? __('local_procurement.change_details.bank') : __('local_procurement.vendor_ui.bank_name'), 'type' => 'text', 'minWidth' => 150, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
            ['field' => 'bank_account_no', 'headerName' => $includeVerifiedAt ? __('ga.detail.bank_number') : __('local_procurement.vendor_ui.bank_number'), 'type' => 'text', 'width' => 165, 'minWidth' => 145, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ['field' => 'account_holder', 'headerName' => __('local_invoice.labels.account_name'), 'type' => 'text', 'minWidth' => 170, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ['field' => 'verification_status', 'headerName' => $includeVerifiedAt ? __('local_procurement.vendor_ui.verification_status') : __('local_invoice.labels.status'), 'type' => 'status', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ['field' => 'active_status', 'headerName' => $includeVerifiedAt ? __('local_invoice.labels.active') : __('ga.labels.active_status'), 'type' => 'status', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
        ];
        if ($includeVerifiedAt) {
            $columns[] = ['field' => 'verified_at', 'headerName' => __('local_procurement.vendor_ui.verified_at'), 'type' => 'datetime', 'width' => 165, 'minWidth' => 145, 'sortable' => true, 'filter' => 'date'];
        }

        return [
            'columns' => $columns,
            ...$built,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function drpItemStatusCell(PaymentItem $item, RegionalDisplayFormatter $formatter): array
    {
        if ($item->status !== 'ACTIVE' || ! $item->localInvoicePayment) {
            return GridCells::status(
                raw: (string) $item->status,
                label: StatusHelper::localFinanceLabel($item->status),
                tone: StatusHelper::localFinanceTone($item->status),
            );
        }

        $payment = $item->localInvoicePayment;
        if ($payment->status === LocalInvoicePayment::STATUS_FINALIZED) {
            $label = __('finance.drp_ui.settled_amount', ['amount' => $formatter->money($payment->actual_paid_total, 0)]);
            $subtitle = null;
            if ($payment->overpayment) {
                if ($payment->overpayment->status === SupplierOverpaymentRefund::STATUS_OPEN) {
                    $subtitle = __('finance.drp_ui.overpayment_status', [
                        'amount' => $formatter->money($payment->overpayment->overpayment_amount, 0),
                        'status' => StatusHelper::localFinanceLabel($payment->overpayment->status),
                    ]);
                } elseif ($payment->overpayment->status === SupplierOverpaymentRefund::STATUS_SETTLED) {
                    $subtitle = __('finance.paid_ui.overpayment_settled', [
                        'amount' => $formatter->money($payment->overpayment->overpayment_amount, 0),
                    ]);
                }
            }

            return GridCells::status(raw: $label, label: $label, tone: 'success', subtitle: $subtitle);
        }

        if ($payment->status === LocalInvoicePayment::STATUS_CORRECTION_REQUIRED) {
            $remaining = max(0, (float) $payment->expected_amount - (float) $payment->actual_paid_total);

            return GridCells::status(
                raw: 'CORRECTION_REQUIRED',
                label: __('finance.drp_surface.underpaid'),
                tone: 'warning',
                subtitle: __('finance.paid_ui.remaining', ['amount' => $formatter->money($remaining, 0)]),
            );
        }

        return GridCells::status(
            raw: (string) $payment->status,
            label: StatusHelper::localFinanceLabel($payment->status),
            tone: StatusHelper::localFinanceTone($payment->status),
        );
    }
}

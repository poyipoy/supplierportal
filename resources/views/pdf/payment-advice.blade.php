{{--
    Payment advice (proof of payment) for one local invoice — fixed English form, styled after PNR261178.

    Every amount and identity comes from the voucher, settlement and transfer records, never from the live
    vendor master. The bank fee share is information only: recorded transfers are never reduced by it.
--}}
@php
    use App\Models\LocalInvoicePaymentTransfer;
    use App\Models\SupplierOverpaymentRefund;
    use App\Support\Money;
    use App\Support\Pdf\FormDocument;

    $label = fn (string $key, array $replace = []) => trans('documents.payment_advice.'.$key, $replace, 'en');
    // String grouping of the BCMath value: number_format() would round-trip through a float.
    $money = function ($value): string {
        [$whole, $cents] = explode('.', Money::normalize($value));

        return 'Rp '.preg_replace('/\B(?=(\d{3})+$)/', '.', $whole).','.$cents;
    };
    // Calendar date columns: no timezone conversion.
    $date = fn ($value) => $value ? $value->locale('en')->translatedFormat('d M Y') : '-';

    $sizing = 'height: 0; line-height: 0; font-size: 0; padding-top: 0; padding-bottom: 0; border: 0';

    $difference = Money::compare($payment->actual_paid_total, $payment->expected_amount);
    $overpayment = $payment->overpayment;

    $letterheadOverrides = [
        'department' => trans('finance.copy_review.finance_department', [], 'en'),
    ];

    $documentTitle = $label($payment->isFinalized() ? 'title' : 'partial_title');
    $documentNumber = $voucher->voucher_number;
    $documentNumberLabel = trans('documents.voucher.number_heading', [], 'en');
    $formKey = null;
    $stamp = FormDocument::barcode($voucher->voucher_number);
    $stampImage = $stamp['barcode'];
    $stampWidthMm = $stamp['barcode_width'];
    $stampCaption = $voucher->voucher_number;

    $fields = [
        'supplier' => $voucher->supplier_name_snapshot,
        'bank' => $voucher->bank_name_snapshot,
        'account_holder' => $voucher->bank_account_holder_snapshot,
        'account_number' => FormDocument::maskAccount($voucher->bank_account_snapshot),
        'invoice_number' => $voucher->invoice_number_snapshot,
        'po_number' => $voucher->po_number_snapshot,
        'gr_numbers' => $voucher->gr_references_snapshot,
    ];
@endphp
@extends('pdf.layout')

@section('document')
    {{-- Percentage columns: dompdf ignores millimetre widths in a fixed layout. --}}
    <table class="fields" style="width: 188.6mm; table-layout: fixed">
        @foreach($fields as $key => $value)
            <tr>
                <td class="field-label" style="width: 24%">{{ $label($key) }}</td>
                <td style="width: 2%">:</td>
                <td style="width: 74%">@foreach(FormDocument::wrap((string) ($value ?: '-'), 136) as $line)<div class="cell-line">{{ $line }}</div>@endforeach</td>
            </tr>
        @endforeach
    </table>

    <div class="spacer-5"></div>

    <table class="totals">
        <tr>
            <td class="total-label" style="width: 72%">{{ $label('dpp') }}</td>
            <td class="amount" style="width: 28%">{{ $money($voucher->dpp_snapshot) }}</td>
        </tr>
        <tr>
            <td class="total-label">{{ $label('ppn') }}</td>
            <td class="amount">{{ $money($voucher->ppn_snapshot) }}</td>
        </tr>
        <tr>
            <td class="total-label">{{ $label('pph') }}</td>
            <td class="amount">({{ $money($voucher->pph_snapshot) }})</td>
        </tr>
        <tr class="grand total-divider">
            <td class="total-label">{{ $label('net_payable') }}</td>
            <td class="amount">{{ $money($voucher->net_payable_snapshot) }}</td>
        </tr>
    </table>

    <div class="spacer-5"></div>

    <table class="form-table">
        <thead>
            {{-- dompdf takes fixed column widths from the first row, so an empty one carries them above the title. --}}
            <tr>
                @foreach(['15%', '16%', '44%', '25%'] as $width)
                    <th style="width: {{ $width }}; {{ $sizing }}"></th>
                @endforeach
            </tr>
            <tr><th colspan="4" style="text-align: left; font-weight: bold">{{ $label('transfers') }}</th></tr>
            <tr>
                <th>{{ $label('transfer_type') }}</th>
                <th>{{ $label('transfer_date') }}</th>
                <th>{{ $label('transfer_reference') }}</th>
                <th>{{ $label('transfer_amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transfers as $transfer)
                <tr style="page-break-inside: avoid">
                    <td>{{ $label($transfer->transfer_type === LocalInvoicePaymentTransfer::TYPE_PRIMARY ? 'type_primary' : 'type_correction') }}</td>
                    <td>{{ $date($transfer->transfer_date) }}</td>
                    <td>@foreach(FormDocument::wrap((string) ($transfer->transfer_reference ?: '-'), 78) as $line)<div class="cell-line">{{ $line }}</div>@endforeach</td>
                    <td class="numeric">{{ $money($transfer->amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals" style="margin-top: 2mm; page-break-inside: avoid">
        <tr>
            <td class="total-label" style="width: 72%">{{ $label('total_transferred') }}</td>
            <td class="amount" style="width: 28%">{{ $money($payment->actual_paid_total) }}</td>
        </tr>
        @if($difference < 0)
            <tr class="grand total-divider">
                <td class="total-label">{{ $label('remaining') }}</td>
                <td class="amount">{{ $money(Money::subtract($payment->expected_amount, $payment->actual_paid_total)) }}</td>
            </tr>
        @elseif($difference > 0)
            <tr class="grand total-divider">
                <td class="total-label">{{ $label('overpaid') }}</td>
                <td class="amount">{{ $money(Money::subtract($payment->actual_paid_total, $payment->expected_amount)) }}</td>
            </tr>
            @if($overpayment)
                <tr>
                    <td class="total-label" colspan="2">{{ $overpayment->status === SupplierOverpaymentRefund::STATUS_SETTLED ? $label('refund_received', ['date' => $date($overpayment->refund_date)]) : $label('refund_pending') }}</td>
                </tr>
            @endif
        @else
            <tr class="grand total-divider">
                <td class="total-label" colspan="2">{{ $label('settled') }}</td>
            </tr>
        @endif
    </table>

    @if($otherItems->isNotEmpty())
        <div class="spacer-5"></div>

        <table class="form-table">
            <thead>
                <tr>
                    <th style="width: 72%; {{ $sizing }}"></th>
                    <th style="width: 28%; {{ $sizing }}"></th>
                </tr>
                <tr><th colspan="2" style="text-align: left; font-weight: bold">{{ $label('other_invoices') }}</th></tr>
                <tr>
                    <th>{{ $label('invoice_number') }}</th>
                    <th>{{ $label('net_payable') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($otherItems as $item)
                    <tr style="page-break-inside: avoid">
                        <td>@foreach(FormDocument::wrap((string) $item->payable->invoice_number, 130) as $line)<div class="cell-line">{{ $line }}</div>@endforeach</td>
                        <td class="numeric">{{ $money($item->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="fields" style="width: 188.6mm; table-layout: fixed; margin-top: 5mm; page-break-inside: avoid">
        <tr>
            <td class="field-label" style="width: 24%">{{ $label('bank_fee_share') }}</td>
            <td style="width: 2%">:</td>
            <td style="width: 74%">{{ $money($feeShare) }}</td>
        </tr>
        <tr>
            <td></td>
            <td></td>
            <td style="font-size: 8pt">@foreach(FormDocument::wrap($label('bank_fee_note'), 136, 8) as $line)<div class="note-line">{{ $line }}</div>@endforeach</td>
        </tr>
    </table>
@endsection

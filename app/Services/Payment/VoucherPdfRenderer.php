<?php

namespace App\Services\Payment;

use App\Models\PaymentVoucher;
use App\Support\Pdf\FormDocument;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shared PDF renderer for Payment Vouchers and Employee Claim Vouchers.
 *
 * Enforces strict branch and format allowlists, chooses between the A4 Landscape
 * SE-27/PJ.22/1986 Daftar Nominatif form (Entertainment) and the A4 Portrait
 * standard Payment Voucher, and applies uniform security framing headers.
 */
class VoucherPdfRenderer
{
    public function render(PaymentVoucher $voucher, Request $request): Response
    {
        $rawBranch = $request->query('branch');
        if ($rawBranch !== null && $rawBranch !== '') {
            if (! is_string($rawBranch) || ! in_array($rawBranch, FormDocument::branchKeys(), true)) {
                abort(422, __('payment_voucher.validation.invalid_branch'));
            }
            $branch = $rawBranch;
        } else {
            $branch = $voucher->resolvedCompanyBranch();
        }

        $rawFormat = $request->query('format');
        if ($rawFormat !== null && $rawFormat !== '') {
            if (! is_string($rawFormat) || ! in_array($rawFormat, ['standard', 'nominative', 'upd'], true)) {
                abort(422, __('payment_voucher.validation.invalid_format'));
            }
            $requestedFormat = $rawFormat;
        } else {
            $requestedFormat = null;
        }

        $voucher->loadMissing([
            'creator',
            'voider',
            'gaClaim.deptHeadApprover',
            'gaClaim.department',
            'gaClaim.employee',
            'gaClaim.entertainmentDetails.relations',
            'gaClaim.advanceClaim.entertainmentDetails.relations',
            'gaClaim.advanceSettlement',
            'gaClaim.advanceClaim.advanceSettlement',
            'gaClaim.updItems',
        ]);

        $claim = $voucher->gaClaim;
        $resolvedFormat = match (true) {
            $claim !== null && $claim->usesEntertainmentNominativeVoucher() => 'nominative',
            $claim !== null && $claim->usesUpdVoucher() => 'upd',
            default => 'standard',
        };

        if ($requestedFormat === 'nominative') {
            $details = $claim?->resolvedEntertainmentDetails();
            if ($claim === null || $details === null || $details->isEmpty()) {
                abort(422, __('ga.entertainment.validation.nominative_not_available'));
            }
            $resolvedFormat = 'nominative';
        } elseif ($requestedFormat === 'upd') {
            if ($claim === null || ! $claim->isUpd()) {
                abort(422, __('ga.upd.validation.pdf_not_available'));
            }
            $resolvedFormat = 'upd';
        } elseif ($requestedFormat === 'standard') {
            $resolvedFormat = 'standard';
        }

        if ($resolvedFormat === 'nominative') {
            $pdf = Pdf::loadView('pdf.entertainment-nominative-voucher', [
                'voucher' => $voucher,
                'branch' => $branch,
            ])->setPaper('a4', 'landscape');
        } elseif ($resolvedFormat === 'upd') {
            $pdf = Pdf::loadView('pdf.upd-claim-voucher', [
                'voucher' => $voucher,
                'branch' => $branch,
            ])->setPaper('a4', 'landscape');
        } else {
            $pdf = Pdf::loadView('pdf.manual-payment-voucher', [
                'voucher' => $voucher,
                'branch' => $branch,
            ])->setPaper('a4', 'portrait');
        }

        $safeName = str_replace('/', '-', (string) $voucher->voucher_number);
        $prefix = match ($resolvedFormat) {
            'nominative' => 'Daftar-Nominatif-Entertainment-',
            'upd' => 'UPD-Claim-',
            default => 'Payment-Voucher-',
        };
        $filename = $prefix.$safeName.'.pdf';

        if ($request->boolean('download')) {
            return $pdf->download($filename)
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('Cache-Control', 'no-store, private');
        }

        return InlinePreviewResponse::applySameOriginFramingHeaders(
            $pdf->stream($filename)
        )->header('X-Content-Type-Options', 'nosniff');
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

class LimitOperationalRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $policy = $this->policy($request);

        return $policy === null ? $next($request)
            : app(ThrottleRequests::class)->handle($request, $next, 'resources.'.$policy);
    }

    private function policy(Request $request): ?string
    {
        if ($request->is('broadcasting/auth')) {
            return 'search';
        }
        if (! $request->isMethod('GET') && $request->routeIs(
            'negotiations.evidence.store', 'purchasing.export.*', 'supplier.export.*', 'supplier.price-history.export',
            'qc.export.*', 'finance.master-invoices.export', 'finance.drp.export',
            'finance.drp.export-transfer', 'accounting.reports.export',
            'finance.ga-claims.nominative-export', 'purchasing.payment-vouchers.nominative-export', 'ga.payment-vouchers.nominative-export',
            'finance.payment-vouchers.export', 'purchasing.payment-vouchers.export', 'ga.payment-vouchers.export',
            'finance.ga-claims.advances.export'
        )) {
            return 'exports';
        }
        if ($request->isMethod('GET') && $request->routeIs('shared.pdf.*', '*.receipt', '*.print', 'receipts.verify-*')) {
            return 'pdf';
        }
        if ($request->isMethod('POST') && $request->routeIs('print-preview.list-report')) {
            return 'pdf';
        }
        if ($request->routeIs('*.search', '*.materials', '*.grid-data', '*.material-calculations.*', 'exports.definitions.show', 'conversations.attachments.index')) {
            return 'search';
        }
        // Polling and downloads never share the dispatch/upload budgets.
        if (! $request->isMethod('GET') && $request->routeIs(
            'local-supplier.invoices.store', 'local-supplier.invoices.resubmit',
            'finance.ga-claims.resubmit',
            'employee.claims.store', 'employee.claims.resubmit',
            '*.claims.settlement.store', 'finance.ga-claims.settlement.store',
            'purchasing.payment-vouchers.claims.resubmit', 'ga.payment-vouchers.claims.resubmit',
            'supplier.register.store', 'supplier.registration.resubmit',
            'finance.payment-vouchers.store', 'purchasing.payment-vouchers.store', 'ga.payment-vouchers.store',
            '*.documents.upload', '*.attachments.store', '*.claims.respond', '*.supplier-audits.result',
            '*.upload-po', '*.import.po.preview', '*.import.gr.preview', '*.quotations.import-preview', '*.requisitions.import-preview', 'finance.overpayments.refund'
        )) {
            return 'uploads';
        }
        if ($request->allFiles() !== [] && $request->routeIs('supplier.quotations.store', 'conversations.messages.store', 'qc.inspections.store')) {
            return 'uploads';
        }

        return null;
    }
}

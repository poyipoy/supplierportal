<?php

namespace App\Http\Controllers\Ga;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;

class GaController extends Controller
{
    public function dashboard()
    {
        $kpis = [
            'total_employees' => Employee::count(),
            'active_employees' => Employee::where('is_active', true)->count(),
            'linked_accounts' => Employee::whereNotNull('user_id')->count(),
            'active_bank_accounts' => EmployeeBankAccount::where('is_active', true)->count(),
        ];

        $recentEmployees = Employee::with(['user', 'activeBankAccounts'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('ga.dashboard', compact('kpis', 'recentEmployees'));
    }

    public function receipt(GaClaim $claim)
    {
        return view('ga.claims.receipt', $this->receiptData($claim));
    }

    /** Printable receipt as a PDF form; same data and authorization as the page. */
    public function receiptPdf(Request $request, GaClaim $claim)
    {
        $data = $this->receiptData($claim);

        $pdf = Pdf::loadView('pdf.ga-claim-receipt', $data)->setPaper('a4', 'portrait');
        $filename = 'GA_Receipt_'.str_replace('/', '-', (string) $claim->receipt->receipt_number).'.pdf';

        if ($request->boolean('inline')) {
            return InlinePreviewResponse::applySameOriginFramingHeaders($pdf->stream($filename));
        }

        return $pdf->download($filename)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Authorization, QR and navigation shared by the receipt page and its PDF.
     *
     * @return array<string, mixed>
     */
    private function receiptData(GaClaim $claim): array
    {
        Gate::authorize('view', $claim);
        $claim->load(['employee', 'bankAccount', 'receipt']);
        abort_unless($claim->receipt, 404);

        $signedUrl = URL::signedRoute('receipts.verify-ga', ['receipt' => $claim->receipt->receipt_number]);
        $qrCode = (new QRCode([
            'outputBase64' => true,
            'scale' => 4,
        ]))->render($signedUrl);

        $detailUrl = route('finance.ga-claims.show', $claim);
        $indexUrl = route('finance.payment-vouchers.index', ['tab' => 'claims']);

        return compact('claim', 'qrCode', 'signedUrl', 'detailUrl', 'indexUrl');
    }
}

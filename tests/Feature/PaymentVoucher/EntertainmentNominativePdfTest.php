<?php

namespace Tests\Feature\PaymentVoucher;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\GaEntertainmentDetail;
use App\Models\GaEntertainmentRelation;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class EntertainmentNominativePdfTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_COLOURS = [
        '#1F5FA6', '#1a5290', '#C0392B', '#22c55e', '#ef4444',
        '#dcfce7', '#fee2e2', '#166534', '#991b1b', '#86efac', '#fca5a5',
    ];

    public function test_entertainment_nominative_pdf_matches_se27_1986_landscape_layout_and_is_monochrome_and_locale_invariant(): void
    {
        $claim = new GaClaim([
            'claim_number' => 'CLM-2026-00801',
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'company_branch' => 'tangerang',
            'claim_date' => '2026-08-03',
            'amount' => '1080400.00',
            'description' => 'Kunjungan customer area Semarang',
            'status' => GaClaim::STATUS_READY_TO_PAY,
        ]);

        $events = [
            [
                'sort_order' => 0,
                'given_on' => '2026-08-03',
                'venue_name' => 'Segoorih',
                'venue_address' => 'Semarang',
                'type' => 'dinner',
                'amount' => '226500.00',
                'total_person' => 6,
                'relations' => [
                    ['Doddy', 'Purchasing', 'PT. Nerangi Sarana Karya', 'Workshop'],
                    ['Iddo', 'Engineering', 'PT. Nerangi Sarana Karya', 'Workshop'],
                    ['Tri', 'Engineering', 'PT. Nerangi Sarana Karya', 'Workshop'],
                    ['Agus', 'Engineering', 'PT. Nerangi Sarana Karya', 'Workshop'],
                    ['Ian', 'Warehouse', 'PT. Nerangi Sarana Karya', 'Workshop'],
                ],
            ],
            [
                'sort_order' => 1,
                'given_on' => '2026-08-04',
                'venue_name' => 'Soto Ayam Dargo Pak Wito',
                'venue_address' => 'Semarang',
                'type' => 'dinner',
                'amount' => '187000.00',
                'total_person' => 4,
                'relations' => [
                    ['Denis', 'Purchasing', 'PT. Geomed', 'Medical'],
                    ['Hari', 'Warehouse', 'PT. Geomed', 'Medical'],
                    ['Sayid', 'Engineering', 'PT. Geomed', 'Medical'],
                ],
            ],
            [
                'sort_order' => 2,
                'given_on' => '2026-08-05',
                'venue_name' => 'Kopi Nako',
                'venue_address' => 'Semarang',
                'type' => 'dinner',
                'amount' => '350900.00',
                'total_person' => 4,
                'relations' => [
                    ['Wisnu', 'Purchasing', 'PT. Multisarana Niaga Mandiri', 'Workshop'],
                    ['Febri', 'Warehouse', 'PT. Multisarana Niaga Mandiri', 'Workshop'],
                    ['Goni', 'PPIC', 'PT. Multisarana Niaga Mandiri', 'Workshop'],
                ],
            ],
            [
                'sort_order' => 3,
                'given_on' => '2026-08-06',
                'venue_name' => 'Tomoro Coffe',
                'venue_address' => 'Semarang',
                'type' => 'dinner',
                'amount' => '138000.00',
                'total_person' => 4,
                'relations' => [
                    ['Sugeng', 'Purchasing', 'PT. Nagamas Cahaya Sentosa', 'Stamping'],
                    ['Eko', 'Engineering', 'PT. Nagamas Cahaya Sentosa', 'Stamping'],
                    ['Handy', 'Engineering', 'PT. Nagamas Cahaya Sentosa', 'Stamping'],
                ],
            ],
            [
                'sort_order' => 4,
                'given_on' => '2026-08-07',
                'venue_name' => 'RM Gasesa',
                'venue_address' => 'Semarang',
                'type' => 'dinner',
                'amount' => '178000.00',
                'total_person' => 4,
                'relations' => [
                    ['Asep', 'Purchasing', 'PT. Surya Mandiri', 'Moldmaker'],
                    ['Slamet', 'Engineering', 'PT. Surya Mandiri', 'Moldmaker'],
                    ['Yudi', 'Warehouse', 'PT. Surya Mandiri', 'Moldmaker'],
                ],
            ],
        ];

        $detailModels = collect($events)->map(function (array $event): GaEntertainmentDetail {
            $detail = new GaEntertainmentDetail([
                'sort_order' => $event['sort_order'],
                'given_on' => $event['given_on'],
                'venue_name' => $event['venue_name'],
                'venue_address' => $event['venue_address'],
                'entertainment_type' => $event['type'],
                'amount' => $event['amount'],
                'total_person' => $event['total_person'],
            ]);
            $detail->setRelation('relations', collect($event['relations'])->values()->map(
                fn (array $rel, int $idx) => new GaEntertainmentRelation([
                    'sort_order' => $idx,
                    'relation_name' => $rel[0],
                    'position' => $rel[1],
                    'company_name' => $rel[2],
                    'business_type' => $rel[3],
                ])
            ));

            return $detail;
        });

        $claim->setRelation('entertainmentDetails', $detailModels);

        $voucher = new PaymentVoucher([
            'voucher_number' => 'VC/2608/0015',
            'voucher_date' => '2026-08-08',
            'source_department' => PaymentVoucher::DEPT_GA,
            'company_branch' => 'tangerang',
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_name_snapshot' => 'Rina Wulandari',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '5270884410',
            'bank_account_holder_snapshot' => 'Rina Wulandari',
            'reference_number' => 'CLM-2026-00801',
            'description' => 'Kunjungan customer area Semarang',
            'dpp_amount' => '1080400.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '1080400.00',
            'terbilang_snapshot' => 'Satu Juta Delapan Puluh Ribu Empat Ratus Rupiah',
            'issued_at' => now(),
        ]);
        $voucher->setRelation('gaClaim', $claim);

        app()->setLocale('en');
        $english = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'tangerang'])->render();
        app()->setLocale('id');
        $indonesian = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'tangerang'])->render();
        app()->setLocale('en');

        $this->assertSame($english, $indonesian, 'SE-27/PJ.22/1986 nominative PDF must be locale-invariant.');

        foreach (self::FORBIDDEN_COLOURS as $colour) {
            $this->assertStringNotContainsStringIgnoringCase($colour, $english);
        }

        $this->assertStringNotContainsString('border-radius', $english);
        $this->assertStringContainsString("font-family: 'PO Noto Sans'", $english);
        $this->assertStringContainsString('size: A4 landscape', $english);
        $this->assertStringContainsString('company-header-tangerang.png', $english);
        $this->assertStringContainsString('DAFTAR NOMINATIF BIAYA ENTERTAINMENT DAN SEJENISNYA', $english);
        $this->assertStringContainsString('TAHUN PAJAK 2026', $english);
        $this->assertStringContainsString('Lampiran Surat Edaran Dirjen Pajak', $english);
        $this->assertStringContainsString('SE-27/PJ.22/1986', $english);
        $this->assertStringContainsString('Tgl 14 Juni 1986', $english);
        $this->assertStringContainsString('No. Voucher', $english);
        $this->assertStringContainsString('VC/2608/0015', $english);
        $this->assertStringContainsString('Pemberian Entertainment dan Sejenisnya', $english);
        $this->assertStringContainsString('Relasi Usaha yang diberikan Entertainment dan Sejenisnya', $english);
        $this->assertStringContainsString('No.Document SAP', $english);
        $this->assertStringContainsString('Diisi oleh Fin.Dept', $english);
        $this->assertStringContainsString('Total Person', $english);
        $this->assertStringContainsString('03/08/2026', $english);
        $this->assertStringContainsString('Segoorih', $english);
        $this->assertStringContainsString('Makan Malam', $english);
        $this->assertStringContainsString('226.500', $english);
        $this->assertStringContainsString('1.080.400', $english);
        $this->assertStringContainsString('PT. Nerangi Sarana Karya', $english);
        $this->assertStringContainsString('PT. Surya Mandiri', $english);
        $this->assertStringContainsString('Moldmaker', $english);
        $this->assertStringContainsString('Mengetahui,', $english);
        $this->assertStringContainsString('Jakarta,', $english);
        $this->assertStringNotContainsString('VOID / CANCELLED', $english);

        // Same company across 5 relations in Event #1 should be rendered once (matching printed photo).
        $this->assertSame(1, substr_count($english, 'PT. Nerangi Sarana Karya'));

        // Dompdf renders the 5-event photo dataset cleanly into a single A4 landscape page.
        $pdf = Pdf::loadView('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'tangerang'])
            ->setPaper('a4', 'landscape');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $this->assertSame(1, $canvas->get_page_count());
        $this->assertGreaterThan($canvas->get_height(), $canvas->get_width());

        // Cancelled voucher prints monochrome VOID banner.
        $cancelled = clone $voucher;
        $cancelled->status = PaymentVoucher::STATUS_CANCELLED;
        $cancelled->void_reason = 'Revisi nominal struk';
        $cancelledHtml = view('pdf.entertainment-nominative-voucher', ['voucher' => $cancelled, 'branch' => 'deltamas'])->render();
        $this->assertStringContainsString('VOID / CANCELLED', $cancelledHtml);
        $this->assertStringContainsString('Revisi nominal struk', $cancelledHtml);
        $this->assertStringContainsString('company-header-deltamas.png', $cancelledHtml);
    }

    public function test_voucher_print_routes_honor_branch_header_override_and_reject_invalid_branch(): void
    {
        Storage::fake('private');

        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $dept = Department::create(['name' => 'Sales', 'is_active' => true]);
        Employee::create([
            'user_id' => $employeeUser->id,
            'name' => 'Rina Branch',
            'department' => 'Sales',
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884410',
            'account_holder_name' => 'Rina Branch',
            'is_active' => true,
        ]);

        // Submit multi-event Entertainment Sales claim with Delta Silicon 8 header and tampered total amount.
        $this->actingAs($employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'company_branch' => 'deltasilicon8',
            'claim_date' => '2026-08-03',
            'amount' => '1.00', // Tampered client total must be ignored by server BCMath sum.
            'description' => 'Kunjungan customer Cikarang',
            'supporting' => [NativeFileFixtures::upload('nota-1.pdf', 20)],
            'entertainment_items' => [
                [
                    'given_on' => '2026-08-03',
                    'type' => 'dinner',
                    'venue_name' => 'Segoorih',
                    'venue_address' => 'Semarang',
                    'amount' => '226500',
                    'total_person' => 2,
                    'relations' => [
                        ['name' => 'Doddy', 'position' => 'Purchasing', 'company' => 'PT. Nerangi Sarana Karya', 'business_type' => 'Workshop'],
                    ],
                ],
                [
                    'given_on' => '2026-08-04',
                    'type' => 'lunch',
                    'venue_name' => 'Soto Ayam Dargo',
                    'venue_address' => 'Semarang',
                    'amount' => '187000',
                    'total_person' => 2,
                    'relations' => [
                        ['name' => 'Denis', 'position' => 'Purchasing', 'company' => 'PT. Geomed', 'business_type' => 'Medical'],
                    ],
                ],
            ],
        ])->assertOk();

        $claim = GaClaim::with(['paymentVoucher', 'entertainmentDetails.relations'])->sole();
        $this->assertSame('deltasilicon8', $claim->company_branch);
        $this->assertSame('deltasilicon8', $claim->paymentVoucher->company_branch);
        $this->assertSame('413500.00', (string) $claim->amount);
        $this->assertSame('413500.00', (string) $claim->paymentVoucher->net_amount);
        $this->assertCount(2, $claim->entertainmentDetails);

        // Print works with stored branch and valid branch override, rejects invalid or traversal branch.
        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', $claim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.print', ['paymentVoucher' => $claim->paymentVoucher, 'branch' => 'tangerang']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.print', ['paymentVoucher' => $claim->paymentVoucher, 'branch' => 'invalid-branch']))
            ->assertStatus(422);

        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.print', ['paymentVoucher' => $claim->paymentVoucher, 'branch' => '../../etc/passwd']))
            ->assertStatus(422);

        // Portrait standard payment voucher renders the chosen branch letterhead image.
        $portraitVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2608/0020',
            'voucher_date' => '2026-08-08',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'company_branch' => 'deltasilicon8',
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'PT Vendor Utama',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '11223344',
            'bank_account_holder_snapshot' => 'PT Vendor Utama',
            'description' => 'Jasa logistik',
            'dpp_amount' => '500000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '500000.00',
            'terbilang_snapshot' => 'Lima Ratus Ribu Rupiah',
            'issued_at' => now(),
        ]);
        $portraitVoucher->setRelation('creator', $finance);

        $siliconHtml = view('pdf.manual-payment-voucher', ['voucher' => $portraitVoucher])->render();
        $this->assertStringContainsString('company-header-deltasilicon8.png', $siliconHtml);
        $this->assertStringContainsString('size: A4 portrait', $siliconHtml);

        $tangerangOverrideHtml = view('pdf.manual-payment-voucher', ['voucher' => $portraitVoucher, 'branch' => 'tangerang'])->render();
        $this->assertStringContainsString('company-header-tangerang.png', $tangerangOverrideHtml);
    }

    public function test_advance_entertainment_prints_portrait_initially_nominative_when_settled_and_landscape_for_shortfall(): void
    {
        Storage::fake('private');

        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $deptHeadUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $dept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $deptHead = Employee::create([
            'user_id' => $deptHeadUser->id,
            'name' => 'Hendra Head',
            'department' => 'Sales',
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884400',
            'account_holder_name' => 'Hendra Head',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $deptHead->id]);

        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'name' => 'Rina Advance',
            'department' => 'Sales',
            'department_id' => $dept->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884410',
            'account_holder_name' => 'Rina Advance',
            'is_active' => true,
        ]);

        $advance = app(GaClaimService::class)->submitClaim($employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_ENTERTAINMENT,
            'company_branch' => 'tangerang',
            'claim_date' => '2026-08-01',
            'amount' => '300000.00',
            'description' => 'Uang muka jamuan customer Semarang',
        ]);
        $advance = app(GaDeptHeadApprovalService::class)->approve($advance, $deptHeadUser);
        $advance->forceFill(['status' => GaClaim::STATUS_PAID, 'paid_at' => now()])->save();

        // Before settlement, ?format=nominative is rejected because no events exist yet.
        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', ['claim' => $advance, 'format' => 'nominative']))
            ->assertStatus(422);

        // Submit multi-event settlement totaling 413,500 (> 300,000 advance -> shortfall claim issued).
        $bankId = (int) $employee->activeBankAccounts()->value('id');
        $settlement = app(GaAdvanceSettlementService::class)->submit($employeeUser, $advance->fresh(), [
            'realization_amount' => '1.00', // Server must compute 413500.00 from items.
            'shortfall_bank_account_id' => $bankId,
            'remarks' => 'Realisasi jamuan Semarang',
            'entertainment_items' => [
                [
                    'given_on' => '2026-08-03',
                    'type' => 'dinner',
                    'venue_name' => 'Segoorih',
                    'venue_address' => 'Semarang',
                    'amount' => '226500',
                    'total_person' => 2,
                    'relations' => [
                        ['name' => 'Doddy', 'position' => 'Purchasing', 'company' => 'PT. Nerangi Sarana Karya', 'business_type' => 'Workshop'],
                    ],
                ],
                [
                    'given_on' => '2026-08-04',
                    'type' => 'dinner',
                    'venue_name' => 'Soto Ayam Dargo',
                    'venue_address' => 'Semarang',
                    'amount' => '187000',
                    'total_person' => 2,
                    'relations' => [
                        ['name' => 'Denis', 'position' => 'Purchasing', 'company' => 'PT. Geomed', 'business_type' => 'Medical'],
                    ],
                ],
            ],
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota-semarang.pdf', 20)]]);

        $this->assertSame('413500.00', (string) $settlement->realization_amount);
        $this->assertSame('113500.00', (string) $settlement->difference_amount);
        $this->assertSame('tangerang', $settlement->shortfallClaim->company_branch);
        $this->assertSame('tangerang', $settlement->shortfallClaim->paymentVoucher->company_branch);

        // After settlement, ?format=nominative renders the A4 landscape PDF on the advance voucher route.
        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', ['claim' => $advance, 'format' => 'nominative']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Finance viewing the settled advance payment voucher detail sees the Print Daftar Nominatif action too.
        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.show', $advance->paymentVoucher))
            ->assertOk()
            ->assertSee('format=nominative', false)
            ->assertSee(__('ga.entertainment.print_nominative_pdf'));

        // And the shortfall claim's voucher prints the nominative PDF directly (and sees advance's events).
        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.print', $settlement->shortfallClaim->paymentVoucher))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_nominative_pdf_resolves_tax_year_from_earliest_given_on_with_voucher_and_claim_date_fallbacks(): void
    {
        $claim = new GaClaim([
            'claim_number' => 'CLM-2026-00999',
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'company_branch' => 'deltamas',
            'claim_date' => '2026-01-05',
            'amount' => '300000.00',
            'status' => GaClaim::STATUS_READY_TO_PAY,
        ]);

        $detailLate = new GaEntertainmentDetail([
            'sort_order' => 0,
            'given_on' => '2026-01-03',
            'venue_name' => 'Venue Jan',
            'venue_address' => 'Jakarta',
            'type' => 'dinner',
            'amount' => '150000.00',
            'total_person' => 1,
        ]);
        $detailLate->setRelation('relations', collect([
            new GaEntertainmentRelation(['relation_name' => 'Budi', 'position' => 'Staff', 'company_name' => 'PT A', 'business_type' => 'Trading']),
        ]));

        $detailEarly = new GaEntertainmentDetail([
            'sort_order' => 1,
            'given_on' => '2025-12-28',
            'venue_name' => 'Venue Dec',
            'venue_address' => 'Jakarta',
            'type' => 'dinner',
            'amount' => '150000.00',
            'total_person' => 1,
        ]);
        $detailEarly->setRelation('relations', collect([
            new GaEntertainmentRelation(['relation_name' => 'Sari', 'position' => 'Manager', 'company_name' => 'PT B', 'business_type' => 'Trading']),
        ]));

        $claim->setRelation('entertainmentDetails', collect([$detailLate, $detailEarly]));

        $voucher = new PaymentVoucher([
            'voucher_number' => 'VC/2601/0001',
            'voucher_date' => '2026-01-06',
            'company_branch' => 'deltamas',
            'status' => PaymentVoucher::STATUS_FINAL,
            'net_amount' => '300000.00',
        ]);
        $voucher->setRelation('gaClaim', $claim);

        // 1. Earliest given_on (2025-12-28) wins even if sort_order=0 is in 2026 and voucher_date is in 2026.
        $htmlFromGivenOn = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'deltamas'])->render();
        $this->assertStringContainsString('TAHUN PAJAK 2025', $htmlFromGivenOn);

        // 2. When no entertainment details exist, fallback to voucher_date (2026).
        $claim->setRelation('entertainmentDetails', collect());
        $htmlFromVoucherDate = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'deltamas'])->render();
        $this->assertStringContainsString('TAHUN PAJAK 2026', $htmlFromVoucherDate);

        // 3. When voucher_date is also null, fallback to claim_date (2024).
        $voucher->voucher_date = null;
        $claim->claim_date = '2024-11-15';
        $htmlFromClaimDate = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher, 'branch' => 'deltamas'])->render();
        $this->assertStringContainsString('TAHUN PAJAK 2024', $htmlFromClaimDate);
    }
}

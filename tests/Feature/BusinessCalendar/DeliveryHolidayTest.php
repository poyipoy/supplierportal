<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\BusinessHoliday;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\LocalInvoice\DeliveryScheduleValidator;
use App\Services\LocalInvoice\LocalPoReferenceService;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use Carbon\CarbonImmutable;
use Database\Seeders\BusinessHolidaySeeder;
use Database\Seeders\ThreeWayMatchDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class DeliveryHolidayTest extends TestCase
{
    use RefreshDatabase;

    private User $supplierUser;

    private User $finance;

    private LocalPurchaseOrder $po;

    private LocalGoodsReceipt $gr;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        LocalPoReferenceService::clearMockPos();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00', 'Asia/Jakarta'));
        // phpunit.xml turns the check off for the older suites, which use "next Wednesday".
        config(['business_calendar.delivery_enabled' => true]);
        BusinessHoliday::query()->delete();
        $this->seed(BusinessHolidaySeeder::class);

        $this->supplierUser = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::firstOrCreate(['supplier_id' => $this->supplierUser->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $this->supplierUser->id,
            'company_name' => 'PT Mitra Sejahtera',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $masters = app(LocalProcurementMasterService::class);
        $this->po = $masters->createPurchaseOrder($this->finance, [
            'supplier_id' => $this->supplierUser->id,
            'po_number' => 'PO-HOL-001',
            'po_date' => '2027-02-10',
            'total_amount' => '1000000.00',
        ]);
        $this->gr = $masters->createGoodsReceipt($this->finance, $this->po, [
            'gr_number' => 'GR-HOL-001', 'gr_date' => '2027-02-11', 'uom' => 'pcs', 'qty' => '1.0',
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function closedWednesdays(): array
    {
        return [
            '10 March, English' => ['2027-03-10', 'en', 'The office is closed on 10 Mar 2027 (Hari Raya Idulfitri), so documents cannot be delivered that day. The next available Wednesday is 17 Mar 2027.'],
            '10 March, Indonesian' => ['2027-03-10', 'id', 'Kantor tutup pada 10 Mar 2027 (Hari Raya Idulfitri) sehingga dokumen tidak dapat diserahkan pada hari itu. Rabu berikutnya yang tersedia adalah 17 Mar 2027.'],
            '19 May, English' => ['2027-05-19', 'en', 'The office is closed on 19 May 2027 (Cuti Bersama Waisak), so documents cannot be delivered that day. The next available Wednesday is 26 May 2027.'],
            '19 May, Indonesian' => ['2027-05-19', 'id', 'Kantor tutup pada 19 Mei 2027 (Cuti Bersama Waisak) sehingga dokumen tidak dapat diserahkan pada hari itu. Rabu berikutnya yang tersedia adalah 26 Mei 2027.'],
        ];
    }

    #[DataProvider('closedWednesdays')]
    public function test_validator_refuses_a_closed_wednesday(string $date, string $locale, string $message): void
    {
        app()->setLocale($locale);

        try {
            app(DeliveryScheduleValidator::class)->assert($date);
            $this->fail('A closed Wednesday was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['scheduled_physical_delivery_date' => [$message]], $exception->errors());
        }
    }

    #[DataProvider('closedWednesdays')]
    public function test_http_submission_refuses_a_closed_wednesday_with_the_real_reason(string $date, string $locale, string $message): void
    {
        $this->supplierUser->preference()->create([...config('user_preferences.defaults'), 'locale' => $locale]);

        $this->submit(['scheduled_physical_delivery_date' => $date])
            ->assertUnprocessable()
            ->assertJsonPath('errors.scheduled_physical_delivery_date', [$message]);

        $this->assertSame(0, LocalInvoice::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_http_submission_accepts_the_next_open_wednesday(): void
    {
        $this->submit(['scheduled_physical_delivery_date' => '2027-03-17'])->assertSuccessful();

        $this->assertSame('2027-03-17', LocalInvoice::query()->sole()->scheduled_physical_delivery_date?->toDateString());
    }

    public function test_demo_seeder_schedules_the_next_open_wednesday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-08 09:00', 'Asia/Jakarta'));

        $this->seed(ThreeWayMatchDemoSeeder::class);

        $dates = LocalInvoice::query()->get()
            ->map(fn (LocalInvoice $invoice) => $invoice->scheduled_physical_delivery_date?->toDateString())
            ->unique()->values()->all();
        $this->assertSame(['2027-03-17'], $dates);
    }

    public function test_flag_off_keeps_accepting_a_holiday_wednesday(): void
    {
        config(['business_calendar.delivery_enabled' => false]);

        app(DeliveryScheduleValidator::class)->assert('2027-05-19');
        $this->submit(['scheduled_physical_delivery_date' => '2027-03-10'])->assertSuccessful();

        $this->assertSame('2027-03-10', LocalInvoice::query()->sole()->scheduled_physical_delivery_date?->toDateString());
    }

    public function test_a_holiday_wednesday_marked_open_is_accepted(): void
    {
        BusinessHoliday::query()->where('date', '2027-05-19')->update(['is_closed' => false]);

        app(DeliveryScheduleValidator::class)->assert('2027-05-19');

        $this->addToAssertionCount(1);
    }

    public function test_message_without_a_later_open_wednesday_names_only_the_holiday(): void
    {
        $wednesday = CarbonImmutable::parse('2029-01-03');
        for ($week = 0; $week <= 26; $week++) {
            BusinessHoliday::create([
                'date' => $wednesday->addWeeks($week)->toDateString(), 'name' => 'Renovasi', 'type' => BusinessHoliday::TYPE_COMPANY,
            ]);
        }

        try {
            app(DeliveryScheduleValidator::class)->assert('2029-01-03');
            $this->fail('A closed Wednesday was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'The office is closed on 03 Jan 2029 (Renovasi), so documents cannot be delivered that day. Choose a later Wednesday.',
                $exception->errors()['scheduled_physical_delivery_date'][0]
            );
        }
    }

    public function test_request_passes_on_each_reason_once(): void
    {
        $this->submit(['scheduled_physical_delivery_date' => '2027-02-24'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.scheduled_physical_delivery_date', [__('local_invoice.validation.delivery_past')]);

        $this->submit(['scheduled_physical_delivery_date' => '2027-03-04'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.scheduled_physical_delivery_date', [__('local_invoice.validation.delivery_wednesday')]);
    }

    public function test_a_malformed_date_is_a_validation_error(): void
    {
        $this->submit(['scheduled_physical_delivery_date' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scheduled_physical_delivery_date');
    }

    public function test_resubmit_refuses_a_stored_holiday_date_but_an_empty_field_keeps_it(): void
    {
        config(['business_calendar.delivery_enabled' => false]);
        $this->submit(['scheduled_physical_delivery_date' => '2027-03-10'])->assertSuccessful();
        $invoice = LocalInvoice::query()->sole();
        $invoice->update(['status' => LocalInvoice::STATUS_NEED_REVISION]);
        $invoice->statusHistories()->create([
            'from_status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'to_status' => LocalInvoice::STATUS_NEED_REVISION,
            'event' => 'revision_requested', 'actor_id' => $this->finance->id, 'notes' => 'Fix the file.', 'created_at' => now(),
        ]);
        config(['business_calendar.delivery_enabled' => true]);
        $url = route('local-supplier.invoices.resubmit', $invoice);

        // The edit form is prefilled with the stored date.
        $this->submit(['scheduled_physical_delivery_date' => '2027-03-10'], $url)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scheduled_physical_delivery_date');
        $this->assertSame(1, $invoice->fresh()->revision_number);

        // Existing behaviour, unchanged: an empty field keeps the stored date without checking it.
        $this->submit(['scheduled_physical_delivery_date' => ''], $url)->assertSuccessful();
        $this->assertSame(2, $invoice->fresh()->revision_number);
        $this->assertSame('2027-03-10', $invoice->fresh()->scheduled_physical_delivery_date?->toDateString());
    }

    /** @param array<string, string> $overrides */
    private function submit(array $overrides, ?string $url = null): TestResponse
    {
        return $this->actingAs($this->supplierUser)->post($url ?? route('local-supplier.invoices.store'), [
            ...NativeFileFixtures::invoiceReferences(),
            'local_purchase_order_id' => $this->po->id,
            'goods_receipt_ids' => [$this->gr->id],
            'invoice_number' => 'INV-HOL-001',
            'invoice_date' => '2027-03-01',
            'invoice_amount' => 1000000,
            'ppn_scheme' => '11%',
            'tax_amount' => 110000,
            'tax_invoice_number' => '01.01.26.12345678901',
            'invoice' => NativeFileFixtures::upload('INV-HOL-001.pdf', 100),
            'tax_invoice' => NativeFileFixtures::upload('01012612345678901.pdf', 100),
            'delivery_note' => NativeFileFixtures::upload('sj.pdf', 100),
            ...$overrides,
        ], ['Accept' => 'application/json']);
    }
}

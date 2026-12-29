<?php

namespace Tests\Feature\LocalInvoice;

use App\Models\BusinessHoliday;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LocalInvoice\InvoiceExpiryService;
use App\Services\LocalInvoice\InvoiceSubmissionService;
use App\Services\LocalInvoice\LocalPoReferenceService;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use App\Support\BusinessCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

/** 6, 13, 20 and 27 October 2027 are Wednesdays. */
class MissedDeliveryExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'local-invoices:process-missed-deliveries';

    private User $supplier;

    private User $finance;

    private LocalInvoice $invoice;

    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->at('2027-10-04 09:00');
        $this->supplier = $this->localSupplier();
        $this->finance = User::factory()->create(['role' => 'finance']);
        $masters = app(LocalProcurementMasterService::class);
        $po = $masters->createPurchaseOrder($this->finance, ['supplier_id' => $this->supplier->id,
            'po_number' => 'PO-MISSED', 'po_date' => '2027-10-01', 'total_amount' => '1000.00']);
        $gr = $masters->createGoodsReceipt($this->finance, $po, ['gr_number' => 'GR-MISSED',
            'gr_date' => '2027-10-02', 'qty' => '1', 'uom' => 'pcs']);
        $this->payload = ['invoice_number' => 'INV-MISSED', 'invoice_date' => '2027-10-03',
            'local_purchase_order_id' => $po->id, 'goods_receipt_ids' => [$gr->id],
            'invoice_amount' => '900.00', 'tax_amount' => '99.00', 'ppn_scheme' => '11%',
            'tax_invoice_number' => '010.000-27.12345678',
            'scheduled_physical_delivery_date' => '2027-10-06'];
        $this->invoice = app(InvoiceSubmissionService::class)->submit($this->supplier, $this->payload,
            [...NativeFileFixtures::invoiceReferences(), 'invoice' => NativeFileFixtures::upload('invoice.pdf'), 'tax_invoice' => NativeFileFixtures::upload('tax.pdf')]);
    }

    public function test_delivery_day_itself_is_not_a_miss(): void
    {
        $this->at('2027-10-06 23:00');
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSchedule('2027-10-06', 0);
    }

    public function test_first_miss_moves_to_next_wednesday_and_tells_supplier_and_finance_once(): void
    {
        $this->at('2027-10-07 17:00');
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSchedule('2027-10-13', 1);
        $history = $this->invoice->statusHistories()->where('event', 'delivery_missed')->sole();
        $this->assertNull($history->actor_id);
        foreach ([$this->supplier, $this->finance] as $recipient) {
            $message = $this->notice($recipient, 'local_invoice.delivery_missed');
            $this->assertStringContainsString('INV-MISSED', $message);
            $this->assertStringNotContainsString(':next_date', $message);
            $this->assertStringNotContainsString(':missed_date', $message);
        }
    }

    public function test_second_miss_expires_the_invoice_and_frees_its_goods_receipt(): void
    {
        $this->expire();

        $this->assertSame(LocalInvoice::STATUS_EXPIRED, $this->invoice->fresh()->status);
        $this->assertNull($this->invoice->statusHistories()->where('event', 'expired')->sole()->actor_id);
        $this->assertSame(LocalGoodsReceipt::STATUS_AVAILABLE, LocalGoodsReceipt::sole()->status);
        $this->notice($this->supplier, 'local_invoice.expired');
        $this->notice($this->finance, 'local_invoice.expired');
        $this->actingAs($this->supplier)->get(route('local-supplier.invoices.show', $this->invoice))->assertOk()
            ->assertSee(route('local-supplier.invoices.revision', $this->invoice), false);
    }

    public function test_closed_office_moves_the_date_without_counting(): void
    {
        BusinessHoliday::create(['date' => '2027-10-06', 'name' => 'Libur kantor', 'type' => BusinessHoliday::TYPE_NATIONAL, 'is_closed' => true]);
        app(BusinessCalendar::class)->forget();
        $this->at('2027-10-07 17:00');
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSchedule('2027-10-13', 0);
    }

    public function test_dates_that_passed_before_the_rule_ran_start_from_zero(): void
    {
        $this->at('2027-10-11 17:00');
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSchedule('2027-10-13', 0);
        $this->notice($this->supplier, 'local_invoice.rescheduled');
    }

    public function test_invoice_received_by_the_cashier_or_without_a_date_is_left_alone(): void
    {
        $this->invoice->forceFill(['status' => LocalInvoice::STATUS_UNDER_VERIFICATION])->saveQuietly();
        $this->at('2027-10-07 17:00');
        $this->assertSame(InvoiceExpiryService::OUTCOME_SKIPPED, app(InvoiceExpiryService::class)->processPastSchedule($this->invoice));

        $this->invoice->forceFill(['status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'scheduled_physical_delivery_date' => null])->saveQuietly();
        $this->assertSame(InvoiceExpiryService::OUTCOME_SKIPPED, app(InvoiceExpiryService::class)->processPastSchedule($this->invoice));
        $this->assertSame(0, $this->invoice->fresh()->missed_delivery_count);
    }

    public function test_supplier_changes_the_date_only_after_a_miss(): void
    {
        $url = route('local-supplier.invoices.reschedule-delivery', $this->invoice);
        $this->actingAs($this->supplier)->post($url, ['scheduled_physical_delivery_date' => '2027-10-20'])->assertForbidden();

        $this->at('2027-10-07 17:00');
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->flushSession();
        $this->actingAs($this->supplier)->get(route('local-supplier.invoices.show', $this->invoice))->assertOk()->assertSee('id="rescheduleDeliveryModal"', false)->assertSee($url, false);
        $this->from(route('local-supplier.invoices.show', $this->invoice))
            ->post($url, ['scheduled_physical_delivery_date' => '2027-10-21'])->assertSessionHasErrors('scheduled_physical_delivery_date');
        $this->post($url, ['scheduled_physical_delivery_date' => '2027-10-20'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSchedule('2027-10-20', 1);
        $this->notice($this->finance, 'local_invoice.rescheduled');
        $this->assertSame(0, $this->supplier->notifications()->where('data->event', 'local_invoice.rescheduled')->count());
    }

    public function test_finance_changes_the_date_and_other_people_cannot(): void
    {
        $data = ['scheduled_physical_delivery_date' => '2027-10-20'];
        $this->actingAs($this->finance)->get(route('finance.invoices.show', $this->invoice))->assertOk()->assertSee('id="rescheduleDeliveryModal"', false);
        $this->post(route('finance.invoices.reschedule-delivery', $this->invoice), $data)->assertSessionHasNoErrors();
        $this->assertSchedule('2027-10-20', 0);
        $this->notice($this->supplier, 'local_invoice.rescheduled');

        $this->invoice->forceFill(['missed_delivery_count' => 1])->saveQuietly();
        $this->actingAs($this->localSupplier())->post(route('local-supplier.invoices.reschedule-delivery', $this->invoice), $data)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'purchasing']))->post(route('finance.invoices.reschedule-delivery', $this->invoice), $data)->assertForbidden();
    }

    public function test_expired_invoice_is_resubmitted_with_the_same_number_and_a_clean_count(): void
    {
        $this->expire();
        $this->actingAs($this->supplier)->get(route('local-supplier.invoices.revision', $this->invoice))->assertOk()
            ->assertSee(__('local_invoice.recovery.heading_expired', ['number' => $this->invoice->submission_number]))->assertSee('recovery_reason');

        $data = [...$this->payload, 'kept_document_ids' => $this->invoice->latestRevision->documents->modelKeys(),
            'scheduled_physical_delivery_date' => '2027-10-20', 'recovery_reason' => 'Kurir terlambat', 'business_document_valid' => '1'];
        $url = route('local-supplier.invoices.resubmit', $this->invoice);
        $this->postJson($url, [...$data, 'recovery_reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('recovery_reason');
        $this->postJson($url, $data)->assertOk();

        $this->assertSchedule('2027-10-20', 0);
        $invoice = $this->invoice->fresh();
        $this->assertSame('INV-MISSED', $invoice->invoice_number);
        $this->assertSame(2, $invoice->revision_number);
        $this->assertNull($invoice->expired_at);
        $this->assertSame(LocalGoodsReceipt::STATUS_RESERVED, LocalGoodsReceipt::sole()->status);
    }

    public function test_expired_invoice_gives_its_value_back_to_the_purchase_order(): void
    {
        $this->expire();
        [$po] = app(LocalPoReferenceService::class)->searchInternalPos($this->supplier, 'PO-MISSED');

        $this->assertSame(1000.0, $po['remaining_amount']);
    }

    public function test_reconcile_accepts_an_expired_invoice_without_goods_receipts(): void
    {
        $this->expire();

        $this->artisan('local-invoices:reconcile')->expectsOutputToContain('No Local Supplier reconciliation issues found.');
    }

    public function test_command_runs_in_the_evening_and_can_be_switched_off(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, self::COMMAND));
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);

        $this->at('2027-10-07 16:00');
        $this->assertFalse($event->isDue($this->app));
        $this->at('2027-10-07 17:00');
        $this->assertTrue($event->isDue($this->app));
        $this->assertTrue($event->filtersPass($this->app));
        config(['business_calendar.missed_delivery_enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    private function at(string $jakartaTime): void
    {
        $this->travelTo(CarbonImmutable::parse($jakartaTime, 'Asia/Jakarta')->utc());
    }

    private function localSupplier(): User
    {
        $user = User::factory()->create();
        $user->supplierScopes()->create(['scope' => 'local']);
        Supplier::create(['user_id' => $user->id, 'company_name' => 'Vendor '.$user->id, 'address' => 'Jakarta', 'phone' => '123',
            'npwp' => (string) $user->id, 'category' => 'Parts', 'vendor_category' => 'Jasa', 'payment_term_days' => 30, 'is_pkp' => true]);

        return $user;
    }

    private function expire(): void
    {
        foreach (['2027-10-07 17:00', '2027-10-14 17:00'] as $time) {
            $this->at($time);
            $this->artisan(self::COMMAND)->assertSuccessful();
        }
    }

    private function assertSchedule(string $date, int $missed): void
    {
        $invoice = $this->invoice->fresh();
        $this->assertSame(LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, $invoice->status);
        $this->assertSame($date, $invoice->scheduled_physical_delivery_date?->toDateString());
        $this->assertSame($missed, $invoice->missed_delivery_count);
    }

    private function notice(User $recipient, string $event): string
    {
        return $recipient->notifications()->where('data->event', $event)->sole()->data['message'];
    }
}

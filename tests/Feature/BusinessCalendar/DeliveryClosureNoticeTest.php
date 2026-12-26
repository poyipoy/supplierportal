<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\BusinessHoliday;
use App\Models\LocalInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\NotificationUrlResolver;
use App\Services\UserPreferenceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeliveryClosureNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'local_invoice.delivery_date_closed';

    private const REMINDER = 'local_invoice.physical_delivery_reminder';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00', 'Asia/Jakarta'));
        config(['business_calendar.delivery_enabled' => true]);
        BusinessHoliday::query()->delete();
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    private function supplier(): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $user->supplierScopes()->delete();
        $user->supplierScopes()->create(['scope' => 'local']);
        Supplier::create(['user_id' => $user->id, 'company_name' => 'PT Uji '.$user->id, 'category' => 'Parts', 'payment_term_days' => 30, 'is_pkp' => true]);

        return $user;
    }

    private function invoice(User $supplier, array $overrides = []): LocalInvoice
    {
        return LocalInvoice::create([
            'submission_number' => 'SUB-'.uniqid(),
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-'.uniqid(),
            'invoice_date' => '2027-02-20',
            'po_number' => 'PO-001',
            'currency' => 'IDR',
            'invoice_amount' => '500000.00',
            'tax_amount' => '55000.00',
            'payment_term_days_snapshot' => 30,
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
            'submitted_at' => now(),
            'scheduled_physical_delivery_date' => '2027-03-10',
            ...$overrides,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return ['date' => '2027-03-10', 'name' => 'Libur Uji', 'type' => 'company', 'is_closed' => 1, ...$overrides];
    }

    private function addHoliday(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('admin.business-holidays.store'), $this->payload($overrides))->assertCreated();
    }

    private function changeHoliday(BusinessHoliday $holiday, array $overrides): TestResponse
    {
        return $this->actingAs($this->admin)->putJson(route('admin.business-holidays.update', $holiday), $this->payload($overrides))->assertOk();
    }

    /** @return list<array<string, mixed>> */
    private function notices(User $user, string $event = self::EVENT): array
    {
        return $user->notifications()->get()->pluck('data')->where('event', $event)->values()->all();
    }

    public function test_each_supplier_gets_one_notice_with_the_count_and_the_next_wednesday(): void
    {
        $a = $this->supplier();
        $b = $this->supplier();
        $first = $this->invoice($a);
        $this->invoice($a);
        $this->invoice($b);
        $other = $this->supplier();
        $this->invoice($other, ['scheduled_physical_delivery_date' => '2027-03-17']);

        $this->addHoliday()
            ->assertJsonPath('impact', ['invoices' => 3, 'suppliers' => 2])
            ->assertJsonPath('message', __('business_holidays.feedback.saved_with_impact', ['invoices' => 3, 'suppliers' => 2]));

        $this->assertCount(1, $this->notices($a));
        $this->assertCount(1, $this->notices($b));
        $this->assertCount(0, $this->notices($other));

        $notice = $this->notices($a)[0];
        $this->assertSame('local', $notice['domain']);
        $this->assertSame('invoice', $notice['category']);
        $this->assertSame('The office is closed on 10 Mar 2027 (Libur Uji), so documents cannot be delivered that day. Invoices scheduled on that date: 2. The next available Wednesday is 17 Mar 2027.', $notice['message']);
        $this->assertSame(route('local-supplier.invoices.index', absolute: false), $notice['url']);
        $this->assertSame('2027-03-10', $first->fresh()->scheduled_physical_delivery_date->toDateString());
        $this->assertNull($first->fresh()->rescheduled_at);
    }

    public function test_clicking_the_notice_opens_the_suppliers_invoice_list(): void
    {
        $supplier = $this->supplier();
        $this->invoice($supplier);
        $this->addHoliday();
        $notification = $supplier->notifications()->get()->firstWhere('data.event', self::EVENT);

        $this->assertSame(
            route('local-supplier.invoices.index', absolute: false),
            app(NotificationUrlResolver::class)->resolve($notification, $supplier),
        );
    }

    public function test_the_notice_is_written_in_the_recipients_language(): void
    {
        $supplier = $this->supplier();
        $supplier->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);
        $this->invoice($supplier);

        $this->addHoliday();

        $this->assertSame('Kantor tutup pada 10 Mar 2027 (Libur Uji) sehingga dokumen tidak dapat diserahkan pada hari itu. Jumlah invoice terjadwal pada tanggal tersebut: 1. Rabu berikutnya yang tersedia adalah 17 Mar 2027.', $this->notices($supplier)[0]['message']);
    }

    public function test_nobody_affected_is_reported_as_zero(): void
    {
        $this->addHoliday()
            ->assertJsonPath('impact', ['invoices' => 0, 'suppliers' => 0])
            ->assertJsonPath('message', __('business_holidays.feedback.saved_with_impact', ['invoices' => 0, 'suppliers' => 0]));
    }

    public function test_only_invoices_waiting_for_the_documents_count(): void
    {
        $supplier = $this->supplier();
        foreach ([LocalInvoice::STATUS_UNDER_VERIFICATION, LocalInvoice::STATUS_CANCELLED, LocalInvoice::STATUS_NEED_REVISION, LocalInvoice::STATUS_PAID] as $status) {
            $this->invoice($supplier, ['status' => $status]);
        }

        $this->addHoliday()->assertJsonPath('impact.invoices', 0);
        $this->assertCount(0, $this->notices($supplier));
    }

    public function test_a_past_date_sends_nothing_and_today_does(): void
    {
        $supplier = $this->supplier();
        $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-02-24']);
        $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-01']);

        $this->addHoliday(['date' => '2027-02-24'])->assertJsonPath('impact', null);
        $this->assertCount(0, $this->notices($supplier));

        $this->addHoliday(['date' => '2027-03-01'])->assertJsonPath('impact.invoices', 1);
        $this->assertCount(1, $this->notices($supplier));
    }

    public function test_moving_a_holiday_or_closing_an_open_day_notifies_the_newly_closed_date(): void
    {
        $moved = $this->supplier();
        $this->invoice($moved, ['scheduled_physical_delivery_date' => '2027-03-24']);
        $opened = $this->supplier();
        $this->invoice($opened, ['scheduled_physical_delivery_date' => '2027-04-07']);

        $this->addHoliday();
        $holiday = BusinessHoliday::firstOrFail();
        $this->changeHoliday($holiday, ['date' => '2027-03-24'])->assertJsonPath('impact.invoices', 1);
        $this->assertCount(1, $this->notices($moved));

        $this->addHoliday(['date' => '2027-04-07', 'is_closed' => 0])->assertJsonPath('impact', null);
        $this->assertCount(0, $this->notices($opened));
        $this->changeHoliday(BusinessHoliday::where('date', '2027-04-07')->firstOrFail(), ['date' => '2027-04-07'])
            ->assertJsonPath('impact.invoices', 1);
        $this->assertCount(1, $this->notices($opened));
    }

    public function test_renaming_reopening_deleting_and_closing_again_send_nothing_more(): void
    {
        $supplier = $this->supplier();
        $this->invoice($supplier);
        $this->addHoliday();
        $holiday = BusinessHoliday::firstOrFail();

        $this->changeHoliday($holiday, ['name' => 'Nama Baru'])->assertJsonPath('impact', null);
        $this->changeHoliday($holiday, ['is_closed' => 0])->assertJsonPath('impact', null);
        $this->changeHoliday($holiday, ['is_closed' => 1]);
        $this->actingAs($this->admin)->deleteJson(route('admin.business-holidays.destroy', $holiday))->assertOk();
        $this->addHoliday();

        $this->assertCount(1, $this->notices($supplier));
    }

    public function test_with_the_delivery_check_off_nothing_is_sent_or_counted(): void
    {
        config(['business_calendar.delivery_enabled' => false]);
        $supplier = $this->supplier();
        $this->invoice($supplier);

        $this->addHoliday()->assertJsonPath('impact', null)->assertJsonPath('message', __('business_holidays.feedback.saved'));
        $this->assertCount(0, $this->notices($supplier));
    }

    public function test_the_notice_can_be_turned_off_like_the_delivery_reminder(): void
    {
        $supplier = $this->supplier();
        $this->invoice($supplier);
        app(UserPreferenceService::class)->saveNotificationPreferences($supplier, ['local_invoice_delivery_date_closed' => false]);

        $this->addHoliday();

        $this->assertCount(0, $this->notices($supplier));
    }

    public function test_reminder_command_sends_the_closed_date_notice_once_instead_of_the_reminder(): void
    {
        $supplier = $this->supplier();
        BusinessHoliday::create(['date' => '2027-03-03', 'name' => 'Libur Uji', 'type' => 'company', 'is_closed' => true]);
        $first = $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-03']);
        $second = $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-03']);
        $open = $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-02']);

        $this->artisan('local-invoices:send-delivery-reminders')->assertSuccessful();
        $this->artisan('local-invoices:send-delivery-reminders')->assertSuccessful();

        $this->assertCount(1, $this->notices($supplier));
        $this->assertStringContainsString('Invoices scheduled on that date: 2.', $this->notices($supplier)[0]['message']);
        $reminders = $this->notices($supplier, self::REMINDER);
        $this->assertSame([$open->id], array_column($reminders, 'local_invoice_id'));
        foreach ([$first, $second] as $invoice) {
            $this->assertNotNull($invoice->fresh()->delivery_reminder_sent_at);
            $this->assertSame('2027-03-03', $invoice->fresh()->scheduled_physical_delivery_date->toDateString());
        }
    }

    public function test_reminder_command_does_not_repeat_a_notice_the_page_already_sent(): void
    {
        $supplier = $this->supplier();
        $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-03']);
        $this->addHoliday(['date' => '2027-03-03']);

        $this->artisan('local-invoices:send-delivery-reminders')->assertSuccessful();

        $this->assertCount(1, $this->notices($supplier));
        $this->assertCount(0, $this->notices($supplier, self::REMINDER));
    }

    public function test_reminder_command_is_unchanged_while_the_delivery_check_is_off(): void
    {
        config(['business_calendar.delivery_enabled' => false]);
        $supplier = $this->supplier();
        BusinessHoliday::create(['date' => '2027-03-03', 'name' => 'Libur Uji', 'type' => 'company', 'is_closed' => true]);
        $this->invoice($supplier, ['scheduled_physical_delivery_date' => '2027-03-03']);

        $this->artisan('local-invoices:send-delivery-reminders')->assertSuccessful();

        $this->assertCount(0, $this->notices($supplier));
        $this->assertCount(1, $this->notices($supplier, self::REMINDER));
    }

    public function test_december_reminder_asks_managers_for_next_years_holidays_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-12-02 08:00', 'Asia/Jakarta'));
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'finance', 'is_active' => false]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        $this->artisan('business-holidays:remind-missing-year')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('business-holidays:remind-missing-year')->assertSuccessful();

        $event = 'business_holidays.missing_year';
        $this->assertCount(1, $this->notices($this->admin, $event));
        $this->assertCount(1, $this->notices($finance, $event));
        $this->assertCount(0, $this->notices($inactive, $event));
        $this->assertCount(0, $this->notices($purchasing, $event));
        $this->assertSame(route('admin.business-holidays.index', absolute: false), $this->notices($this->admin, $event)[0]['url']);
        $this->assertSame(route('finance.business-holidays.index', absolute: false), $this->notices($finance, $event)[0]['url']);
        $this->assertStringContainsString('2028', $this->notices($finance, $event)[0]['message']);
    }

    public function test_december_reminder_is_still_sent_while_only_a_company_day_is_listed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-12-02 08:00', 'Asia/Jakarta'));
        BusinessHoliday::create(['date' => '2028-08-07', 'name' => 'Ulang Tahun Perusahaan', 'type' => 'company', 'is_closed' => true]);

        $this->artisan('business-holidays:remind-missing-year')->assertSuccessful();

        $this->assertCount(1, $this->notices($this->admin, 'business_holidays.missing_year'));
    }

    public function test_december_reminder_is_silent_when_next_year_has_a_national_holiday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-12-02 08:00', 'Asia/Jakarta'));
        BusinessHoliday::create(['date' => '2028-01-01', 'name' => 'Tahun Baru', 'type' => 'national', 'is_closed' => true]);

        $this->artisan('business-holidays:remind-missing-year')->assertSuccessful();

        $this->assertCount(0, $this->notices($this->admin, 'business_holidays.missing_year'));
    }

    public function test_december_reminder_is_scheduled_at_eight_in_december_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'business-holidays:remind-missing-year'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 8 * 12 *', $event->expression);
        $this->assertSame(config('app.business_timezone'), $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_the_invoice_form_receives_the_closed_dates_of_the_coming_year(): void
    {
        foreach (['2027-02-24' => 'Lewat', '2027-03-10' => 'Libur "Uji"', '2028-04-05' => 'Terlalu Jauh'] as $date => $name) {
            BusinessHoliday::create(['date' => $date, 'name' => $name, 'type' => 'company', 'is_closed' => true]);
        }
        $supplier = $this->supplier();

        $html = $this->actingAs($supplier)->get(route('local-supplier.invoices.create'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-calendar-closed-dates="([^"]*)"/', $html, $matches));
        $this->assertSame(['2027-03-10' => 'Libur "Uji"'], json_decode(html_entity_decode($matches[1], ENT_QUOTES), true));

        config(['business_calendar.delivery_enabled' => false]);
        $this->actingAs($supplier)->get(route('local-supplier.invoices.create'))->assertOk()
            ->assertDontSee('data-calendar-closed-dates', false);
    }
}

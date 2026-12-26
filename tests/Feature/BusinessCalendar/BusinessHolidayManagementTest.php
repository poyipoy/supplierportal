<?php

namespace Tests\Feature\BusinessCalendar;

use App\Models\BusinessHoliday;
use App\Models\MasterDataAuditLog;
use App\Models\User;
use App\Services\Calendar\BusinessHolidayService;
use App\Support\BusinessCalendar;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BusinessHolidayManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00', 'Asia/Jakarta'));
        BusinessHoliday::query()->delete();
    }

    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, ...$attributes]);
    }

    private function holiday(string $date, string $name = 'Libur Uji', string $type = 'company', bool $closed = true): BusinessHoliday
    {
        return BusinessHoliday::create(['date' => $date, 'name' => $name, 'type' => $type, 'is_closed' => $closed]);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return ['date' => '2027-04-07', 'name' => 'Libur Perusahaan', 'type' => 'company', 'is_closed' => 1, ...$overrides];
    }

    /** @return array<string, array{string, string}> */
    public static function managers(): array
    {
        return [
            'admin on admin routes' => ['admin', 'admin.business-holidays'],
            'finance on finance routes' => ['finance', 'finance.business-holidays'],
            'admin on finance routes' => ['admin', 'finance.business-holidays'],
        ];
    }

    #[DataProvider('managers')]
    public function test_managers_can_list_add_change_and_delete(string $role, string $prefix): void
    {
        $actor = $this->user($role);

        $this->actingAs($actor)->get(route($prefix.'.index'))->assertOk()
            ->assertSee('data-adasi-ag-grid', false)
            ->assertSee('business_holidays.index', false)
            ->assertSee('"drillAction":"edit_holiday"', false)
            ->assertSee('<label for="holiday-date"', false)
            ->assertSee('ui-infor-dialog__statusbar', false);
        $this->actingAs($actor)->getJson(route($prefix.'.grid-data'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->actingAs($actor)->postJson(route($prefix.'.store'), $this->payload())->assertCreated();
        $holiday = BusinessHoliday::where('date', '2027-04-07')->firstOrFail();
        $this->assertSame($actor->id, $holiday->created_by);
        $this->assertSame($actor->id, $holiday->updated_by);

        $this->actingAs($actor)->putJson(route($prefix.'.update', $holiday), $this->payload(['name' => 'Libur Diubah']))->assertOk();
        $this->assertSame('Libur Diubah', $holiday->fresh()->name);

        $this->actingAs($actor)->deleteJson(route($prefix.'.destroy', $holiday))->assertOk();
        $this->assertNull($holiday->fresh());
    }

    public function test_form_posts_redirect_back_to_the_list_of_the_same_prefix(): void
    {
        $this->actingAs($this->user('finance'))
            ->post(route('finance.business-holidays.store'), $this->payload())
            ->assertRedirect(route('finance.business-holidays.index'))
            ->assertSessionHas('success');
    }

    public function test_a_refused_edit_reopens_on_the_same_holiday(): void
    {
        $admin = $this->user('admin');
        $holiday = $this->holiday('2027-04-07');
        $index = route('admin.business-holidays.index');

        $this->actingAs($admin)->from($index)
            ->put(route('admin.business-holidays.update', $holiday), $this->payload(['name' => '', '_holiday_modal' => 'edit', '_edit_hash' => $holiday->hash]))
            ->assertRedirect($index);

        $this->get($index)->assertOk()
            ->assertSee('data-holiday-reopen', false)
            ->assertSee('action="'.route('admin.business-holidays.update', $holiday).'"', false)
            ->assertSee('name="_method" id="holidayMethod" value="PUT"', false);
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('tamperedOldInput')]
    public function test_tampered_old_input_never_changes_the_form_target_or_breaks_the_page(array $input): void
    {
        $admin = $this->user('admin');
        $index = route('admin.business-holidays.index');

        $this->actingAs($admin)->from($index)
            ->post(route('admin.business-holidays.store'), $this->payload(['name' => '', ...$input]))
            ->assertRedirect($index);

        $this->get($index)->assertOk()
            ->assertSee('action="'.route('admin.business-holidays.store').'"', false)
            ->assertDontSee('evil.example', false);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function tamperedOldInput(): array
    {
        return [
            'foreign form action' => [['_holiday_modal' => 'edit', '_edit_action' => 'https://evil.example/x']],
            'unknown hash' => [['_holiday_modal' => 'edit', '_edit_hash' => 'https://evil.example/x']],
            'lists instead of text' => [[
                '_holiday_modal' => ['edit'], '_edit_hash' => ['a'],
                'date' => ['2027-04-07'], 'name' => ['x'], 'type' => ['company'], 'is_closed' => ['1'],
            ]],
        ];
    }

    public function test_other_roles_are_refused_on_every_route(): void
    {
        $holiday = $this->holiday('2027-03-10');

        foreach (['purchasing', 'supplier', 'qc', 'ga', 'accounting', 'employee'] as $role) {
            $actor = $this->user($role);
            foreach (['admin.business-holidays', 'finance.business-holidays'] as $prefix) {
                $this->actingAs($actor)->get(route($prefix.'.index'))->assertForbidden();
                $this->actingAs($actor)->getJson(route($prefix.'.grid-data'))->assertForbidden();
                $this->actingAs($actor)->postJson(route($prefix.'.store'), $this->payload())->assertForbidden();
                $this->actingAs($actor)->putJson(route($prefix.'.update', $holiday), $this->payload())->assertForbidden();
                $this->actingAs($actor)->deleteJson(route($prefix.'.destroy', $holiday))->assertForbidden();
            }
        }

        $this->actingAs($this->user('finance'))->get(route('admin.business-holidays.index'))->assertForbidden();
        $this->assertSame(['Libur Uji'], BusinessHoliday::pluck('name')->all());
    }

    public function test_guests_and_inactive_managers_have_no_access(): void
    {
        $this->get(route('finance.business-holidays.index'))->assertRedirect(route('login'));

        foreach (['admin', 'finance'] as $role) {
            $inactive = $this->user($role, ['is_active' => false]);
            foreach (['viewAny', 'create'] as $ability) {
                $this->assertFalse(Gate::forUser($inactive)->allows($ability, BusinessHoliday::class), "{$role} {$ability}");
            }
            $this->assertFalse(Gate::forUser($inactive)->allows('update', new BusinessHoliday));
            $this->assertFalse(Gate::forUser($inactive)->allows('delete', new BusinessHoliday));
        }
    }

    public function test_urls_use_hashids_and_raw_ids_are_not_found(): void
    {
        $holiday = $this->holiday('2027-03-10');
        $admin = $this->user('admin');

        $this->assertSame($holiday->hash, $holiday->getRouteKey());
        $this->assertNotSame((string) $holiday->id, (string) $holiday->getRouteKey());

        $this->actingAs($admin)->putJson('/admin/business-holidays/'.$holiday->id, $this->payload())->assertNotFound();
        $this->actingAs($admin)->deleteJson('/admin/business-holidays/'.$holiday->id)->assertNotFound();
        $this->assertNotNull($holiday->fresh());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): array
    {
        return [
            'no date' => [['date' => ''], 'date'],
            'impossible date' => [['date' => '2027-02-30'], 'date'],
            'other date format' => [['date' => '10/03/2027'], 'date'],
            'blank name' => [['name' => '   '], 'name'],
            'name too long' => [['name' => str_repeat('a', 151)], 'name'],
            'name not text' => [['name' => ['x']], 'name'],
            'unknown type' => [['type' => 'weekend'], 'type'],
            'no closed flag' => [['is_closed' => ''], 'is_closed'],
            'closed flag not boolean' => [['is_closed' => 'maybe'], 'is_closed'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_input_is_rejected(array $override, string $field): void
    {
        $this->actingAs($this->user('admin'))
            ->postJson(route('admin.business-holidays.store'), $this->payload($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field);
        $this->assertSame(0, BusinessHoliday::count());
    }

    public function test_a_taken_date_is_reported_in_words_and_a_row_keeps_its_own_date(): void
    {
        $admin = $this->user('admin');
        $first = $this->holiday('2027-04-07');
        $second = $this->holiday('2027-04-14', 'Kedua');

        $this->actingAs($admin)->postJson(route('admin.business-holidays.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', __('business_holidays.validation.date_taken'));
        $this->actingAs($admin)->putJson(route('admin.business-holidays.update', $second), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', __('business_holidays.validation.date_taken'));
        $this->actingAs($admin)->putJson(route('admin.business-holidays.update', $first), $this->payload(['name' => 'Baru']))
            ->assertOk();
    }

    public function test_a_date_taken_between_validation_and_insert_is_a_validation_error(): void
    {
        $raced = false;
        BusinessHoliday::creating(function () use (&$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            DB::table('business_holidays')->insert(['date' => '2027-04-07', 'name' => 'Winner', 'type' => 'company', 'is_closed' => true]);
        });

        $this->actingAs($this->user('admin'))
            ->postJson(route('admin.business-holidays.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', __('business_holidays.validation.date_taken'));

        $this->assertTrue($raced);
        $this->assertSame(0, MasterDataAuditLog::where('entity_type', 'business_holiday')->count());
    }

    public function test_a_date_taken_between_validation_and_update_is_a_validation_error(): void
    {
        $holiday = $this->holiday('2027-04-14');
        $raced = false;
        BusinessHoliday::updating(function () use (&$raced): void {
            if ($raced) {
                return;
            }
            $raced = true;
            DB::table('business_holidays')->insert(['date' => '2027-04-07', 'name' => 'Winner', 'type' => 'company', 'is_closed' => true]);
        });

        $this->actingAs($this->user('admin'))
            ->putJson(route('admin.business-holidays.update', $holiday), $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.date.0', __('business_holidays.validation.date_taken'));

        $this->assertTrue($raced);
        $this->assertSame('2027-04-14', $holiday->fresh()->date->toDateString());
    }

    public function test_every_change_is_audited_with_before_and_after(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin)->postJson(route('admin.business-holidays.store'), $this->payload())->assertCreated();
        $holiday = BusinessHoliday::firstOrFail();
        $this->actingAs($admin)->putJson(route('admin.business-holidays.update', $holiday), $this->payload(['is_closed' => 0]))->assertOk();
        $this->actingAs($admin)->deleteJson(route('admin.business-holidays.destroy', $holiday))->assertOk();

        $logs = MasterDataAuditLog::where('entity_type', 'business_holiday')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('action')->all());
        $this->assertSame([$holiday->id], $logs->pluck('entity_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame($admin->id, (int) $logs[0]->actor_id);

        $open = ['date' => '2027-04-07', 'name' => 'Libur Perusahaan', 'type' => 'company', 'is_closed' => false];
        $closed = [...$open, 'is_closed' => true];
        $this->assertNull($logs[0]->before);
        $this->assertEquals($closed, $logs[0]->after);
        $this->assertEquals($closed, $logs[1]->before);
        $this->assertEquals($open, $logs[1]->after);
        $this->assertEquals($open, $logs[2]->before);
        $this->assertNull($logs[2]->after);
    }

    public function test_a_save_without_changes_writes_nothing(): void
    {
        $holiday = $this->holiday('2027-04-07', 'Libur Perusahaan');
        $before = $holiday->fresh()->updated_at;
        $this->travel(1)->hours();

        $this->actingAs($this->user('admin'))
            ->putJson(route('admin.business-holidays.update', $holiday), $this->payload(['name' => '  Libur Perusahaan  ']))
            ->assertOk();

        $this->assertNull($holiday->fresh()->updated_by);
        $this->assertTrue($before->equalTo($holiday->fresh()->updated_at));
        $this->assertSame(0, MasterDataAuditLog::where('entity_type', 'business_holiday')->count());
    }

    public function test_the_calendar_of_the_same_request_sees_each_write(): void
    {
        $calendar = app(BusinessCalendar::class);
        $service = app(BusinessHolidayService::class);
        $admin = $this->user('admin');
        $data = ['date' => '2027-03-10', 'name' => 'Libur Uji', 'type' => 'company', 'is_closed' => true];

        $this->assertNull($calendar->closureName('2027-03-10'));
        $holiday = $service->create($data, $admin)['holiday'];
        $this->assertSame('Libur Uji', $calendar->closureName('2027-03-10'));

        $service->update($holiday, [...$data, 'name' => 'Ganti Nama'], $admin);
        $this->assertSame('Ganti Nama', $calendar->closureName('2027-03-10'));

        $service->delete($holiday, $admin);
        $this->assertNull($calendar->closureName('2027-03-10'));
    }

    public function test_grid_lists_coming_holidays_first_then_past_ones_newest_first(): void
    {
        foreach (['2027-01-01', '2027-02-05', '2027-03-01', '2027-05-19', '2027-03-10'] as $date) {
            $this->holiday($date);
        }

        $response = $this->actingAs($this->user('finance'))->getJson(route('finance.business-holidays.grid-data'))->assertOk();

        $this->assertSame(
            ['2027-03-01', '2027-03-10', '2027-05-19', '2027-02-05', '2027-01-01'],
            array_column(array_column(array_column($response->json('data'), 'cells'), 'date'), 'raw'),
        );
    }

    public function test_grid_cells_say_the_office_status_in_words_and_name_the_last_editor(): void
    {
        $finance = $this->user('finance', ['name' => 'Rina Finance']);
        $this->actingAs($finance)->postJson(route('finance.business-holidays.store'), $this->payload(['date' => '2027-03-10', 'name' => '<b>Libur</b>', 'is_closed' => 0]))->assertCreated();

        $row = $this->actingAs($finance)->getJson(route('finance.business-holidays.grid-data'))->assertOk()->json('data.0');

        $this->assertSame('open', $row['cells']['office']['raw']);
        $this->assertSame(__('business_holidays.office.open'), $row['cells']['office']['label']);
        $this->assertSame('<b>Libur</b>', $row['cells']['name']['raw']);
        $this->assertSame('Wednesday', $row['cells']['weekday']['formatted']);
        $this->assertSame('Rina Finance', $row['cells']['updated_by']['formatted']);
        $this->assertSame('datetime', $row['cells']['updated_at']['type']);
        $this->assertSame(['edit_holiday', 'delete_holiday'], array_column($row['actions'], 'key'));
        $this->assertTrue($row['actions'][1]['confirm']);
        $this->assertStringStartsWith('/', $row['actions'][0]['url']);
    }

    public function test_grid_filters_sorts_and_searches_on_the_server(): void
    {
        $this->holiday('2027-03-10', 'Idulfitri', 'national');
        $this->holiday('2027-04-07', 'Acara Kantor', 'company', false);
        $this->holiday('2027-05-19', 'Cuti Waisak', 'joint_leave');
        $admin = $this->user('admin');

        $names = fn (array $query): array => array_column(array_column(array_column(
            $this->actingAs($admin)->getJson(route('admin.business-holidays.grid-data', $query))->assertOk()->json('data'),
            'cells'), 'name'), 'raw');

        $this->assertSame(['Cuti Waisak'], $names(['filters' => ['name' => ['op' => 'contains', 'val' => 'waisak']]]));
        $this->assertSame(['Idulfitri'], $names(['filters' => ['type' => ['op' => 'eq', 'val' => 'national']]]));
        $this->assertSame(['Acara Kantor'], $names(['filters' => ['office' => ['op' => 'eq', 'val' => 'open']]]));
        $this->assertSame(['Acara Kantor', 'Cuti Waisak'], $names(['filters' => ['date' => ['op' => 'gte', 'val' => '2027-04-01']]]));
        $this->assertSame(['Cuti Waisak', 'Acara Kantor', 'Idulfitri'], $names(['sort' => [['col' => 'date', 'dir' => 'desc']]]));
        $this->assertSame(['Acara Kantor'], $names(['search' => 'acara']));
    }

    public function test_page_renders_in_both_languages_with_the_notice_sentence(): void
    {
        foreach (['en', 'id'] as $locale) {
            $admin = $this->user('admin');
            $admin->preference()->create([...config('user_preferences.defaults'), 'locale' => $locale]);
            config(['business_calendar.delivery_enabled' => true]);

            $html = $this->actingAs($admin)->get(route('admin.business-holidays.index'))->assertOk()
                ->assertSee(__('business_holidays.title', [], $locale))
                ->assertSee(__('business_holidays.actions.add', [], $locale))
                ->assertSee(__('business_holidays.dialog.supplier_notice', [], $locale))
                ->assertSee('data-adasi-date-picker', false)
                ->getContent();

            $this->assertDoesNotMatchRegularExpression('/business_holidays\.(title|fields|actions|dialog|table|office|types)\./', $html);
        }

        config(['business_calendar.delivery_enabled' => false]);
        app()->setLocale('en');
        $this->actingAs($this->user('admin'))->get(route('admin.business-holidays.index'))->assertOk()
            ->assertDontSee(__('business_holidays.dialog.supplier_notice', [], 'en'));
    }

    public function test_page_is_in_both_menus_and_in_the_finance_maintenance_module(): void
    {
        $registry = json_encode(config('menu_registry'), JSON_THROW_ON_ERROR);
        foreach (['admin.business-holidays.index', 'finance.business-holidays.index'] as $name) {
            $this->assertStringContainsString('"route_name":"'.$name.'"', $registry);
            $this->assertContains($name, config('page_registry'));
        }

        $maintenance = app(MaintenanceModuleRegistry::class);
        foreach (['index', 'grid-data', 'store', 'update', 'destroy'] as $action) {
            $this->assertSame(
                ['staff.business_calendar'],
                $maintenance->classifyRoute(Route::getRoutes()->getByName('finance.business-holidays.'.$action))->modules,
                $action,
            );
        }
    }

    public function test_rollback_refuses_while_a_holiday_has_audit_history(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin)->postJson(route('admin.business-holidays.store'), $this->payload())->assertCreated();
        $this->actingAs($admin)->deleteJson(route('admin.business-holidays.destroy', BusinessHoliday::firstOrFail()))->assertOk();

        // The deleted row is gone, so only the audit trail shows that a person worked on the table.
        $migration = require database_path('migrations/2026_12_23_000001_create_business_holidays_table.php');

        try {
            $migration->down();
            RefreshDatabaseState::$migrated = false;
            $this->fail('Rollback dropped a table that has holiday history.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('business holiday', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('business_holidays'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegionalMaterialClaimDataTablesContractTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplier;

    private User $foreignSupplier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 9, 28)->setTime(23, 35));
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->supplier = User::factory()->create(['role' => 'supplier']);
        $this->foreignSupplier = User::factory()->create(['role' => 'supplier']);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_deadline_presets_preserve_raw_fields_deferred_aliases_actions_and_sla(): void
    {
        $claims = collect([
            $this->claim($this->supplier, '2026-09-27', 'pending'),
            $this->claim($this->supplier, '2026-09-28', 'pending'),
            $this->claim($this->supplier, '2026-10-01', 'responded'),
            $this->claim($this->supplier, '2026-10-02', 'resolved'),
            $this->claim($this->supplier, null, 'escalated'),
        ]);
        $attributes = $claims->map(fn ($claim) => $claim->getRawOriginal())->all();
        foreach (['purchasing', 'supplier'] as $portal) {
            $user = $portal === 'purchasing' ? $this->purchasing : $this->supplier;
            $this->preference($user, 'system');
            $baseline = $this->grid($user, $portal)->assertOk()->json();
            foreach (['system' => '27 Sep 2026', 'human' => '27 Sep 2026', 'dmy' => '27/09/2026', 'iso' => '2026-09-27'] as $preset => $expected) {
                $this->preference($user, $preset);
                $result = $this->grid($user, $portal)->assertOk()->json();
                $this->assertSame($baseline['pagination']['total'], $result['pagination']['total']);
                $this->assertSame(array_column($baseline['data'], 'id'), array_column($result['data'], 'id'));
                $baseRows = collect($baseline['data'])->keyBy('id');
                $rows = collect($result['data'])->keyBy('id');
                $this->assertStringStartsWith($expected.' · ', $rows[$claims[0]->getRouteKey()]['cells']['deadline']['label']);
                $this->assertStringStartsWith('— · ', $rows[$claims[4]->getRouteKey()]['cells']['deadline']['label']);
                foreach ($rows as $id => $row) {
                    $this->assertSame($this->withoutDeadlineDisplay($baseRows[$id]), $this->withoutDeadlineDisplay($row));
                    $this->assertSame($this->deadlineSlaSuffix($baseRows[$id]), $this->deadlineSlaSuffix($row));
                }
            }
        }
        $this->assertSame($attributes, $claims->map(fn ($claim) => $claim->fresh()->getRawOriginal())->all());
    }

    public function test_deadline_order_filters_and_pagination_preserve_canonical_results(): void
    {
        $pending = $this->claim($this->supplier, '2026-09-30', 'pending');
        $this->claim($this->supplier, '2026-10-02', 'responded');
        $this->claim($this->foreignSupplier, '2026-10-01', 'resolved');
        foreach (['purchasing', 'supplier'] as $portal) {
            $user = $portal === 'purchasing' ? $this->purchasing : $this->supplier;
            foreach ([
                ['sort' => [['col' => 'deadline', 'dir' => 'asc']]],
                ['sort' => [['col' => 'deadline', 'dir' => 'desc']]],
                ['filters' => ['deadline' => ['op' => 'eq', 'val' => '2026-09-30']]],
                ['filters' => ['status' => ['op' => 'eq', 'val' => 'pending']]],
                ['mode' => 'infinite', 'start_row' => 1, 'end_row' => 2],
            ] as $parameters) {
                $this->preference($user, 'system');
                $before = $this->grid($user, $portal, $parameters)->assertOk()->json();
                if (isset($parameters['filters'])) {
                    $this->assertSame(1, $before['pagination']['total']);
                    $this->assertSame([$pending->getRouteKey()], array_column($before['data'], 'id'));
                }
                if (isset($parameters['start_row'])) {
                    $this->assertCount(1, $before['data']);
                }
                $this->preference($user, 'dmy');
                $after = $this->grid($user, $portal, $parameters)->assertOk()->json();
                $this->assertSame($before['pagination']['total'], $after['pagination']['total']);
                $this->assertSame(
                    array_map($this->withoutDeadlineDisplay(...), $before['data']),
                    array_map($this->withoutDeadlineDisplay(...), $after['data'])
                );
            }
        }
    }

    public function test_preference_lookup_is_one_for_one_and_many_rows_and_supplier_scope_is_owned(): void
    {
        $owned = $this->claim($this->supplier, '2026-09-30', 'pending');
        $foreign = $this->claim($this->foreignSupplier, '2026-10-01', 'pending');
        $counter = (object) ['count' => 0];
        DB::listen(function ($query) use ($counter): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains(strtolower($query->sql), 'user_preferences')) {
                $counter->count++;
            }
        });
        foreach (['purchasing', 'supplier'] as $portal) {
            $user = $portal === 'purchasing' ? $this->purchasing : $this->supplier;
            $this->preference($user, 'iso');
            foreach ([10, 25] as $perPage) {
                $counter->count = 0;
                $response = $this->grid($user, $portal, ['per_page' => $perPage])->assertOk();
                $this->assertLessThanOrEqual(1, $counter->count);
                if ($portal === 'supplier') {
                    $this->assertSame([$owned->getRouteKey()], array_column($response->json('data'), 'id'));
                    $this->assertStringNotContainsString($foreign->claim_number, $response->getContent());
                }
            }
        }
        for ($i = 0; $i < 5; $i++) {
            $this->claim($this->supplier, '2026-10-02', 'pending');
        }
        foreach (['purchasing', 'supplier'] as $portal) {
            $counter->count = 0;
            $user = $portal === 'purchasing' ? $this->purchasing : $this->supplier;
            $this->grid($user, $portal)->assertOk()->assertJsonPath('pagination.total', $portal === 'purchasing' ? 7 : 6);
            $this->assertLessThanOrEqual(1, $counter->count);
        }
    }

    public function test_local_supplier_and_unrelated_role_cannot_access_import_claim_presenters(): void
    {
        $local = User::factory()->create(['role' => 'supplier']);
        $local->supplierScopes()->delete();
        $local->supplierScopes()->create(['scope' => 'local']);
        $this->grid($local, 'supplier')->assertForbidden();
        $this->grid($this->supplier, 'purchasing')->assertForbidden();
    }

    public function test_action_needed_inspection_alias_actions_and_raw_response_are_unchanged(): void
    {
        // Compare the normal response contract without debug query timing/history diagnostics.
        config(['app.debug' => false]);
        // A resolved claim keeps this claim-needed PO eligible without an active claim.
        $claim = $this->claim($this->supplier, '2026-09-30', 'resolved');
        $request = function () {
            $this->app->forgetScopedInstances();

            return $this->actingAs($this->purchasing)
                ->getJson(route('purchasing.claims.action-needed.grid-data', ['page' => 1, 'per_page' => 25]))
                ->assertOk();
        };
        $this->preference($this->purchasing, 'system');
        $before = $request()->json();
        $this->assertSame(1, $before['pagination']['total']);
        $this->assertSame($claim->purchaseOrder->getRouteKey(), $before['data'][0]['id']);
        $this->assertNotSame('—', $before['data'][0]['cells']['inspection_date']['formatted']);
        // Gate 2 PUR-08 (Gate 1 RISK-04): claims.store refuses an inspection that already has a
        // claim, so the resolved claim's inspection is not offered as a Create Claim target.
        $this->assertStringNotContainsString(
            route('purchasing.claims.create', $claim->inspection, absolute: false),
            json_encode($before['data'][0]['actions'], JSON_THROW_ON_ERROR)
        );
        $this->preference($this->purchasing, 'iso');
        $after = $request()->json();
        $this->assertSame($before, $after);
    }

    private function grid(User $user, string $portal, array $extra = [])
    {
        $this->app->forgetScopedInstances();
        $parameters = $extra + ['page' => 1, 'per_page' => 25];
        $route = $portal === 'purchasing' ? 'purchasing.claims.history.grid-data' : 'supplier.claims.grid-data';

        return $this->actingAs($user)
            ->withSession(['supplier_context' => 'import'])
            ->getJson(route($route).'?'.http_build_query($parameters));
    }

    private function preference(User $user, string $preset): void
    {
        $defaults = config('user_preferences.defaults');
        unset($defaults['sidebar_revision']);
        $user->preference()->updateOrCreate([], [...$defaults, 'timezone' => 'Asia/Jakarta', 'date_format' => $preset]);
    }

    private function withoutDeadlineDisplay(array $row): array
    {
        unset($row['cells']['deadline']['formatted'], $row['cells']['deadline']['label']);

        return $row;
    }

    private function deadlineSlaSuffix(array $row): string
    {
        $label = (string) ($row['cells']['deadline']['label'] ?? '');
        $parts = explode(' · ', $label, 2);

        return $parts[1] ?? $label;
    }

    private function claim(User $supplier, ?string $deadline, string $status): MaterialClaim
    {
        $this->sequence++;
        $po = PurchaseOrder::create(['supplier_id' => $supplier->id, 'currency' => 'IDR', 'po_number' => 'PO-REG-CLAIM-'.$this->sequence, 'status' => 'claim_needed', 'created_by' => $this->purchasing->id]);
        $inspection = QcInspection::create(['po_id' => $po->id, 'inspected_by' => $this->purchasing->id, 'status' => 'ng', 'inspected_at' => '2026-09-28 23:35:00']);
        $claim = MaterialClaim::create(['inspection_id' => $inspection->id, 'po_id' => $po->id, 'supplier_id' => $supplier->id, 'submitted_by' => $this->purchasing->id, 'status' => $status, 'description' => 'Regional boundary claim', 'resolution_expected' => 'Replacement', 'deadline' => $deadline]);
        $claim->forceFill(['created_at' => now()->addSeconds($this->sequence)])->save();

        return $claim->fresh();
    }
}

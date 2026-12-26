<?php

namespace Tests\Feature\Procurement;

use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrBiddingEvent;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MaterialHsCodeMasterSeeder;

/**
 * Records for the quotation deadline tests. The clock is frozen on Monday
 * 2 November 2026 10:00 WIB (03:00 UTC), a plain working day.
 */
trait QuotationDeadlineFixtures
{
    use ProcurementFixtures;

    protected const NOW_UTC = '2026-11-02 03:00:00';

    protected function freezeClock(string $utc = self::NOW_UTC): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    protected function utc(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }

    /** An open requisition with an invited supplier and, unless null, a deadline (UTC). */
    protected function openRequisition(?string $deadlineUtc, string $status = 'submitted', bool $invite = true): PurchaseRequisition
    {
        $pr = $this->createRequisition([[]], $status);
        if ($deadlineUtc !== null) {
            $pr->forceFill(['quotation_deadline_at' => $this->utc($deadlineUtc)])->save();
        }
        if ($invite) {
            $pr->invitedSuppliers()->attach([$this->supplier->id => ['invited_at' => now()]]);
        }

        return $pr->fresh(['items']);
    }

    /** @return array<string, mixed> */
    protected function offerPayload(PurchaseRequisition $pr, string $action): array
    {
        return [
            'action' => $action,
            'currency' => 'USD',
            'estimated_delivery' => '2026-12-01',
            'payment_terms' => 'TT 30 Days',
            'validity_period' => '2026-12-31',
            'items' => $pr->items->map(fn (PrItem $item) => [
                'pr_item_id' => $item->id,
                'is_available' => '1',
                'available_qty' => $item->quantity_value,
                'offered_weight_per_unit' => 3,
                'price_per_kg' => '2.5',
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> Payload of the Purchasing PR form. */
    protected function prPayload(string $action, array $extra = []): array
    {
        $material = MaterialMaster::query()->where('material_code', 'S45C')->firstOrFail();

        return array_merge([
            'period_id' => $this->openPeriodId(),
            'action' => $action,
            'port_of_discharge' => 'TANJUNG_PRIOK',
            'incoterm' => 'CIF',
            'supplier_selection_present' => 1,
            'items' => [[
                'material_master_id' => $material->id,
                'hs_code' => '7209.16.00',
                'material_name' => 'Deadline Material',
                'quantity' => 2,
                'shape' => PrItem::SHAPE_FLAT,
                'thickness' => 5,
                'width' => 700,
                'length' => 2000,
                'weight_needed' => 150.5,
            ]],
        ], $extra);
    }

    protected function seedMaterials(): void
    {
        $this->seed(MaterialHsCodeMasterSeeder::class);
    }

    protected function openPeriodId(): int
    {
        return Period::query()->where('status', 'open')->value('id')
            ?? Period::create([
                'name' => 'Deadline Period', 'month' => 11, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id,
            ])->id;
    }

    protected function adminUser(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    /** @return list<string> */
    protected function eventsOf(PurchaseRequisition $pr): array
    {
        return PrBiddingEvent::query()->where('pr_id', $pr->id)->orderBy('id')->pluck('event')->all();
    }
}

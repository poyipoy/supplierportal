<?php

namespace Tests\Feature\Procurement;

use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\OfferVersionRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Sealed requisitions and quotations whose every value is an unmistakable
 * marker, so a test can search any response for it.
 */
trait SealedBiddingFixtures
{
    use QuotationDeadlineFixtures;

    /** Thursday 5 November 2026 17:00 WIB; the clock is frozen on Monday the 2nd. */
    protected const SEAL_DEADLINE = '2026-11-05 10:00:00';

    /** Frozen instant after the sealed deadline. */
    protected const AFTER_DEADLINE = '2026-11-06 03:00:00';

    protected const MARKERS = [
        1 => [
            'price' => '79193.5771', 'amounts' => ['91727.3519', '53871.6617'], 'weight' => '413.7793', 'thickness' => '37.7913',
            'terms' => 'ZZTERMS7Q1', 'note' => 'ZZNOTE7Q1', 'item_note' => 'ZZITEM7Q1', 'delivery' => '2027-03-19', 'validity' => '2027-04-27',
        ],
        2 => [
            'price' => '68377.2913', 'amounts' => ['84629.1733', '47317.8839'], 'weight' => '389.6173', 'thickness' => '29.3719',
            'terms' => 'ZZTERMS7Q2', 'note' => 'ZZNOTE7Q2', 'item_note' => 'ZZITEM7Q2', 'delivery' => '2027-03-23', 'validity' => '2027-04-29',
        ],
    ];

    protected function sealedRequisition(?string $deadlineUtc = self::SEAL_DEADLINE, string $status = 'submitted'): PurchaseRequisition
    {
        $pr = $this->createRequisition([[], []], $status === 'draft' || $deadlineUtc === null ? 'draft' : $status);
        $pr->forceFill([
            'is_sealed' => true,
            'quotation_deadline_at' => $deadlineUtc === null ? null : $this->utc($deadlineUtc),
            'status' => $status,
        ])->save();

        return $pr->fresh(['items']);
    }

    protected function markedSupplier(string $name): User
    {
        return User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => $name]);
    }

    protected function markedQuotation(PurchaseRequisition $pr, User $supplier, int $set = 1, string $status = Quotation::STATUS_SUBMITTED): Quotation
    {
        $marker = self::MARKERS[$set];
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => $status,
            'estimated_delivery' => $marker['delivery'],
            'payment_terms' => $marker['terms'],
            'validity_period' => $marker['validity'],
            'general_notes' => $marker['note'],
            'submitted_at' => now(),
        ]);

        foreach ($pr->items->values() as $index => $item) {
            /** @var PrItem $item */
            $quotation->items()->create([
                'pr_item_id' => $item->id,
                'is_available' => true,
                'price_per_kg' => $marker['price'],
                'amount' => $marker['amounts'][$index % 2],
                'available_qty' => 7,
                'available_thickness' => $marker['thickness'],
                'offered_weight_per_unit' => $marker['weight'],
                'notes' => $marker['item_note'],
            ]);
        }

        return $quotation->fresh(['items']);
    }

    /**
     * A marked quotation of the fixture supplier with a chat the supplier opened
     * and its offer snapshot, as the negotiation workspace would hold them.
     *
     * @return array{quotation: Quotation, thread: NegotiationThread, conversation: Conversation}
     */
    protected function negotiable(PurchaseRequisition $pr): array
    {
        $quotation = $this->markedQuotation($pr, $this->supplier);
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        $thread = DB::transaction(function () use ($pr, $quotation): NegotiationThread {
            PurchaseRequisition::whereKey($pr->id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get();

            return app(OfferVersionRecorder::class)->baselineForLockedQuotation(Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail());
        });
        $thread->update(['conversation_id' => $conversation->id]);

        return ['quotation' => $quotation, 'thread' => $thread->fresh(), 'conversation' => $conversation];
    }

    /**
     * Every way a screen could print the secrets of the given marker sets:
     * raw, rounded to 0-4 decimals in both separator styles, the IDR
     * conversion at 16,000, the line and quotation totals, dates and texts.
     *
     * @return list<string>
     */
    protected function markerStrings(int ...$sets): array
    {
        $strings = [];
        foreach ($sets ?: [1, 2] as $set) {
            $marker = self::MARKERS[$set];
            $total = bcadd($marker['amounts'][0], $marker['amounts'][1], 4);
            $numbers = [$marker['price'], ...$marker['amounts'], $total, $marker['weight'], $marker['thickness']];
            foreach ([$marker['price'], ...$marker['amounts'], $total] as $money) {
                $numbers[] = bcmul($money, '16000', 4);
            }
            foreach ($numbers as $number) {
                $strings = [...$strings, ...$this->numberVariants($number)];
            }
            foreach ([$marker['delivery'], $marker['validity']] as $date) {
                $at = new \DateTimeImmutable($date);
                $strings = [...$strings, $date, $at->format('d M Y'), $at->format('d/m/Y'), $at->format('d F Y'), $at->format('M d, Y'), $at->format('d-m-Y')];
            }
            $strings = [...$strings, $marker['terms'], $marker['note'], $marker['item_note']];
        }

        return array_values(array_unique($strings));
    }

    /** @return list<string> */
    private function numberVariants(string $number): array
    {
        $variants = [$number, rtrim(rtrim($number, '0'), '.')];
        foreach ([0, 1, 2, 3, 4] as $decimals) {
            $value = (float) $number;
            $variants[] = number_format($value, $decimals, '.', ',');
            $variants[] = number_format($value, $decimals, ',', '.');
            $variants[] = number_format($value, $decimals, '.', '');
            $variants[] = number_format($value, $decimals, ',', '');
        }

        // Short roundings ("414", "29") occur in any page by chance.
        return array_values(array_unique(array_filter($variants, static fn (string $variant): bool => strlen((string) preg_replace('/\D/', '', $variant)) >= 5)));
    }

    /**
     * The markers found in a response body or file text.
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    protected function markersIn(string $content, array $markers): array
    {
        $content = preg_replace('/(nonce="[^"]*"|name="csrf-token" content="[^"]*"|name="_token" value="[^"]*")/', '', $content) ?? $content;
        $content = str_replace(['\\/', '\\u0026'], ['/', '&'], html_entity_decode($content, ENT_QUOTES | ENT_HTML5));

        return array_values(array_filter($markers, static function (string $marker) use ($content): bool {
            if (! str_contains($content, $marker)) {
                return false;
            }

            return preg_match('/(?<![A-Za-z0-9_])'.preg_quote($marker, '/').'(?![A-Za-z0-9_])/', $content) === 1;
        }));
    }
}

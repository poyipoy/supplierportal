<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\QuotationStatus;
use App\Exceptions\Negotiation\NegotiationDecisionRefused;
use App\Exceptions\Negotiation\OfferVersionConflictException;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\Message;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Services\Procurement\QuotationStateEngine;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Negotiation\CanonicalOfferPayload;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Procurement\SealedOffers;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Counter-offers (T02, T03, T14) and the supplier's answer (T04, T15).
 *
 * A counter is a BUYER version only: quotation_items keep the supplier's
 * numbers until the supplier accepts. Every action follows §5.7: lock PR →
 * PR items → quotation → thread → conversation, replay lookup, authorize,
 * expiry, version check, then one version, one message and one audit event.
 */
class NegotiationOfferService
{
    private const SCALE = 4;

    public function __construct(
        private readonly OfferVersionRecorder $versions,
        private readonly NegotiationStateEngine $states,
        private readonly QuotationStateEngine $quotations,
        private readonly NegotiationAuditRecorder $audit,
        private readonly NegotiationReplayGuard $replays,
        private readonly NegotiationDecisionService $decisions,
    ) {}

    /**
     * @param  array{response_due_date?: ?string, note?: ?string, currency?: ?string, terms?: array<string, mixed>, lines?: list<array<string, mixed>>}  $data
     * @return array{thread: NegotiationThread, message_id: ?int, replayed: bool}
     */
    public function counter(NegotiationThread $negotiation, Request $request, array $data): array
    {
        $expected = NegotiationDecisionService::expectedVersion($request);
        $actor = $request->user();
        abort_unless($actor?->isAuthenticationEligible() && $actor->role === 'purchasing', 403);
        $context = AuditContext::fromRequest($request);

        return $this->run($request, function (?UniqueConstraintViolationException $duplicate) use ($negotiation, $request, $data, $expected, $actor, $context): array {
            ['pr' => $pr, 'items' => $prItems, 'quotation' => $quotation, 'thread' => $thread, 'chat' => $chat] = $this->lock($negotiation);
            if ($chat !== null) {
                Gate::forUser($actor)->authorize('decide', $thread);
            }
            if ($replay = $this->replay($request, $duplicate, $actor, $thread)) {
                return $replay;
            }

            if ($pr->isCancelled()) {
                $this->refuse('purchasing.copy.pr_cancelled_action_blocked', 'negotiation_locked');
            }
            SealedOffers::assertOpened($pr);
            if ($thread->current_offer_version !== $expected) {
                throw new OfferVersionConflictException($thread);
            }
            if ($pr->status === 'completed') {
                $this->refuse('purchasing.copy.the_pr_is_completed_a_quotation_revision_cannot_be_requested');
            }
            if ($quotation->isReferencedByAwardOrPurchaseOrder()) {
                if (! $quotation->canRequestValidityUpdateForExpiredAward()) {
                    $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
                }
                $this->decisions->releaseExpiredAwards($quotation, $actor);
            }
            $status = $thread->effectiveStatus();
            if (! $status->canTransitionTo(NegotiationStatus::COUNTERED)) {
                $this->refuse('negotiation.errors.invalid_transition');
            }
            if ($quotation->status !== Quotation::STATUS_REVISION_REQUESTED && ! $quotation->canRequestRevision()) {
                $this->refuse('purchasing.copy.a_revision_can_only_be_requested_for_submitted_or_unavailable_quotations_that_have_not_been_used_to');
            }

            $current = $thread->versions()->where('offer_version', $thread->current_offer_version)->with('lines')->firstOrFail();
            $base = $current->party === 'SUPPLIER'
                ? $current
                : $thread->versions()->where('party', 'SUPPLIER')->orderByDesc('offer_version')->with('lines')->firstOrFail();
            $replacing = $current->party === 'BUYER' && $current->kind === 'counter';

            $counter = $this->buildCounter($base, $prItems, $data);
            if (hash_equals($base->content_hash, $counter['content_hash'])
                || ($replacing && hash_equals($current->content_hash, $counter['content_hash']))) {
                $this->refuse('negotiation_flow.errors.counter_unchanged', 'counter_unchanged');
            }

            $version = $thread->versions()->create([
                ...$counter['attributes'],
                'offer_version' => $thread->current_offer_version + 1,
                'party' => 'BUYER',
                'kind' => 'counter',
                'basis_offer_version' => $thread->current_offer_version,
                'note' => $data['note'] ?? null,
                'created_by' => $actor->id,
                'created_by_name' => $actor->name,
            ]);
            $version->lines()->createMany($counter['lines']);
            $thread->update(['current_offer_version' => $version->offer_version]);

            if ($quotation->status !== Quotation::STATUS_REVISION_REQUESTED) {
                $this->quotations->transition($quotation, QuotationStatus::REVISION_REQUESTED, $actor, metadata: ['attributes' => [
                    'reviewed_at' => BusinessTime::toStorage(BusinessTime::now()),
                    'reviewed_by' => $actor->id,
                    'reviewer_notes' => $data['note'] ?? null,
                ]]);
            }
            $thread = $this->states->transition($thread, NegotiationStatus::COUNTERED, [
                'response_due_date' => $counter['response_due_date'],
            ]);

            if ($chat === null) {
                $chat = Conversation::query()->lockForUpdate()->firstOrCreate([
                    'conversable_type' => $pr->getMorphClass(),
                    'conversable_id' => $pr->id,
                    'purchasing_user_id' => $actor->id,
                    'supplier_user_id' => $quotation->supplier_id,
                ]);
                Gate::forUser($actor)->authorize('decide', $chat);
                if (NegotiationThread::where('conversation_id', $chat->id)->where('id', '!=', $thread->id)->exists()) {
                    $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
                }
            }
            if ($thread->conversation_id === null) {
                $thread->update(['conversation_id' => $chat->id]);
            }
            $message = $chat->messages()->create([
                'sender_id' => $actor->id,
                'body' => __($replacing ? 'negotiation_flow.counter_replaced' : 'negotiation_flow.counter_sent', [
                    'version' => $version->offer_version,
                    'date' => $counter['response_due_date'],
                ]),
                'type' => 'counter',
                'negotiation_offer_version_id' => $version->id,
            ]);
            $chat->forceFill(['status' => Conversation::STATUS_WAITING_SUPPLIER, 'resolved_at' => null])->save();

            $event = $this->audit->record(
                $thread,
                $replacing ? 'counter_replaced' : 'counter_sent',
                $actor,
                $context,
                payload: [...$version->auditPayload(), 'message_id' => $message->id],
                offerVersion: $version->offer_version,
                idempotencyKey: RequireIdempotencyKey::keyFrom($request),
                requestFingerprint: RequireIdempotencyKey::fingerprintFrom($request),
            );
            // Relay hook (Gemini): enqueue one relay for this business action here, inside the transaction.
            RelayNegotiationEvent::enqueueForAudit($event, message: $message, conversation: $chat, actor: $actor);

            return ['thread' => $thread->fresh(), 'message_id' => $message->id, 'replayed' => false];
        });
    }

    /**
     * @param  array{response: string, note?: ?string}  $data
     * @return array{thread: NegotiationThread, message_id: ?int, replayed: bool}
     */
    public function respond(NegotiationThread $negotiation, Request $request, array $data): array
    {
        $expected = NegotiationDecisionService::expectedVersion($request);
        $actor = $request->user();
        abort_unless($actor?->isAuthenticationEligible() && $actor->role === 'supplier', 403);
        $accept = $data['response'] === 'accept_counter';
        $context = AuditContext::fromRequest($request);

        return $this->run($request, function (?UniqueConstraintViolationException $duplicate) use ($negotiation, $request, $data, $expected, $actor, $accept, $context): array {
            ['pr' => $pr, 'quotation' => $quotation, 'thread' => $thread] = $this->lock($negotiation);
            Gate::forUser($actor)->authorize('respond', $thread);
            if ($replay = $this->replay($request, $duplicate, $actor, $thread)) {
                return $replay;
            }

            if ($pr->isCancelled() || $quotation->isReferencedByAwardOrPurchaseOrder()) {
                $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
            }
            if ($thread->current_offer_version !== $expected) {
                throw new OfferVersionConflictException($thread);
            }
            $status = $thread->effectiveStatus();
            $current = $thread->versions()->where('offer_version', $thread->current_offer_version)->with('lines')->firstOrFail();
            $openCounter = $current->party === 'BUYER' && $current->kind === 'counter';
            if ($quotation->status !== Quotation::STATUS_REVISION_REQUESTED
                || ! in_array($status, [NegotiationStatus::COUNTERED, NegotiationStatus::EXPIRED], true)
                || ($accept && ! $openCounter)) {
                $this->refuse('negotiation_flow.errors.no_open_counter', 'invalid_transition');
            }
            if ($accept && $status === NegotiationStatus::EXPIRED) {
                $this->refuse('negotiation_flow.errors.counter_due_passed', 'counter_due_passed');
            }

            $validity = $accept ? $current->validity_period : $quotation->validity_period;
            if ($validity === null || $validity->toDateString() < BusinessTime::today()->toDateString()) {
                $this->refuse('negotiation_flow.errors.response_validity_past', 'response_validity_past');
            }
            $rate = ExchangeRate::latestRate($quotation->currency);
            if ($rate === null) {
                throw new NegotiationDecisionRefused(__('supplier.errors.rate_missing', ['currency' => $quotation->currency]), 'rate_missing');
            }

            $this->rewriteItems($quotation, $accept ? $current->lines->keyBy('pr_item_id') : collect());
            $header = ['exchange_rate_id' => $rate->id, 'submitted_at' => now()];
            if ($accept) {
                $header += [
                    'payment_terms' => $current->payment_terms,
                    'estimated_delivery' => $current->estimated_delivery?->toDateString(),
                    'validity_period' => $current->validity_period?->toDateString(),
                ];
            }
            $quotation = $this->quotations->transition($quotation, QuotationStatus::SUBMITTED, $actor, metadata: ['attributes' => $header]);
            $quotation->revisionDraft()->delete();

            $recorded = $this->versions->recordSupplierResponse(
                $quotation->setRelation('purchaseRequisition', $pr),
                $accept ? 'counter_accepted' : 'offer_held',
                $current->offer_version,
                $actor,
                $context,
                $data['note'] ?? null,
                RequireIdempotencyKey::keyFrom($request),
                RequireIdempotencyKey::fingerprintFrom($request),
            );
            // Relay: enqueued once by OfferVersionRecorder::recordSupplierResponse(); no second enqueue here.
            $message = $recorded['message'];

            return ['thread' => $thread->fresh(), 'message_id' => $message?->id, 'replayed' => false];
        });
    }

    /**
     * @return array{pr: PurchaseRequisition, items: Collection<int, PrItem>, quotation: Quotation, thread: NegotiationThread, chat: ?Conversation}
     */
    private function lock(NegotiationThread $negotiation): array
    {
        $pr = PurchaseRequisition::whereKey($negotiation->pr_id)->lockForUpdate()->firstOrFail();
        $items = PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $quotation = Quotation::whereKey($negotiation->quotation_id)->where('pr_id', $pr->id)->lockForUpdate()->firstOrFail();
        $quotation->setRelation('purchaseRequisition', $pr);
        $thread = NegotiationThread::whereKey($negotiation->id)->lockForUpdate()->firstOrFail();
        $chat = $thread->conversation_id === null
            ? null
            : Conversation::whereKey($thread->conversation_id)->lockForUpdate()->firstOrFail();
        $thread->setRelation('conversation', $chat);

        return compact('pr', 'items', 'quotation', 'thread', 'chat');
    }

    /**
     * @param  Collection<int, PrItem>  $prItems
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, content_hash: string, response_due_date: string}
     */
    private function buildCounter(NegotiationOfferVersion $base, Collection $prItems, array $data): array
    {
        if (isset($data['currency']) && strtoupper((string) $data['currency']) !== strtoupper($base->currency)) {
            $this->refuse('negotiation_flow.errors.counter_currency', 'invalid_counter');
        }

        $lines = $base->lines->keyBy('pr_item_id')->map(fn ($line): array => [
            'pr_item_id' => (int) $line->pr_item_id,
            'material_name' => $line->material_name,
            'shape' => $line->shape,
            'requested_qty' => (int) $line->requested_qty,
            'is_available' => (bool) $line->is_available,
            'qty' => $line->qty,
            'price_per_kg' => $line->price_per_kg,
            'weight_per_unit' => $line->weight_per_unit,
            'total_weight_kg' => $line->total_weight_kg,
            'amount' => Money::normalize($line->amount, self::SCALE),
            'dimensions' => $line->dimensions,
            'notes' => $line->notes,
        ]);

        foreach ($data['lines'] ?? [] as $change) {
            $id = (int) ($change['pr_item_id'] ?? 0);
            $line = $lines->get($id);
            $prItem = $prItems->get($id);
            if ($line === null || $prItem === null || ! $line['is_available']) {
                $this->refuse('negotiation_flow.errors.counter_item', 'invalid_counter');
            }

            $qty = array_key_exists('qty', $change) && $change['qty'] !== null ? (int) $change['qty'] : $line['qty'];
            if ($qty !== null && ($qty < 1 || $qty > (int) $prItem->quantity_value)) {
                $this->refuse('negotiation_flow.errors.counter_qty', 'invalid_counter');
            }
            if ($line['weight_per_unit'] === null && $qty !== $line['qty']) {
                $this->refuse('negotiation_flow.errors.counter_legacy_qty', 'invalid_counter');
            }
            $price = array_key_exists('price_per_kg', $change) && $change['price_per_kg'] !== null
                ? Money::normalize($change['price_per_kg'], self::SCALE)
                : $line['price_per_kg'];

            [$amount, $totalWeight] = self::lineAmount($prItem, $line['weight_per_unit'], $qty, $price, $line['total_weight_kg']);
            $lines->put($id, [...$line, 'qty' => $qty, 'price_per_kg' => $price, 'amount' => $amount, 'total_weight_kg' => $totalWeight]);
        }

        $terms = $data['terms'] ?? [];
        $attributes = [
            'currency' => $base->currency,
            'exchange_rate_id' => $base->exchange_rate_id,
            'payment_terms' => array_key_exists('payment_terms', $terms) ? $terms['payment_terms'] : $base->payment_terms,
            'estimated_delivery' => array_key_exists('estimated_delivery', $terms) ? $terms['estimated_delivery'] : $base->estimated_delivery?->toDateString(),
            'validity_period' => array_key_exists('validity_period', $terms) ? $terms['validity_period'] : $base->validity_period?->toDateString(),
        ];
        $lines = $lines->sortKeys()->values()->all();
        $hash = CanonicalOfferPayload::hashArray([...$attributes, 'lines' => $lines]);

        $due = $data['response_due_date'] ?? BusinessTime::today()->addDays(NegotiationFeatures::defaultResponseDays())->toDateString();
        if ($due <= BusinessTime::today()->toDateString()) {
            $this->refuse('negotiation_flow.errors.counter_due_date', 'invalid_counter');
        }
        if ($attributes['validity_period'] === null || $attributes['validity_period'] < $due) {
            $this->refuse('negotiation_flow.errors.counter_validity', 'invalid_counter');
        }

        $total = Money::sum(array_column($lines, 'amount'), self::SCALE);
        $rate = $base->rate_to_idr;

        return [
            'attributes' => [
                ...$attributes,
                'rate_to_idr' => $rate,
                'response_due_date' => $due,
                'total_amount' => $total,
                'total_amount_idr' => $rate === null ? null : Money::multiply($total, $rate, self::SCALE),
                'content_hash' => $hash,
            ],
            'lines' => $lines,
            'content_hash' => $hash,
            'response_due_date' => $due,
        ];
    }

    /**
     * One amount rule for the counter version and for the quotation row written
     * on accept_counter, so the accepted offer equals the counter exactly.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function lineAmount(PrItem $prItem, ?string $weightPerUnit, ?int $qty, ?string $price, ?string $fallbackWeight = null): array
    {
        if ($weightPerUnit === null) {
            // Legacy row without an offered weight: same path as QuotationItem::resolved_amount.
            return [Money::normalize(QuotationItem::calculateRequestedAmount($prItem, $price) ?? 0, self::SCALE), $fallbackWeight];
        }

        $totalWeight = Money::multiply((int) $qty, $weightPerUnit, self::SCALE);

        return [Money::normalize(QuotationItem::calculateOfferAmount($totalWeight, $price), self::SCALE), $totalWeight];
    }

    /**
     * Replaces every quotation item with a copy so quotation_item_id changes,
     * moves its attachments (MTC history) and applies the counter numbers.
     *
     * @param  Collection<int, mixed>  $counterLines
     */
    private function rewriteItems(Quotation $quotation, Collection $counterLines): void
    {
        $morph = (new QuotationItem)->getMorphClass();
        foreach ($quotation->items()->orderBy('id')->lockForUpdate()->get() as $item) {
            $copy = $item->replicate();
            $line = $counterLines->get($item->pr_item_id);
            if ($line !== null && $item->is_available) {
                $copy->price_per_kg = $line->price_per_kg;
                if ($line->weight_per_unit !== null) {
                    $copy->available_qty = $line->qty;
                }
                $copy->amount = $line->amount;
            }

            QuotationItem::whereKey($item->id)->delete();
            $copy->save();
            Attachment::where('attachable_type', $morph)->where('attachable_id', $item->id)
                ->update(['attachable_id' => $copy->id]);
        }
        $quotation->unsetRelation('items');
    }

    private function run(Request $request, Closure $operation): array
    {
        try {
            return DB::transaction(fn () => $operation(null), 3);
        } catch (UniqueConstraintViolationException $exception) {
            if (RequireIdempotencyKey::keyFrom($request) === null) {
                throw $exception;
            }

            return DB::transaction(fn () => $operation($exception), 3);
        }
    }

    private function replay(Request $request, ?UniqueConstraintViolationException $duplicate, User $actor, NegotiationThread $thread): ?array
    {
        $key = RequireIdempotencyKey::keyFrom($request);
        $fingerprint = RequireIdempotencyKey::fingerprintFrom($request);
        if ($key === null || $fingerprint === null) {
            return null;
        }

        $event = $duplicate === null
            ? $this->replays->find($actor->id, $key, $fingerprint)
            : $this->replays->resolveUniqueViolation($duplicate, $actor->id, $key, $fingerprint);
        if ($event === null) {
            return null;
        }
        abort_unless((int) $event->negotiation_thread_id === (int) $thread->id, 404);

        return ['thread' => $thread, 'message_id' => $event->payload['message_id'] ?? null, 'replayed' => true];
    }

    private function refuse(string $message, string $code = 'invalid_transition'): never
    {
        throw new NegotiationDecisionRefused(__($message), $code);
    }
}

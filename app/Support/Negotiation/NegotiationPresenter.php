<?php

namespace App\Support\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\StatusHelper;
use Illuminate\Support\Facades\Gate;

final class NegotiationPresenter
{
    public static function purchaseOrderOfferBases(PurchaseOrder $po, User $actor): array
    {
        $ids = $po->quotations->pluck('pivot.negotiation_offer_version_id')->filter()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $versions = NegotiationOfferVersion::query()->whereIn('id', $ids)->with('thread.conversation')->get()->keyBy('id');
        $prefix = $actor->isSupplier() ? 'supplier' : 'purchasing';
        $bases = [];
        foreach ($po->quotations as $quotation) {
            $version = $versions->get($quotation->pivot->negotiation_offer_version_id);
            if (! $version) {
                continue;
            }
            $chat = $version->thread?->conversation;
            $url = $chat && $actor->can('view', $chat)
                ? route($prefix.'.conversations.show', $chat)
                : route($prefix.'.quotations.show', $quotation);
            $bases[] = ['version' => $version->offer_version, 'url' => $url, 'pr_number' => $quotation->purchaseRequisition?->pr_number ?? '-'];
        }

        return $bases;
    }

    public static function state(NegotiationThread $thread, User $actor): array
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $thread);
        if ($thread->quotation?->isSealedFor($actor)) {
            return self::sealedState($thread);
        }
        $state = NegotiationDecisionState::make($thread);
        $status = $thread->effectiveStatus();
        $canDecide = $gate->allows('decide', $thread);
        foreach (['request_revision', 'accept', 'reject'] as $action) {
            $state['permissions'][$action] = $canDecide && $state['permissions'][$action];
        }
        $state['permissions']['counter'] = $canDecide && NegotiationFeatures::counterOfferEnabled()
            && ($state['lock_reason'] === null || $state['permissions']['request_revision'])
            && $status->canTransitionTo(NegotiationStatus::COUNTERED)
            && $thread->purchaseRequisition?->status !== 'completed'
            && ($thread->quotation->status === Quotation::STATUS_REVISION_REQUESTED
                || $thread->quotation->canRequestRevision()
                || $thread->quotation->canRequestValidityUpdateForExpiredAward());
        $state['permissions']['respond'] = NegotiationFeatures::counterOfferEnabled() && $gate->allows('respond', $thread)
            && $state['lock_reason'] === null && $thread->quotation->status === Quotation::STATUS_REVISION_REQUESTED
            && $status->canTransitionTo(NegotiationStatus::SUBMITTED);
        $state['status_label'] = StatusHelper::negotiationLabel($status);
        $state['status_tone'] = StatusHelper::negotiationTone($status);
        if ($state['current']) {
            $formatter = app(RegionalDisplayFormatter::class);
            foreach (['total_amount', 'total_amount_idr'] as $field) {
                $state['current'][$field.'_display'] = $state['current'][$field] === null ? null : $formatter->groupedDecimal($state['current'][$field]);
            }
            foreach (['estimated_delivery', 'validity_period'] as $field) {
                $state['current'][$field.'_display'] = $formatter->date($state['current'][$field]);
            }
        }
        if ($actor->isSupplier()) {
            unset($state['permissions']['note_internal'], $state['permissions']['approve']);
            $state['permissions']['accept_counter'] = $state['permissions']['respond']
                && $status === NegotiationStatus::COUNTERED && ($state['current']['party'] ?? null) === 'BUYER'
                && ($state['current']['kind'] ?? null) === 'counter';
            $state['permissions']['hold_offer'] = $state['permissions']['respond'];
            if ($status === NegotiationStatus::PENDING_APPROVAL) {
                $state['status_label'] = __('negotiation.buyer_reviewing');
            }
        } else {
            $state['permissions']['note_internal'] = $thread->conversation !== null && $gate->allows('noteInternal', $thread->conversation);
            $pending = $status === NegotiationStatus::PENDING_APPROVAL && $state['lock_reason'] === null;
            $state['permissions']['approve'] = $pending && $gate->allows('approve', $thread);
            $state['permissions']['return'] = $state['permissions']['approve'];
            $state['permissions']['withdraw'] = $pending && (int) $thread->approval_requested_by === (int) $actor->id;
        }

        return $state;
    }

    /** Nothing from the offer, and no action on it, until Purchasing opens the offers. */
    private static function sealedState(NegotiationThread $thread): array
    {
        return [
            'id' => $thread->getRouteKey(),
            'status' => NegotiationStatus::SUBMITTED->value,
            'turn' => NegotiationStatus::SUBMITTED->turn($thread->turn)->value,
            'offer_version' => null,
            'agreed_offer_version' => null,
            'response_due_date' => null,
            'validity_until' => null,
            'lock_reason' => null,
            'current' => null,
            'permissions' => array_fill_keys([
                'counter', 'request_revision', 'respond', 'accept', 'reject',
                'approve', 'return', 'withdraw', 'note_internal',
            ], false),
            'status_label' => __('purchasing.sealed.status'),
            'status_tone' => 'neutral',
        ];
    }

    /**
     * @return array{id: string, name: string, side: string, role: string, can_decide: bool, joined_at: ?string, joined_at_display: ?string}
     */
    public static function formatParticipant(ConversationParticipant $participant): array
    {
        return [
            'id' => $participant->getRouteKey(),
            'name' => $participant->user?->name ?? '-',
            'side' => $participant->side,
            'role' => $participant->role,
            'can_decide' => (bool) $participant->can_decide,
            'joined_at' => $participant->joined_at?->toIso8601String(),
            'joined_at_display' => $participant->joined_at ? BusinessTime::format($participant->joined_at) : null,
        ];
    }

    /**
     * @return list<array{id: string, name: string, side: string, role: string, can_decide: bool, joined_at: ?string, joined_at_display: ?string}>
     */
    public static function participants(Conversation $conversation): array
    {
        return $conversation->participants()
            ->whereNull('removed_at')
            ->with('user')
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ConversationParticipant $participant): array => self::formatParticipant($participant))
            ->values()
            ->all();
    }

    public static function version(NegotiationOfferVersion $version, User $actor): array
    {
        $data = $version->only(['offer_version', 'party', 'kind', 'basis_offer_version', 'currency', 'payment_terms', 'note', 'total_amount', 'total_amount_idr', 'content_hash']);
        foreach (['estimated_delivery', 'validity_period', 'response_due_date'] as $field) {
            $data[$field] = $version->{$field}?->toDateString();
        }
        $data['created_at'] = $version->created_at?->toIso8601String();
        $data['created_by_name'] = $version->created_by_name;
        $data['lines'] = $version->lines->map(fn ($line) => $line->only(['pr_item_id', 'material_name', 'shape', 'requested_qty', 'is_available', 'qty', 'price_per_kg', 'weight_per_unit', 'total_weight_kg', 'amount', 'dimensions', 'notes']))->values();

        return $data;
    }
}

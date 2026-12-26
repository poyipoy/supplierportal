<?php

namespace App\Services\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes one history row. Call it inside the transaction that changes the
 * document: a status change that cannot be recorded must not happen.
 */
class DocumentTimelineRecorder
{
    public function record(
        string $subjectType,
        Model $subject,
        string $event,
        ?string $from,
        ?string $to,
        ?User $actor = null,
        ?string $reason = null,
        bool $reasonForSupplier = false,
    ): DocumentTimelineEvent {
        // Jobs and commands have no route, so whoever the guard still remembers is not the actor.
        $actor ??= request()->route() !== null ? auth()->user() : null;
        $reason = $reason !== null && trim($reason) !== '' ? $reason : null;

        $context = array_filter([
            // Kept with the row so a deleted or reassigned user still reads as the same role.
            'actor_role' => $actor?->role,
            'reason_for_supplier' => $reasonForSupplier && $reason !== null,
        ]);

        return DocumentTimelineEvent::create([
            'subject_type' => $subjectType,
            'subject_id' => $subject->getKey(),
            'event' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor?->id,
            'reason' => $reason,
            'context' => $context === [] ? null : $context,
            'occurred_at' => now(),
        ]);
    }

    public function created(string $subjectType, Model $subject, ?User $actor = null): DocumentTimelineEvent
    {
        $status = $subject->getAttribute('status');

        return $this->record(
            $subjectType,
            $subject,
            DocumentTimelineEvent::CREATED,
            null,
            $status instanceof \BackedEnum ? $status->value : (string) $status,
            $actor,
        );
    }
}

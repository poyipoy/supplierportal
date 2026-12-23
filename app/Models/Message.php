<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Message extends Model
{
    protected $touches = ['conversation'];

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'body',
        'read_at',
        'type',
        'negotiation_offer_version_id',
        'visibility',
        'client_message_id',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function scopeVisibleTo($query, ?User $user)
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('conversation', fn ($q) => $q->forUser($user))
            ->when($user->role !== 'purchasing', fn ($q) => $q->where('messages.visibility', 'external'));
    }

    public function scopeUnreadFor($query, User $user)
    {
        return $query->visibleTo($user)->where('messages.sender_id', '!=', $user->id)
            ->whereRaw('messages.id > COALESCE((SELECT p.last_read_message_id FROM conversation_participants p WHERE p.conversation_id = messages.conversation_id AND p.user_id = ? AND p.removed_at IS NULL), 0)', [$user->id]);
    }

    public function getTouchedRelations()
    {
        return $this->visibility === 'internal' ? [] : parent::getTouchedRelations();
    }

    // ─── Relationships ───

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

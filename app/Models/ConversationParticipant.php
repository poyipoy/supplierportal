<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationParticipant extends Model
{
    use HasHashids;

    public $timestamps = false;

    protected $fillable = ['conversation_id', 'user_id', 'side', 'role', 'can_decide', 'last_read_message_id', 'added_by', 'joined_at', 'removed_at'];

    protected function casts(): array
    {
        return [
            'can_decide' => 'boolean',
            'last_read_message_id' => 'integer',
            'joined_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}

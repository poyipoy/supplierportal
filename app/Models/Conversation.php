<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

class Conversation extends Model
{
    use HasFactory, HasHashids;

    public const STATUS_OPEN = 'open';

    public const STATUS_WAITING_SUPPLIER = 'waiting_supplier';

    public const STATUS_WAITING_PURCHASING = 'waiting_purchasing';

    public const STATUS_RESOLVED = 'resolved';

    protected $fillable = [
        'conversable_type',
        'conversable_id',
        'purchasing_user_id',
        'supplier_user_id',
        'status',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Conversation $conversation): void {
            ConversationParticipant::insert([
                ['conversation_id' => $conversation->id, 'user_id' => $conversation->purchasing_user_id, 'side' => 'BUYER', 'role' => 'OWNER', 'can_decide' => true],
                ['conversation_id' => $conversation->id, 'user_id' => $conversation->supplier_user_id, 'side' => 'SUPPLIER', 'role' => 'OWNER', 'can_decide' => false],
            ]);
        });
    }

    public function negotiationThread(): HasOne
    {
        return $this->hasOne(NegotiationThread::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function activeParticipant(User $user): ?ConversationParticipant
    {
        if (! $user->isAuthenticationEligible() || (! $user->isImportEligible() && $user->role !== 'purchasing')) {
            return null;
        }
        if ($user->isSupplier() && (int) $this->supplier_user_id !== (int) $user->id) {
            return null;
        }

        $side = $user->isSupplier() ? 'SUPPLIER' : 'BUYER';
        if ($this->relationLoaded('participants')) {
            return $this->participants->first(static fn (ConversationParticipant $participant): bool => (int) $participant->user_id === (int) $user->id
                && $participant->side === $side
                && $participant->removed_at === null);
        }

        return $this->participants()->where('user_id', $user->id)
            ->where('side', $side)->whereNull('removed_at')->first();
    }

    // ─── Relationships ───

    /**
     * Polymorphic: bisa PR atau PO.
     */
    public function conversable(): MorphTo
    {
        return $this->morphTo();
    }

    public function purchasingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchasing_user_id');
    }

    public function supplierUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at', 'asc');
    }

    public const MESSAGE_PAGE_SIZE = 50;

    /**
     * Load the newest page of messages (oldest first, with sender and
     * attachments) into the `messages` relation. Returns whether older
     * messages exist. Pages are keyed by id, which follows insertion order.
     */
    public function loadRecentMessages(int $limit = self::MESSAGE_PAGE_SIZE): bool
    {
        [$page, $hasMore] = $this->messagePage(null, $limit);
        $this->setRelation('messages', $page);

        return $hasMore;
    }

    /**
     * The page of messages directly before $beforeId, oldest first.
     *
     * @return array{0: Collection, 1: bool}
     */
    public function messagesBefore(int $beforeId, int $limit = self::MESSAGE_PAGE_SIZE): array
    {
        return $this->messagePage($beforeId, $limit);
    }

    private function messagePage(?int $beforeId, int $limit): array
    {
        $page = $this->messages()->visibleTo(auth()->user())->reorder()->with(['sender', 'attachments'])
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            ->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $page->count() > $limit;

        return [$page->take($limit)->reverse()->values(), $hasMore];
    }

    // ─── Scopes ───

    /**
     * Filter conversation yang bisa diakses oleh user tertentu.
     */
    public function scopeForUser($query, $userId)
    {
        $user = $userId instanceof User ? $userId : (auth()->id() == $userId ? auth()->user() : User::find($userId));
        if (! $user || ! $user->isAuthenticationEligible() || (! $user->isImportEligible() && $user->role !== 'purchasing')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)
            ->where('side', $user->isSupplier() ? 'SUPPLIER' : 'BUYER')->whereNull('removed_at'))
            ->when($user->isSupplier(), fn ($q) => $q->where('supplier_user_id', $user->id));
    }

    // ─── Helpers ───

    /**
     * Cek apakah user adalah member dari conversation ini.
     */
    public function isMember($userId): bool
    {
        $user = $userId instanceof User ? $userId : (auth()->id() == $userId ? auth()->user() : User::find($userId));

        return $user !== null && $this->activeParticipant($user) !== null;
    }

    /**
     * Dapatkan partner (lawan bicara) dari sudut pandang user tertentu.
     */
    public function getPartner($userId): ?User
    {
        if ($this->supplier_user_id != $userId) {
            return $this->supplierUser;
        }

        return $this->purchasingUser;
    }

    public function markWaitingForPartner(User $sender): void
    {
        if ($sender->role === 'purchasing') {
            $this->forceFill([
                'status' => self::STATUS_WAITING_SUPPLIER,
                'resolved_at' => null,
            ])->save();

            return;
        }

        if ($sender->id === $this->supplier_user_id) {
            $this->forceFill([
                'status' => self::STATUS_WAITING_PURCHASING,
                'resolved_at' => null,
            ])->save();
        }
    }

    public function markResolved(): void
    {
        $this->forceFill([
            'status' => self::STATUS_RESOLVED,
            'resolved_at' => now(),
        ])->save();
    }

    public function statusLabelFor(User $viewer): string
    {
        return match ($this->status) {
            self::STATUS_WAITING_SUPPLIER => $viewer->id === $this->supplier_user_id
                ? __('purchasing.copy.needs_reply')
                : __('purchasing.copy.waiting_for_supplier'),
            self::STATUS_WAITING_PURCHASING => $viewer->role === 'purchasing'
                ? __('purchasing.copy.needs_reply')
                : __('purchasing.copy.waiting_for_purchasing'),
            self::STATUS_RESOLVED => __('purchasing.copy.completed'),
            default => __('purchasing.copy.active'),
        };
    }

    public function statusBadgeClassFor(User $viewer): string
    {
        if ($this->status === self::STATUS_RESOLVED) {
            return 'bg-success';
        }

        if (
            ($this->status === self::STATUS_WAITING_SUPPLIER && $viewer->id === $this->supplier_user_id)
            || ($this->status === self::STATUS_WAITING_PURCHASING && $viewer->role === 'purchasing')
        ) {
            return 'bg-warning text-dark';
        }

        return $this->status === self::STATUS_OPEN ? 'bg-secondary' : 'bg-primary';
    }

    /**
     * Hitung pesan yang belum dibaca oleh user tertentu.
     */
    public function unreadCountFor($userId): int
    {
        $user = auth()->id() == $userId ? auth()->user() : User::find($userId);

        return $user ? $this->messages()->unreadFor($user)->count() : 0;
    }

    public function markVisibleRead(User $user, ?int $through = null): void
    {
        DB::transaction(function () use ($user, $through): void {
            $participant = $this->activeParticipant($user);
            if (! $participant) {
                return;
            }
            $participant = $this->participants()->whereKey($participant->id)->whereNull('removed_at')->lockForUpdate()->first();
            if (! $participant) {
                return;
            }
            $visible = $this->messages()->visibleTo($user)->reorder()->when($through !== null, fn ($q) => $q->where('messages.id', '<=', $through));
            $max = (int) (clone $visible)->max('messages.id');
            if ($max > (int) $participant->last_read_message_id) {
                $participant->update(['last_read_message_id' => $max]);
            }
            // Pick the ids with a plain read, then update by primary key only. An UPDATE carrying the
            // visibleTo EXISTS(conversations) took next-key locks on messages and then a shared lock
            // on the conversation row, the reverse of a writer (conversation, then INSERT messages),
            // and deadlocked the writer on MariaDB (NEG-28).
            $visible->where('messages.id', '<=', $max)->where('sender_id', '!=', $user->id)
                ->whereNull('read_at')->pluck('messages.id')
                ->chunk(500)
                ->each(fn ($ids) => Message::query()->whereKey($ids->all())->whereNull('read_at')->update(['read_at' => now()]));
        });
    }

    /**
     * Pesan terakhir dalam conversation.
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->ofMany(['id' => 'max'], function ($query): void {
            if (auth()->user()) {
                $query->visibleTo(auth()->user());
            } else {
                $query->where('visibility', 'external');
            }
        });
    }

    /**
     * Label konteks (Nomor PR/PO).
     */
    public function getContextLabelAttribute(): string
    {
        if ($this->conversable_type === PurchaseRequisition::class) {
            return 'PR: '.($this->conversable?->pr_number ?? __('purchasing.copy.draft_requisition'));
        }
        if ($this->conversable_type === PurchaseOrder::class) {
            return 'PO: '.($this->conversable?->po_number ?? __('purchasing.copy.purchase_order'));
        }

        return __('purchasing.copy.diskusi_pengadaan');
    }
}

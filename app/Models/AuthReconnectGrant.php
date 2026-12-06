<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuthReconnectGrant extends Model
{
    use MassPrunable;

    protected $fillable = [
        'user_id',
        'token_hash',
        'session_id',
        'device_hash',
        'auth_session_version',
        'sso_authenticated',
        'issued_at',
        'expires_at',
        'last_used_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected $hidden = [
        'token_hash',
        'session_id',
        'device_hash',
    ];

    protected function casts(): array
    {
        return [
            'auth_session_version' => 'integer',
            'sso_authenticated' => 'boolean',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        $cutoff = now()->subDays(7);

        return static::query()->where(function (Builder $query) use ($cutoff): void {
            $query->where('expires_at', '<=', $cutoff)
                ->orWhere(function (Builder $revoked) use ($cutoff): void {
                    $revoked->whereNotNull('revoked_at')->where('revoked_at', '<=', $cutoff);
                });
        });
    }
}

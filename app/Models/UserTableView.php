<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserTableView extends Model
{
    use HasHashids;

    public const SCOPE_PERSONAL = 'personal';

    public const SCOPE_TEAM = 'team';

    /** @var list<string> */
    public const SCOPES = [
        self::SCOPE_PERSONAL,
        self::SCOPE_TEAM,
    ];

    public const MAX_VIEWS_PER_TABLE = 20;

    public const MAX_STATE_BYTES = 16384;

    public const MIN_COLUMN_WIDTH = 48;

    public const MAX_COLUMN_WIDTH = 1200;

    public const MAX_PINNED_LEFT = 2;

    public const MIN_MMT_SPLIT_RATIO = 20;

    public const MAX_MMT_SPLIT_RATIO = 80;

    /** @var list<string> */
    public const MMT_ORIENTATIONS = ['vertical', 'horizontal'];

    /**
     * `user_id` is intentionally excluded from `$fillable` so ownership can never
     * be mass-assigned from request input.
     *
     * @var list<string>
     */
    protected $fillable = [
        'table_key',
        'scope',
        'audience',
        'name',
        'is_default',
        'state',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => 'array',
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function scopeVisibleTo(Builder $query, User $user, string $tableKey, ?string $teamAudience = null): Builder
    {
        return $query
            ->where('table_key', $tableKey)
            ->where(function (Builder $visibility) use ($user, $teamAudience): void {
                $visibility->where('user_id', $user->id);

                if ($teamAudience !== null && ! $user->isSupplier()) {
                    $visibility->orWhere(function (Builder $team) use ($teamAudience): void {
                        $team->where('scope', self::SCOPE_TEAM)
                            ->where('audience', $teamAudience);
                    });
                }
            });
    }
}

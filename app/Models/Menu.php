<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Menu extends Model
{
    public const TYPE_GROUP = 'group';

    public const TYPE_ITEM = 'item';

    protected $fillable = [
        'parent_id',
        'profile_key',
        'slug',
        'session_code',
        'node_type',
        'label_key',
        'short_label_key',
        'icon',
        'route_name',
        'route_patterns',
        'active_patterns',
        'meta',
        'sort_order',
        'is_active',
        'is_locked_for_admin',
    ];

    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'route_patterns' => 'array',
            'active_patterns' => 'array',
            'meta' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'is_locked_for_admin' => 'boolean',
        ];
    }

    public function isGroup(): bool
    {
        return $this->node_type === self::TYPE_GROUP;
    }

    public function isItem(): bool
    {
        return $this->node_type === self::TYPE_ITEM;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function rolePermissions(): HasMany
    {
        return $this->hasMany(RoleMenuPermission::class, 'menu_id');
    }

    public function userOverrides(): HasMany
    {
        return $this->hasMany(UserMenuOverride::class, 'menu_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForProfile(Builder $query, string $profileKey): Builder
    {
        return $query->where('profile_key', $profileKey);
    }
}

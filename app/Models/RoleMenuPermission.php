<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoleMenuPermission extends Model
{
    protected $fillable = [
        'profile_key',
        'menu_id',
        'can_access',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'menu_id' => 'integer',
            'can_access' => 'boolean',
            'updated_by' => 'integer',
        ];
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class, 'menu_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

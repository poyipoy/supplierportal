<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuAccessAuditLog extends Model
{
    public const UPDATED_AT = null;

    public const TARGET_ROLE = 'role';

    public const TARGET_USER = 'user';

    public const ACTION_ROLE_UPDATED = 'role_updated';

    public const ACTION_USER_UPDATED = 'user_overrides_updated';

    public const ACTION_USER_RESET = 'user_overrides_reset';

    protected $fillable = [
        'actor_id',
        'actor_name_snapshot',
        'target_type',
        'target_profile_key',
        'target_user_id',
        'target_label_snapshot',
        'action',
        'changes_summary',
        'changed_count',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'target_user_id' => 'integer',
            'changes_summary' => 'array',
            'changed_count' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }
}

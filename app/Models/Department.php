<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    use HasHashids;

    public const DEPT_HEAD_MODE_DEFAULT = 'default';

    public const DEPT_HEAD_MODE_REQUIRED = 'required';

    public const DEPT_HEAD_MODE_EXEMPT = 'exempt';

    public const DEPT_HEAD_MODES = [
        self::DEPT_HEAD_MODE_DEFAULT,
        self::DEPT_HEAD_MODE_REQUIRED,
        self::DEPT_HEAD_MODE_EXEMPT,
    ];

    protected static function booted(): void
    {
        static::saved(static function (): void {
            User::resetSupplierScopeMemos();
        });

        static::deleted(static function (): void {
            User::resetSupplierScopeMemos();
        });
    }

    protected $fillable = [
        'name',
        'head_employee_id',
        'dept_head_approval_mode',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'head_employee_id' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    public static function normalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    public static function normalizedKey(string $name): string
    {
        return mb_strtolower(self::normalizeName($name), 'UTF-8');
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'head_employee_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'department_id');
    }

    public function activeEmployees(): HasMany
    {
        return $this->hasMany(Employee::class, 'department_id')->where('is_active', true);
    }

    public function gaClaims(): HasMany
    {
        return $this->hasMany(GaClaim::class, 'department_id');
    }

    public function paymentVouchers(): HasMany
    {
        return $this->hasMany(PaymentVoucher::class, 'payee_department_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function hasValidHead(): bool
    {
        if ($this->head_employee_id === null) {
            return false;
        }

        $head = $this->relationLoaded('head')
            ? $this->head
            : $this->head()->with('user')->first();

        // Reload if a caller sparsely eager-loaded head without the columns needed to verify eligibility.
        if ($head !== null && (
            ! array_key_exists('is_active', $head->getAttributes())
            || ! array_key_exists('user_id', $head->getAttributes())
        )) {
            $head = $this->head()->with('user')->first();
        }

        if ($head === null || ! $head->is_active || $head->user_id === null) {
            return false;
        }

        $user = $head->relationLoaded('user') ? $head->user : $head->user()->first();
        if ($user !== null && (
            ! array_key_exists('is_active', $user->getAttributes())
            || ! array_key_exists('account_status', $user->getAttributes())
        )) {
            $user = $head->user()->first();
        }

        return $user !== null && $user->isAuthenticationEligible();
    }

    public function hasInvalidHead(): bool
    {
        return $this->head_employee_id !== null && ! $this->hasValidHead();
    }

    public function deptHeadApprovalMode(): string
    {
        $mode = (string) ($this->dept_head_approval_mode ?? self::DEPT_HEAD_MODE_DEFAULT);

        return in_array($mode, self::DEPT_HEAD_MODES, true) ? $mode : self::DEPT_HEAD_MODE_DEFAULT;
    }

    public static function deptHeadModeLabel(string $mode, ?string $locale = null): string
    {
        $normalized = in_array($mode, self::DEPT_HEAD_MODES, true) ? $mode : self::DEPT_HEAD_MODE_DEFAULT;

        return __('departments.dept_head_modes.'.$normalized, [], $locale);
    }

    public function deptHeadApprovalModeLabel(?string $locale = null): string
    {
        return self::deptHeadModeLabel($this->deptHeadApprovalMode(), $locale);
    }
}

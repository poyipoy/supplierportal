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

        if ($head === null || ! $head->is_active || $head->user_id === null) {
            return false;
        }

        $user = $head->relationLoaded('user') ? $head->user : $head->user()->first();

        return $user !== null && $user->isAuthenticationEligible();
    }

    public function hasInvalidHead(): bool
    {
        return $this->head_employee_id !== null && ! $this->hasValidHead();
    }
}

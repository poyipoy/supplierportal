<?php

namespace App\Models;

use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\BankTransferMapping;
use App\Support\HashidCodec;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeBankAccount extends Model
{
    use HasFactory, HasHashids;

    public const BANK_FIELDS = Employee::BANK_FIELDS;

    public ?User $bankChangeActor = null;

    public bool $syncingFromEmployeeMirror = false;

    public bool $skipModelAudit = false;

    /** @var array<string, mixed>|null */
    private ?array $bankChangeBefore = null;

    protected $fillable = [
        'employee_id',
        'bank_name',
        'account_number',
        'account_holder_name',
        'label',
        'is_primary',
        'primary_slot',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'is_primary' => 'boolean',
            'primary_slot' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (EmployeeBankAccount $account): void {
            $account->bankChangeBefore = null;
            if ($account->syncingFromEmployeeMirror) {
                if (DB::transactionLevel() < 1) {
                    throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_actor')]);
                }

                return;
            }

            $bankDirty = $account->isDirty(self::BANK_FIELDS);
            $deactivating = $account->isDirty('is_active') && ! $account->is_active;
            if (! $bankDirty && ! $deactivating) {
                return;
            }

            $actor = $account->bankChangeActor;
            if (DB::transactionLevel() < 1 || ! $actor?->is_active || (! $actor->isGa() && ! $actor->isAdmin() && ! $actor->isFinance())) {
                throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_actor')]);
            }

            $current = self::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($current->hasFrozenClaims(lock: true)) {
                throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_frozen')]);
            }

            if ($bankDirty && ! $account->skipModelAudit) {
                $account->bankChangeBefore = $current->only(self::BANK_FIELDS);
            }
        });

        static::updated(function (EmployeeBankAccount $account): void {
            if ($account->bankChangeBefore !== null && $account->bankChangeActor && ! $account->skipModelAudit) {
                app(LocalFinanceAuditService::class)->record(
                    $account,
                    'employee_bank_changed',
                    $account->bankChangeActor,
                    $account->bankChangeBefore,
                    $account->only(self::BANK_FIELDS),
                    ['employee_id' => $account->employee_id]
                );
                $account->bankChangeBefore = null;
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(GaClaim::class, 'employee_bank_account_id');
    }

    /**
     * Support HasHashids inside Laravel's ->scopeBindings() child route binding queries.
     *
     * @param  \Illuminate\Database\Eloquent\Model|\Illuminate\Database\Eloquent\Relations\Relation  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if ($field !== null && $field !== $this->getRouteKeyName()) {
            return $query->whereRaw('1 = 0');
        }

        if (! is_string($value) || ctype_digit($value)) {
            return $query->whereRaw('1 = 0');
        }

        $id = HashidCodec::decode($value);
        if ($id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($this->qualifyColumn($this->getRouteKeyName()), $id);
    }

    /**
     * @return array{bank_name: string, account_number: string, account_holder_name: string}
     */
    public function bankDetails(): array
    {
        return array_map(static fn ($value) => trim((string) $value), $this->only(self::BANK_FIELDS));
    }

    public function bankFingerprint(): string
    {
        return hash('sha256', json_encode($this->bankDetails(), JSON_THROW_ON_ERROR));
    }

    public function hasCompleteBankDetails(): bool
    {
        return ! in_array('', $this->bankDetails(), true);
    }

    public function hasFrozenClaims(bool $lock = false): bool
    {
        $query = GaClaim::where('employee_id', $this->employee_id)
            ->whereIn('status', GaClaim::FROZEN_BANK_STATUSES)
            ->where(function (Builder $q): void {
                $q->where('employee_bank_account_id', $this->id);
                if ($this->is_primary) {
                    $q->orWhereNull('employee_bank_account_id');
                }
            });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first(['id']) !== null;
    }

    public function maskedAccountNumber(): string
    {
        $raw = trim((string) $this->account_number);
        if ($raw === '') {
            return '-';
        }
        if (strlen($raw) <= 4) {
            return $raw;
        }

        return str_repeat('*', max(4, strlen($raw) - 4)).substr($raw, -4);
    }

    public function isBca(): bool
    {
        return BankTransferMapping::isBca((string) $this->bank_name);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function displayLabel(): string
    {
        $parts = [trim((string) $this->bank_name), trim((string) $this->account_number)];
        $base = implode(' · ', array_filter($parts, static fn ($v) => $v !== ''));
        $label = trim((string) ($this->label ?? ''));

        return $label !== '' ? "{$base} ({$label})" : $base;
    }
}

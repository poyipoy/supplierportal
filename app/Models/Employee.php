<?php

namespace App\Models;

use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\BankTransferMapping;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Employee extends Model
{
    use HasFactory, HasHashids;

    public const BANK_FIELDS = ['bank_name', 'account_number', 'account_holder_name'];

    public ?User $bankChangeActor = null;

    public bool $syncingPrimaryBankMirror = false;

    public bool $skipInitialBankProvision = false;

    /** @var array<string, mixed>|null */
    private ?array $bankChangeBefore = null;

    protected static function booted(): void
    {
        static::saving(function (Employee $employee): void {
            if ($employee->department_id === null) {
                return;
            }

            if ($employee->relationLoaded('departmentRef')
                && (int) $employee->departmentRef?->id !== (int) $employee->department_id) {
                $employee->unsetRelation('departmentRef');
            }

            if (! $employee->isDirty('department_id') && trim((string) $employee->department) !== '') {
                return;
            }

            $name = $employee->relationLoaded('departmentRef')
                ? $employee->departmentRef?->name
                : Department::whereKey($employee->department_id)->value('name');

            if (is_string($name) && $name !== '') {
                $employee->department = $name;
            }
        });

        static::created(function (Employee $employee): void {
            if ($employee->skipInitialBankProvision) {
                return;
            }
            $details = $employee->bankDetails();
            if (in_array('', $details, true) || $employee->bankAccounts()->exists()) {
                return;
            }

            EmployeeBankAccount::create([
                'employee_id' => $employee->id,
                'bank_name' => $details['bank_name'],
                'account_number' => $details['account_number'],
                'account_holder_name' => $details['account_holder_name'],
                'label' => null,
                'is_primary' => true,
                'primary_slot' => 1,
                'is_active' => true,
            ]);
        });

        static::updating(function (Employee $employee): void {
            $employee->bankChangeBefore = null;
            if (! $employee->isDirty(self::BANK_FIELDS)) {
                return;
            }
            if ($employee->syncingPrimaryBankMirror) {
                if (DB::transactionLevel() < 1) {
                    throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_actor')]);
                }

                return;
            }
            $actor = $employee->bankChangeActor;
            if (DB::transactionLevel() < 1 || ! $actor?->is_active || (! $actor->isGa() && ! $actor->isAdmin() && ! $actor->isFinance())) {
                throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_actor')]);
            }
            $current = self::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $primary = $current->primaryBankAccount()->lockForUpdate()->first();
            $blocked = $primary
                ? $primary->hasFrozenClaims(lock: true)
                : ($current->claims()->whereIn('status', GaClaim::FROZEN_BANK_STATUSES)->lockForUpdate()->first(['id']) !== null);
            if ($blocked) {
                throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_frozen')]);
            }
            $employee->bankChangeBefore = $current->only(self::BANK_FIELDS);
        });

        static::updated(function (Employee $employee): void {
            if ($employee->bankChangeBefore !== null && $employee->bankChangeActor) {
                $primary = $employee->primaryBankAccount()->lockForUpdate()->first();
                $details = $employee->bankDetails();
                if ($primary) {
                    $primary->syncingFromEmployeeMirror = true;
                    try {
                        $primary->fill($details)->save();
                    } finally {
                        $primary->syncingFromEmployeeMirror = false;
                    }
                } elseif (! in_array('', $details, true)) {
                    EmployeeBankAccount::create([
                        'employee_id' => $employee->id,
                        'bank_name' => $details['bank_name'],
                        'account_number' => $details['account_number'],
                        'account_holder_name' => $details['account_holder_name'],
                        'label' => null,
                        'is_primary' => true,
                        'primary_slot' => 1,
                        'is_active' => true,
                    ]);
                }

                app(LocalFinanceAuditService::class)->record($employee, 'employee_bank_changed', $employee->bankChangeActor, $employee->bankChangeBefore, $employee->only(self::BANK_FIELDS));
                $employee->bankChangeBefore = null;
            }
        });
    }

    public function bankDetails(): array
    {
        return array_map(static fn ($value) => trim((string) $value), $this->only(self::BANK_FIELDS));
    }

    public function bankFingerprint(): string
    {
        return hash('sha256', json_encode($this->bankDetails(), JSON_THROW_ON_ERROR));
    }

    protected $fillable = [
        'user_id',
        'name',
        'npk',
        'department',
        'department_id',
        'bank_name',
        'account_number',
        'account_holder_name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'department_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function departmentRef(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function headedDepartments(): HasMany
    {
        return $this->hasMany(Department::class, 'head_employee_id');
    }

    public function isDepartmentHead(): bool
    {
        return $this->headedDepartments()->exists();
    }

    public function claims(): HasMany
    {
        return $this->hasMany(GaClaim::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(EmployeeBankAccount::class)
            ->orderByDesc('is_primary')
            ->orderByDesc('is_active')
            ->orderBy('id');
    }

    public function activeBankAccounts(): HasMany
    {
        return $this->hasMany(EmployeeBankAccount::class)
            ->where('is_active', true)
            ->orderByDesc('is_primary')
            ->orderBy('id');
    }

    public function primaryBankAccount(): HasOne
    {
        return $this->hasOne(EmployeeBankAccount::class)->where('is_primary', true);
    }

    public function primaryActiveBankAccount(bool $lock = false): ?EmployeeBankAccount
    {
        $query = $this->activeBankAccounts();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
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

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isBca(): bool
    {
        return BankTransferMapping::isBca((string) $this->bank_name);
    }
}

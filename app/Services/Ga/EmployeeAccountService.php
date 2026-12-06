<?php

namespace App\Services\Ga;

use App\Enums\GaAdvanceSettlementStatus;
use App\Events\AuthSecurityEvent;
use App\Models\Employee;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\PasswordHistoryService;
use App\Services\Auth\RememberTokenService;
use App\Services\Employee\DepartmentService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeAccountService
{
    public const LINKABLE_ROLES = [
        'employee',
        'purchasing',
        'qc',
        'ga',
        'finance',
        'admin',
    ];

    /**
     * @return list<string>
     */
    public static function linkableRolesFor(?User $actor = null): array
    {
        if ($actor !== null && $actor->isAdmin()) {
            return self::LINKABLE_ROLES;
        }

        return ['employee', 'purchasing', 'qc', 'ga', 'finance'];
    }

    public const MODE_NONE = 'none';

    public const MODE_KEEP = 'keep';

    public const MODE_CREATE_NEW = 'create_new';

    public const MODE_LINK_EXISTING = 'link_existing';

    public const MODE_UNLINK = 'unlink';

    public function __construct(
        private PasswordHistoryService $passwordHistory,
        private RememberTokenService $rememberTokens,
        private LocalFinanceAuditService $audit,
        private NotificationService $notifications,
    ) {}

    /**
     * List internal staff accounts eligible to be linked to an employee profile.
     *
     * @return Collection<int, User>
     */
    public function availableInternalUsers(?int $allowCurrentlyLinkedEmployeeId = null, ?User $actor = null): Collection
    {
        return User::query()
            ->whereIn('role', self::linkableRolesFor($actor))
            ->where('is_active', true)
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->where(function ($query) use ($allowCurrentlyLinkedEmployeeId): void {
                $query->whereDoesntHave('employee');
                if ($allowCurrentlyLinkedEmployeeId !== null) {
                    $query->orWhereHas('employee', fn ($empQuery) => $empQuery->where('employees.id', $allowCurrentlyLinkedEmployeeId));
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role']);
    }

    /**
     * Apply account provisioning or linking inside an outer or new DB transaction.
     *
     * @param  array<string, mixed>  $accountInput
     */
    public function applyAccountConfiguration(Employee $employee, array $accountInput, User $actor): Employee
    {
        $mode = (string) ($accountInput['account_mode'] ?? self::MODE_KEEP);
        if ($mode === '' || $mode === self::MODE_KEEP || $mode === self::MODE_NONE) {
            return $employee;
        }

        [$updatedEmployee, $postCommitEvents] = DB::transaction(function () use ($employee, $mode, $accountInput, $actor): array {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $events = [];

            if ($mode === self::MODE_CREATE_NEW) {
                $this->assertCanModifyExistingAccountLink($lockedEmployee, $actor, self::MODE_CREATE_NEW);

                $email = Str::lower(trim((string) ($accountInput['account_email'] ?? '')));
                $plainPassword = (string) ($accountInput['account_password'] ?? '');

                Validator::make(
                    ['account_email' => $email, 'account_password' => $plainPassword],
                    [
                        'account_email' => ['required', 'string', 'email', 'max:255'],
                        'account_password' => ['required', 'string', Password::defaults()],
                    ]
                )->validate();

                if (User::where('email', $email)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'account_email' => __('validation.unique', ['attribute' => 'email']),
                    ]);
                }

                $newUser = new User;
                $newUser->forceFill([
                    'name' => $lockedEmployee->name,
                    'email' => $email,
                    'password' => Hash::make($plainPassword),
                    'role' => 'employee',
                    'is_active' => (bool) $lockedEmployee->is_active,
                    'account_status' => User::ACCOUNT_STATUS_ACTIVE,
                    'must_change_password' => true,
                ])->save();

                $this->passwordHistory->record($newUser, (string) $newUser->password);

                $beforeUserId = $lockedEmployee->user_id;
                $lockedEmployee->update(['user_id' => $newUser->id]);

                if ($beforeUserId !== null && (int) $beforeUserId !== (int) $newUser->id) {
                    $this->deactivateDisplacedEmployeeUser((int) $beforeUserId, $events);
                }

                $this->audit->record(
                    $lockedEmployee,
                    'employee_account_provisioned',
                    $actor,
                    ['user_id' => $beforeUserId],
                    ['user_id' => $newUser->id, 'email' => $newUser->email, 'role' => $newUser->role]
                );

                $events[] = [
                    'type' => 'provisioned',
                    'user' => $newUser,
                ];

                return [$lockedEmployee->fresh('user'), $events];
            }

            if ($mode === self::MODE_LINK_EXISTING) {
                $targetUserId = isset($accountInput['linked_user_id']) ? (int) $accountInput['linked_user_id'] : 0;
                /** @var User|null $targetUser */
                $targetUser = $targetUserId > 0 ? User::whereKey($targetUserId)->lockForUpdate()->first() : null;

                if (
                    ! $targetUser
                    || ! in_array($targetUser->role, self::linkableRolesFor($actor), true)
                    || ! $targetUser->is_active
                    || $targetUser->account_status !== User::ACCOUNT_STATUS_ACTIVE
                ) {
                    throw ValidationException::withMessages([
                        'linked_user_id' => __('ga.validation.account_link_invalid'),
                    ]);
                }

                $alreadyLinked = Employee::where('user_id', $targetUser->id)
                    ->where('id', '!=', $lockedEmployee->id)
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyLinked) {
                    throw ValidationException::withMessages([
                        'linked_user_id' => __('ga.validation.account_already_linked'),
                    ]);
                }

                $beforeUserId = $lockedEmployee->user_id;
                if ((int) $beforeUserId !== (int) $targetUser->id) {
                    if ($beforeUserId !== null) {
                        $this->assertCanModifyExistingAccountLink($lockedEmployee, $actor, self::MODE_LINK_EXISTING);
                    }

                    $lockedEmployee->update(['user_id' => $targetUser->id]);

                    if ($beforeUserId !== null) {
                        $this->deactivateDisplacedEmployeeUser((int) $beforeUserId, $events);
                    }

                    $this->audit->record(
                        $lockedEmployee,
                        'employee_account_linked',
                        $actor,
                        ['user_id' => $beforeUserId],
                        ['user_id' => $targetUser->id, 'email' => $targetUser->email, 'role' => $targetUser->role]
                    );
                }

                return [$lockedEmployee->fresh('user'), $events];
            }

            if ($mode === self::MODE_UNLINK && $lockedEmployee->user_id !== null) {
                $this->assertCanModifyExistingAccountLink($lockedEmployee, $actor, self::MODE_UNLINK);

                $beforeUserId = (int) $lockedEmployee->user_id;
                $lockedEmployee->update(['user_id' => null]);
                $this->deactivateDisplacedEmployeeUser($beforeUserId, $events);

                $this->audit->record(
                    $lockedEmployee,
                    'employee_account_unlinked',
                    $actor,
                    ['user_id' => $beforeUserId],
                    ['user_id' => null]
                );

                return [$lockedEmployee->fresh('user'), $events];
            }

            return [$lockedEmployee->fresh('user'), $events];
        });

        if ($postCommitEvents !== []) {
            DB::afterCommit(function () use ($postCommitEvents, $actor): void {
                foreach ($postCommitEvents as $item) {
                    /** @var User $eventUser */
                    $eventUser = $item['user'];
                    if ($item['type'] === 'provisioned') {
                        event(new AuthSecurityEvent('password_changed', $eventUser, metadata: [
                            'actor_user_id' => $actor->id,
                            'reason' => 'employee_account_create',
                        ]));
                        $this->notifications->send(
                            $eventUser,
                            'auth.password_set_by_admin',
                            'auth:password-set:'.$eventUser->id.':'.$eventUser->auth_session_version,
                            'finance_controls.password_notice_title',
                            'finance_controls.password_notice_body',
                            route('profile.security'),
                            'shield'
                        );
                    } elseif ($item['type'] === 'deactivated') {
                        event(new AuthSecurityEvent('account_deactivated', $eventUser, metadata: [
                            'actor_user_id' => $actor->id,
                        ]));
                    }
                }
            });
        }

        return $updatedEmployee;
    }

    /**
     * Guard against unauthorized displacement/unlinking of an existing linked user:
     * - Never displace or unlink a Department Head's account (service-level SoD).
     * - Non-Admin actors cannot displace or unlink an employee currently linked to an Admin account.
     * - Non-Admin actors cannot unlink or replace their own linked employee account.
     * - Unlinking is blocked while claims or settlements for this employee are pending approval.
     */
    private function assertCanModifyExistingAccountLink(Employee $lockedEmployee, User $actor, string $mode): void
    {
        if ($lockedEmployee->user_id === null) {
            return;
        }

        app(DepartmentService::class)->assertNotHead($lockedEmployee);

        /** @var User|null $currentLinkedUser */
        $currentLinkedUser = User::whereKey((int) $lockedEmployee->user_id)->lockForUpdate()->first();

        if ($currentLinkedUser instanceof User && $currentLinkedUser->isAdmin() && ! $actor->isAdmin()) {
            throw ValidationException::withMessages([
                'account_mode' => __('ga.validation.admin_account_protected'),
            ]);
        }

        if ((int) $lockedEmployee->user_id === (int) $actor->id && ! $actor->isAdmin()) {
            throw ValidationException::withMessages([
                'account_mode' => __('ga.validation.cannot_unlink_own_account'),
            ]);
        }

        if ($mode === self::MODE_UNLINK) {
            $hasPendingClaim = GaClaim::query()
                ->where('employee_id', $lockedEmployee->id)
                ->whereIn('status', [
                    GaClaim::STATUS_PENDING_GA,
                    GaClaim::STATUS_PENDING_DEPT_HEAD,
                ])
                ->exists();

            $hasPendingSettlement = ! $hasPendingClaim && GaAdvanceSettlement::query()
                ->where('status', GaAdvanceSettlementStatus::PENDING_GA->value)
                ->whereHas('advanceClaim', static fn ($query) => $query->where('employee_id', $lockedEmployee->id))
                ->exists();

            if ($hasPendingClaim || $hasPendingSettlement) {
                throw ValidationException::withMessages([
                    'account_mode' => __('ga.validation.cannot_unlink_with_pending_claims'),
                ]);
            }
        }
    }

    /**
     * @param  array<int, array{type: string, user: User}>  $events
     */
    private function deactivateDisplacedEmployeeUser(int $previousUserId, array &$events): void
    {
        /** @var User|null $previousUser */
        $previousUser = User::whereKey($previousUserId)->lockForUpdate()->first();
        if ($previousUser && $previousUser->isEmployee() && $previousUser->is_active) {
            $previousUser->forceFill([
                'is_active' => false,
                'auth_session_version' => ((int) $previousUser->auth_session_version) + 1,
                'remember_token' => Str::random(60),
            ])->save();
            $this->rememberTokens->revokeOtherTokens($previousUser);
            app(KnownDeviceService::class)->revokeAllForUser($previousUser);
            $events[] = [
                'type' => 'deactivated',
                'user' => $previousUser,
            ];
        }
    }

    /**
     * Synchronize login eligibility when an Employee's active state changes.
     * Dedicated `employee` accounts mirror `employees.is_active`; multi-role operational
     * staff (`qc`, `purchasing`, `ga`, `finance`, `admin`) retain their primary portal login.
     */
    public function syncEmployeeActiveState(Employee $employee, User $actor): void
    {
        if ($employee->user_id === null) {
            return;
        }

        $deactivatedUser = DB::transaction(function () use ($employee): ?User {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($lockedEmployee->user_id === null) {
                return null;
            }

            /** @var User|null $linkedUser */
            $linkedUser = User::whereKey($lockedEmployee->user_id)->lockForUpdate()->first();
            if (! $linkedUser || ! $linkedUser->isEmployee()) {
                return null;
            }

            $desiredActive = (bool) $lockedEmployee->is_active;
            if ((bool) $linkedUser->is_active === $desiredActive) {
                return null;
            }

            $linkedUser->forceFill([
                'is_active' => $desiredActive,
                'auth_session_version' => ((int) $linkedUser->auth_session_version) + 1,
                'remember_token' => Str::random(60),
            ])->save();

            $this->rememberTokens->revokeOtherTokens($linkedUser);
            if (! $desiredActive) {
                app(KnownDeviceService::class)->revokeAllForUser($linkedUser);
            }

            return ! $desiredActive ? $linkedUser : null;
        });

        if ($deactivatedUser !== null) {
            DB::afterCommit(static function () use ($deactivatedUser, $actor): void {
                event(new AuthSecurityEvent('account_deactivated', $deactivatedUser, metadata: [
                    'actor_user_id' => $actor->id,
                ]));
            });
        }
    }
}

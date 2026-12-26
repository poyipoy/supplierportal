<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\User;
use App\Services\Auth\PasswordHistoryService;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class EmployeePortalAccountSeeder extends Seeder
{
    public const EMAIL_DOMAIN = 'astra-daido.co.id';

    public const DEFAULT_PASSWORD = 'password';

    /**
     * Provision active portal accounts for active employees from master data.
     */
    public function run(PasswordHistoryService $passwordHistory): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('EmployeePortalAccountSeeder must not run in production.');
        }

        $created = 0;
        $updated = 0;
        $skippedNonEmployee = 0;
        $skippedInactive = Employee::query()->where('is_active', false)->count();
        /** @var list<string> $warnings */
        $warnings = [];

        Employee::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->select(['id'])
            ->chunkById(100, function ($employees) use (
                $passwordHistory,
                &$created,
                &$updated,
                &$skippedNonEmployee,
                &$warnings,
            ): void {
                foreach ($employees as $employee) {
                    $this->processEmployee(
                        (int) $employee->id,
                        $passwordHistory,
                        $created,
                        $updated,
                        $skippedNonEmployee,
                        $warnings,
                    );
                }
            });

        $this->command?->info(sprintf(
            'EmployeePortalAccountSeeder finished: %d created, %d reset/activated, %d skipped (non-employee role), %d skipped (inactive employee), %d warning(s).',
            $created,
            $updated,
            $skippedNonEmployee,
            $skippedInactive,
            count($warnings),
        ));

        foreach ($warnings as $warning) {
            $this->command?->warn($warning);
        }
    }

    /**
     * Build email from employee name:
     * - 1 token:  <name>@astra-daido.co.id
     * - 2+ tokens: <first>.<last>@astra-daido.co.id
     */
    public static function generateEmail(string $name): ?string
    {
        $normalized = trim(Str::lower(Str::ascii($name)));
        if ($normalized === '') {
            return null;
        }

        $rawTokens = preg_split('/\s+/', $normalized);
        if (! is_array($rawTokens)) {
            return null;
        }

        $tokens = [];
        foreach ($rawTokens as $rawToken) {
            $clean = (string) preg_replace('/[^a-z0-9]/', '', $rawToken);
            if ($clean !== '') {
                $tokens[] = $clean;
            }
        }

        if ($tokens === []) {
            return null;
        }

        $localPart = count($tokens) === 1
            ? $tokens[0]
            : $tokens[0].'.'.$tokens[count($tokens) - 1];

        if (strlen($localPart) > 64) {
            return null;
        }

        $email = $localPart.'@'.self::EMAIL_DOMAIN;

        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $email;
    }

    /**
     * @param  list<string>  $warnings
     */
    private function processEmployee(
        int $employeeId,
        PasswordHistoryService $passwordHistory,
        int &$created,
        int &$updated,
        int &$skippedNonEmployee,
        array &$warnings,
    ): void {
        $employeeName = '';
        $candidateEmail = null;

        try {
            DB::transaction(function () use (
                $employeeId,
                $passwordHistory,
                &$created,
                &$updated,
                &$skippedNonEmployee,
                &$warnings,
                &$employeeName,
                &$candidateEmail,
            ): void {
                /** @var Employee|null $lockedEmployee */
                $lockedEmployee = Employee::query()
                    ->whereKey($employeeId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedEmployee || ! $lockedEmployee->is_active) {
                    return;
                }

                $employeeName = (string) $lockedEmployee->name;

                if ($lockedEmployee->user_id !== null) {
                    /** @var User|null $linkedUser */
                    $linkedUser = User::query()
                        ->whereKey($lockedEmployee->user_id)
                        ->lockForUpdate()
                        ->first();

                    if ($linkedUser !== null) {
                        if (! $linkedUser->isEmployee()) {
                            $skippedNonEmployee++;

                            return;
                        }

                        $linkedUser->forceFill([
                            'password' => Hash::make(self::DEFAULT_PASSWORD),
                            'is_active' => true,
                            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
                            'must_change_password' => false,
                        ])->save();

                        $passwordHistory->record($linkedUser, (string) $linkedUser->password);
                        $updated++;

                        return;
                    }
                }

                $candidateEmail = self::generateEmail($employeeName);
                if ($candidateEmail === null) {
                    $warnings[] = "Skipped employee #{$lockedEmployee->id} ({$employeeName}): cannot generate valid email.";

                    return;
                }

                if (User::query()->where('email', $candidateEmail)->lockForUpdate()->exists()) {
                    $warnings[] = "Skipped employee #{$lockedEmployee->id} ({$employeeName}): email {$candidateEmail} already exists.";

                    return;
                }

                $user = new User;
                $user->forceFill([
                    'name' => $employeeName,
                    'email' => $candidateEmail,
                    'password' => Hash::make(self::DEFAULT_PASSWORD),
                    'role' => 'employee',
                    'is_active' => true,
                    'account_status' => User::ACCOUNT_STATUS_ACTIVE,
                    'must_change_password' => false,
                ])->save();

                $passwordHistory->record($user, (string) $user->password);
                $lockedEmployee->update(['user_id' => $user->id]);
                $created++;
            });
        } catch (UniqueConstraintViolationException) {
            $emailInfo = $candidateEmail !== null ? "email {$candidateEmail}" : 'account';
            $warnings[] = "Skipped employee #{$employeeId} ({$employeeName}): {$emailInfo} conflicted during concurrent write.";
        }
    }
}

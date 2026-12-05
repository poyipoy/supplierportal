<?php

namespace Tests\Feature\Ga;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\EmployeePortalAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeePortalAccountSeederTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Department::create([
            'name' => 'PRODUCTION',
            'is_active' => true,
        ]);
    }

    private function createEmployee(string $name, array $overrides = []): Employee
    {
        return Employee::create(array_merge([
            'name' => $name,
            'department_id' => $this->department->id,
            'department' => $this->department->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => $name,
            'is_active' => true,
        ], $overrides));
    }

    public function test_provisions_active_accounts_for_two_word_multi_word_single_word_and_punctuated_names(): void
    {
        $twoWord = $this->createEmployee('AGUS PRIYANTO');
        $multiWord = $this->createEmployee('DINA NIMAS AYU WULAN PRIHANTINI');
        $singleWord = $this->createEmployee('GUNAWAN');
        $apostrophe = $this->createEmployee("FAIZAL AFDA'U");
        $middleDot = $this->createEmployee('RUSLAN M. ALI');
        $initialFirst = $this->createEmployee('M RIDWAN GUNAWAN');

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('6 created, 0 reset/activated, 0 skipped (non-employee role), 0 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $expectedEmails = [
            [$twoWord, 'agus.priyanto@astra-daido.co.id'],
            [$multiWord, 'dina.prihantini@astra-daido.co.id'],
            [$singleWord, 'gunawan@astra-daido.co.id'],
            [$apostrophe, 'faizal.afdau@astra-daido.co.id'],
            [$middleDot, 'ruslan.ali@astra-daido.co.id'],
            [$initialFirst, 'm.gunawan@astra-daido.co.id'],
        ];

        foreach ($expectedEmails as [$employee, $expectedEmail]) {
            $employee->refresh();
            $this->assertNotNull($employee->user_id);

            $user = User::findOrFail($employee->user_id);
            $this->assertSame($employee->name, $user->name);
            $this->assertSame($expectedEmail, $user->email);
            $this->assertSame('employee', $user->role);
            $this->assertTrue($user->is_active);
            $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, $user->account_status);
            $this->assertFalse((bool) $user->must_change_password);
            $this->assertTrue($user->isAuthenticationEligible());
            $this->assertTrue(Hash::check('password', $user->password));
            $this->assertTrue(
                DB::table('auth_password_histories')->where('user_id', $user->id)->exists()
            );
        }
    }

    public function test_skips_inactive_employees(): void
    {
        $active = $this->createEmployee('ANDI SANTOSO', ['is_active' => true]);
        $inactive = $this->createEmployee('BUDI NONAKTIF', ['is_active' => false]);

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('1 created, 0 reset/activated, 0 skipped (non-employee role), 1 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $active->refresh();
        $inactive->refresh();

        $this->assertNotNull($active->user_id);
        $this->assertNull($inactive->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'budi.nonaktif@astra-daido.co.id']);
    }

    public function test_resets_and_activates_already_linked_employee_role_accounts_without_changing_email(): void
    {
        $existingEmployeeUser = User::factory()->create([
            'name' => 'MEDI KRISNANTO',
            'email' => 'medi.custom@astra-daido.co.id',
            'password' => Hash::make('OldSecretPass#2026!'),
            'role' => 'employee',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_PENDING,
            'must_change_password' => true,
        ]);

        $employee = $this->createEmployee('MEDI KRISNANTO', [
            'user_id' => $existingEmployeeUser->id,
        ]);

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('0 created, 1 reset/activated, 0 skipped (non-employee role), 0 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $existingEmployeeUser->refresh();
        $employee->refresh();

        $this->assertSame($existingEmployeeUser->id, $employee->user_id);
        $this->assertSame('medi.custom@astra-daido.co.id', $existingEmployeeUser->email);
        $this->assertTrue($existingEmployeeUser->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, $existingEmployeeUser->account_status);
        $this->assertFalse((bool) $existingEmployeeUser->must_change_password);
        $this->assertTrue(Hash::check('password', $existingEmployeeUser->password));
        $this->assertFalse(Hash::check('OldSecretPass#2026!', $existingEmployeeUser->password));
    }

    public function test_does_not_reset_password_for_linked_non_employee_staff_accounts(): void
    {
        $purchasingUser = User::factory()->create([
            'name' => 'ILYAS NOOR FIRDAUS',
            'email' => 'ilyasnoor@gmail.com',
            'password' => Hash::make('StaffSecretPass#2026!'),
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => true,
        ]);

        $employee = $this->createEmployee('ILYAS NOOR FIRDAUS', [
            'user_id' => $purchasingUser->id,
        ]);

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('0 created, 0 reset/activated, 1 skipped (non-employee role), 0 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $purchasingUser->refresh();
        $employee->refresh();

        $this->assertSame($purchasingUser->id, $employee->user_id);
        $this->assertSame('purchasing', $purchasingUser->role);
        $this->assertTrue((bool) $purchasingUser->must_change_password);
        $this->assertTrue(Hash::check('StaffSecretPass#2026!', $purchasingUser->password));
        $this->assertFalse(Hash::check('password', $purchasingUser->password));
    }

    public function test_skips_and_warns_on_email_conflicts_and_invalid_names(): void
    {
        User::factory()->create([
            'name' => 'Existing Account',
            'email' => 'existing.user@astra-daido.co.id',
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $conflictWithExisting = $this->createEmployee('EXISTING USER');
        $firstDuplicate = $this->createEmployee('ANDI WIJAYA');
        $secondDuplicate = $this->createEmployee('ANDI SAPUTRA WIJAYA');
        $invalidName = $this->createEmployee('--- ...');

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('1 created, 0 reset/activated, 0 skipped (non-employee role), 0 skipped (inactive employee), 3 warning(s).')
            ->expectsOutputToContain("Skipped employee #{$conflictWithExisting->id} (EXISTING USER): email existing.user@astra-daido.co.id already exists.")
            ->expectsOutputToContain("Skipped employee #{$secondDuplicate->id} (ANDI SAPUTRA WIJAYA): email andi.wijaya@astra-daido.co.id already exists.")
            ->expectsOutputToContain("Skipped employee #{$invalidName->id} (--- ...): cannot generate valid email.")
            ->assertExitCode(0);

        $conflictWithExisting->refresh();
        $firstDuplicate->refresh();
        $secondDuplicate->refresh();
        $invalidName->refresh();

        $this->assertNull($conflictWithExisting->user_id);
        $this->assertNotNull($firstDuplicate->user_id);
        $this->assertSame('andi.wijaya@astra-daido.co.id', $firstDuplicate->user->email);
        $this->assertNull($secondDuplicate->user_id);
        $this->assertNull($invalidName->user_id);
    }

    public function test_is_idempotent_across_repeated_runs(): void
    {
        $employee = $this->createEmployee('JESSICA PAUNE');

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('1 created, 0 reset/activated, 0 skipped (non-employee role), 0 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $firstUserId = $employee->fresh()->user_id;
        $this->assertNotNull($firstUserId);

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->expectsOutputToContain('0 created, 1 reset/activated, 0 skipped (non-employee role), 0 skipped (inactive employee), 0 warning(s).')
            ->assertExitCode(0);

        $this->assertSame($firstUserId, $employee->fresh()->user_id);
        $this->assertSame(1, User::where('email', 'jessica.paune@astra-daido.co.id')->count());
    }

    public function test_seeded_employee_can_authenticate_directly_without_forced_password_change(): void
    {
        $this->createEmployee('SENDY PRABOWO');

        $this->artisan('db:seed', ['--class' => EmployeePortalAccountSeeder::class])
            ->assertExitCode(0);

        $response = $this->post(route('login.store'), [
            'email' => 'sendy.prabowo@astra-daido.co.id',
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect();
        $this->assertNotEquals(route('profile.security'), $response->headers->get('Location'));
    }

    public function test_generate_email_helper_handles_edge_cases(): void
    {
        $this->assertSame('gunawan@astra-daido.co.id', EmployeePortalAccountSeeder::generateEmail('  GUNAWAN  '));
        $this->assertSame('faizal.afdau@astra-daido.co.id', EmployeePortalAccountSeeder::generateEmail("FAIZAL AFDA'U"));
        $this->assertSame('yusuf.syafaat@astra-daido.co.id', EmployeePortalAccountSeeder::generateEmail("YUSUF SYAFA'AT"));
        $this->assertSame('abdur.faaiz@astra-daido.co.id', EmployeePortalAccountSeeder::generateEmail('ABDUR RAHMAN AL FAAIZ'));
        $this->assertSame('ruslan.ali@astra-daido.co.id', EmployeePortalAccountSeeder::generateEmail('RUSLAN M. ALI'));
        $this->assertNull(EmployeePortalAccountSeeder::generateEmail('   '));
        $this->assertNull(EmployeePortalAccountSeeder::generateEmail("'''..."));
    }
}

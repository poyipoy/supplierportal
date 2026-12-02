<?php

namespace Tests\Feature\Employee;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LocalFinanceAuditLog;
use App\Models\User;
use App\Services\Employee\EmployeeExcelImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class EmployeeExcelImportTest extends TestCase
{
    use RefreshDatabase;

    private function seedDefaultDepartments(): void
    {
        foreach ([
            'PRODUCTION',
            'SALES',
            'LOGISTIC & WAREHOUSE',
            'FINANCE, ACC & HRGA',
            'INV, PROC & IT',
        ] as $name) {
            Department::create(['name' => $name, 'is_active' => true]);
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string}>  $rows
     */
    private function createTempWorkbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Form Responses 1');
        $sheet->fromArray([
            ['Timestamp', 'Email', 'Name', 'Department', 'Bank', 'Holder', 'Account'],
            ...array_map(
                static fn (array $r): array => ['2026-12-01', '', $r[0], $r[1], $r[2], $r[3], $r[4]],
                $rows
            ),
        ]);

        $path = storage_path('framework/testing/employee_import_'.uniqid('', true).'.xlsx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function test_employee_import_command_successfully_imports_records_from_excel(): void
    {
        $this->seedDefaultDepartments();
        $this->assertSame(0, Employee::count());

        $this->artisan('employee:import-excel')
            ->expectsOutputToContain('Berhasil mengimpor')
            ->assertSuccessful();

        $this->assertSame(100, Employee::count());
        $this->assertSame(0, Employee::whereNull('department_id')->count());

        // 1. Verify standard row + master department link
        $faaiz = Employee::where('name', 'ABDUR RAHMAN AL FAAIZ')->first();
        $this->assertNotNull($faaiz);
        $this->assertSame('LOGISTIC & WAREHOUSE', $faaiz->department);
        $this->assertSame(
            Department::where('name', 'LOGISTIC & WAREHOUSE')->value('id'),
            $faaiz->department_id
        );
        $this->assertSame('BCA', $faaiz->bank_name);
        $this->assertSame('5220804200', $faaiz->account_number);
        $this->assertSame('ABDUR RAHMAN AL FAAIZ', $faaiz->account_holder_name);
        $this->assertTrue($faaiz->is_active);

        // 2. Verify cleaned account number with parenthesis (Row 21)
        $row21 = Employee::where('account_number', '1222469666')->first();
        $this->assertNotNull($row21, 'Account number with parenthesis must be cleaned to pure digits');

        // 3. Verify cleaned account number with curly quote (Row 31)
        $row31 = Employee::where('account_number', '4110043657')->first();
        $this->assertNotNull($row31, 'Account number with curly single quote must be cleaned to pure digits');

        // 4. Verify cleaned account number with hyphens (Row 39)
        $row39 = Employee::where('account_number', '9949588278')->first();
        $this->assertNotNull($row39, 'Account number with hyphens must be cleaned to pure digits');

        // 5. Verify cleaned account number with spaces (Row 65)
        $row65 = Employee::where('account_number', '4124432230')->first();
        $this->assertNotNull($row65, 'Account number with spaces must be cleaned to pure digits');

        // 6. Verify standardized uppercase bank name (Row 27: 'jago' -> 'JAGO')
        $jagoEmployee = Employee::where('bank_name', 'JAGO')->first();
        $this->assertNotNull($jagoEmployee, "Lowercase bank 'jago' must be normalized to uppercase 'JAGO'");

        // 7. Verify bank 'Bank NIAGA' -> 'BANK NIAGA'
        $niagaEmployee = Employee::where('bank_name', 'BANK NIAGA')->first();
        $this->assertNotNull($niagaEmployee, "Mixed case bank 'Bank NIAGA' must be normalized to uppercase 'BANK NIAGA'");
    }

    public function test_employee_import_is_idempotent_on_repeated_runs(): void
    {
        $this->seedDefaultDepartments();
        $importer = app(EmployeeExcelImportService::class);

        $firstRun = $importer->import();
        $this->assertSame(100, $firstRun['total']);
        $this->assertSame(100, $firstRun['created']);
        $this->assertSame(0, $firstRun['updated']);
        $this->assertSame(0, $firstRun['department_skipped']);
        $this->assertSame(100, Employee::count());

        // Second run must update existing records without creating duplicates
        $secondRun = $importer->import();
        $this->assertSame(100, $secondRun['total']);
        $this->assertSame(0, $secondRun['created']);
        $this->assertSame(100, $secondRun['updated']);
        $this->assertSame(0, $secondRun['department_skipped']);
        $this->assertSame(100, Employee::count());
    }

    public function test_employee_master_seeder_runs_cleanly(): void
    {
        $this->artisan('db:seed', ['--class' => 'EmployeeMasterSeeder'])
            ->assertSuccessful();

        $this->assertSame(5, Department::count());
        $this->assertSame(100, Employee::count());
        $this->assertSame(0, Employee::whereNull('department_id')->count());
    }

    public function test_import_rejects_empty_unknown_and_inactive_departments_atomically_before_any_write(): void
    {
        $activeDept = Department::create(['name' => 'Production', 'is_active' => true]);
        Department::create(['name' => 'Archived Dept', 'is_active' => false]);

        $importer = app(EmployeeExcelImportService::class);

        // 1. Empty department cell (row 3) must fail whole file without creating row 2.
        $emptyFile = $this->createTempWorkbook([
            ['Valid Row One', '  production  ', 'BCA', 'Valid Row One', '1000000001'],
            ['Empty Dept Row', '   ', 'BCA', 'Empty Dept Row', '1000000002'],
        ]);
        try {
            $thrown = false;
            try {
                $importer->import($emptyFile, 'Form Responses 1');
            } catch (InvalidArgumentException $e) {
                $thrown = true;
            }
            $this->assertTrue($thrown, 'Empty department cell must throw InvalidArgumentException');
            $this->assertSame(0, Employee::count());
        } finally {
            @unlink($emptyFile);
        }

        // 2. Unknown department must fail whole file with zero writes.
        $unknownFile = $this->createTempWorkbook([
            ['Valid Row One', 'PRODUCTION', 'BCA', 'Valid Row One', '1000000001'],
            ['Unknown Dept Row', 'Nonexistent Division', 'BCA', 'Unknown Dept Row', '1000000003'],
        ]);
        try {
            $thrown = false;
            try {
                $importer->import($unknownFile, 'Form Responses 1');
            } catch (InvalidArgumentException $e) {
                $thrown = true;
            }
            $this->assertTrue($thrown);
            $this->assertSame(0, Employee::count());
        } finally {
            @unlink($unknownFile);
        }

        // 3. Inactive department must fail whole file with zero writes.
        $inactiveFile = $this->createTempWorkbook([
            ['Valid Row One', 'Production', 'BCA', 'Valid Row One', '1000000001'],
            ['Inactive Dept Row', 'archived   dept', 'BCA', 'Inactive Dept Row', '1000000004'],
        ]);
        try {
            $thrown = false;
            try {
                $importer->import($inactiveFile, 'Form Responses 1');
            } catch (InvalidArgumentException $e) {
                $thrown = true;
            }
            $this->assertTrue($thrown);
            $this->assertSame(0, Employee::count());
        } finally {
            @unlink($inactiveFile);
        }

        // 4. Case-insensitive & collapsed-whitespace matching writes canonical master name.
        $validFile = $this->createTempWorkbook([
            ['Canonical Match Emp', '  pRoDuCtIoN  ', 'bca', 'Canonical Match Emp', '1000000005'],
        ]);
        try {
            $res = $importer->import($validFile, 'Form Responses 1');
            $this->assertSame(1, $res['created']);
            $emp = Employee::where('name', 'Canonical Match Emp')->firstOrFail();
            $this->assertSame($activeDept->id, $emp->department_id);
            $this->assertSame('Production', $emp->department);
        } finally {
            @unlink($validFile);
        }
    }

    public function test_import_department_change_respects_actor_role_rules(): void
    {
        $deptA = Department::create(['name' => 'Production', 'is_active' => true]);
        $deptB = Department::create(['name' => 'Sales', 'is_active' => true]);
        $deptC = Department::create(['name' => 'Warehouse', 'is_active' => true]);

        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $employee = Employee::create([
            'name' => 'Budi Santoso',
            'department_id' => $deptA->id,
            'department' => $deptA->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $importer = app(EmployeeExcelImportService::class);

        // 1. GA actor cannot move existing employee; department change is skipped and counted.
        $fileMoveB = $this->createTempWorkbook([
            ['Budi Santoso', 'sales', 'MANDIRI', 'Budi Santoso', '9998887776'],
        ]);
        try {
            $gaResult = $importer->import($fileMoveB, 'Form Responses 1', $ga);
            $this->assertSame(1, $gaResult['updated']);
            $this->assertSame(1, $gaResult['department_skipped']);

            $employee->refresh();
            $this->assertSame($deptA->id, $employee->department_id);
            $this->assertSame('Production', $employee->department);
            // Secondary bank account was still imported cleanly.
            $this->assertSame(2, $employee->bankAccounts()->count());
        } finally {
            @unlink($fileMoveB);
        }

        // 2. Admin actor CAN move existing employee and writes employee_department_changed audit log.
        $fileMoveB2 = $this->createTempWorkbook([
            ['Budi Santoso', 'SALES', 'BCA', 'Budi Santoso', '1234567890'],
        ]);
        try {
            $adminResult = $importer->import($fileMoveB2, 'Form Responses 1', $admin);
            $this->assertSame(1, $adminResult['updated']);
            $this->assertSame(0, $adminResult['department_skipped']);

            $employee->refresh();
            $this->assertSame($deptB->id, $employee->department_id);
            $this->assertSame('Sales', $employee->department);

            $this->assertDatabaseHas('local_finance_audit_logs', [
                'auditable_type' => Employee::class,
                'auditable_id' => $employee->id,
                'action' => 'employee_department_changed',
                'actor_id' => $admin->id,
            ]);
            $auditCount = LocalFinanceAuditLog::where('auditable_type', Employee::class)
                ->where('auditable_id', $employee->id)
                ->where('action', 'employee_department_changed')
                ->count();
            $this->assertSame(1, $auditCount);
        } finally {
            @unlink($fileMoveB2);
        }

        // 3. System/null actor CAN move existing employee.
        $fileMoveC = $this->createTempWorkbook([
            ['Budi Santoso', '  warehouse  ', 'BCA', 'Budi Santoso', '1234567890'],
        ]);
        try {
            $sysResult = $importer->import($fileMoveC, 'Form Responses 1', null);
            $this->assertSame(1, $sysResult['updated']);
            $this->assertSame(0, $sysResult['department_skipped']);

            $employee->refresh();
            $this->assertSame($deptC->id, $employee->department_id);
            $this->assertSame('Warehouse', $employee->department);
        } finally {
            @unlink($fileMoveC);
        }
    }
}

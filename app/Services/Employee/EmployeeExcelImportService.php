<?php

namespace App\Services\Employee;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Ga\EmployeeBankAccountService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class EmployeeExcelImportService
{
    /**
     * Resolve the default path to TARIKAN TRANSFER.xlsx
     */
    public function resolveDefaultFilePath(): string
    {
        $candidatePaths = [
            base_path('TARIKAN TRANSFER.xlsx'),
            database_path('data/TARIKAN TRANSFER.xlsx'),
            storage_path('app/imports/TARIKAN TRANSFER.xlsx'),
            resource_path('templates/drp/TARIKAN TRANSFER.xlsx'),
        ];

        foreach ($candidatePaths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return base_path('TARIKAN TRANSFER.xlsx');
    }

    /**
     * Import employee records from the specified Excel file and sheet.
     *
     * @return array{total: int, created: int, updated: int, department_skipped: int}
     */
    public function import(?string $filePath = null, ?string $sheetName = null, ?User $actor = null): array
    {
        if ($actor !== null && (! $actor->is_active || (! $actor->isGa() && ! $actor->isAdmin()))) {
            throw new InvalidArgumentException(__('finance_controls.import_actor'));
        }
        $path = $filePath ?: $this->resolveDefaultFilePath();

        if (! file_exists($path)) {
            throw new InvalidArgumentException("File [{$path}] tidak ditemukan.");
        }

        app(FileInspectionService::class)->inspectPath($path, basename($path), 'employee_spreadsheet', 'import_file');
        $spreadsheet = IOFactory::load($path);

        // Find sheet: prioritize "Form Responses 1" or "Form Response 1"
        $targetSheet = null;
        if ($sheetName) {
            $targetSheet = $spreadsheet->getSheetByName($sheetName);
        } else {
            foreach ($spreadsheet->getSheetNames() as $name) {
                if (in_array(strtolower(trim($name)), ['form responses 1', 'form response 1'], true)) {
                    $targetSheet = $spreadsheet->getSheetByName($name);
                    break;
                }
            }
        }

        if (! $targetSheet) {
            $targetSheet = $spreadsheet->getActiveSheet();
        }

        $highestRow = $targetSheet->getHighestRow();
        $createdCount = 0;
        $updatedCount = 0;
        $totalProcessed = 0;
        $departmentSkippedCount = 0;

        DB::transaction(function () use (
            $targetSheet,
            $highestRow,
            $actor,
            &$createdCount,
            &$updatedCount,
            &$totalProcessed,
            &$departmentSkippedCount
        ) {
            // Pass 1: parse and validate every non-empty row against active master departments BEFORE any DB write.
            $activeByKey = [];
            foreach (Department::query()->where('is_active', true)->orderBy('id')->get(['id', 'name']) as $department) {
                $activeByKey[Department::normalizedKey($department->name)] = $department;
            }

            /** @var list<array{name: string, department_id: int, bank: string, account: string, holder: string}> $parsedRows */
            $parsedRows = [];
            /** @var array<int, int> $matchedDepartmentIds */
            $matchedDepartmentIds = [];

            for ($row = 2; $row <= $highestRow; $row++) {
                $name = trim((string) $targetSheet->getCell('C'.$row)->getValue());
                $dept = trim((string) $targetSheet->getCell('D'.$row)->getValue());
                $bank = trim((string) $targetSheet->getCell('E'.$row)->getValue());
                $holder = trim((string) $targetSheet->getCell('F'.$row)->getValue());
                $rawAccount = trim((string) $targetSheet->getCell('G'.$row)->getValue());

                // Skip empty row
                if ($name === '' && $rawAccount === '') {
                    continue;
                }

                if ($name === '') {
                    continue;
                }

                $normalizedDept = Department::normalizeName($dept);
                if ($normalizedDept === '') {
                    throw new InvalidArgumentException(__('departments.import.empty_department', [
                        'row' => $row,
                        'name' => $name,
                    ]));
                }

                $deptKey = Department::normalizedKey($normalizedDept);
                if (! isset($activeByKey[$deptKey])) {
                    throw new InvalidArgumentException(__('departments.import.unknown_or_inactive_department', [
                        'row' => $row,
                        'name' => $name,
                        'department' => $normalizedDept,
                    ]));
                }

                $matchedDept = $activeByKey[$deptKey];
                $matchedDepartmentIds[(int) $matchedDept->id] = (int) $matchedDept->id;

                // Clean account number: remove non-digits (quotes, hyphens, parentheses, spaces)
                $cleanAccount = (string) preg_replace('/[^0-9]/', '', $rawAccount);

                // Standardize bank name to uppercase
                $cleanBank = strtoupper(trim($bank));

                // Account holder name defaults to employee name if empty
                $cleanHolder = $holder !== '' ? $holder : $name;

                $resolvedBank = $cleanBank !== '' ? $cleanBank : 'BCA';

                $parsedRows[] = [
                    'name' => $name,
                    'department_id' => (int) $matchedDept->id,
                    'bank' => $resolvedBank,
                    'account' => $cleanAccount,
                    'holder' => $cleanHolder,
                ];
            }

            // Pass 2: lock departments in ascending ID order before locking employees.
            $departmentIds = array_values($matchedDepartmentIds);
            sort($departmentIds);
            $lockedDepartments = $departmentIds === []
                ? collect()
                : Department::query()->whereIn('id', $departmentIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($departmentIds as $departmentId) {
                $locked = $lockedDepartments->get($departmentId);
                if (! $locked instanceof Department || ! $locked->is_active) {
                    throw new InvalidArgumentException(__('departments.import.department_became_inactive', [
                        'id' => $departmentId,
                    ]));
                }
            }

            $bankService = app(EmployeeBankAccountService::class);
            $audit = app(LocalFinanceAuditService::class);
            $canChangeDepartment = $actor === null || $actor->isAdmin();

            foreach ($parsedRows as $rowData) {
                /** @var Department $targetDepartment */
                $targetDepartment = $lockedDepartments->get($rowData['department_id']);
                $name = $rowData['name'];
                $resolvedBank = $rowData['bank'];
                $cleanAccount = $rowData['account'];
                $cleanHolder = $rowData['holder'];

                $existingEmployee = Employee::where('name', $name)->lockForUpdate()->first();

                if (! $existingEmployee) {
                    $employee = new Employee([
                        'name' => $name,
                        'department_id' => $targetDepartment->id,
                        'department' => $targetDepartment->name,
                        'bank_name' => $resolvedBank,
                        'account_number' => $cleanAccount,
                        'account_holder_name' => $cleanHolder,
                        'is_active' => true,
                    ]);
                    $employee->skipInitialBankProvision = true;
                    $employee->save();

                    if ($resolvedBank !== '' && $cleanAccount !== '' && $cleanHolder !== '') {
                        if ($actor !== null) {
                            $bankService->create($employee, [
                                'bank_name' => $resolvedBank,
                                'account_number' => $cleanAccount,
                                'account_holder_name' => $cleanHolder,
                            ], $actor, makePrimary: true);
                        } else {
                            EmployeeBankAccount::create([
                                'employee_id' => $employee->id,
                                'bank_name' => $resolvedBank,
                                'account_number' => $cleanAccount,
                                'account_holder_name' => $cleanHolder,
                                'label' => null,
                                'is_primary' => true,
                                'primary_slot' => 1,
                                'is_active' => true,
                            ]);
                        }
                    }

                    $createdCount++;
                } else {
                    $currentDepartmentId = $existingEmployee->department_id !== null ? (int) $existingEmployee->department_id : null;
                    $departmentDiffers = $currentDepartmentId !== (int) $targetDepartment->id;

                    if ($departmentDiffers && ! $canChangeDepartment) {
                        $departmentSkippedCount++;
                        $existingDeptActive = $currentDepartmentId !== null
                            && Department::query()->whereKey($currentDepartmentId)->where('is_active', true)->exists();
                        if ($existingDeptActive && ! $existingEmployee->is_active) {
                            $existingEmployee->fill(['is_active' => true])->save();
                        }
                    } else {
                        $previousDepartmentId = $currentDepartmentId;
                        $previousDepartmentName = $existingEmployee->department;

                        $existingEmployee->fill([
                            'department_id' => $targetDepartment->id,
                            'department' => $targetDepartment->name,
                            'is_active' => true,
                        ])->save();

                        if ($departmentDiffers && $actor !== null) {
                            $audit->record(
                                $existingEmployee,
                                'employee_department_changed',
                                $actor,
                                [
                                    'department_id' => $previousDepartmentId,
                                    'department' => $previousDepartmentName,
                                ],
                                [
                                    'department_id' => $targetDepartment->id,
                                    'department' => $targetDepartment->name,
                                    'source' => 'excel_import',
                                ]
                            );
                        }
                    }

                    if ($resolvedBank !== '' && $cleanAccount !== '' && $cleanHolder !== '') {
                        $matchedAccount = EmployeeBankAccount::where('employee_id', $existingEmployee->id)
                            ->whereRaw('LOWER(bank_name) = ?', [strtolower($resolvedBank)])
                            ->where('account_number', $cleanAccount)
                            ->lockForUpdate()
                            ->first();

                        if ($matchedAccount) {
                            if ($matchedAccount->account_holder_name !== $cleanHolder) {
                                if ($actor !== null) {
                                    $bankService->update($existingEmployee, $matchedAccount, [
                                        'bank_name' => $resolvedBank,
                                        'account_number' => $cleanAccount,
                                        'account_holder_name' => $cleanHolder,
                                        'label' => $matchedAccount->label,
                                    ], $actor);
                                } else {
                                    $matchedAccount->bankChangeActor = $actor;
                                    $matchedAccount->update(['account_holder_name' => $cleanHolder]);
                                }
                            }
                        } else {
                            $hasAnyAccount = EmployeeBankAccount::where('employee_id', $existingEmployee->id)->lockForUpdate()->exists();
                            if ($actor !== null) {
                                $bankService->create($existingEmployee, [
                                    'bank_name' => $resolvedBank,
                                    'account_number' => $cleanAccount,
                                    'account_holder_name' => $cleanHolder,
                                ], $actor, makePrimary: ! $hasAnyAccount);
                            } else {
                                $newAcc = EmployeeBankAccount::create([
                                    'employee_id' => $existingEmployee->id,
                                    'bank_name' => $resolvedBank,
                                    'account_number' => $cleanAccount,
                                    'account_holder_name' => $cleanHolder,
                                    'label' => null,
                                    'is_primary' => ! $hasAnyAccount,
                                    'primary_slot' => ! $hasAnyAccount ? 1 : null,
                                    'is_active' => true,
                                ]);
                                if ($newAcc->is_primary) {
                                    $bankService->syncEmployeePrimaryMirror($existingEmployee, $newAcc);
                                }
                            }
                        }
                    }

                    $updatedCount++;
                }

                $totalProcessed++;
            }
        });

        return [
            'total' => $totalProcessed,
            'created' => $createdCount,
            'updated' => $updatedCount,
            'department_skipped' => $departmentSkippedCount,
        ];
    }
}

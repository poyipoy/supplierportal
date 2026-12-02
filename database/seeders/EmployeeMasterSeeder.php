<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Services\Employee\EmployeeExcelImportService;
use Illuminate\Database\Seeder;

class EmployeeMasterSeeder extends Seeder
{
    /** @var list<string> */
    private const DEFAULT_DEPARTMENTS = [
        'PRODUCTION',
        'SALES',
        'LOGISTIC & WAREHOUSE',
        'FINANCE, ACC & HRGA',
        'INV, PROC & IT',
    ];

    /**
     * Run the database seeds.
     */
    public function run(EmployeeExcelImportService $importer): void
    {
        foreach (self::DEFAULT_DEPARTMENTS as $departmentName) {
            $exists = Department::query()
                ->whereRaw('LOWER(name) = ?', [Department::normalizedKey($departmentName)])
                ->exists();

            if (! $exists) {
                Department::create([
                    'name' => $departmentName,
                    'is_active' => true,
                ]);
            }
        }

        $filePath = $importer->resolveDefaultFilePath();

        if (file_exists($filePath)) {
            $importer->import($filePath);
        }
    }
}

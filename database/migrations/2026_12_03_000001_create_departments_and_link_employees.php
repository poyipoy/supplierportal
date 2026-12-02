<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique('departments_name_unique');
            $table->foreignId('head_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'name'], 'departments_active_name_idx');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->foreignId('department_id')
                ->nullable()
                ->after('department')
                ->constrained('departments')
                ->restrictOnDelete();

            $table->index(['department_id', 'is_active'], 'employees_department_active_idx');
        });

        DB::transaction(function (): void {
            $rows = DB::table('employees')
                ->select(['id', 'department'])
                ->orderBy('id')
                ->get();

            if ($rows->isEmpty()) {
                return;
            }

            /** @var array<string, array{variants: array<string, int>, employee_ids: list<int>}> $groups */
            $groups = [];

            foreach ($rows as $row) {
                $collapsed = trim((string) preg_replace('/\s+/u', ' ', (string) $row->department));
                if ($collapsed === '') {
                    continue;
                }

                $key = mb_strtolower($collapsed, 'UTF-8');
                if (! isset($groups[$key])) {
                    $groups[$key] = ['variants' => [], 'employee_ids' => []];
                }

                $groups[$key]['variants'][$collapsed] = ($groups[$key]['variants'][$collapsed] ?? 0) + 1;
                $groups[$key]['employee_ids'][] = (int) $row->id;
            }

            if ($groups === []) {
                return;
            }

            ksort($groups, SORT_STRING);
            $now = now();

            foreach ($groups as $group) {
                $variants = $group['variants'];
                uksort($variants, static function (string $a, string $b) use ($variants): int {
                    $countCmp = $variants[$b] <=> $variants[$a];

                    return $countCmp !== 0 ? $countCmp : strcmp($a, $b);
                });

                $canonicalName = mb_substr((string) array_key_first($variants), 0, 100, 'UTF-8');

                $departmentId = DB::table('departments')->insertGetId([
                    'name' => $canonicalName,
                    'head_employee_id' => null,
                    'is_active' => true,
                    'created_by' => null,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach (array_chunk($group['employee_ids'], 500) as $idChunk) {
                    DB::table('employees')
                        ->whereIn('id', $idChunk)
                        ->update([
                            'department_id' => $departmentId,
                            'department' => $canonicalName,
                        ]);
                }
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('master_data_audit_logs')
            && DB::table('master_data_audit_logs')->where('entity_type', 'department')->exists()) {
            throw new RuntimeException('Cannot roll back departments: department audit history exists.');
        }

        if (Schema::hasTable('departments')
            && DB::table('departments')->whereNotNull('head_employee_id')->exists()) {
            throw new RuntimeException('Cannot roll back departments: one or more departments have a head_employee_id assigned.');
        }

        if (Schema::hasColumn('employees', 'department_id')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropForeign(['department_id']);
                $table->dropIndex('employees_department_active_idx');
                $table->dropColumn('department_id');
            });
        }

        Schema::dropIfExists('departments');
    }
};

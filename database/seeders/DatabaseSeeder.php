<?php

namespace Database\Seeders;

use App\Models\ExchangeRate;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DatabaseSeeder must not run in production.');
        }

        // ─── Admin ───
        $admin = new User;
        $admin->forceFill([
            'name' => 'Administrator',
            'email' => 'admin@adasi.com',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ])->save();

        // ─── Purchasing ───
        $purchasing = new User;
        $purchasing->forceFill([
            'name' => 'Purchasing ADASI',
            'email' => 'purchasing@adasi.com',
            'password' => Hash::make('password'),
            'role' => 'purchasing',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ])->save();

        // ─── QC ───
        $qc = new User;
        $qc->forceFill([
            'name' => 'QC Inspector',
            'email' => 'qc@adasi.com',
            'password' => Hash::make('password'),
            'role' => 'qc',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ])->save();

        // ─── Supplier 1 ───
        $supplier1 = new User;
        $supplier1->forceFill([
            'name' => 'Supplier Satu',
            'email' => 'supplier1@test.com',
            'password' => Hash::make('password'),
            'role' => 'supplier',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ])->save();

        $supplier1->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create([
            'user_id' => $supplier1->id,
            'company_name' => 'PT. Supplier Satu',
            'address' => 'Jl. Industri No. 1, Karawang',
            'phone' => '021-12345678',
            'npwp' => '01.234.567.8-012.000',
            'category' => 'Steel',
        ]);

        // ─── Supplier 2 ───
        $supplier2 = new User;
        $supplier2->forceFill([
            'name' => 'Supplier Dua',
            'email' => 'supplier2@test.com',
            'password' => Hash::make('password'),
            'role' => 'supplier',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ])->save();

        $supplier2->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create([
            'user_id' => $supplier2->id,
            'company_name' => 'PT. Supplier Dua',
            'address' => 'Jl. Industri No. 2, Bekasi',
            'phone' => '021-87654321',
            'npwp' => '09.876.543.2-098.000',
            'category' => 'Steel',
        ]);

        // ─── Exchange Rates (valid_from: hari ini) ───
        ExchangeRate::create([
            'currency' => ExchangeRate::CURRENCY_USD,
            'rate_to_idr' => 16200.0000,
            'valid_from' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        ExchangeRate::create([
            'currency' => ExchangeRate::CURRENCY_JPY,
            'rate_to_idr' => 108.0000,
            'valid_from' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        ExchangeRate::create([
            'currency' => ExchangeRate::CURRENCY_IDR,
            'rate_to_idr' => 1.0000,
            'valid_from' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        ExchangeRate::create([
            'currency' => ExchangeRate::CURRENCY_CNY,
            'rate_to_idr' => 2250.0000,
            'valid_from' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        $this->call(EmployeeMasterSeeder::class);
        $this->call(LocalInvoiceSampleSeeder::class);
        $this->call(MenuSeeder::class);
    }
}

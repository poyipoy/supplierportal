<?php

use Database\Seeders\SupplierAuditTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Mengisi template checklist Supplier Audit v1 otomatis saat migrate,
 * sehingga tidak perlu langkah seeder manual per environment.
 * Seeder idempoten per [code, version]; aman dijalankan ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Versi 1 saja: template berikutnya butuh kolom dari migrasi yang lebih baru (2026_12_05_*).
        (new SupplierAuditTemplateSeeder)->seedVersion(1);
    }

    public function down(): void
    {
        // Sengaja kosong: template bisa sudah dirujuk audit (FK restrict).
        // Tabelnya dihapus oleh down() migrasi 2026_10_09_000001.
    }
};

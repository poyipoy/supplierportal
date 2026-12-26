<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Import Supplier Legal Documents (KPI 6 Legalitas, 5%):
 * Dedicated table isolated from Local Supplier `supplier_master_documents`,
 * storing private files through polymorphic `attachments` (`FileInspectionService` profile `vendor`).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        if (! Schema::hasTable('supplier_import_legal_documents')) {
            Schema::create('supplier_import_legal_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('supplier_id')->constrained('users')->cascadeOnDelete();
                $table->string('doc_type', 32);
                $table->string('document_number', 120)->nullable();
                $table->date('expires_at')->nullable();
                $table->string('status', 20)->default('PENDING');
                $table->foreignId('attachment_id')->nullable()->constrained('attachments')->restrictOnDelete();
                $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
                $table->string('uploaded_by_role', 20);
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_notes')->nullable();
                $table->timestamps();

                $table->index(['supplier_id', 'doc_type', 'status', 'id'], 'sild_supplier_type_status_idx');
                $table->index(['status', 'created_at'], 'sild_status_created_idx');
            });
        }

        if (! $this->constraintExists('supplier_import_legal_documents', 'sild_doc_type_chk')) {
            DB::statement("ALTER TABLE supplier_import_legal_documents ADD CONSTRAINT sild_doc_type_chk CHECK (doc_type IN ('business_license', 'export_license', 'iso_certificate'))");
        }

        if (! $this->constraintExists('supplier_import_legal_documents', 'sild_status_chk')) {
            DB::statement("ALTER TABLE supplier_import_legal_documents ADD CONSTRAINT sild_status_chk CHECK (status IN ('PENDING', 'VERIFIED', 'REJECTED'))");
        }

        if (! $this->constraintExists('supplier_import_legal_documents', 'sild_review_consistency_chk')) {
            // Non-FK columns only for MySQL 8.0 + MariaDB 11.4 compatibility.
            DB::statement("ALTER TABLE supplier_import_legal_documents ADD CONSTRAINT sild_review_consistency_chk CHECK ((status = 'PENDING' AND reviewed_at IS NULL) OR (status = 'VERIFIED' AND reviewed_at IS NOT NULL) OR (status = 'REJECTED' AND reviewed_at IS NOT NULL AND review_notes IS NOT NULL AND review_notes <> ''))");
        }
    }

    public function down(): void
    {
        $this->requireMysql();

        if (! Schema::hasTable('supplier_import_legal_documents')) {
            return;
        }

        if (DB::table('supplier_import_legal_documents')->exists()) {
            throw new RuntimeException('Cannot roll back supplier_import_legal_documents while legal document records exist.');
        }

        Schema::dropIfExists('supplier_import_legal_documents');
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        return DB::table('information_schema.table_constraints')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('constraint_name', $constraintName)
            ->exists();
    }

    private function requireMysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Import legal documents migration requires the project MySQL/MariaDB database platform.');
        }
    }
};

<?php

namespace Tests\Feature\Scorecard;

use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Policies\AttachmentPolicy;
use App\Services\VendorMaster\ImportSupplierLegalDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class ImportSupplierLegalDocumentTest extends TestCase
{
    use RefreshDatabase;

    private function createImportSupplier(string $name = 'PT Import Steel'): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->firstOrCreate(['scope' => 'import']);

        return $user->fresh();
    }

    private function createLocalOnlySupplier(): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => 'PT Local Only']);
        $user->supplierScopes()->where('scope', 'import')->delete();
        $user->supplierScopes()->firstOrCreate(['scope' => 'local']);

        return $user->fresh();
    }

    private function fakePdf(string $name = 'license.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, NativeFileFixtures::pdf($name));
    }

    public function test_supplier_upload_creates_pending_and_preserves_existing_active_verified_document(): void
    {
        Storage::fake('private');

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = $this->createImportSupplier();

        // Purchasing uploads initial verified Business License (active, non-expired).
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.store', $supplier), [
                'doc_type' => SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE,
                'document_number' => 'BL-2026-001',
                'expires_at' => '2027-12-31',
                'file' => $this->fakePdf('bl-v1.pdf'),
            ])
            ->assertRedirect(route('purchasing.import-suppliers.show', $supplier));

        $v1 = SupplierImportLegalDocument::query()->firstOrFail();
        $this->assertSame(SupplierImportLegalDocument::STATUS_VERIFIED, $v1->status);
        $this->assertNotNull($v1->attachment_id);
        $this->assertNotNull($v1->reviewed_at);

        // Supplier uploads renewal → PENDING. Existing v1 must remain active!
        $this->actingAs($supplier)
            ->post(route('supplier.company-profile.legal-documents.store'), [
                'doc_type' => SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE,
                'document_number' => 'BL-2027-002',
                'expires_at' => '2028-12-31',
                'file' => $this->fakePdf('bl-v2.pdf'),
            ])
            ->assertRedirect(route('supplier.company-profile.show'));

        $v2 = SupplierImportLegalDocument::query()->latest('id')->firstOrFail();
        $this->assertSame(SupplierImportLegalDocument::STATUS_PENDING, $v2->status);
        $this->assertNull($v2->reviewed_at);

        $summary = app(ImportSupplierLegalDocumentService::class)->summaryForSupplier($supplier, '2026-12-24');
        $slot = $summary[SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE];
        $this->assertSame('active', $slot['effective_status']);
        $this->assertSame($v1->id, $slot['active']?->id);
        $this->assertSame($v2->id, $slot['pending']?->id);

        // Purchasing approves renewal → v2 becomes latest active VERIFIED.
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.review', $v2), [
                'decision' => 'approve',
            ])
            ->assertRedirect(route('purchasing.import-suppliers.show', $supplier));

        $summaryAfter = app(ImportSupplierLegalDocumentService::class)->summaryForSupplier($supplier, '2026-12-24');
        $this->assertSame($v2->id, $summaryAfter[SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE]['active']?->id);
        $this->assertNull($summaryAfter[SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE]['pending']);
    }

    public function test_rejection_requires_review_notes_and_cannot_review_twice(): void
    {
        Storage::fake('private');

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = $this->createImportSupplier();

        $this->actingAs($supplier)
            ->post(route('supplier.company-profile.legal-documents.store'), [
                'doc_type' => SupplierImportLegalDocument::TYPE_ISO_CERTIFICATE,
                'document_number' => 'ISO-9001',
                'expires_at' => '',
                'file' => $this->fakePdf('iso.pdf'),
            ])
            ->assertRedirect();

        $doc = SupplierImportLegalDocument::query()->firstOrFail();
        $this->assertNull($doc->expires_at);

        // Missing review_notes fails validation.
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.review', $doc), [
                'decision' => 'reject',
            ])
            ->assertSessionHasErrors('review_notes');

        // Reject with notes succeeds.
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.review', $doc), [
                'decision' => 'reject',
                'review_notes' => 'Certificate scan is blurred.',
            ])
            ->assertRedirect(route('purchasing.import-suppliers.show', $supplier));

        $doc->refresh();
        $this->assertSame(SupplierImportLegalDocument::STATUS_REJECTED, $doc->status);
        $this->assertSame('Certificate scan is blurred.', $doc->review_notes);

        // Second review attempt is rejected cleanly.
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.review', $doc), [
                'decision' => 'approve',
            ])
            ->assertSessionHas('error');
    }

    public function test_authorization_isolates_local_suppliers_cross_supplier_attachments_and_non_staff_reviewers(): void
    {
        Storage::fake('private');

        $admin = User::factory()->create(['role' => 'admin']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $qc = User::factory()->create(['role' => 'qc']);
        $supplierA = $this->createImportSupplier('Supplier A');
        $supplierB = $this->createImportSupplier('Supplier B');
        $localOnly = $this->createLocalOnlySupplier();

        // Admin can upload on behalf of import supplier (auto-verified, perpetual expires_at = null).
        $this->actingAs($admin)
            ->post(route('admin.import-suppliers.legal-documents.store', $supplierA), [
                'doc_type' => SupplierImportLegalDocument::TYPE_EXPORT_LICENSE,
                'document_number' => 'EXP-001',
                'file' => $this->fakePdf('export.pdf'),
            ])
            ->assertRedirect();

        $doc = SupplierImportLegalDocument::query()->with('attachment')->firstOrFail();
        $this->assertTrue($doc->isActiveOn('2030-01-01'), 'Perpetual verified document remains active without expires_at.');

        // Local-only supplier cannot upload via import company profile route.
        $this->actingAs($localOnly)
            ->post(route('supplier.company-profile.legal-documents.store'), [
                'doc_type' => SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE,
                'file' => $this->fakePdf('local.pdf'),
            ])
            ->assertForbidden();

        // Purchasing cannot upload import legal documents for a local-only vendor (404).
        $this->actingAs($purchasing)
            ->post(route('purchasing.import-suppliers.legal-documents.store', $localOnly), [
                'doc_type' => SupplierImportLegalDocument::TYPE_BUSINESS_LICENSE,
                'file' => $this->fakePdf('local.pdf'),
            ])
            ->assertNotFound();

        // Attachment authorization: owner (import), purchasing, and admin allowed; other supplier, local-only, and QC denied.
        $policy = app(AttachmentPolicy::class);
        $attachment = $doc->attachment->setRelation('attachable', $doc);
        $this->assertTrue($policy->view($supplierA, $attachment));
        $this->assertTrue($policy->view($purchasing, $attachment));
        $this->assertTrue($policy->view($admin, $attachment));
        $this->assertFalse($policy->view($supplierB, $attachment));
        $this->assertFalse($policy->view($localOnly, $attachment));
        $this->assertFalse($policy->view($qc, $attachment));

        // Supplier cannot call internal review route.
        $this->actingAs($supplierA)
            ->post(route('purchasing.import-suppliers.legal-documents.review', $doc), ['decision' => 'approve'])
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

/**
 * Supplier Profile > Request changes on the Flush surface: a profile form (General | Contact | PIC
 * as Infor field rows, master values in data-change-original) and a separate bank account form.
 */
class SupplierVendorProfileChangeFormsTest extends TestCase
{
    use RefreshDatabase;

    private function localSupplier(): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::where('supplier_id', $user->id)->delete();
        SupplierScope::create(['supplier_id' => $user->id, 'scope' => 'local']);

        Supplier::create([
            'user_id' => $user->id,
            'company_name' => 'PT Baja Unggul',
            'category' => 'Barang',
            'vendor_category' => 'Jasa',
            'is_pkp' => false,
            'npwp' => '01.234.567.8-999.000',
            'phone' => '021-555555',
            'address' => 'Kawasan Industri MM2100',
            'pic_name' => 'Budi Santoso',
            'pic_email' => 'budi@bajaunggul.test',
            'pic_phone' => '08123456789',
            'payment_term_days' => 30,
        ]);

        return $user;
    }

    private function bankDocument(User $user): SupplierMasterDocument
    {
        Storage::fake('private');
        $stored = app(FileInspectionService::class)->storeUpload(
            NativeFileFixtures::upload('bank.pdf', 10),
            'vendor',
            'vendor-documents/bank-flush-test.pdf'
        );

        return SupplierMasterDocument::create([
            'supplier_id' => $user->id,
            'document_type' => SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING,
            'file_path' => $stored['file_path'],
            'original_filename' => 'surat-rekening.pdf',
            'mime_type' => $stored['file_type'],
            'file_size' => $stored['file_size'],
            'file_inspection_id' => $stored['file_inspection_id'],
            'uploaded_by' => $user->id,
        ]);
    }

    private function formHtml(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/<form\b[^>]*\bid="'.$id.'"[^>]*>(.*?)<\/form>/s', $html, $match), "form #{$id} not rendered");

        return $match[0];
    }

    public function test_flush_renders_separate_profile_and_bank_forms_with_master_originals(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $user = $this->localSupplier();

        $html = $this->actingAs($user)->get(route('local-supplier.vendor-profile.show'))->assertOk()->getContent();
        $profile = $this->formHtml($html, 'vendorProfileChangeForm');
        $bank = $this->formHtml($html, 'vendorBankChangeForm');

        $this->assertStringContainsString('x-data="vendorChangeForm"', $profile);
        $this->assertStringContainsString('ui-infor-form__field-row', $profile);
        $this->assertStringContainsString('ui-record-columns--3', $profile);
        foreach (['company_name' => 'PT Baja Unggul', 'vendor_category' => 'Jasa', 'is_pkp' => '0', 'npwp' => '01.234.567.8-999.000', 'phone' => '021-555555', 'address' => 'Kawasan Industri MM2100', 'pic_name' => 'Budi Santoso', 'pic_email' => 'budi@bajaunggul.test', 'pic_phone' => '08123456789'] as $name => $original) {
            $this->assertMatchesRegularExpression('/name="'.$name.'"[^>]*data-change-original="'.preg_quote($original, '/').'"/', $profile, "{$name} original");
            $this->assertStringContainsString("isChanged('{$name}')", $profile);
        }
        $this->assertStringNotContainsString('name="bank_name"', $profile);
        $this->assertStringContainsString(__('local_procurement.vendor_ui.submit_profile_change'), $profile);
        $this->assertStringContainsString('x-bind:disabled="!hasChanges"', $profile);

        // The bank form carries only the four bank fields, each required.
        foreach (['company_name', 'phone', 'pic_name', 'npwp'] as $profileField) {
            $this->assertStringNotContainsString('name="'.$profileField.'"', $bank);
        }
        foreach (['account_number', 'account_holder_name', 'bank_confirmation_document_id'] as $bankField) {
            $this->assertMatchesRegularExpression('/name="'.$bankField.'"[^>]*\brequired\b|\brequired\b[^>]*name="'.$bankField.'"/', $bank, "{$bankField} required");
        }
        $this->assertStringContainsString('name="bank_name"', $bank);

        // The card-surface single form is not rendered on flush.
        $this->assertStringNotContainsString(__('local_procurement.vendor_ui.submit_change'), $html);
    }

    public function test_bank_form_without_declaration_document_explains_and_links_to_the_documents_tab(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $user = $this->localSupplier();

        $bank = $this->formHtml($this->actingAs($user)->get(route('local-supplier.vendor-profile.show'))->getContent(), 'vendorBankChangeForm');

        $this->assertStringContainsString('id="vendorBankDocumentMissing"', $bank);
        $this->assertStringContainsString(__('local_procurement.vendor_ui.open_documents_tab'), $bank);
        $this->assertStringContainsString('openDocuments()', $bank);
        $this->assertMatchesRegularExpression('/<button type="submit"[^>]*disabled[^>]*aria-describedby="vendorBankDocumentMissing"/', $bank);
    }

    public function test_bank_form_lists_owned_declaration_documents_and_submits_a_bank_only_request(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $user = $this->localSupplier();
        $document = $this->bankDocument($user);

        $bank = $this->formHtml($this->actingAs($user)->get(route('local-supplier.vendor-profile.show'))->getContent(), 'vendorBankChangeForm');
        $this->assertStringContainsString('value="'.$document->hash.'"', $bank);
        $this->assertStringNotContainsString('id="vendorBankDocumentMissing"', $bank);

        // Exactly what the bank form posts.
        $this->actingAs($user)->post(route('local-supplier.vendor-profile.change-requests.store'), [
            'bank_name' => 'Mandiri',
            'account_number' => '987654321',
            'account_holder_name' => 'PT Baja Unggul',
            'bank_confirmation_document_id' => $document->hash,
        ])->assertRedirect()->assertSessionHas('success');

        $request = SupplierChangeRequest::where('supplier_id', $user->id)->sole();
        $this->assertSame(SupplierChangeRequest::TYPE_BANK_ACCOUNT, $request->change_type);
        $this->assertEqualsCanonicalizing(
            ['bank_name', 'account_number', 'account_holder_name', 'bank_confirmation_document_id'],
            array_keys($request->proposed_data)
        );
    }

    public function test_failed_bank_submit_shows_inline_errors_and_keeps_the_profile_master_values(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $user = $this->localSupplier();
        $show = route('local-supplier.vendor-profile.show');

        $html = $this->actingAs($user)->from($show)->followingRedirects()
            ->post(route('local-supplier.vendor-profile.change-requests.store'), ['bank_name' => 'Mandiri', 'account_number' => '123'])
            ->assertOk()
            ->getContent();

        $bank = $this->formHtml($html, 'vendorBankChangeForm');
        $this->assertMatchesRegularExpression('/name="account_holder_name"[^>]*aria-invalid="true" aria-describedby="account_holder_name-error"/', $bank);
        $this->assertStringContainsString('id="account_holder_name-error"', $bank);
        $this->assertMatchesRegularExpression('/name="account_number" value="123"/', $bank);

        $profile = $this->formHtml($html, 'vendorProfileChangeForm');
        $this->assertMatchesRegularExpression('/name="company_name" value="PT Baja Unggul"/', $profile);
        $this->assertDatabaseCount('supplier_change_requests', 0);
    }

    public function test_card_surface_keeps_the_single_change_form(): void
    {
        config(['ui.flush_layout.enabled' => false]);
        $user = $this->localSupplier();

        $html = $this->actingAs($user)->get(route('local-supplier.vendor-profile.show'))->assertOk()->getContent();

        $this->assertStringContainsString(__('local_procurement.vendor_ui.submit_change'), $html);
        $this->assertStringNotContainsString('vendorProfileChangeForm', $html);
        $this->assertStringNotContainsString('vendorBankChangeForm', $html);
    }

    public function test_both_forms_submit_async_and_guard_the_other_forms_unsent_input(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $user = $this->localSupplier();

        $html = $this->actingAs($user)->get(route('local-supplier.vendor-profile.show'))->assertOk()->getContent();

        foreach (['vendorProfileChangeForm' => 'vendorBankChangeForm', 'vendorBankChangeForm' => 'vendorProfileChangeForm'] as $form => $peer) {
            $this->assertMatchesRegularExpression('/<form\b[^>]*id="'.$form.'"[^>]*data-async-submit[^>]*data-peer-form="'.$peer.'"/s', $html);
        }
        $this->assertMatchesRegularExpression('/<form\b[^>]*id="vendorProfileChangeForm"[^>]*x-on:submit="confirmSubmit\(\$event\)"/s', $html);

        // Bank fields start empty, so anything typed there counts as unsent input.
        $bank = $this->formHtml($html, 'vendorBankChangeForm');
        foreach (['bank_name', 'account_number', 'account_holder_name', 'bank_confirmation_document_id'] as $name) {
            $this->assertMatchesRegularExpression('/<(?:input|select)\b(?=[^>]*\bname="'.$name.'")(?=[^>]*\bdata-change-original="")[^>]*>/', $bank, "{$name} has an empty original");
        }
    }

    public function test_async_submit_answers_json_redirect_and_flashes_success(): void
    {
        $user = $this->localSupplier();

        $this->actingAs($user)
            ->postJson(route('local-supplier.vendor-profile.change-requests.store'), ['phone' => '021-999999'])
            ->assertOk()
            ->assertExactJson(['redirect' => route('local-supplier.vendor-profile.show')])
            ->assertSessionHas('success', __('local_procurement.vendor_ui.change_submitted'));

        $this->assertSame(SupplierChangeRequest::TYPE_PROFILE, SupplierChangeRequest::where('supplier_id', $user->id)->sole()->change_type);
    }

    public function test_async_bank_validation_failure_is_a_422_without_reload(): void
    {
        $user = $this->localSupplier();

        $this->actingAs($user)
            ->postJson(route('local-supplier.vendor-profile.change-requests.store'), ['bank_name' => 'Mandiri'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['account_number', 'account_holder_name', 'bank_confirmation_document_id']);

        $this->assertDatabaseCount('supplier_change_requests', 0);
    }
}

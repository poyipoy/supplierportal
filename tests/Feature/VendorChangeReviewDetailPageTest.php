<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pending vendor change requests can be reviewed on the vendor detail page (Finance Vendor
 * Master and Purchasing Local Vendors), not only on the list. The panel posts to the same
 * approve/reject routes the list grid uses.
 */
class VendorChangeReviewDetailPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function reviewerPages(): array
    {
        return [
            'finance' => ['finance', 'finance.vendor-master.show', 'finance.vendor-change-requests.approve', 'finance.vendor-change-requests.reject', 'finance-vendor'],
            'purchasing' => ['purchasing', 'purchasing.local-vendors.show', 'purchasing.local-vendors.change-requests.approve', 'purchasing.local-vendors.change-requests.reject', 'purchasing-vendor'],
        ];
    }

    #[DataProvider('reviewerPages')]
    public function test_detail_page_shows_pending_request_with_approve_and_reject(string $role, string $showRoute, string $approveRoute, string $rejectRoute, string $prefix): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $reviewer = User::factory()->create(['role' => $role]);

        $response = $this->actingAs($reviewer)->get(route($showRoute, $vendor))->assertOk();

        $response->assertSee('id="'.$prefix.'-review-tab"', false);
        $response->assertSee(__('local_procurement.vendor_review.pending_tab'));
        // The review pane opens first; the bank history pane waits behind its tab.
        $this->assertMatchesRegularExpression('/id="'.$prefix.'-review"[^>]*tabindex="0"[^>]*data-record-pane\s*>/', $response->getContent());
        $this->assertMatchesRegularExpression('/id="'.$prefix.'-banks"[^>]*\shidden/', $response->getContent());

        $base = $prefix.'-cr-'.$request->getRouteKey();
        $response->assertSee('PT Baja Lama');
        $response->assertSee('PT Baja Baru');
        $response->assertSee(__('local_procurement.vendor_review.status_changed'));
        $response->assertSee('data-ui-modal-open="#'.$base.'-approve"', false);
        $response->assertSee('data-ui-modal-open="#'.$base.'-reject"', false);
        $response->assertSee('action="'.route($approveRoute, $request, false).'"', false);
        $response->assertSee('action="'.route($rejectRoute, $request, false).'"', false);
        $response->assertSee('name="_review_request" value="'.$request->getRouteKey().'"', false);
    }

    public function test_no_review_tab_without_pending_request_and_contact_changes_stay_on_import_review(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $request->update(['change_type' => SupplierChangeRequest::TYPE_CONTACT, 'proposed_data' => ['pic_name' => 'PIC Baru']]);
        $finance = User::factory()->create(['role' => 'finance']);

        $response = $this->actingAs($finance)->get(route('finance.vendor-master.show', $vendor))->assertOk();

        $response->assertDontSee('id="finance-vendor-review"', false);
        $response->assertDontSee('-approve"', false);
        $this->assertDoesNotMatchRegularExpression('/id="finance-vendor-banks"[^>]*\shidden/', $response->getContent());
    }

    public function test_bank_change_without_statement_letter_blocks_approval_but_allows_rejection(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $request->update([
            'change_type' => SupplierChangeRequest::TYPE_BANK_ACCOUNT,
            'proposed_data' => ['bank_name' => 'Mandiri', 'account_number' => '1234567890', 'account_holder_name' => 'PT Baja Lama'],
        ]);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $base = 'purchasing-vendor-cr-'.$request->getRouteKey();

        $response = $this->actingAs($purchasing)->get(route('purchasing.local-vendors.show', $vendor))->assertOk();

        $response->assertSee('id="'.$base.'-blocked"', false);
        $response->assertSee('aria-describedby="'.$base.'-blocked"', false);
        $response->assertDontSee('id="'.$base.'-approve"', false);
        $response->assertSee('id="'.$base.'-reject"', false);
    }

    public function test_bank_change_without_selected_letter_asks_for_one_of_the_suppliers_letters(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $request->update([
            'change_type' => SupplierChangeRequest::TYPE_BANK_ACCOUNT,
            'proposed_data' => ['bank_name' => 'Mandiri', 'account_number' => '1234567890', 'account_holder_name' => 'PT Baja Lama'],
        ]);
        $letter = SupplierMasterDocument::create([
            'supplier_id' => $vendor->id, 'document_type' => SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING,
            'file_path' => 'bank/letter.pdf', 'original_filename' => 'surat-rekening.pdf', 'mime_type' => 'application/pdf',
            'file_size' => 100, 'uploaded_by' => $vendor->id,
        ]);
        $finance = User::factory()->create(['role' => 'finance']);
        $base = 'finance-vendor-cr-'.$request->getRouteKey();

        $response = $this->actingAs($finance)->get(route('finance.vendor-master.show', $vendor))->assertOk();

        $response->assertSee('id="'.$base.'-doc" name="bank_confirmation_document_id"', false);
        $response->assertSee('<option value="'.$letter->id.'"', false);
        $response->assertSee('surat-rekening.pdf');
        $response->assertDontSee('id="'.$base.'-blocked"', false);
    }

    public function test_approving_from_the_detail_page_applies_the_change_and_returns_to_it(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $finance = User::factory()->create(['role' => 'finance']);
        $detailUrl = route('finance.vendor-master.show', $vendor);

        $this->actingAs($finance)
            ->from($detailUrl)
            ->post(route('finance.vendor-change-requests.approve', $request), [
                '_review_request' => $request->getRouteKey(),
                '_review_action' => 'approve',
                'notes' => 'Sesuai akta terbaru',
            ])
            ->assertRedirect($detailUrl)
            ->assertSessionHas('success');

        $request->refresh();
        $this->assertSame(SupplierChangeRequest::STATUS_APPROVED, $request->status);
        $this->assertSame('Sesuai akta terbaru', $request->review_notes);
        $this->assertSame('PT Baja Baru', $vendor->supplier()->first()->company_name);

        $this->actingAs($finance)->get($detailUrl)->assertOk()->assertDontSee('id="finance-vendor-review"', false);
    }

    public function test_rejecting_without_reason_reopens_the_reject_dialog_with_the_error(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $detailUrl = route('purchasing.local-vendors.show', $vendor);
        $base = 'purchasing-vendor-cr-'.$request->getRouteKey();

        $response = $this->actingAs($purchasing)
            ->from($detailUrl)
            ->followingRedirects()
            ->post(route('purchasing.local-vendors.change-requests.reject', $request), [
                '_review_request' => $request->getRouteKey(),
                '_review_action' => 'reject',
                'notes' => '',
            ])
            ->assertOk();

        $response->assertSee(__('local_procurement.vendor_review.error_heading'));
        $response->assertSee('"#'.$base.'-reject"', false);
        $this->assertSame(SupplierChangeRequest::STATUS_PENDING, $request->refresh()->status);
    }

    public function test_rejecting_from_the_detail_page_keeps_master_and_stores_reason(): void
    {
        [$vendor, $request] = $this->localVendorWithPendingProfileChange();
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $detailUrl = route('purchasing.local-vendors.show', $vendor);

        $this->actingAs($purchasing)
            ->from($detailUrl)
            ->post(route('purchasing.local-vendors.change-requests.reject', $request), [
                '_review_request' => $request->getRouteKey(),
                '_review_action' => 'reject',
                'notes' => 'Akta belum dilampirkan',
            ])
            ->assertRedirect($detailUrl)
            ->assertSessionHas('success');

        $request->refresh();
        $this->assertSame(SupplierChangeRequest::STATUS_REJECTED, $request->status);
        $this->assertSame('Akta belum dilampirkan', $request->review_notes);
        $this->assertSame('PT Baja Lama', $vendor->supplier()->first()->company_name);
    }

    /**
     * @return array{0: User, 1: SupplierChangeRequest}
     */
    private function localVendorWithPendingProfileChange(): array
    {
        $vendor = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $vendor->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $vendor->id,
            'company_name' => 'PT Baja Lama',
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'npwp' => '01.234.567.8-123.000',
            'payment_term_days' => 30,
        ]);

        $request = SupplierChangeRequest::create([
            'supplier_id' => $vendor->id,
            'change_type' => SupplierChangeRequest::TYPE_PROFILE,
            'current_data_snapshot' => ['company_name' => 'PT Baja Lama'],
            'proposed_data' => ['company_name' => 'PT Baja Baru'],
            'status' => SupplierChangeRequest::STATUS_PENDING,
            'requested_by' => $vendor->id,
            'requested_at' => now(),
        ]);

        return [$vendor, $request];
    }
}

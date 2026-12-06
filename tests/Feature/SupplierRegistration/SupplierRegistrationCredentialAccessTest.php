<?php

namespace Tests\Feature\SupplierRegistration;

use App\Models\SupplierMasterDocument;
use App\Models\SupplierRegistrationAccess;
use App\Models\SupplierRegistrationAttempt;
use App\Models\SupplierRegistrationAudit;
use App\Models\User;
use App\Services\SupplierRegistrationService;
use App\Support\BusinessTime;
use App\Support\SupplierComplianceQuestionnaire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class SupplierRegistrationCredentialAccessTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'procurement@bajabersama.com';

    private const PASSWORD = 'Password123!';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    private function register(): User
    {
        $response = $this->post(route('supplier.register.store'), [
            'company_title' => 'PT',
            'company_name' => 'PT Baja Bersama Abadi',
            'address' => 'Jl. Industri No. 88, Cikarang',
            'phone' => '021-89898989',
            'category' => 'Steel Supplier',
            'is_pkp' => '1',
            'nib' => '1234567890123',
            'npwp' => '01.234.567.8-412.000',
            'pic_name' => 'Budi Santoso',
            'pic_email' => 'budi@bajabersama.com',
            'pic_phone' => '081234567890',
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1230009876543',
            'account_holder_name' => 'PT Baja Bersama Abadi',
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'nib_file' => NativeFileFixtures::upload('nib.pdf', 500),
            'npwp_file' => UploadedFile::fake()->image('npwp.jpg', 20, 20),
            'sknr_file' => NativeFileFixtures::upload('sknr.pdf', 600),
            'sppkp_file' => NativeFileFixtures::upload('sppkp.pdf', 600),
            'questionnaire' => SupplierComplianceQuestionnaire::QUESTIONS,
        ]);

        $response->assertRedirect(route('supplier.registration.success'));

        return User::where('email', self::EMAIL)->firstOrFail();
    }

    private function credentials(array $overrides = []): array
    {
        return array_merge(['email' => self::EMAIL, 'password' => self::PASSWORD], $overrides);
    }

    private function assertGenericFailure($response): void
    {
        $response->assertRedirect();
        $response->assertSessionHasErrors('email', null, 'credentials');
        $this->assertSame(__('registration.feedback.invalid_credentials'), session('errors')->getBag('credentials')->first('email'));
        $this->assertNull(session('registration_access_id'));
        $this->assertGuest();
    }

    public function test_acknowledgement_is_shown_once(): void
    {
        $this->register();

        $this->get(route('supplier.registration.success'))->assertOk();

        // The acknowledgement is one-time; a refresh returns to status access.
        $this->get(route('supplier.registration.success'))
            ->assertRedirect(route('supplier.registration.access-form'));
    }

    public function test_success_shows_access_credentials_once_and_keeps_email_password_tracking_available(): void
    {
        $this->register();
        $receipt = session('registration_receipt');

        $response = $this->get(route('supplier.registration.success'));

        $response->assertOk()
            ->assertSee(__('registration.received_heading'))
            ->assertSee(__('registration.received_tracking'))
            ->assertSee('id="registration_receipt"', false)
            ->assertSee($receipt['reference'])->assertSee($receipt['access_key'])
            ->assertDontSee('id="receipt_print"', false);

        $access = SupplierRegistrationAccess::firstOrFail();
        $response->assertSee($access->registration_reference);
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(hash('sha256', $receipt['access_key']), $access->token_hash);
        $this->assertNull(session('registration_receipt'));
        $this->get(route('supplier.registration.success'))->assertRedirect(route('supplier.registration.access-form'));
        $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => $receipt['access_key']])
            ->assertRedirect(route('supplier.registration.status'));
    }

    public function test_pending_applicant_can_open_status_with_email_and_password(): void
    {
        $user = $this->register();

        $response = $this->post(route('supplier.registration.access.credentials'), $this->credentials());

        $response->assertRedirect(route('supplier.registration.status'));
        $this->assertGuest();
        $this->assertSame($user->id, session('registration_user_id'));

        $this->get(route('supplier.registration.status'))->assertOk();

        $this->assertDatabaseHas('supplier_registration_audits', [
            'user_id' => $user->id,
            'event' => 'status_accessed_credentials',
            'actor_role' => 'applicant',
        ]);
    }

    public function test_email_is_normalized_before_lookup(): void
    {
        $this->register();

        $this->post(route('supplier.registration.access.credentials'), $this->credentials([
            'email' => '  PROCUREMENT@BajaBersama.com ',
        ]))->assertRedirect(route('supplier.registration.status'));
    }

    public function test_revision_applicant_can_access_status(): void
    {
        $user = $this->register();
        $user->registrationAttempts()->update(['status' => SupplierRegistrationAttempt::STATUS_REVISION]);

        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));
    }

    public function test_wrong_password_and_unknown_email_share_one_generic_error(): void
    {
        $this->register();

        $this->assertGenericFailure(
            $this->post(route('supplier.registration.access.credentials'), $this->credentials(['password' => 'WrongPassword1!']))
        );
        $this->assertGenericFailure(
            $this->post(route('supplier.registration.access.credentials'), $this->credentials(['email' => 'nobody@example.com']))
        );
    }

    public function test_failure_preserves_credentials_tab_without_echoing_password(): void
    {
        $this->register();

        $this->from(route('supplier.registration.access-form'))
            ->post(route('supplier.registration.access.credentials'), $this->credentials(['password' => 'WrongPassword1!']))
            ->assertRedirect(route('supplier.registration.access-form'))
            ->assertSessionHas('access_tab', 'credentials')
            ->assertSessionHasInput('email', self::EMAIL)
            ->assertSessionMissing('_old_input.password');
    }

    public static function finalAccessMethods(): array
    {
        return [['APPROVED', 'key'], ['APPROVED', 'password'], ['REJECTED', 'key'], ['REJECTED', 'password']];
    }

    private function decide(User $user, string $status): void
    {
        $service = app(SupplierRegistrationService::class);
        $reviewer = User::factory()->create(['role' => 'purchasing']);
        $attempt = $user->registrationAttempts()->orderByDesc('attempt_number')->firstOrFail();
        if ($status === SupplierRegistrationAttempt::STATUS_APPROVED) {
            $service->approveRegistration($attempt, $reviewer, ['local'], 'Barang');
        } else {
            $service->rejectRegistration($attempt, $reviewer, 'Bank declaration does not match the legal company.');
        }
    }

    #[DataProvider('finalAccessMethods')]
    public function test_final_decisions_are_readable_without_restoring_workflow_access(string $status, string $method): void
    {
        $user = $this->register();
        $receipt = session('registration_receipt');
        $this->decide($user, $status);
        $revokedAt = $user->registrationAccesses()->sole()->revoked_at;
        $this->assertNotNull($revokedAt);

        $response = $method === 'key'
            ? $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => $receipt['access_key']])
            : $this->post(route('supplier.registration.access.credentials'), $this->credentials());
        $response->assertRedirect(route('supplier.registration.status'));
        $result = $this->get(route('supplier.registration.status'))->assertOk()
            ->assertViewIs('auth.supplier-registration-result')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($receipt['reference'])
            ->assertSee(BusinessTime::format($user->registrationAttempts()->latest('attempt_number')->first()->reviewed_at))
            ->assertDontSee('1230009876543')->assertDontSee('01.234.567.8-412.000')
            ->assertDontSee('nib.pdf')->assertDontSee(self::EMAIL)
            ->assertDontSee(__('registration.submitted_details'))
            ->assertDontSee(__('registration.documents'));
        if ($status === SupplierRegistrationAttempt::STATUS_REJECTED) {
            $result->assertSee('Bank declaration does not match the legal company.')
                ->assertSee(route('supplier.register'), false);
        } else {
            $result->assertSee(__('registration.approved'))->assertSee(route('login'), false);
        }
        $this->assertGuest();
        $this->assertTrue($revokedAt->equalTo($user->registrationAccesses()->sole()->revoked_at));

        $this->get(route('supplier.registration.edit'))->assertForbidden();
        $this->post(route('supplier.registration.resubmit'), [])->assertForbidden();
        $document = $user->supplierMasterDocuments()->firstOrFail();
        $this->get(route('supplier.registration.document.download', $document))->assertForbidden();
        $this->get(route('supplier.dashboard'))->assertRedirect(route('login'));
        $this->get(route('local-supplier.dashboard'))->assertRedirect(route('login'));
        $this->post(route('supplier.registration.logout'))->assertRedirect(route('supplier.registration.access-form'));
        $this->assertNull(session('registration_access_id'));
    }

    public function test_expired_final_key_requires_password_proof_to_renew_tracking(): void
    {
        $user = $this->register();
        $receipt = session('registration_receipt');
        $this->decide($user, SupplierRegistrationAttempt::STATUS_REJECTED);
        $access = $user->registrationAccesses()->sole();
        $access->update(['expires_at' => now()->subDay()]);
        $revokedAt = $access->revoked_at;

        $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => $receipt['access_key']])
            ->assertSessionHas('error', __('registration.feedback.invalid_access'));
        $this->assertNull(session('registration_access_id'));
        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));
        $this->assertTrue($access->fresh()->expires_at->isAfter(now()->addDays(29)));
        $this->assertTrue($revokedAt->equalTo($access->fresh()->revoked_at));
        $this->get(route('supplier.registration.status'))->assertOk();
    }

    public function test_open_tracking_session_becomes_result_only_after_a_decision(): void
    {
        $user = $this->register();
        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));
        $this->decide($user, SupplierRegistrationAttempt::STATUS_APPROVED);
        $this->get(route('supplier.registration.status'))->assertOk()->assertViewIs('auth.supplier-registration-result');
        $this->get(route('supplier.registration.edit'))->assertForbidden();
    }

    public function test_wrong_final_credentials_do_not_open_a_result_session(): void
    {
        $user = $this->register();
        $receipt = session('registration_receipt');
        $this->decide($user, SupplierRegistrationAttempt::STATUS_APPROVED);
        $this->assertGenericFailure($this->post(route('supplier.registration.access.credentials'), $this->credentials(['password' => 'WrongPassword1!'])));
        $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => 'wrong-key'])
            ->assertSessionHas('error', __('registration.feedback.invalid_access'));
        $this->assertNull(session('registration_access_id'));
    }

    public function test_final_result_session_expires_and_rejects_mismatched_identity(): void
    {
        $user = $this->register();
        $this->decide($user, SupplierRegistrationAttempt::STATUS_REJECTED);
        $access = $user->registrationAccesses()->sole();
        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));

        $this->withSession(['registration_user_id' => $user->id + 1])
            ->get(route('supplier.registration.status'))->assertRedirect(route('supplier.registration.access-form'));
        $this->assertNull(session('registration_access_id'));

        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));
        $access->update(['expires_at' => now()]);
        $this->get(route('supplier.registration.status'))->assertRedirect(route('supplier.registration.access-form'));
        $this->assertNull(session('registration_access_id'));
    }

    public function test_non_supplier_role_cannot_use_final_access_key(): void
    {
        $user = $this->register();
        $receipt = session('registration_receipt');
        $this->decide($user, SupplierRegistrationAttempt::STATUS_APPROVED);
        $user->forceFill(['role' => 'purchasing'])->save();
        $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => $receipt['access_key']])
            ->assertSessionHas('error', __('registration.feedback.invalid_access'));
        $this->assertNull(session('registration_access_id'));
    }

    public function test_final_result_rechecks_reference_after_loading_the_session(): void
    {
        $user = $this->register();
        $this->decide($user, SupplierRegistrationAttempt::STATUS_REJECTED);
        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));
        $accessId = $user->registrationAccesses()->sole()->id;
        $changed = false;
        $event = 'eloquent.retrieved: '.SupplierRegistrationAccess::class;
        Event::listen($event, function (SupplierRegistrationAccess $access) use ($accessId, &$changed): void {
            if ($access->id === $accessId && ! $changed) {
                $changed = true;
                DB::table('supplier_registration_access')->where('id', $accessId)
                    ->update(['registration_reference' => 'REG-REPLACED-CYCLE']);
            }
        });

        try {
            $this->get(route('supplier.registration.status'))->assertForbidden()
                ->assertDontSee('Bank declaration does not match the legal company.');
            $this->assertTrue($changed);
        } finally {
            Event::forget($event);
        }
    }

    public function test_revoked_access_row_fails_closed(): void
    {
        $user = $this->register();
        $receipt = session('registration_receipt');
        SupplierRegistrationAccess::where('user_id', $user->id)->update(['revoked_at' => now()]);

        $this->assertGenericFailure(
            $this->post(route('supplier.registration.access.credentials'), $this->credentials())
        );
        $this->post(route('supplier.registration.access'), ['reference' => $receipt['reference'], 'access_key' => $receipt['access_key']])
            ->assertSessionHas('error', __('registration.feedback.invalid_access'));
        $this->assertNull(session('registration_access_id'));
    }

    public function test_non_supplier_role_cannot_use_credential_access(): void
    {
        $this->register();
        User::where('email', self::EMAIL)->update(['role' => 'purchasing']);

        $this->assertGenericFailure(
            $this->post(route('supplier.registration.access.credentials'), $this->credentials())
        );
    }

    public function test_expired_access_is_renewed_after_password_is_proven(): void
    {
        $user = $this->register();
        SupplierRegistrationAccess::where('user_id', $user->id)->update(['expires_at' => now()->subDay()]);

        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertRedirect(route('supplier.registration.status'));

        $ttl = (int) config('supplier_registration.access.token_ttl_days');
        $this->assertSame(30, $ttl);
        $this->assertTrue(SupplierRegistrationAccess::where('user_id', $user->id)->firstOrFail()->expires_at->isAfter(now()->addDays($ttl - 1)));
    }

    public function test_credential_session_does_not_grant_operational_access(): void
    {
        $this->register();

        $this->post(route('supplier.registration.access.credentials'), $this->credentials());

        $this->assertGuest();
        $this->get(route('supplier.dashboard'))->assertRedirect(route('login'));
    }

    public function test_credential_session_cannot_download_a_document_owned_by_someone_else(): void
    {
        $this->register();
        $other = User::factory()->create(['role' => 'supplier']);

        $document = SupplierMasterDocument::query()->firstOrFail();
        $document->forceFill(['supplier_id' => $other->id])->save();

        $this->post(route('supplier.registration.access.credentials'), $this->credentials());

        $this->get(route('supplier.registration.document.download', $document))->assertForbidden();
    }

    public function test_repeated_failures_trigger_rate_limit_page_with_access_form_link(): void
    {
        $this->register();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('supplier.registration.access.credentials'), $this->credentials(['password' => 'WrongPassword1!']));
        }

        $this->post(route('supplier.registration.access.credentials'), $this->credentials())
            ->assertStatus(429)
            ->assertSee(route('supplier.registration.access-form'), false);
    }

    public function test_access_key_flow_is_unchanged(): void
    {
        $this->register();
        $access = SupplierRegistrationAccess::firstOrFail();

        $this->post(route('supplier.registration.access'), [
            'reference' => $access->registration_reference,
            'access_key' => 'definitely-not-the-key',
        ])->assertSessionHas('error', __('registration.feedback.invalid_access'));
    }

    public function test_access_form_renders_both_tabs(): void
    {
        $this->get(route('supplier.registration.access-form'))
            ->assertOk()
            ->assertSee('id="access_tab_key"', false)
            ->assertSee('id="access_tab_credentials"', false)
            ->assertSee(route('supplier.registration.access.credentials'), false);
    }

    public function test_credential_access_audit_is_visible_to_reviewers(): void
    {
        $user = $this->register();
        $this->post(route('supplier.registration.access.credentials'), $this->credentials());

        $this->assertSame(1, SupplierRegistrationAudit::where('user_id', $user->id)->where('event', 'status_accessed_credentials')->count());
    }
}

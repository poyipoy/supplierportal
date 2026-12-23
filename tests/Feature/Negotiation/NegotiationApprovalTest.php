<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\NegotiationSetting;
use App\Models\NegotiationThread;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\NegotiationApprovalPolicyService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationApprovalTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;
    use RegistersWave1NegotiationRoutes;

    /** Fixture offer: 2 items x 10 pcs x 3 kg x 2.5 USD x 16,000 = IDR 2,400,000. */
    private const OFFER_IDR = '2400000';

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['negotiation.workspace_enabled' => true]);
        $this->registerWave1NegotiationRoutes();
    }

    public static function thresholds(): array
    {
        return [
            'below the threshold' => ['2400000.0001', 'AGREED'],
            'exactly at the threshold' => [self::OFFER_IDR, 'PENDING_APPROVAL'],
            'above the threshold' => ['2000000', 'PENDING_APPROVAL'],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_accept_chooses_t05_or_t08_by_the_idr_threshold(string $threshold, string $status): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval($threshold);

        $this->accept($thread)->assertOk()->assertJsonPath('negotiation.status', $status);

        $events = $thread->auditEvents()->orderBy('seq')->pluck('event')->all();
        $this->assertSame($status === 'AGREED' ? ['baseline_created', 'deal_agreed'] : ['baseline_created', 'approval_requested'], $events);
    }

    public function test_a_missing_exchange_rate_counts_as_over_the_threshold(): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval('999999999999', beforeBaseline: function (Quotation $quotation): void {
            $quotation->forceFill(['exchange_rate_id' => null])->save();
        });

        $this->accept($thread)->assertOk()->assertJsonPath('negotiation.status', 'PENDING_APPROVAL');
    }

    public function test_disabled_approval_keeps_the_old_direct_accept(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThreadWithApproval('1', enabled: false);

        $this->accept($thread)->assertOk()->assertJsonPath('negotiation.status', 'AGREED');
        $this->assertSame(Quotation::STATUS_ACCEPTED, $quotation->fresh()->status);
    }

    public function test_t05_without_another_active_approver_is_refused_before_any_change(): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval('1', approvers: fn () => [$this->purchasing->id]);

        $this->accept($thread)->assertUnprocessable();
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->status);
        $this->assertSame(['baseline_created'], $thread->auditEvents()->pluck('event')->all());
    }

    public function test_the_requester_cannot_approve_even_when_listed_and_an_approver_completes_the_deal(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->openThreadWithApproval(
            '1',
            approvers: fn () => [$this->purchasing->id, $this->approver->id],
        );
        $this->accept($thread)->assertOk();
        $this->assertSame('APPROVER', $conversation->participants()->where('user_id', $this->approver->id)->value('role'));

        $this->decideApproval($this->purchasing, $thread, ['decision' => 'approve'])->assertForbidden();
        $this->decideApproval($this->approver, $thread, ['decision' => 'approve'])->assertOk()
            ->assertJsonPath('negotiation.status', 'AGREED');

        $this->assertSame(Quotation::STATUS_ACCEPTED, $quotation->fresh()->status);
        $this->assertSame(
            ['baseline_created', 'approval_requested', 'approval_granted', 'deal_agreed'],
            $thread->auditEvents()->orderBy('seq')->pluck('event')->all(),
        );
        $decision = $conversation->messages()->where('type', 'decision')->sole();
        $this->assertSame(['external', (int) $this->purchasing->id], [$decision->visibility, (int) $decision->sender_id]);
        $this->assertSame(2, $conversation->messages()->where('type', 'approval')->where('visibility', 'internal')->count());
    }

    public function test_approval_request_and_grant_enqueue_one_relay_each(): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval('1');
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        $this->accept($thread)->assertOk()->assertJsonPath('negotiation.status', 'PENDING_APPROVAL');
        $this->assertDatabaseCount('jobs', 1);
        $this->decideApproval($this->approver, $thread, ['decision' => 'approve'])->assertOk();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(['baseline_created', 'approval_requested', 'approval_granted', 'deal_agreed'], $thread->auditEvents()->orderBy('seq')->pluck('event')->all());
    }

    public function test_approval_after_the_validity_passed_is_refused_and_persists_expired(): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval('1');
        $this->accept($thread)->assertOk();
        NegotiationThread::whereKey($thread->id)->update(['validity_until' => BusinessTime::today()->subDay()->toDateString()]);

        $this->decideApproval($this->approver, $thread, ['decision' => 'approve'])->assertUnprocessable()
            ->assertJsonPath('code', 'approval_expired');

        $this->assertSame(NegotiationStatus::EXPIRED, $thread->fresh()->status);
        $this->assertSame(0, $thread->auditEvents()->where('event', 'approval_granted')->count());
    }

    public function test_return_needs_a_reason_and_is_internal_and_only_the_requester_can_withdraw(): void
    {
        ['thread' => $thread, 'conversation' => $conversation] = $this->openThreadWithApproval('1');
        $this->accept($thread)->assertOk();

        $this->decideApproval($this->approver, $thread, ['decision' => 'return'])->assertUnprocessable();
        $this->decideApproval($this->approver, $thread, ['decision' => 'return', 'reason' => 'Ask for a better price'])->assertOk()
            ->assertJsonPath('negotiation.status', 'SUBMITTED');
        $fresh = $thread->fresh();
        $this->assertNull($fresh->approval_requested_by);
        $this->assertSame('internal', $conversation->messages()->where('body', 'like', '%Ask for a better price%')->sole()->visibility);

        $this->accept($thread)->assertOk()->assertJsonPath('negotiation.status', 'PENDING_APPROVAL');
        $this->decideApproval($this->approver, $thread, ['decision' => 'withdraw', 'reason' => 'Not mine'])->assertForbidden();
        $this->decideApproval($this->purchasing, $thread, ['decision' => 'withdraw', 'reason' => 'Will renegotiate'])->assertOk()
            ->assertJsonPath('negotiation.status', 'SUBMITTED');
        $this->assertSame(
            ['baseline_created', 'approval_requested', 'approval_returned', 'approval_requested', 'approval_withdrawn'],
            $thread->auditEvents()->orderBy('seq')->pluck('event')->all(),
        );
    }

    public function test_a_pending_request_completes_after_the_setting_changes_and_with_one_approver_deactivated(): void
    {
        $second = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        ['thread' => $thread] = $this->openThreadWithApproval('1', approvers: fn () => [$this->approver->id, $second->id]);
        $this->accept($thread)->assertOk();

        NegotiationSetting::where('setting_key', NegotiationApprovalPolicyService::SETTING_KEY)->update(['is_enabled' => false]);
        $this->approver->forceFill(['is_active' => false])->save();

        $this->decideApproval($second, $thread, ['decision' => 'approve'])->assertOk()->assertJsonPath('negotiation.status', 'AGREED');
    }

    public function test_the_supplier_state_hides_the_approver_and_the_threshold(): void
    {
        ['thread' => $thread] = $this->openThreadWithApproval('1234567');
        $this->approver->forceFill(['name' => 'Approver Marker Zeta'])->save();
        $this->accept($thread)->assertOk();

        $body = $this->actingAs($this->supplier)->getJson(route('negotiations.state', $thread))->assertOk()->getContent();
        $this->assertStringNotContainsString('Approver Marker Zeta', $body);
        $this->assertStringNotContainsString('1234567', $body);
        $this->assertStringNotContainsString('approve', $body);
    }

    public function test_admin_updates_the_settings_with_a_reason_and_others_are_refused(): void
    {
        $this->setUpProcurementActors();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $payload = ['is_enabled' => '1', 'threshold_idr' => '500000000', 'approver_user_ids' => [$this->purchasing->id], 'reason' => 'Policy 2027'];

        $this->actingAs($this->purchasing)->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('admin.negotiation-settings.update'), $payload)->assertForbidden();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('admin.negotiation-settings.update'), [...$payload, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('admin.negotiation-settings.update'), $payload)->assertRedirect();

        $settings = app(NegotiationApprovalPolicyService::class)->settings();
        $this->assertSame([true, '500000000.0000', [(int) $this->purchasing->id]], [$settings['is_enabled'], $settings['threshold_idr'], $settings['approver_user_ids']]);
        $this->assertDatabaseHas('local_finance_audit_logs', ['action' => 'negotiation_approval_settings_updated', 'actor_id' => $admin->id]);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.negotiation-settings.edit'))->assertOk()->assertSee('500');
    }

    private function openThreadWithApproval(string $threshold, bool $enabled = true, ?callable $approvers = null, ?callable $beforeBaseline = null): array
    {
        $opened = $this->openThread(beforeBaseline: $beforeBaseline);
        $this->approver = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        DB::table('negotiation_settings')->insert([
            'setting_key' => NegotiationApprovalPolicyService::SETTING_KEY,
            'is_enabled' => $enabled,
            'payload' => json_encode([
                'threshold_idr' => $threshold,
                'approver_user_ids' => $approvers ? $approvers() : [$this->approver->id],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $opened;
    }

    private function accept(NegotiationThread $thread): TestResponse
    {
        return $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.decisions.store', $thread), [
                'decision' => 'accept',
                'expected_offer_version' => $thread->fresh()->current_offer_version,
            ]);
    }

    private function decideApproval(User $user, NegotiationThread $thread, array $payload): TestResponse
    {
        return $this->actingAs($user)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.approvals.store', $thread), [
                ...$payload,
                'expected_offer_version' => $thread->fresh()->current_offer_version,
            ]);
    }
}

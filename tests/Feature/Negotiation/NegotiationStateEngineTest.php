<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Exceptions\InvalidStateTransitionException;
use App\Models\NegotiationThread;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Support\StatusHelper;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NegotiationStateEngineTest extends TestCase
{
    public function test_first_submission_sets_the_status_turn_and_business_timestamp(): void
    {
        $this->freezeSecond();
        $thread = $this->draft();

        $result = (new NegotiationStateEngine)->transition($thread, NegotiationStatus::SUBMITTED, [
            'validity_until' => '2027-01-08',
        ]);

        $this->assertSame($thread, $result);
        $this->assertSame(1, $thread->saveCalls);
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->status);
        $this->assertSame(NegotiationTurn::BUYER, $thread->turn);
        $this->assertEquals(now(), $thread->turn_started_at);
        $this->assertSame('2027-01-08', $thread->validity_until->toDateString());
    }

    public function test_an_invalid_transition_leaves_the_draft_untouched(): void
    {
        $thread = $this->draft();

        try {
            (new NegotiationStateEngine)->transition($thread, NegotiationStatus::AGREED);
            $this->fail('A draft cannot be agreed.');
        } catch (InvalidStateTransitionException $exception) {
            $this->assertSame('DRAFT', $exception->fromStatus);
            $this->assertSame('AGREED', $exception->toStatus);
            $this->assertSame(NegotiationStatus::DRAFT, $thread->status);
            $this->assertSame(NegotiationTurn::SUPPLIER, $thread->turn);
            $this->assertFalse($thread->isDirty());
            $this->assertSame(0, $thread->saveCalls);
        }
    }

    public function test_negotiation_labels_and_tones_use_the_status_helper(): void
    {
        app()->setLocale('en');
        $this->assertSame('Countered', StatusHelper::negotiationLabel(NegotiationStatus::COUNTERED));
        $this->assertSame('warning', StatusHelper::negotiationTone(NegotiationStatus::EXPIRED));
        $this->assertSame('success', StatusHelper::negotiationTone(NegotiationStatus::AGREED));

        app()->setLocale('id');
        $this->assertSame('Menunggu Persetujuan', StatusHelper::negotiationLabel(NegotiationStatus::PENDING_APPROVAL));
    }

    private function draft(): NegotiationThread
    {
        $this->assertSame('adasi_portal_test', DB::selectOne('SELECT DATABASE() AS db')->db);

        return new class extends NegotiationThread
        {
            public int $saveCalls = 0;

            public function lockReason(): ?string
            {
                return null;
            }

            public function save(array $options = [])
            {
                $this->saveCalls++;

                return true;
            }
        };
    }
}

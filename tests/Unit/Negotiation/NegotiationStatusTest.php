<?php

namespace Tests\Unit\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Models\Quotation;
use PHPUnit\Framework\TestCase;

class NegotiationStatusTest extends TestCase
{
    public function test_transition_matrix_matches_all_sixteen_allowed_transitions(): void
    {
        $expectedTargets = [
            'DRAFT' => ['SUBMITTED'],
            'SUBMITTED' => ['COUNTERED', 'PENDING_APPROVAL', 'AGREED', 'REJECTED', 'EXPIRED'],
            'COUNTERED' => ['COUNTERED', 'SUBMITTED', 'REJECTED', 'EXPIRED'],
            'PENDING_APPROVAL' => ['SUBMITTED', 'AGREED', 'EXPIRED'],
            'AGREED' => [],
            'REJECTED' => [],
            'EXPIRED' => ['COUNTERED', 'SUBMITTED', 'REJECTED'],
        ];

        $statuses = NegotiationStatus::cases();
        $this->assertEqualsCanonicalizing(array_keys($expectedTargets), array_column($statuses, 'value'));

        foreach ($statuses as $from) {
            $targets = $from->allowedTransitions();
            $this->assertCount(count($expectedTargets[$from->value]), $targets, $from->value);

            foreach ($statuses as $to) {
                $this->assertSame(
                    in_array($to->value, $expectedTargets[$from->value], true),
                    in_array($to, $targets, true),
                    "{$from->value} -> {$to->value}",
                );
            }
        }
    }

    public function test_status_mapping_for_existing_quotations(): void
    {
        foreach ([
            Quotation::STATUS_DRAFT => NegotiationStatus::DRAFT,
            Quotation::STATUS_SUBMITTED => NegotiationStatus::SUBMITTED,
            Quotation::STATUS_ALL_UNAVAILABLE => NegotiationStatus::SUBMITTED,
            Quotation::STATUS_REVISION_REQUESTED => NegotiationStatus::COUNTERED,
            Quotation::STATUS_ACCEPTED => NegotiationStatus::AGREED,
            Quotation::STATUS_REJECTED => NegotiationStatus::REJECTED,
        ] as $status => $expected) {
            $this->assertSame($expected, NegotiationStatus::forQuotation(new Quotation(['status' => $status])));
        }
    }

    public function test_turns_follow_state_and_expired_turn_uses_the_previous_actor(): void
    {
        $this->assertSame(NegotiationTurn::SUPPLIER, NegotiationStatus::DRAFT->turn());
        $this->assertSame(NegotiationTurn::BUYER, NegotiationStatus::SUBMITTED->turn());
        $this->assertSame(NegotiationTurn::SUPPLIER, NegotiationStatus::COUNTERED->turn());
        $this->assertSame(NegotiationTurn::APPROVER, NegotiationStatus::PENDING_APPROVAL->turn());
        $this->assertSame(NegotiationTurn::NONE, NegotiationStatus::AGREED->turn());
        $this->assertSame(NegotiationTurn::NONE, NegotiationStatus::REJECTED->turn());

        $this->assertSame(NegotiationTurn::BUYER, NegotiationStatus::EXPIRED->turn(NegotiationTurn::BUYER));
        $this->assertSame(NegotiationTurn::BUYER, NegotiationStatus::EXPIRED->turn(NegotiationTurn::APPROVER));
        $this->assertSame(NegotiationTurn::SUPPLIER, NegotiationStatus::EXPIRED->turn(NegotiationTurn::SUPPLIER));
    }
}

<?php

namespace Tests\Feature\Negotiation;

use App\Models\PrItemAward;
use App\Models\Quotation;
use App\Services\Negotiation\NegotiationMetricsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-31: metrics over a small hand-computed data set (business timezone Asia/Jakarta, UTC+7).
 *
 * Thread A (USD, live)  v1 offer 100 @11-02 01:00Z, counter @05:00 (BUYER 4h), counter_accepted v3=90 @11-03 05:00
 *                       (SUPPLIER 24h), deal_agreed @07:00 (BUYER 2h). Cycle 30h, 2 rounds, 100 → 90.
 * Thread B (USD, live)  v1 200 @11-10 00:00Z, approval_requested @10:00 (BUYER 10h), approval_granted + deal_agreed
 *
 *                       @12:00 (APPROVER 2h). Cycle 12h, 1 round, 200 → 200.
 * Thread C (JPY→USD)    v1 JPY 1000 @11-20 00:00Z, revision_requested @06:00 (BUYER 6h), v2 USD offer @11-21 00:00
 *                       (SUPPLIER 18h), deal_agreed @11-22 00:00 (BUYER 24h). Cycle 48h, 2 rounds, currency changed.
 * Thread D (baseline)   baseline v1 @11-05, deal_agreed @11-06: excluded from cycle metrics; no turn is timed.
 * Thread F (USD, live)  v1 40 @11-30 10:00Z, deal_agreed @11-30 18:00Z = 12-01 01:00 WIB → December. BUYER 8h.
 * Thread E (USD, live)  v1 @12-01 00:00Z, counter @02:00 (BUYER 2h), offer_expired @12-04 00:00 (SUPPLIER 70h).
 * Thread G (USD, live)  still SUBMITTED, awarded @12-02 03:00Z: awarded without AGREED in December.
 *
 * November: cycle [12, 30, 48] → median 30, p90 44.4 (PERCENTILE.INC); rounds [1, 2, 2] → median 2, p90 2, total 5;
 *           BUYER [2, 4, 6, 10, 24] → median 6, p90 18.4; SUPPLIER [18, 24] → median 21, p90 23.4; APPROVER [2];
 *           USD first 300 → agreed 290, change -10.0000 (-3.33%); one thread excluded for a currency change.
 * December: cycle [8]; rounds [1]; BUYER [2, 8] → median 5, p90 7.4; SUPPLIER [70]; 1 expiry; 1 award without AGREED.
 */
class NegotiationMetricsTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    public function test_monthly_metrics_match_the_hand_computed_values(): void
    {
        $this->seedScenario();

        $report = app(NegotiationMetricsService::class)->report('2026-11-01', '2026-12-31');

        $this->assertSame('Asia/Jakarta', $report['timezone']);
        $this->assertSame(['2026-11', '2026-12'], array_keys($report['months']));

        $nov = $report['months']['2026-11'];
        $this->assertSame(3, $nov['agreed_threads']);
        $this->assertSame(1, $nov['baseline_threads_excluded']);
        $this->assertSame(['count' => 3, 'median' => 30.0, 'p90' => 44.4], $nov['cycle_hours']);
        $this->assertSame(['count' => 3, 'median' => 2.0, 'p90' => 2.0, 'total' => 5], $nov['rounds']);
        $this->assertSame([
            'BUYER' => ['count' => 5, 'median' => 6.0, 'p90' => 18.4],
            'SUPPLIER' => ['count' => 2, 'median' => 21.0, 'p90' => 23.4],
            'APPROVER' => ['count' => 1, 'median' => 2.0, 'p90' => 2.0],
        ], $nov['turn_hours']);
        $this->assertSame(['USD' => [
            'threads' => 2,
            'first_total' => '300.0000',
            'agreed_total' => '290.0000',
            'change' => '-10.0000',
            'change_percent' => '-3.33',
        ]], $nov['amount_change']);
        $this->assertSame(1, $nov['amount_change_excluded_currency']);
        $this->assertSame(0, $nov['expired']);
        $this->assertSame(0, $nov['awarded_without_agreed']);

        $dec = $report['months']['2026-12'];
        $this->assertSame(1, $dec['agreed_threads']);
        $this->assertSame(['count' => 1, 'median' => 8.0, 'p90' => 8.0], $dec['cycle_hours']);
        $this->assertSame(['count' => 1, 'median' => 1.0, 'p90' => 1.0, 'total' => 1], $dec['rounds']);
        $this->assertSame([
            'BUYER' => ['count' => 2, 'median' => 5.0, 'p90' => 7.4],
            'SUPPLIER' => ['count' => 1, 'median' => 70.0, 'p90' => 70.0],
            'APPROVER' => ['count' => 0, 'median' => null, 'p90' => null],
        ], $dec['turn_hours']);
        $this->assertSame('0.0000', $dec['amount_change']['USD']['change']);
        $this->assertSame(1, $dec['expired']);
        $this->assertSame(1, $dec['awarded_without_agreed']);
    }

    public function test_an_empty_period_reports_zero_counts_and_null_percentiles(): void
    {
        $report = app(NegotiationMetricsService::class)->report('2026-10-01', '2026-10-31');

        $oct = $report['months']['2026-10'];
        $this->assertSame(0, $oct['agreed_threads']);
        $this->assertSame(['count' => 0, 'median' => null, 'p90' => null], $oct['cycle_hours']);
        $this->assertSame([], $oct['amount_change']);
    }

    public function test_the_command_prints_json_and_never_writes(): void
    {
        $this->seedScenario();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('negotiations:metrics', ['--from' => '2026-11-01', '--to' => '2026-12-31', '--json' => true]));
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(44.4, $json['months']['2026-11']['cycle_hours']['p90']);
        $this->assertSame([], $writes);
        $this->assertSame(1, Artisan::call('negotiations:metrics', ['--from' => '2026-12-31', '--to' => '2026-11-01']));
    }

    private function seedScenario(): void
    {
        $this->setUpProcurementActors();

        $a = $this->thread('AGREED', 3);
        $this->version($a, 1, 'SUPPLIER', 'offer', 'USD', '100', '2026-11-02 01:00:00');
        $this->version($a, 2, 'BUYER', 'counter', 'USD', '90', '2026-11-02 05:00:00');
        $this->version($a, 3, 'SUPPLIER', 'counter_accepted', 'USD', '90', '2026-11-03 05:00:00');
        $this->events($a, ['offer_submitted' => '2026-11-02 01:00:00', 'counter_sent' => '2026-11-02 05:00:00', 'counter_accepted' => '2026-11-03 05:00:00', 'deal_agreed' => '2026-11-03 07:00:00']);

        $b = $this->thread('AGREED', 1);
        $this->version($b, 1, 'SUPPLIER', 'offer', 'USD', '200', '2026-11-10 00:00:00');
        $this->events($b, ['offer_submitted' => '2026-11-10 00:00:00', 'approval_requested' => '2026-11-10 10:00:00', 'approval_granted' => '2026-11-10 12:00:00', 'deal_agreed' => '2026-11-10 12:00:01']);

        $c = $this->thread('AGREED', 2);
        $this->version($c, 1, 'SUPPLIER', 'offer', 'JPY', '1000', '2026-11-20 00:00:00');
        $this->version($c, 2, 'SUPPLIER', 'offer', 'USD', '9.5', '2026-11-21 00:00:00');
        $this->events($c, ['offer_submitted' => '2026-11-20 00:00:00', 'revision_requested' => '2026-11-20 06:00:00', 'offer_submitted#2' => '2026-11-21 00:00:00', 'deal_agreed' => '2026-11-22 00:00:00']);

        $d = $this->thread('AGREED', 1);
        $this->version($d, 1, 'SUPPLIER', 'baseline', 'USD', '50', '2026-11-05 00:00:00');
        $this->events($d, ['baseline_created' => '2026-11-05 00:00:00', 'deal_agreed' => '2026-11-06 00:00:00']);

        $f = $this->thread('AGREED', 1);
        $this->version($f, 1, 'SUPPLIER', 'offer', 'USD', '40', '2026-11-30 10:00:00');
        $this->events($f, ['offer_submitted' => '2026-11-30 10:00:00', 'deal_agreed' => '2026-11-30 18:00:00']);

        $e = $this->thread('EXPIRED', null);
        $this->version($e, 1, 'SUPPLIER', 'offer', 'USD', '70', '2026-12-01 00:00:00');
        $this->version($e, 2, 'BUYER', 'counter', 'USD', '60', '2026-12-01 02:00:00');
        $this->events($e, ['offer_submitted' => '2026-12-01 00:00:00', 'counter_sent' => '2026-12-01 02:00:00', 'offer_expired' => '2026-12-04 00:00:00']);

        $g = $this->thread('SUBMITTED', null);
        $this->version($g, 1, 'SUPPLIER', 'offer', 'USD', '10', '2026-12-02 00:00:00');
        $this->events($g, ['offer_submitted' => '2026-12-02 00:00:00']);
        $quotation = Quotation::with('items')->findOrFail(DB::table('negotiation_threads')->where('id', $g)->value('quotation_id'));
        $item = $quotation->items->first();
        PrItemAward::create([
            'pr_id' => $quotation->pr_id,
            'pr_item_id' => $item->pr_item_id,
            'quotation_id' => $quotation->id,
            'quotation_item_id' => $item->id,
            'supplier_id' => $quotation->supplier_id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => '2026-12-02 03:00:00',
        ]);
    }

    private function thread(string $status, ?int $agreedVersion): int
    {
        $quotation = $this->createQuotation($this->createRequisition());

        return DB::table('negotiation_threads')->insertGetId([
            'quotation_id' => $quotation->id,
            'pr_id' => $quotation->pr_id,
            'supplier_id' => $quotation->supplier_id,
            'status' => $status,
            'turn' => in_array($status, ['AGREED', 'REJECTED'], true) ? 'NONE' : 'BUYER',
            'turn_started_at' => '2026-11-01 00:00:00',
            'current_offer_version' => 0,
            'agreed_offer_version' => $agreedVersion,
            'created_at' => '2026-11-01 00:00:00',
            'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    private function version(int $thread, int $number, string $party, string $kind, string $currency, string $total, string $at): void
    {
        DB::table('negotiation_offer_versions')->insert([
            'negotiation_thread_id' => $thread,
            'offer_version' => $number,
            'party' => $party,
            'kind' => $kind,
            'currency' => $currency,
            'total_amount' => $total,
            'content_hash' => str_repeat('a', 64),
            'created_by' => $kind === 'baseline' ? null : $this->purchasing->id,
            'created_at' => $at,
        ]);
        DB::table('negotiation_threads')->where('id', $thread)->update(['current_offer_version' => $number]);
    }

    /** @param  array<string, string>  $events  event name (optionally suffixed #n) => occurred_at UTC */
    private function events(int $thread, array $events): void
    {
        $seq = 0;
        foreach ($events as $event => $at) {
            DB::table('negotiation_audit_events')->insert([
                'negotiation_thread_id' => $thread,
                'seq' => ++$seq,
                'event' => explode('#', $event)[0],
                'actor_side' => 'SYSTEM',
                'event_hash' => hash('sha256', $thread.':'.$seq),
                'hash_key_id' => 'test',
                'occurred_at' => $at,
            ]);
        }
        DB::table('negotiation_threads')->where('id', $thread)->update(['audit_seq' => $seq]);
    }
}

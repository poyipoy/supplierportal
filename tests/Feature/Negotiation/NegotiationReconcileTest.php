<?php

namespace Tests\Feature\Negotiation;

use App\Models\Quotation;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-31: procurement:reconcile reports every negotiation/quotation mismatch kind and never writes.
 */
class NegotiationReconcileTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;

    private const COUNTS = [
        'negotiation_thread_status_mismatch_count',
        'negotiation_quotation_without_thread_count',
        'negotiation_offer_version_drift_count',
        'negotiation_supplier_hash_mismatch_count',
        'negotiation_relay_jobs_stale_count',
    ];

    public function test_a_consistent_thread_reports_zero_for_every_negotiation_metric(): void
    {
        $this->openThread();
        $this->relayJob(ageSeconds: 60);

        $metrics = $this->reconcile();

        $this->assertTrue($metrics['negotiation_tables_present']);
        foreach (self::COUNTS as $key) {
            $this->assertSame(0, $metrics[$key], $key);
        }
    }

    /** @return array<string, array{string}> */
    public static function mismatches(): array
    {
        return array_combine(self::COUNTS, array_map(fn (string $key): array => [$key], self::COUNTS));
    }

    #[DataProvider('mismatches')]
    public function test_each_injected_mismatch_is_reported_without_changing_a_row(string $expected): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();

        match ($expected) {
            'negotiation_thread_status_mismatch_count' => DB::table('quotations')->where('id', $quotation->id)->update(['status' => Quotation::STATUS_ACCEPTED]),
            'negotiation_quotation_without_thread_count' => $this->createQuotation($this->createRequisition()),
            'negotiation_offer_version_drift_count' => DB::table('negotiation_threads')->where('id', $thread->id)->update(['current_offer_version' => 7]),
            'negotiation_supplier_hash_mismatch_count' => DB::table('quotation_items')->where('quotation_id', $quotation->id)->limit(1)->update(['price_per_kg' => '999.99']),
            'negotiation_relay_jobs_stale_count' => $this->relayJob(ageSeconds: 16 * 60),
        };
        $this->relayJob(ageSeconds: 60);
        $before = $this->fingerprint();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $metrics = $this->reconcile();

        foreach (self::COUNTS as $key) {
            $this->assertSame($key === $expected ? 1 : 0, $metrics[$key], $key);
        }
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->fingerprint());
    }

    private function reconcile(): array
    {
        $this->assertSame(0, Artisan::call('procurement:reconcile', ['--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['metrics'];
    }

    private function relayJob(int $ageSeconds): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\RelayNegotiationEvent', 'data' => ['commandName' => 'App\\Jobs\\RelayNegotiationEvent']]),
            'attempts' => 0,
            'available_at' => BusinessTime::now()->getTimestamp() - $ageSeconds,
            'created_at' => BusinessTime::now()->getTimestamp() - $ageSeconds,
        ]);
    }

    /** @return array<string, string> */
    private function fingerprint(): array
    {
        return collect(['negotiation_threads', 'negotiation_offer_versions', 'quotations', 'quotation_items', 'jobs'])
            ->mapWithKeys(fn (string $table): array => [$table => md5(DB::table($table)->orderBy('id')->get()->toJson())])
            ->all();
    }
}

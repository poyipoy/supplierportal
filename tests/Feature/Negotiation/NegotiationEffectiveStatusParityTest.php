<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationOfferVersionLine;
use App\Models\NegotiationThread;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NegotiationEffectiveStatusParityTest extends TestCase
{
    public function test_effective_status_matches_the_sql_filter_for_each_deadline_combination(): void
    {
        $this->assertSame('adasi_portal_test', DB::selectOne('SELECT DATABASE() AS db')->db);
        config(['app.business_timezone' => 'Asia/Jakarta']);
        $this->travelTo(Carbon::parse('2026-12-17 17:30:00', 'UTC'));

        $dates = [null, '2026-12-17', '2026-12-18', '2026-12-19'];
        $expectedIds = array_fill_keys(array_column(NegotiationStatus::cases(), 'value'), []);
        $source = null;
        $id = 0;

        foreach (NegotiationStatus::cases() as $status) {
            foreach ($dates as $validity) {
                foreach ($dates as $responseDue) {
                    $row = [
                        'id' => ++$id,
                        'status' => $status->value,
                        'validity_until' => $validity,
                        'response_due_date' => $responseDue,
                    ];
                    $deadline = match ($status) {
                        NegotiationStatus::SUBMITTED, NegotiationStatus::PENDING_APPROVAL => $validity,
                        NegotiationStatus::COUNTERED => $responseDue,
                        default => null,
                    };
                    $expected = $deadline === '2026-12-17' ? NegotiationStatus::EXPIRED : $status;
                    $expectedIds[$expected->value][] = $id;

                    $thread = (new NegotiationThread)->setRawAttributes($row, true);
                    $this->assertSame($expected, $thread->effectiveStatus(), json_encode($row, JSON_THROW_ON_ERROR));
                    $this->assertFalse($thread->isDirty());

                    $select = DB::query()->selectRaw(
                        '? AS id, ? AS status, CAST(? AS DATE) AS validity_until, CAST(? AS DATE) AS response_due_date',
                        array_values($row),
                    );
                    $source = $source === null ? $select : $source->unionAll($select);
                }
            }
        }

        foreach (NegotiationStatus::cases() as $status) {
            $actual = NegotiationThread::query()
                ->fromSub($source, 'negotiation_threads')
                ->whereEffectiveStatus($status)
                ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

            $this->assertSame($expectedIds[$status->value], $actual, $status->value);
        }
    }

    public static function immutableRecordActions(): array
    {
        $cases = [];
        foreach ([NegotiationOfferVersion::class, NegotiationOfferVersionLine::class, NegotiationAuditEvent::class] as $class) {
            foreach (['update', 'delete'] as $action) {
                $cases[class_basename($class).' '.$action] = [$class, $action];
            }
        }

        return $cases;
    }

    #[DataProvider('immutableRecordActions')]
    public function test_immutable_records_refuse_writes_through_eloquent(string $class, string $action): void
    {
        $record = (new $class)->setRawAttributes(['id' => 1], true);
        $record->exists = true;

        $this->expectException(LogicException::class);

        if ($action === 'update') {
            $record->setAttribute('id', 2)->save();
        } else {
            $record->delete();
        }
    }
}

<?php

namespace Tests\Unit\Support\Grid;

use App\Exceptions\BusinessRuleException;
use App\Models\Period;
use App\Models\User;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridResponse;
use App\Support\HashidCodec;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GridInlineBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_inline_version_detects_same_second_field_changes_and_timestamp_changes(): void
    {
        $model = new Period(['name' => 'January', 'year' => 2026]);
        $model->updated_at = CarbonImmutable::parse('2026-12-16 10:00:00', 'UTC');

        $tokenA = GridInlineVersion::token($model, ['name' => 'January', 'status' => 'open']);
        $this->assertSame(24, strlen($tokenA));
        $this->assertTrue(GridInlineVersion::matches($tokenA, $model, ['status' => 'open', 'name' => 'January']));

        // Same timestamp, changed snapshot value must invalidate token (prevents same-second lost update).
        $this->assertFalse(GridInlineVersion::matches($tokenA, $model, ['name' => 'January', 'status' => 'closed']));

        // Same snapshot, changed timestamp must invalidate token.
        $model->updated_at = CarbonImmutable::parse('2026-12-16 10:00:01', 'UTC');
        $this->assertFalse(GridInlineVersion::matches($tokenA, $model, ['name' => 'January', 'status' => 'open']));
        $this->assertFalse(GridInlineVersion::matches('', $model, ['name' => 'January', 'status' => 'open']));
    }

    public function test_parse_validates_ids_hashids_duplicates_limit_and_column_allowlist(): void
    {
        $hash1 = HashidCodec::encode(101);
        $hash2 = HashidCodec::encode(202);

        $okRequest = Request::create('/inline', 'PATCH', [
            'rows' => [
                ['id' => $hash1, 'version' => 'v1', 'changes' => ['name' => 'Dept A']],
                ['id' => $hash2, 'version' => 'v2', 'changes' => ['name' => 'Dept B']],
            ],
        ]);
        $parsed = GridInlineBatch::parse($okRequest, ['name', 'status'], GridInlineBatch::ID_HASHID);
        $this->assertCount(2, $parsed);
        $this->assertSame(101, $parsed[0]['modelId']);
        $this->assertSame(202, $parsed[1]['modelId']);

        // Int mode accepts int or positive digit strings and detects numeric duplicates.
        $intRequest = Request::create('/inline', 'PATCH', [
            'rows' => [
                ['id' => 12, 'version' => 'v1', 'changes' => ['name' => 'Alpha']],
                ['id' => '13', 'version' => 'v1', 'changes' => ['name' => 'Beta']],
            ],
        ]);
        $parsedInt = GridInlineBatch::parse($intRequest, ['name'], GridInlineBatch::ID_INT);
        $this->assertSame('12', $parsedInt[0]['rowId']);
        $this->assertSame(12, $parsedInt[0]['modelId']);
        $this->assertSame(13, $parsedInt[1]['modelId']);

        // Raw numeric ID is strictly rejected in hashid mode.
        try {
            GridInlineBatch::parse(
                Request::create('/inline', 'PATCH', [
                    'rows' => [['id' => '101', 'version' => 'v1', 'changes' => ['name' => 'X']]],
                ]),
                ['name'],
                GridInlineBatch::ID_HASHID,
            );
            $this->fail('Expected ValidationException for raw numeric ID in hashid mode.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rows.0.id', $e->errors());
        }

        // Duplicate resolved ID (12 and '12') rejected.
        try {
            GridInlineBatch::parse(
                Request::create('/inline', 'PATCH', [
                    'rows' => [
                        ['id' => 12, 'version' => 'v1', 'changes' => ['name' => 'X']],
                        ['id' => '12', 'version' => 'v1', 'changes' => ['name' => 'Y']],
                    ],
                ]),
                ['name'],
                GridInlineBatch::ID_INT,
            );
            $this->fail('Expected ValidationException for duplicate model ID.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rows.1.id', $e->errors());
        }

        // Unknown / mass-assignment column rejected.
        try {
            GridInlineBatch::parse(
                Request::create('/inline', 'PATCH', [
                    'rows' => [['id' => $hash1, 'version' => 'v1', 'changes' => ['is_admin' => true]]],
                ]),
                ['name'],
                GridInlineBatch::ID_HASHID,
            );
            $this->fail('Expected ValidationException for unknown column.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rows.0.changes.is_admin', $e->errors());
        }

        // Batch > MAX_ROWS rejected.
        $tooMany = [];
        for ($i = 1; $i <= GridInlineBatch::MAX_ROWS + 1; $i++) {
            $tooMany[] = ['id' => $i, 'version' => 'v1', 'changes' => ['name' => 'R'.$i]];
        }
        try {
            GridInlineBatch::parse(
                Request::create('/inline', 'PATCH', ['rows' => $tooMany]),
                ['name'],
                GridInlineBatch::ID_INT,
            );
            $this->fail('Expected ValidationException when batch exceeds MAX_ROWS.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rows', $e->errors());
        }
    }

    public function test_execute_isolates_per_row_transactions_maps_outcomes_and_sets_security_headers(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);
        $periodA = Period::create(['name' => 'Jan <script>', 'month' => 1, 'year' => 2026, 'status' => 'open', 'created_by' => $user->id]);
        $periodB = Period::create(['name' => 'Feb', 'month' => 2, 'year' => 2026, 'status' => 'open', 'created_by' => $user->id]);

        $response = GridInlineBatch::execute(
            [
                ['rowId' => (string) $periodA->id, 'modelId' => $periodA->id, 'version' => 'v1', 'changes' => ['name' => 'Updated Jan <script>']],
                ['rowId' => (string) $periodB->id, 'modelId' => $periodB->id, 'version' => 'v1', 'changes' => ['name' => 'Bad Feb']],
            ],
            static function (array $entry): array {
                $p = Period::query()->whereKey($entry['modelId'])->firstOrFail();
                $p->update(['name' => $entry['changes']['name']]);

                if ($entry['changes']['name'] === 'Bad Feb') {
                    throw ValidationException::withMessages(['name' => ['Invalid period name']]);
                }

                return GridResponse::row(
                    id: (string) $p->id,
                    cells: ['name' => GridCells::text($p->name)],
                );
            },
        );

        $this->assertSame(207, $response->getStatusCode());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringNotContainsString('<script>', (string) $response->getContent());

        $payload = $response->getData(true);
        $this->assertFalse($payload['ok']);
        $this->assertSame(['total' => 2, 'saved' => 1, 'failed' => 1, 'conflicts' => 0], $payload['summary']);
        $this->assertSame('saved', $payload['results'][0]['status']);
        $this->assertSame('validation_error', $payload['results'][1]['status']);
        $this->assertSame(['name' => ['Invalid period name']], $payload['results'][1]['errors']);

        // Per-row transaction guarantee: Period A committed, Period B rolled back cleanly.
        $this->assertSame('Updated Jan <script>', $periodA->fresh()->name);
        $this->assertSame('Feb', $periodB->fresh()->name);
    }

    public function test_execute_returns_conflict_forbidden_not_found_and_business_rule_statuses(): void
    {
        $baselineTxLevel = DB::transactionLevel();
        $entries = [
            ['rowId' => '1', 'modelId' => 1, 'version' => 'v1', 'changes' => ['name' => 'A']],
        ];

        $conflictRes = GridInlineBatch::execute($entries, static function (): array {
            throw new GridInlineConflictException(
                'Stale row',
                GridResponse::row('1', ['name' => GridCells::text('Server Name')]),
            );
        });
        $this->assertSame(409, $conflictRes->getStatusCode());
        $conflictData = $conflictRes->getData(true);
        $this->assertSame('conflict', $conflictData['results'][0]['status']);
        $this->assertSame('Server Name', $conflictData['results'][0]['current_row']['cells']['name']['raw']);

        $forbiddenRes = GridInlineBatch::execute($entries, static function (): array {
            throw new AuthorizationException('No permission');
        });
        $this->assertSame(403, $forbiddenRes->getStatusCode());
        $this->assertSame('forbidden', $forbiddenRes->getData(true)['results'][0]['status']);

        $missingRes = GridInlineBatch::execute($entries, static function (): array {
            throw new ModelNotFoundException;
        });
        $this->assertSame(422, $missingRes->getStatusCode());
        $this->assertSame('not_found', $missingRes->getData(true)['results'][0]['status']);

        $ruleRes = GridInlineBatch::execute($entries, static function (): array {
            throw new BusinessRuleException('Cannot deactivate');
        });
        $this->assertSame(422, $ruleRes->getStatusCode());
        $this->assertSame(['_row' => ['Cannot deactivate']], $ruleRes->getData(true)['results'][0]['errors']);
        $this->assertSame($baselineTxLevel, DB::transactionLevel());
    }
}

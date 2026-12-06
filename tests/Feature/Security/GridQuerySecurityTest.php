<?php

namespace Tests\Feature\Security;

use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GridQuerySecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplierA;

    private User $supplierB;

    private ExchangeRate $rateUsd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'name' => 'Buyer Alpha',
            'is_active' => true,
        ]);
        $this->supplierA = User::factory()->create([
            'role' => 'supplier',
            'name' => 'PT Supplier Alpha',
            'is_active' => true,
        ]);
        $this->supplierB = User::factory()->create([
            'role' => 'supplier',
            'name' => 'PT Supplier Beta',
            'is_active' => false,
        ]);
        $this->supplierA->forceFill(['two_factor_secret' => 'SECRET-TOTP-ALPHA'])->saveQuietly();
        $this->supplierB->forceFill(['two_factor_secret' => 'SECRET-TOTP-BETA'])->saveQuietly();

        $this->rateUsd = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => '16125.75',
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);
    }

    public function test_sqli_sensitive_and_undeclared_columns_are_blocked_and_never_reach_sql(): void
    {
        $this->createPo($this->supplierA, 'PO/2026/0001', 'active', '2026-08-20', 'Normal order');
        $this->createPo($this->supplierA, 'PO/2026/0002', 'completed', '2026-08-25', 'Second order');

        $columns = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::enum('status', 'purchase_orders.status', allowedValues: ['active', 'completed'], sortable: true, filterable: true),
        ]);

        $sqliRequest = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'search' => "' OR 1=1 -- ",
            'sort' => [
                ['col' => 'password', 'dir' => 'asc'],
                ['col' => 'two_factor_secret', 'dir' => 'desc'],
                ['col' => 'po_number; DROP TABLE purchase_orders;--', 'dir' => 'asc'],
                ['col' => 'notes', 'dir' => 'asc'], // undeclared column
            ],
            'filters' => [
                'password' => ['op' => 'contains', 'val' => '$2y$'],
                'two_factor_secret' => ['op' => 'eq', 'val' => 'SECRET-TOTP-ALPHA'],
                'notes' => ['op' => 'contains', 'val' => 'Normal'], // undeclared column
                'status' => ['op' => "eq' OR '1'='1", 'val' => 'active'], // invalid op
                'po_number' => ['op' => 'gt', 'val' => 'PO/2026/0000'], // disallowed op on text column
            ],
        ]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = GridQueryApplier::apply(
            query: PurchaseOrder::query(),
            request: $sqliRequest,
            columns: $columns,
            defaultOrder: fn ($q) => $q->orderBy('purchase_orders.po_number', 'desc'),
        );
        $sql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        // SQLi string in search is safely bound as a literal pattern (0 matches, zero error).
        $this->assertSame(0, $result->total);
        $this->assertCount(0, $result->rows);
        $this->assertSame([], $result->appliedSort);
        $this->assertSame([], $result->appliedFilters);
        $this->assertStringNotContainsString('password', $sql);
        $this->assertStringNotContainsString('two_factor_secret', $sql);
        $this->assertStringNotContainsString('drop table', $sql);
        $this->assertStringNotContainsString('notes', $sql);
    }

    public function test_like_wildcards_percent_underscore_backslash_and_bang_match_literally_on_mysql(): void
    {
        $poPercent = $this->createPo($this->supplierA, 'PO/100%/01', 'active', '2026-08-10', 'Discount 100% net');
        $poThousand = $this->createPo($this->supplierA, 'PO/1000/02', 'active', '2026-08-11', 'Batch 1000 net');
        $poUnderscore = $this->createPo($this->supplierA, 'PO/A_B/03', 'active', '2026-08-12', 'Spec A_B');
        $poAlphaX = $this->createPo($this->supplierA, 'PO/AXB/04', 'active', '2026-08-13', 'Spec AXB');
        $poBackslash = $this->createPo($this->supplierA, 'PO/C:\TEMP/05', 'active', '2026-08-14', 'Path C:\TEMP');
        $poNoBackslash = $this->createPo($this->supplierA, 'PO/C:XTEMP/06', 'active', '2026-08-15', 'Path C:XTEMP');
        $poBang = $this->createPo($this->supplierA, 'PO/ALERT!1/07', 'active', '2026-08-16', 'Flag !1');

        $columns = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('notes', 'purchase_orders.notes', filterable: true, searchable: true),
        ]);

        // 1. Literal `%` via QBE contains & global search must match ONLY `PO/100%/01` (not `PO/1000/02`).
        $percentQbe = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'contains', 'val' => '100%']],
            ])),
            $columns,
        );
        $this->assertSame([$poPercent->id], $percentQbe->rows->pluck('id')->all());

        $percentSearch = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['search' => '100%'])),
            $columns,
        );
        $this->assertSame([$poPercent->id], $percentSearch->rows->pluck('id')->all());

        // 2. Literal `_` via starts/contains must match ONLY `PO/A_B/03` (not `PO/AXB/04`).
        $underscoreStarts = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'starts', 'val' => 'PO/A_B']],
            ])),
            $columns,
        );
        $this->assertSame([$poUnderscore->id], $underscoreStarts->rows->pluck('id')->all());

        // 3. Literal `\` must match ONLY `PO/C:\TEMP/05` (not `PO/C:XTEMP/06`).
        $backslashQbe = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'contains', 'val' => 'C:\TEMP']],
            ])),
            $columns,
        );
        $this->assertSame([$poBackslash->id], $backslashQbe->rows->pluck('id')->all());

        // 4. Literal `!` (our ESCAPE char itself!) must match ONLY `PO/ALERT!1/07`.
        $bangEnds = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'ends', 'val' => '!1/07']],
            ])),
            $columns,
        );
        $this->assertSame([$poBang->id], $bangEnds->rows->pluck('id')->all());

        // 5. `not_contains` with literal `%` must exclude ONLY `PO/100%/01` and keep the other 6 POs.
        $notPercent = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'not_contains', 'val' => '%']],
            ])),
            $columns,
        );
        $this->assertSame(6, $notPercent->total);
        $this->assertNotContains($poPercent->id, $notPercent->rows->pluck('id')->all());
        $this->assertContains($poThousand->id, $notPercent->rows->pluck('id')->all());
        $this->assertContains($poAlphaX->id, $notPercent->rows->pluck('id')->all());
        $this->assertContains($poNoBackslash->id, $notPercent->rows->pluck('id')->all());

        // 6. Verify ESCAPE '!' survives NO_BACKSLASH_ESCAPES SQL mode (MariaDB / hardened MySQL parity).
        $originalMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        try {
            $withNoBackslash = $originalMode === '' ? 'NO_BACKSLASH_ESCAPES' : $originalMode.',NO_BACKSLASH_ESCAPES';
            DB::statement('SET SESSION sql_mode = ?', [$withNoBackslash]);

            $percentUnderMode = GridQueryApplier::apply(
                PurchaseOrder::query(),
                GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                    'filters' => ['po_number' => ['op' => 'contains', 'val' => '100%']],
                ])),
                $columns,
            );
            $backslashUnderMode = GridQueryApplier::apply(
                PurchaseOrder::query(),
                GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                    'filters' => ['po_number' => ['op' => 'contains', 'val' => 'C:\TEMP']],
                ])),
                $columns,
            );

            $this->assertSame([$poPercent->id], $percentUnderMode->rows->pluck('id')->all());
            $this->assertSame([$poBackslash->id], $backslashUnderMode->rows->pluck('id')->all());
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$originalMode]);
        }
    }

    public function test_global_search_and_disjunctive_qbe_filters_never_escape_supplier_isolation_scope(): void
    {
        $poA1 = $this->createPo($this->supplierA, 'PO/SHARED/01', 'active', '2026-08-15', 'MATCH-KEYWORD', '2026-08-15 05:00:00');
        $poA2 = $this->createPo($this->supplierA, 'PO/ALPHA/02', 'active', '2026-08-16', null, '2026-08-10 05:00:00');
        $poB1 = $this->createPo($this->supplierB, 'PO/SHARED/99', 'active', '2026-08-15', 'MATCH-KEYWORD', '2026-08-15 05:00:00');
        $poB2 = $this->createPo($this->supplierB, 'PO/BETA/98', 'active', '2026-08-16', null, '2026-08-10 05:00:00');

        $columns = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', filterable: true, searchable: true),
            GridColumn::text('notes', 'purchase_orders.notes', filterable: true, searchable: true),
            GridColumn::datetime('created_at', 'purchase_orders.created_at', filterable: true),
            // Custom searchUsing & filterUsing deliberately using ungrouped orWhere to prove GridQueryApplier wraps them.
            GridColumn::text(
                key: 'custom_or',
                dbColumn: null,
                filterable: true,
                filterUsing: fn ($q, GridFilterCriterion $c) => $q->where('purchase_orders.po_number', '=', $c->val)
                    ->orWhere('purchase_orders.status', '=', 'active'),
                searchable: true,
                searchUsing: fn ($q, string $term) => $q->where('purchase_orders.notes', 'like', '%'.GridQueryApplier::escapeLike($term).'%')
                    ->orWhere('purchase_orders.status', '=', 'active'),
            ),
        ]);

        // 1. Multi-column global search + custom searchUsing with orWhere must stay locked inside supplierA.
        $scopedSearch = GridQueryApplier::apply(
            PurchaseOrder::query()->where('purchase_orders.supplier_id', $this->supplierA->id),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['search' => 'MATCH-KEYWORD'])),
            $columns,
        );
        $this->assertNotEmpty($scopedSearch->rows);
        foreach ($scopedSearch->rows as $row) {
            $this->assertSame($this->supplierA->id, (int) $row->supplier_id);
        }
        $this->assertNotContains($poB1->id, $scopedSearch->rows->pluck('id')->all());
        $this->assertNotContains($poB2->id, $scopedSearch->rows->pluck('id')->all());

        // 2. Text `empty` (IS NULL OR = '') must stay locked inside supplierA.
        $scopedEmpty = GridQueryApplier::apply(
            PurchaseOrder::query()->where('purchase_orders.supplier_id', $this->supplierA->id),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['notes' => ['op' => 'empty']],
            ])),
            $columns,
        );
        $this->assertSame([$poA2->id], $scopedEmpty->rows->pluck('id')->all());

        // 3. Datetime `neq` (< start OR >= nextStart) must stay locked inside supplierA.
        $scopedDtNeq = GridQueryApplier::apply(
            PurchaseOrder::query()->where('purchase_orders.supplier_id', $this->supplierA->id),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'neq', 'val' => '2026-08-15']],
            ])),
            $columns,
        );
        $this->assertSame([$poA2->id], $scopedDtNeq->rows->pluck('id')->all());

        // 4. Custom filterUsing with raw orWhere must stay locked inside supplierA.
        $scopedCustomOr = GridQueryApplier::apply(
            PurchaseOrder::query()->where('purchase_orders.supplier_id', $this->supplierA->id),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['custom_or' => ['op' => 'eq', 'val' => 'PO/SHARED/99']],
            ])),
            $columns,
        );
        $this->assertEqualsCanonicalizing([$poA1->id, $poA2->id], $scopedCustomOr->rows->pluck('id')->all());
        $this->assertNotContains($poB1->id, $scopedCustomOr->rows->pluck('id')->all());
    }

    public function test_typed_qbe_filters_for_date_datetime_businesstime_number_enum_boolean_and_text_empty(): void
    {
        config()->set('app.timezone', 'UTC');
        config()->set('app.business_timezone', 'Asia/Jakarta');

        // UTC timestamps straddling 2026-08-15 Asia/Jakarta (WIB = UTC+7):
        // Aug 14 23:59:59 WIB = 2026-08-14 16:59:59 UTC
        // Aug 15 00:00:00 WIB = 2026-08-14 17:00:00 UTC
        // Aug 15 23:59:59 WIB = 2026-08-15 16:59:59 UTC
        // Aug 16 00:00:00 WIB = 2026-08-15 17:00:00 UTC
        $poAug14Late = $this->createPo($this->supplierA, 'PO/TZ/01', 'active', '2026-08-14', '', '2026-08-14 16:59:59');
        $poAug15Start = $this->createPo($this->supplierA, 'PO/TZ/02', 'active', '2026-08-15', null, '2026-08-14 17:00:00');
        $poAug15End = $this->createPo($this->supplierA, 'PO/TZ/03', 'completed', '2026-08-15', 'Has note', '2026-08-15 16:59:59');
        $poAug16Start = $this->createPo($this->supplierA, 'PO/TZ/04', 'cancelled', null, 'Cancelled note', '2026-08-15 17:00:00');

        $poColumns = GridColumnMap::make([
            GridColumn::text('notes', 'purchase_orders.notes', filterable: true),
            GridColumn::date('estimated_arrival', 'purchase_orders.estimated_arrival', filterable: true),
            GridColumn::datetime('created_at', 'purchase_orders.created_at', filterable: true),
            GridColumn::enum('status', 'purchase_orders.status', allowedValues: ['active', 'completed'], filterable: true),
        ]);

        // Datetime eq '2026-08-15' (WIB day) matches ONLY Aug 15 WIB rows (UTC 2026-08-14 17:00..2026-08-15 16:59:59).
        $dtEq = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'eq', 'val' => '2026-08-15']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug15Start->id, $poAug15End->id], $dtEq->rows->pluck('id')->all());

        // Datetime lt '2026-08-15' -> only Aug 14 WIB; gt '2026-08-15' -> only Aug 16 WIB.
        $dtLt = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'lt', 'val' => '2026-08-15']],
            ])),
            $poColumns,
        );
        $this->assertSame([$poAug14Late->id], $dtLt->rows->pluck('id')->all());

        $dtGt = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'gt', 'val' => '2026-08-15']],
            ])),
            $poColumns,
        );
        $this->assertSame([$poAug16Start->id], $dtGt->rows->pluck('id')->all());

        // Datetime between '2026-08-15' .. '2026-08-16' matches 3 rows (excludes Aug 14 late WIB).
        $dtBetween = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'between', 'val' => '2026-08-15', 'val_to' => '2026-08-16']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug15Start->id, $poAug15End->id, $poAug16Start->id], $dtBetween->rows->pluck('id')->all());

        // Datetime gte/lte & exact WIB timestamp '2026-08-15 00:00:00' (= '2026-08-14 17:00:00' UTC).
        $dtLte = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'lte', 'val' => '2026-08-15']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug14Late->id, $poAug15Start->id, $poAug15End->id], $dtLte->rows->pluck('id')->all());

        $dtExactInstant = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'eq', 'val' => '2026-08-15 00:00:00']],
            ])),
            $poColumns,
        );
        $this->assertSame([$poAug15Start->id], $dtExactInstant->rows->pluck('id')->all());

        // Pure calendar DATE column: exact Y-m-d without timezone drift + NULL empty/not_empty + invalid date ignored.
        $dateEq = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['estimated_arrival' => ['op' => 'eq', 'val' => '2026-08-15']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug15Start->id, $poAug15End->id], $dateEq->rows->pluck('id')->all());

        $dateEmpty = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['estimated_arrival' => ['op' => 'empty']],
            ])),
            $poColumns,
        );
        $this->assertSame([$poAug16Start->id], $dateEmpty->rows->pluck('id')->all());

        $dateInvalid = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['estimated_arrival' => ['op' => 'eq', 'val' => '2026-02-30']],
            ])),
            $poColumns,
        );
        $this->assertSame(4, $dateInvalid->total);
        $this->assertSame([], $dateInvalid->appliedFilters);

        // Text empty matches BOTH NULL and '' (2 rows); not_empty excludes both (2 rows).
        $textEmpty = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['notes' => ['op' => 'empty']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug14Late->id, $poAug15Start->id], $textEmpty->rows->pluck('id')->all());

        $textNotEmpty = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['notes' => ['op' => 'not_empty']],
            ])),
            $poColumns,
        );
        $this->assertEqualsCanonicalizing([$poAug15End->id, $poAug16Start->id], $textNotEmpty->rows->pluck('id')->all());

        // Enum `in` strips disallowed enum value ('cancelled' not in allowedValues) cleanly.
        $enumIn = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['status' => ['op' => 'in', 'values' => ['completed', 'cancelled', 'HACKED']]],
            ])),
            $poColumns,
        );
        $this->assertSame([$poAug15End->id], $enumIn->rows->pluck('id')->all());
        $this->assertSame(['completed'], $enumIn->appliedFilters['status']->values);

        // Number (DECIMAL) exact comparisons & malformed bound rejection on ExchangeRate.
        $rateLow = ExchangeRate::create([
            'currency' => 'JPY',
            'rate_to_idr' => '105.50',
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);
        $rateHigh = ExchangeRate::create([
            'currency' => 'CNY',
            'rate_to_idr' => '2250.25',
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);
        $rateColumns = GridColumnMap::make([
            GridColumn::number('rate_to_idr', 'exchange_rates.rate_to_idr', sortable: true, filterable: true),
        ]);

        $numBetween = GridQueryApplier::apply(
            ExchangeRate::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['rate_to_idr' => ['op' => 'between', 'val' => '200.00', 'val_to' => '5000.00']],
            ])),
            $rateColumns,
        );
        $this->assertSame([$rateHigh->id], $numBetween->rows->pluck('id')->all());

        // Malformed upper bound in between must discard the whole criterion (never fail open).
        $numBadBound = GridQueryApplier::apply(
            ExchangeRate::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['rate_to_idr' => ['op' => 'between', 'val' => '200.00', 'val_to' => '1e999']],
            ])),
            $rateColumns,
        );
        $this->assertSame(3, $numBadBound->total);
        $this->assertSame([], $numBadBound->appliedFilters);
        $this->assertNotNull($rateLow->id);

        // Boolean strict parsing on User::is_active.
        $userColumns = GridColumnMap::make([
            GridColumn::boolean('is_active', 'users.is_active', filterable: true),
        ]);
        $inactiveUsers = GridQueryApplier::apply(
            User::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['is_active' => ['op' => 'eq', 'val' => 'false']],
            ])),
            $userColumns,
        );
        $this->assertSame([$this->supplierB->id], $inactiveUsers->rows->pluck('id')->all());

        $badBool = GridQueryApplier::apply(
            User::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['is_active' => ['op' => 'eq', 'val' => 'maybe']],
            ])),
            $userColumns,
        );
        $this->assertSame(3, $badBool->total);
        $this->assertSame([], $badBool->appliedFilters);
    }

    public function test_ordering_overrides_base_order_applies_multi_sort_and_tie_breaker_and_avoids_order_by_in_count(): void
    {
        $po1 = $this->createPo($this->supplierA, 'PO/SORT/02', 'active', '2026-08-10', null, '2026-08-01 08:00:00');
        $po2 = $this->createPo($this->supplierA, 'PO/SORT/01', 'active', '2026-08-10', null, '2026-08-02 08:00:00');
        $po3 = $this->createPo($this->supplierA, 'PO/SORT/03', 'completed', '2026-08-10', null, '2026-08-03 08:00:00');
        $poSoftDeleted = $this->createPo($this->supplierA, 'PO/SORT/00', 'active', '2026-08-10', null, '2026-08-04 08:00:00');
        $poSoftDeleted->delete();

        $columns = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true),
            GridColumn::enum('status', 'purchase_orders.status', allowedValues: ['active', 'completed'], sortable: true),
            GridColumn::text(
                key: 'supplier_name',
                dbColumn: null,
                sortable: true,
                sortUsing: fn ($q, string $dir) => $q->orderBy(
                    User::query()->select('name')->whereColumn('users.id', 'purchase_orders.supplier_id')->limit(1),
                    $dir
                ),
            ),
        ]);

        // Even if the caller passed a base query WITH a conflicting orderBy + selectSub,
        // COUNT must have ZERO ORDER BY and ZERO derived table, and client sort must override base order!
        $baseQuery = PurchaseOrder::query()
            ->select(['purchase_orders.*'])
            ->selectSub(
                User::query()->select('name')->whereColumn('users.id', 'purchase_orders.supplier_id')->limit(1),
                'resolved_supplier_name'
            )
            ->orderBy('purchase_orders.created_at', 'desc');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $sortedAsc = GridQueryApplier::apply(
            query: $baseQuery,
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'po_number', 'dir' => 'asc']],
            ])),
            columns: $columns,
            defaultOrder: fn ($q) => $q->orderBy('purchase_orders.created_at', 'desc'),
            tieBreaker: fn ($q) => $q->orderBy('purchase_orders.id', 'desc'),
        );
        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn (string $q): string => strtolower($q));
        DB::disableQueryLog();

        // Soft-deleted PO excluded; order matches po_number ASC (not base created_at DESC).
        $this->assertSame(3, $sortedAsc->total);
        $this->assertSame(['PO/SORT/01', 'PO/SORT/02', 'PO/SORT/03'], $sortedAsc->rows->pluck('po_number')->all());
        $this->assertSame([['col' => 'po_number', 'dir' => 'asc']], $sortedAsc->appliedSort);

        // Verify COUNT query is flat with ZERO `order by` and ZERO derived table.
        $countSql = $queries->first(fn (string $q): bool => str_contains($q, 'count(*)'));
        $this->assertNotNull($countSql);
        $this->assertStringNotContainsString('order by', $countSql);
        $this->assertStringNotContainsString('count_row_table', $countSql);
        $this->assertStringNotContainsString('grid_count_table', $countSql);
        $this->assertStringContainsString('deleted_at', $countSql);

        // Original $baseQuery must remain completely unmutated.
        $this->assertCount(1, $baseQuery->getQuery()->orders ?? []);

        // Multi-sort priority (status ASC, then tieBreaker id DESC -> po2 before po1 since po2->id > po1->id).
        $multiSort = GridQueryApplier::apply(
            query: PurchaseOrder::query(),
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'status', 'dir' => 'asc']],
            ])),
            columns: $columns,
            defaultOrder: fn ($q) => $q->orderBy('purchase_orders.created_at', 'desc'),
            tieBreaker: fn ($q) => $q->orderBy('purchase_orders.id', 'desc'),
        );
        $this->assertSame([$po2->id, $po1->id, $po3->id], $multiSort->rows->pluck('id')->all());

        // When client sends zero valid allowlisted sort columns, defaultOrder runs.
        $fallbackDefault = GridQueryApplier::apply(
            query: PurchaseOrder::query(),
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'undeclared_col', 'dir' => 'asc']],
            ])),
            columns: $columns,
            defaultOrder: fn ($q) => $q->orderBy('purchase_orders.created_at', 'desc'),
        );
        $this->assertSame([$po3->id, $po2->id, $po1->id], $fallbackDefault->rows->pluck('id')->all());
        $this->assertSame([], $fallbackDefault->appliedSort);

        // Real PurchaseOrder::withResolvedTotalIdr() query + custom sortUsing executes flat COUNT and returns exact rows.
        $poBeta = $this->createPo($this->supplierB, 'PO/SORT/04', 'active', '2026-08-10', null, '2026-08-05 08:00:00');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $withSubquery = GridQueryApplier::apply(
            query: PurchaseOrder::query()->select(['purchase_orders.*'])->withResolvedTotalIdr(),
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'supplier_name', 'dir' => 'desc']],
            ])),
            columns: $columns,
            tieBreaker: fn ($q) => $q->orderBy('purchase_orders.id', 'asc'),
        );
        $subQueries = collect(DB::getQueryLog())->pluck('query')->map(fn (string $q): string => strtolower($q));
        DB::disableQueryLog();

        $this->assertSame(4, $withSubquery->total);
        // 'PT Supplier Beta' sorts before 'PT Supplier Alpha' under DESC.
        $this->assertSame($poBeta->id, $withSubquery->rows->first()->id);
        $subCountSql = $subQueries->first(fn (string $q): bool => str_contains($q, 'count(*)'));
        $this->assertNotNull($subCountSql);
        $this->assertStringNotContainsString('order by', $subCountSql);
        $this->assertStringNotContainsString('grid_count_table', $subCountSql);
    }

    public function test_group_by_and_distinct_queries_count_accurately_with_zero_order_by_in_count_sql(): void
    {
        $this->createPo($this->supplierA, 'PO/GRP/01', 'active', '2026-08-10');
        $this->createPo($this->supplierA, 'PO/GRP/02', 'active', '2026-08-11');
        $this->createPo($this->supplierA, 'PO/GRP/03', 'completed', '2026-08-12');
        $this->createPo($this->supplierB, 'PO/GRP/04', 'active', '2026-08-13');

        $columns = GridColumnMap::make([
            GridColumn::text('supplier_id', 'purchase_orders.supplier_id', sortable: true),
            GridColumn::enum('status', 'purchase_orders.status', allowedValues: ['active', 'completed'], sortable: true, filterable: true),
        ]);

        // 1. Raw QueryBuilder GROUP BY + HAVING + pre-existing ORDER BY -> 1 supplier group with COUNT(*) > 1.
        $groupedQuery = DB::table('purchase_orders')
            ->select('purchase_orders.supplier_id', DB::raw('COUNT(*) AS po_count'))
            ->whereNull('purchase_orders.deleted_at')
            ->groupBy('purchase_orders.supplier_id')
            ->havingRaw('COUNT(*) > ?', [1])
            ->orderBy('purchase_orders.supplier_id', 'desc');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $groupedResult = GridQueryApplier::apply(
            query: $groupedQuery,
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'supplier_id', 'dir' => 'asc']],
            ])),
            columns: $columns,
        );
        $groupedCountSql = strtolower((string) collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn (string $q): bool => str_contains(strtolower($q), 'count(*)')));
        DB::disableQueryLog();

        $this->assertSame(1, $groupedResult->total);
        $this->assertCount(1, $groupedResult->rows);
        $this->assertSame($this->supplierA->id, (int) $groupedResult->rows->first()->supplier_id);
        $this->assertStringNotContainsString('order by', $groupedCountSql);

        // 2. DISTINCT query (2 distinct statuses: active, completed) must count 2 (not 4!).
        $distinctQuery = DB::table('purchase_orders')
            ->select('purchase_orders.status')
            ->whereNull('purchase_orders.deleted_at')
            ->distinct()
            ->orderBy('purchase_orders.status', 'desc');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $distinctResult = GridQueryApplier::apply(
            query: $distinctQuery,
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'status', 'dir' => 'asc']],
            ])),
            columns: $columns,
        );
        $distinctCountSql = strtolower((string) collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn (string $q): bool => str_contains(strtolower($q), 'count(*)')));
        DB::disableQueryLog();

        $this->assertSame(2, $distinctResult->total);
        $this->assertSame(['active', 'completed'], $distinctResult->rows->pluck('status')->all());
        $this->assertStringNotContainsString('order by', $distinctCountSql);

        // 3. applySearchAndFilters() returns an independent filtered query for summary totals without pagination.
        $filtered = GridQueryApplier::applySearchAndFilters(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['status' => ['op' => 'eq', 'val' => 'active']],
            ])),
            $columns,
        );
        $this->assertSame(3, $filtered['query']->count());
        $this->assertArrayHasKey('status', $filtered['applied_filters']);
    }

    public function test_paginated_and_infinite_slicing_enforce_hard_caps_and_short_circuit_out_of_range_pages(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            Period::create([
                'name' => sprintf('Period %03d', $i),
                'month' => (($i - 1) % 12) + 1,
                'year' => 2020 + intdiv($i - 1, 12),
                'status' => 'open',
                'created_by' => $this->purchasing->id,
            ]);
        }

        $columns = GridColumnMap::make([
            GridColumn::text('name', 'periods.name', sortable: true),
            GridColumn::number('year', 'periods.year', sortable: true, filterable: true),
        ]);

        // Paginated: per_page=100000 falls back to default (25); per_page=100 returns 100.
        $cappedPaginated = GridQueryApplier::apply(
            Period::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'page' => '1',
                'per_page' => '100000',
                'sort' => [['col' => 'name', 'dir' => 'asc']],
            ])),
            $columns,
        );
        $this->assertSame(105, $cappedPaginated->total);
        $this->assertCount(25, $cappedPaginated->rows);
        $this->assertSame('Period 001', $cappedPaginated->rows->first()->name);
        $this->assertSame(1, $cappedPaginated->pagination()['from']);
        $this->assertSame(25, $cappedPaginated->pagination()['to']);

        // Paginated final partial page (page 2 of per_page=100 -> 5 rows: 101..105).
        $finalPage = GridQueryApplier::apply(
            Period::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'page' => '2',
                'per_page' => '100',
                'sort' => [['col' => 'name', 'dir' => 'asc']],
            ])),
            $columns,
        );
        $this->assertCount(5, $finalPage->rows);
        $this->assertSame('Period 101', $finalPage->rows->first()->name);
        $this->assertSame(101, $finalPage->pagination()['from']);
        $this->assertSame(105, $finalPage->pagination()['to']);

        // Out-of-range page short-circuits after COUNT (only 1 SQL query executed!).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $outOfRange = GridQueryApplier::apply(
            Period::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['page' => '999999', 'per_page' => '25'])),
            $columns,
        );
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(105, $outOfRange->total);
        $this->assertCount(0, $outOfRange->rows);
        $this->assertSame(1, $queryCount, 'Out-of-range page must skip data fetch after COUNT');
        $this->assertNull($outOfRange->pagination()['from']);
        $this->assertNull($outOfRange->pagination()['to']);

        // Infinite mode: extreme end_row=100000 strictly capped at 100 rows max.
        $cappedInfinite = GridQueryApplier::apply(
            Period::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'mode' => 'infinite',
                'start_row' => '0',
                'end_row' => '100000',
                'sort' => [['col' => 'name', 'dir' => 'asc']],
            ])),
            $columns,
        );
        $this->assertCount(100, $cappedInfinite->rows);
        $this->assertSame([
            'start_row' => 0,
            'end_row' => 100,
            'last_row' => 105,
        ], $cappedInfinite->infinite());

        // Infinite second block 100..120 returns remaining 5 rows with last_row = 105.
        $tailInfinite = GridQueryApplier::apply(
            Period::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'mode' => 'infinite',
                'start_row' => '100',
                'end_row' => '120',
                'sort' => [['col' => 'name', 'dir' => 'asc']],
            ])),
            $columns,
        );
        $this->assertCount(5, $tailInfinite->rows);
        $this->assertSame('Period 101', $tailInfinite->rows->first()->name);
        $this->assertSame(105, $tailInfinite->infinite()['last_row']);
    }

    public function test_complex_join_distinct_group_by_and_union_queries_count_filter_and_sort_accurately_on_mysql(): void
    {
        $poA1 = $this->createPo($this->supplierA, 'PO/CMP/01', 'active', '2026-08-10', 'Alpha 1', '2026-08-10 05:00:00');
        $poA2 = $this->createPo($this->supplierA, 'PO/CMP/02', 'completed', '2026-08-11', 'Alpha 2', '2026-08-11 05:00:00');
        $poB1 = $this->createPo($this->supplierB, 'PO/CMP/03', 'active', '2026-08-12', 'Beta 1', '2026-08-12 05:00:00');
        $poDeleted = $this->createPo($this->supplierB, 'PO/CMP/DEL', 'active', '2026-08-13', 'Deleted', '2026-08-13 05:00:00');
        $poDeleted->delete();

        $emptyCols = GridColumnMap::make([]);

        // 1. Aliased FROM + JOIN + DISTINCT (with no explicit select columns) must extract `po.*`, not `purchase_orders as po.*`.
        $aliasedDistinct = GridQueryApplier::apply(
            DB::table('purchase_orders as po')
                ->join('users as u', 'u.id', '=', 'po.supplier_id')
                ->whereNull('po.deleted_at')
                ->distinct(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
            $emptyCols,
        );
        $this->assertSame(3, $aliasedDistinct->total);

        // 2. fromSub() (Expression $from) + JOIN + DISTINCT must extract derived alias `po.*` without fatal Expression cast error.
        $fromSubDistinct = GridQueryApplier::apply(
            DB::query()
                ->fromSub(
                    DB::table('purchase_orders')->select(['id', 'supplier_id', 'po_number'])->whereNull('deleted_at'),
                    'po'
                )
                ->join('users as u', 'u.id', '=', 'po.supplier_id')
                ->distinct(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
            $emptyCols,
        );
        $this->assertSame(3, $fromSubDistinct->total);

        // 3. JOIN + explicit select('*') + DISTINCT must avoid MySQL 1060 Duplicate column name 'id'.
        $starDistinct = GridQueryApplier::apply(
            DB::table('purchase_orders')
                ->join('users', 'users.id', '=', 'purchase_orders.supplier_id')
                ->whereNull('purchase_orders.deleted_at')
                ->select('*')
                ->distinct(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
            $emptyCols,
        );
        $this->assertSame(3, $starDistinct->total);

        // 4. JOIN + duplicate column names (`purchase_orders.*`, `users.id`) + GROUP BY without HAVING
        //    projects `SELECT 1` inside count subquery (no 1060 Duplicate column name, zero ORDER BY).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $dupColGroupBy = GridQueryApplier::apply(
            DB::table('purchase_orders')
                ->join('users', 'users.id', '=', 'purchase_orders.supplier_id')
                ->whereNull('purchase_orders.deleted_at')
                ->select(['purchase_orders.*', 'users.id'])
                ->groupBy('purchase_orders.id', 'users.id')
                ->orderBy('purchase_orders.id', 'desc'),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
            $emptyCols,
        );
        $dupGroupCountSql = strtolower((string) collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn (string $q): bool => str_contains(strtolower($q), 'count(*)')));
        DB::disableQueryLog();

        $this->assertSame(3, $dupColGroupBy->total);
        $this->assertStringNotContainsString('order by', $dupGroupCountSql);

        // 5. GROUP BY referencing a SELECT alias (`yr`) preserves SELECT projection and counts accurately.
        $aliasGroupBy = GridQueryApplier::apply(
            DB::table('purchase_orders')
                ->selectRaw('YEAR(created_at) AS yr, COUNT(*) AS cnt')
                ->whereNull('deleted_at')
                ->groupBy('yr'),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
            $emptyCols,
        );
        $this->assertSame(1, $aliasGroupBy->total);

        // 6. QueryBuilder UNION ALL: search & filters MUST apply to ALL union branches (never leaking branch 2!).
        $branchA = DB::table('purchase_orders')
            ->select(['id', 'po_number', 'supplier_id', 'status'])
            ->whereNull('deleted_at')
            ->where('supplier_id', $this->supplierA->id);
        $branchB = DB::table('purchase_orders')
            ->select(['id', 'po_number', 'supplier_id', 'status'])
            ->whereNull('deleted_at')
            ->where('supplier_id', $this->supplierB->id);

        $unionCols = GridColumnMap::make([
            GridColumn::text('po_number', 'po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::enum('status', 'status', allowedValues: ['active', 'completed'], sortable: true, filterable: true),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $unionResult = GridQueryApplier::apply(
            $branchA->unionAll($branchB)->orderBy('id', 'desc')->limit(1),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'search' => 'PO/CMP/03',
                'sort' => [['col' => 'po_number', 'dir' => 'asc']],
            ])),
            $unionCols,
        );
        $unionCountSql = strtolower((string) collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn (string $q): bool => str_contains(strtolower($q), 'count(*)')));
        DB::disableQueryLog();

        $this->assertSame(1, $unionResult->total);
        $this->assertSame([$poB1->id], $unionResult->rows->pluck('id')->all());
        $this->assertStringNotContainsString('order by', $unionCountSql);

        // Filtering for PO/CMP/01 must exclude branch B's PO/CMP/03 completely!
        $unionFilterBranchAOnly = GridQueryApplier::apply(
            (clone $branchA)->unionAll(clone $branchB),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['po_number' => ['op' => 'eq', 'val' => 'PO/CMP/01']],
            ])),
            $unionCols,
        );
        $this->assertSame(1, $unionFilterBranchAOnly->total);
        $this->assertSame([$poA1->id], $unionFilterBranchAOnly->rows->pluck('id')->all());

        // 7. EloquentBuilder UNION ALL with SoftDeletes preserves SoftDeletes on every branch & hydrates models cleanly.
        $eloquentUnion = PurchaseOrder::query()
            ->select(['id', 'po_number', 'supplier_id', 'status'])
            ->where('supplier_id', $this->supplierA->id)
            ->unionAll(
                PurchaseOrder::query()
                    ->select(['id', 'po_number', 'supplier_id', 'status'])
                    ->where('supplier_id', $this->supplierB->id)
            );
        $eloquentUnionResult = GridQueryApplier::apply(
            $eloquentUnion,
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['status' => ['op' => 'eq', 'val' => 'active']],
                'sort' => [['col' => 'po_number', 'dir' => 'desc']],
            ])),
            $unionCols,
        );
        $this->assertSame(2, $eloquentUnionResult->total);
        $this->assertSame([$poB1->id, $poA1->id], $eloquentUnionResult->rows->pluck('id')->all());
        $this->assertInstanceOf(PurchaseOrder::class, $eloquentUnionResult->rows->first());
        $this->assertNotContains($poA2->id, $eloquentUnionResult->rows->pluck('id')->all());
        $this->assertNotContains($poDeleted->id, $eloquentUnionResult->rows->pluck('id')->all());
    }

    public function test_iso8601_datetime_roundtrip_custom_filter_using_ops_multiclause_bindings_and_invalid_utf8_end_to_end(): void
    {
        config()->set('app.timezone', 'UTC');
        config()->set('app.business_timezone', 'Asia/Jakarta');

        $po1 = $this->createPo($this->supplierA, 'PO/RT/01', 'active', '2026-08-15', 'First', '2026-08-14 17:30:00');
        $po2 = $this->createPo($this->supplierB, 'PO/RT/02', 'completed', '2026-08-20', 'Second', '2026-08-15 10:00:00');

        // 1. Round-trip GridCells::datetime()['raw'] (`2026-08-14T17:30:00Z`) and explicit `+07:00` offset.
        $dtCell = GridCells::datetime('2026-08-14 17:30:00');
        $columns = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::datetime('created_at', 'purchase_orders.created_at', filterable: true),
            GridColumn::text(
                key: 'po_range',
                dbColumn: null,
                filterable: true,
                allowedOps: [GridFilterCriterion::OP_BETWEEN],
                filterUsing: function ($q, GridFilterCriterion $c): void {
                    if ($c->val !== null) {
                        $q->where('purchase_orders.po_number', '>=', $c->val);
                    }
                    if ($c->valTo !== null) {
                        $q->where('purchase_orders.po_number', '<=', $c->valTo);
                    }
                },
            ),
            GridColumn::date(
                key: 'eta_set',
                dbColumn: null,
                filterable: true,
                allowedOps: [GridFilterCriterion::OP_IN],
                filterUsing: fn ($q, GridFilterCriterion $c) => $q->whereIn('purchase_orders.estimated_arrival', $c->values),
            ),
        ]);

        $zuluMatch = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'eq', 'val' => $dtCell['raw']]],
            ])),
            $columns,
        );
        $this->assertSame([$po1->id], $zuluMatch->rows->pluck('id')->all());
        $this->assertSame('2026-08-14T17:30:00Z', $zuluMatch->appliedFilters['created_at']->val);

        $offsetMatch = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => ['created_at' => ['op' => 'eq', 'val' => '2026-08-15T00:30:00+07:00']],
            ])),
            $columns,
        );
        $this->assertSame([$po1->id], $offsetMatch->rows->pluck('id')->all());

        // 2. Custom filterUsing receives complete bounds on `text` + `between` and validated values on `date` + `in`.
        $customOps = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'filters' => [
                    'po_range' => ['op' => 'between', 'val' => 'PO/RT/01', 'val_to' => 'PO/RT/01'],
                    'eta_set' => ['op' => 'in', 'values' => ['2026-08-15', 'invalid-date']],
                ],
            ])),
            $columns,
        );
        $this->assertSame([$po1->id], $customOps->rows->pluck('id')->all());
        $this->assertSame('PO/RT/01', $customOps->appliedFilters['po_range']->valTo);
        $this->assertSame(['2026-08-15'], $customOps->appliedFilters['eta_set']->values);

        // 3. Multi-clause query with simultaneous SELECT, JOIN, WHERE, and ORDER BY RAW bindings aligns cleanly.
        $multiClauseQuery = DB::table('purchase_orders')
            ->select(['purchase_orders.id', 'purchase_orders.po_number'])
            ->selectRaw('CASE WHEN purchase_orders.status = ? THEN 1 ELSE 0 END AS is_active_po', ['active'])
            ->leftJoin('users', function ($join): void {
                $join->on('users.id', '=', 'purchase_orders.supplier_id')
                    ->where('users.role', '=', 'supplier');
            })
            ->whereNull('purchase_orders.deleted_at')
            ->where('purchase_orders.currency', '=', 'USD')
            ->orderByRaw('CASE WHEN purchase_orders.status = ? THEN 0 ELSE 1 END', ['completed']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $multiClauseResult = GridQueryApplier::apply(
            $multiClauseQuery,
            GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'sort' => [['col' => 'po_number', 'dir' => 'desc']],
            ])),
            $columns,
        );
        $multiCountSql = strtolower((string) collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn (string $q): bool => str_contains(strtolower($q), 'count(*)')));
        DB::disableQueryLog();

        $this->assertSame(2, $multiClauseResult->total);
        $this->assertSame([$po2->id, $po1->id], $multiClauseResult->rows->pluck('id')->all());
        $this->assertStringNotContainsString('order by', $multiCountSql);

        // 4. Malformed invalid UTF-8 bytes in HTTP request survive GridRequest -> GridQueryApplier -> GridResponse::toResponse() (HTTP 200).
        $badUtf8HttpRequest = Request::create('/grid', 'GET', [
            'search' => "PO\xFF\xFE",
            'filters' => [
                'po_number' => ['op' => 'contains', 'val' => "PO\xFF\xFE"],
            ],
        ]);
        $badUtf8Page = GridQueryApplier::apply(
            PurchaseOrder::query(),
            GridRequest::fromHttpRequest($badUtf8HttpRequest),
            $columns,
        );
        $httpResponse = GridResponse::fromPage(
            $badUtf8Page,
            fn (PurchaseOrder $po): array => GridResponse::row((string) $po->id, [
                'po_number' => GridCells::text($po->po_number),
            ]),
        )->toResponse($badUtf8HttpRequest);

        $this->assertSame(200, $httpResponse->getStatusCode());
        $this->assertSame(2, $httpResponse->getData(true)['pagination']['total']);
    }

    private function createPo(
        User $supplier,
        string $poNumber,
        string $status,
        ?string $estimatedArrival,
        ?string $notes = null,
        ?string $createdAtUtc = null,
    ): PurchaseOrder {
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->rateUsd->id,
            'po_number' => $poNumber,
            'status' => $status,
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => $estimatedArrival,
            'notes' => $notes,
        ]);

        if ($createdAtUtc !== null) {
            DB::table('purchase_orders')
                ->where('id', $po->id)
                ->update(['created_at' => $createdAtUtc]);
            $po->refresh();
        }

        return $po;
    }
}

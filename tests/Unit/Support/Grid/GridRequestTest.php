<?php

namespace Tests\Unit\Support\Grid;

use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridRequest;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

class GridRequestTest extends TestCase
{
    public function test_defaults_to_paginated_mode_and_configured_page_size(): void
    {
        config()->set('user_preferences.defaults.page_size', 25);

        $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET'));

        $this->assertSame(GridRequest::MODE_PAGINATED, $grid->mode);
        $this->assertTrue($grid->isPaginated());
        $this->assertFalse($grid->isInfinite());
        $this->assertSame(1, $grid->page);
        $this->assertSame(25, $grid->perPage);
        $this->assertSame(0, $grid->startRow);
        $this->assertSame(25, $grid->endRow);
        $this->assertSame(0, $grid->offset());
        $this->assertSame(25, $grid->limit());
        $this->assertSame([], $grid->sort);
        $this->assertSame([], $grid->filters);
        $this->assertSame('', $grid->search);
    }

    public function test_per_page_strictly_validates_against_allowlist_and_blocks_bypasses(): void
    {
        config()->set('user_preferences.defaults.page_size', 25);

        foreach ([10, 25, 50, 100] as $allowed) {
            $intGrid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['per_page' => $allowed]));
            $strGrid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['per_page' => " {$allowed} "]));
            $this->assertSame($allowed, $intGrid->perPage);
            $this->assertSame($allowed, $strGrid->perPage);
        }

        $invalidValues = [-1, 0, 1, 15, 75, 101, 100000, 'abc', '1e6', '1e309', '25.5', ['100'], true, false, ''];
        foreach ($invalidValues as $invalid) {
            $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['per_page' => $invalid]));
            $this->assertSame(25, $grid->perPage, 'Invalid per_page must fall back to safe default');
        }

        // Explicit valid defaultPerPage argument overrides config default.
        $customDefault = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['per_page' => -1]), 50);
        $this->assertSame(50, $customDefault->perPage);

        // Misconfigured config or invalid explicit defaultPerPage still falls back to 25 (never > 100).
        config()->set('user_preferences.defaults.page_size', 500);
        $misconfigured = GridRequest::fromHttpRequest(Request::create('/grid', 'GET'));
        $this->assertSame(25, $misconfigured->perPage);

        $badExplicitDefault = GridRequest::fromHttpRequest(Request::create('/grid', 'GET'), 999);
        $this->assertSame(25, $badExplicitDefault->perPage);
    }

    public function test_page_is_bounded_so_offset_never_exceeds_max_offset(): void
    {
        $pageThree = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['page' => '3', 'per_page' => '50']));
        $this->assertSame(3, $pageThree->page);
        $this->assertSame(100, $pageThree->offset());
        $this->assertSame(50, $pageThree->limit());

        foreach ([0, -1, -999, 'abc', '1.5', '1e9', ['2'], true] as $badPage) {
            $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['page' => $badPage, 'per_page' => 25]));
            $this->assertSame(1, $grid->page);
            $this->assertSame(0, $grid->offset());
        }

        $extreme = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'page' => '999999999999999999999999999999',
            'per_page' => 25,
        ]));
        $this->assertLessThanOrEqual(GridRequest::MAX_OFFSET, $extreme->offset());
        $this->assertSame(intdiv(GridRequest::MAX_OFFSET, 25) + 1, $extreme->page);
    }

    public function test_infinite_mode_clamps_start_row_and_block_size_strictly(): void
    {
        $valid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'infinite',
            'start_row' => '40',
            'end_row' => '80',
        ]));
        $this->assertTrue($valid->isInfinite());
        $this->assertSame(40, $valid->startRow);
        $this->assertSame(80, $valid->endRow);
        $this->assertSame(40, $valid->offset());
        $this->assertSame(40, $valid->limit());

        // CamelCase startRow/endRow also accepted.
        $camel = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'INFINITE',
            'startRow' => 0,
            'endRow' => 1,
        ]));
        $this->assertSame(0, $camel->startRow);
        $this->assertSame(1, $camel->endRow);
        $this->assertSame(1, $camel->limit());

        // Extreme block size strictly clamped to 100.
        $hugeBlock = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'infinite',
            'start_row' => '10',
            'end_row' => '999999999999999999999999',
        ]));
        $this->assertSame(10, $hugeBlock->startRow);
        $this->assertSame(110, $hugeBlock->endRow);
        $this->assertSame(100, $hugeBlock->limit());

        // Invalid or inverted end_row defaults block size to perPage.
        foreach (['0', '-5', 'abc', ['100'], '10'] as $badEnd) {
            $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
                'mode' => 'infinite',
                'start_row' => '50',
                'end_row' => $badEnd,
                'per_page' => '50',
            ]));
            $this->assertSame(50, $grid->startRow);
            $this->assertSame(100, $grid->endRow);
            $this->assertSame(50, $grid->limit());
        }

        // Negative start_row clamps to 0; huge start_row clamps to MAX_OFFSET.
        $negStart = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'infinite',
            'start_row' => '-50',
            'end_row' => '30',
        ]));
        $this->assertSame(0, $negStart->startRow);
        $this->assertSame(30, $negStart->endRow);

        $hugeStart = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'infinite',
            'start_row' => '999999999999999999999',
            'end_row' => '99999999999999999999999',
        ]));
        $this->assertSame(GridRequest::MAX_OFFSET, $hugeStart->startRow);
        $this->assertSame(GridRequest::MAX_OFFSET + 100, $hugeStart->endRow);
        $this->assertSame(100, $hugeStart->limit());

        // Unknown mode falls back to paginated.
        $unknownMode = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => ['infinite'],
        ]));
        $this->assertTrue($unknownMode->isPaginated());
    }

    public function test_sort_accepts_array_or_json_caps_at_three_deduplicates_and_ignores_malformed_entries(): void
    {
        $arrayReq = Request::create('/grid', 'GET', [
            'sort' => [
                'bad-scalar',
                ['col' => 'po_number; DROP TABLE users--', 'dir' => 'asc'],
                ['col' => ['nested'], 'dir' => 'asc'],
                ['col' => 'po_number', 'dir' => 'invalid_dir'],
                ['col' => 'po_number', 'dir' => 'ASC'],
                ['col' => 'PO_NUMBER', 'dir' => 'desc'], // duplicate case-insensitive -> skipped
                ['col' => 'status', 'dir' => 'desc'],
                ['col' => 'created_at', 'dir' => 'asc'],
                ['col' => 'fourth_col', 'dir' => 'desc'], // > 3 -> ignored
            ],
        ]);
        $grid = GridRequest::fromHttpRequest($arrayReq);

        $this->assertSame([
            ['col' => 'po_number', 'dir' => 'asc'],
            ['col' => 'status', 'dir' => 'desc'],
            ['col' => 'created_at', 'dir' => 'asc'],
        ], $grid->sort);

        $jsonReq = Request::create('/grid', 'GET', [
            'sort' => json_encode([
                ['col' => 'total_idr', 'dir' => 'desc'],
                ['col' => 'supplier_name', 'dir' => 'asc'],
            ]),
        ]);
        $fromJson = GridRequest::fromHttpRequest($jsonReq);
        $this->assertSame([
            ['col' => 'total_idr', 'dir' => 'desc'],
            ['col' => 'supplier_name', 'dir' => 'asc'],
        ], $fromJson->sort);

        // Malformed / oversized / deeply nested JSON must never throw 500.
        $malformed = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['sort' => '{broken-json']));
        $this->assertSame([], $malformed->sort);

        $deepJson = str_repeat('[', 20).'1'.str_repeat(']', 20);
        $deep = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', ['sort' => $deepJson]));
        $this->assertSame([], $deep->sort);

        $oversized = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'sort' => '['.str_repeat('{"col":"a","dir":"asc"},', 4000).'{"col":"b","dir":"asc"}]',
        ]));
        $this->assertSame([], $oversized->sort);
    }

    public function test_filters_parse_all_operators_enforce_caps_and_survive_malformed_payloads(): void
    {
        $sixtyValues = array_map(static fn (int $i): string => "val_{$i}", range(1, 60));

        $req = Request::create('/grid', 'GET', [
            'filters' => [
                'po_number' => ['op' => 'contains', 'val' => "  PO/08\0  "],
                'notes' => ['op' => 'empty', 'val' => 'ignored'],
                'supplier_name' => ['op' => 'not_empty'],
                'amount' => ['op' => 'between', 'val' => '0', 'val_to' => '1500.50'],
                'alt_between' => ['op' => 'between', 'val' => null, 'valTo' => '999'],
                'empty_between' => ['op' => 'between', 'val' => '', 'val_to' => '   '],
                'status' => ['op' => 'in', 'values' => array_merge($sixtyValues, [['nested'], null, ''])],
                'in_via_val' => ['op' => 'in', 'val' => ['active', 'active', 'completed']],
                'empty_in' => ['op' => 'in', 'values' => [[], null, '   ']],
                'is_active' => ['op' => 'eq', 'val' => false],
                'bad;col' => ['op' => 'eq', 'val' => 'x'],
                'bad_op' => ['op' => 'regex', 'val' => '.*'],
                'bad_spec' => 'not-an-array',
                'nested_val' => ['op' => 'eq', 'val' => ['array_val']],
                'long_text' => ['op' => 'starts', 'val' => str_repeat('é', 250)],
            ],
        ]);

        $grid = GridRequest::fromHttpRequest($req);

        $this->assertArrayHasKey('po_number', $grid->filters);
        $this->assertSame('PO/08', $grid->filters['po_number']->val);
        $this->assertSame(GridFilterCriterion::OP_CONTAINS, $grid->filters['po_number']->op);

        $this->assertSame(GridFilterCriterion::OP_EMPTY, $grid->filters['notes']->op);
        $this->assertNull($grid->filters['notes']->val);

        $this->assertSame(GridFilterCriterion::OP_NOT_EMPTY, $grid->filters['supplier_name']->op);

        // '0' must be preserved (never treated as empty!).
        $this->assertSame('0', $grid->filters['amount']->val);
        $this->assertSame('1500.50', $grid->filters['amount']->valTo);

        $this->assertNull($grid->filters['alt_between']->val);
        $this->assertSame('999', $grid->filters['alt_between']->valTo);

        $this->assertArrayNotHasKey('empty_between', $grid->filters);
        $this->assertArrayNotHasKey('empty_in', $grid->filters);
        $this->assertArrayNotHasKey('bad;col', $grid->filters);
        $this->assertArrayNotHasKey('bad_op', $grid->filters);
        $this->assertArrayNotHasKey('bad_spec', $grid->filters);
        $this->assertArrayNotHasKey('nested_val', $grid->filters);

        // `in` values strictly capped at 50 and deduplicated.
        $this->assertCount(50, $grid->filters['status']->values);
        $this->assertSame(['active', 'completed'], $grid->filters['in_via_val']->values);

        // Boolean false normalized to 'false' string.
        $this->assertSame('false', $grid->filters['is_active']->val);

        // UTF-8 multibyte filter value capped at 200 characters cleanly without corrupting UTF-8.
        $this->assertSame(200, mb_strlen((string) $grid->filters['long_text']->val, 'UTF-8'));
    }

    public function test_filters_support_json_string_and_cap_total_criteria_at_twenty_five(): void
    {
        $many = [];
        for ($i = 1; $i <= 40; $i++) {
            $many["col_{$i}"] = ['op' => 'eq', 'val' => (string) $i];
        }

        $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'filters' => json_encode($many),
        ]));

        $this->assertCount(GridRequest::MAX_FILTERS, $grid->filters);
        $this->assertArrayHasKey('col_1', $grid->filters);
        $this->assertArrayHasKey('col_25', $grid->filters);
        $this->assertArrayNotHasKey('col_26', $grid->filters);

        $invalidJson = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'filters' => '{invalid',
        ]));
        $this->assertSame([], $invalidJson->filters);
    }

    public function test_search_is_trimmed_bounded_and_isolated_from_filters(): void
    {
        $grid = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'search' => "  \0".str_repeat('A', 240).'  ',
            'filters' => [
                'status' => ['op' => 'eq', 'val' => 'active'],
            ],
        ]));

        $this->assertSame(GridRequest::MAX_SEARCH_LENGTH, mb_strlen($grid->search, 'UTF-8'));
        $this->assertCount(1, $grid->filters);

        // Legacy array search['value'] or bool never crashes and normalizes to ''.
        $arraySearch = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'search' => ['value' => 'legacy'],
        ]));
        $this->assertSame('', $arraySearch->search);

        $boolSearch = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'search' => true,
        ]));
        $this->assertSame('', $boolSearch->search);
    }

    public function test_in_filter_deduplicates_before_capping_and_sanitizes_invalid_utf8_inputs(): void
    {
        // 50 duplicate 'active' values followed by 'completed' and 'cancelled' must preserve all 3 unique values.
        $duplicatesFirst = array_merge(array_fill(0, 50, 'active'), ['completed', 'cancelled']);
        $deduped = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'filters' => [
                'status' => ['op' => 'in', 'values' => $duplicatesFirst],
            ],
        ]));
        $this->assertSame(['active', 'completed', 'cancelled'], $deduped->filters['status']->values);

        // Large list of junk values is bounded safely and yields no criterion.
        $junk = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'filters' => [
                'status' => ['op' => 'in', 'values' => array_fill(0, 1000, '')],
            ],
        ]));
        $this->assertArrayNotHasKey('status', $junk->filters);

        // Invalid UTF-8 bytes in search or filters are dropped cleanly (never causing json_encode 500s).
        $badUtf8 = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'search' => "hello\xFF\xFEworld",
            'filters' => [
                'po_number' => ['op' => 'contains', 'val' => "PO\xFF\xFE/01"],
                'status' => ['op' => 'in', 'values' => ["bad\xFF", 'active']],
            ],
        ]));
        $this->assertSame('', $badUtf8->search);
        $this->assertArrayNotHasKey('po_number', $badUtf8->filters);
        $this->assertSame(['active'], $badUtf8->filters['status']->values);

        // Direct GridFilterCriterion construction also deduplicates before cap and rejects invalid UTF-8.
        $criterion = new GridFilterCriterion('status', GridFilterCriterion::OP_IN, values: $duplicatesFirst);
        $this->assertSame(['active', 'completed', 'cancelled'], $criterion->values);

        $this->expectException(InvalidArgumentException::class);
        new GridFilterCriterion('po_number', GridFilterCriterion::OP_CONTAINS, val: "bad\xFF");
    }

    public function test_direct_grid_request_constructor_enforces_all_invariants(): void
    {
        $invalidConstructors = [
            'invalid mode' => fn () => new GridRequest('unknown', 1, 25, 0, 25),
            'page zero' => fn () => new GridRequest('paginated', 0, 25, 0, 25),
            'perPage zero' => fn () => new GridRequest('paginated', 1, 0, 0, 25),
            'perPage unbounded' => fn () => new GridRequest('paginated', 1, 500, 0, 50),
            'negative startRow' => fn () => new GridRequest('paginated', 1, 25, -1, 24),
            'startRow above MAX_OFFSET' => fn () => new GridRequest('paginated', 1, 25, GridRequest::MAX_OFFSET + 1, GridRequest::MAX_OFFSET + 26),
            'inverted endRow' => fn () => new GridRequest('infinite', 1, 25, 50, 50),
            'block size > 100' => fn () => new GridRequest('infinite', 1, 25, 0, 101),
            'sort > 3' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [
                ['col' => 'a', 'dir' => 'asc'],
                ['col' => 'b', 'dir' => 'asc'],
                ['col' => 'c', 'dir' => 'asc'],
                ['col' => 'd', 'dir' => 'asc'],
            ]),
            'sqli sort dir' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [
                ['col' => 'po_number', 'dir' => 'asc; DROP TABLE users--'],
            ]),
            'duplicate case-insensitive sort' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [
                ['col' => 'po_number', 'dir' => 'asc'],
                ['col' => 'PO_NUMBER', 'dir' => 'desc'],
            ]),
            'non-criterion filter' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [], ['status' => 'active']),
            'mismatched filter key' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [], [
                'status' => new GridFilterCriterion('po_number', GridFilterCriterion::OP_EQ, 'x'),
            ]),
            'invalid utf8 search' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [], [], "bad\xFF"),
            'oversized search' => fn () => new GridRequest('paginated', 1, 25, 0, 25, [], [], str_repeat('a', 201)),
        ];

        foreach ($invalidConstructors as $label => $factory) {
            try {
                $factory();
                $this->fail("Direct GridRequest constructor must reject [{$label}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_query_and_input_string_helpers_handle_arrays_nulls_booleans_and_scalars_safely(): void
    {
        $req = Request::create('/grid', 'GET', [
            'q' => "  hello\0world  ",
            'arr' => ['Alice', 'Bob'],
            'nested' => ['a' => ['b']],
            'flag' => true,
            'num' => 42,
            'bad_utf8' => "bad\xFF",
        ]);

        $this->assertSame('helloworld', GridRequest::queryString($req, 'q'));
        $this->assertSame('fallback', GridRequest::queryString($req, 'arr', 'fallback'));
        $this->assertSame('', GridRequest::queryString($req, 'nested'));
        $this->assertSame('', GridRequest::queryString($req, 'flag'));
        $this->assertSame('42', GridRequest::queryString($req, 'num'));
        $this->assertSame('def', GridRequest::queryString($req, 'bad_utf8', 'def'));
        $this->assertSame('def', GridRequest::queryString($req, 'missing', 'def'));
        $this->assertSame('fallback', GridRequest::inputString($req, 'arr', 'fallback'));
        $this->assertSame('helloworld', GridRequest::inputString($req, 'q'));
    }
}

<?php

namespace Tests\Unit\Support\Grid;

use App\Enums\PurchaseOrderStatus;
use App\Support\DataTables\SafeQueryDataTable;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridPageResult;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\GridUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tests\TestCase;

class GridResponseContractTest extends TestCase
{
    public function test_grid_column_rejects_every_sensitive_column_and_invalid_identifiers(): void
    {
        foreach (SafeQueryDataTable::SENSITIVE_COLUMNS as $sensitive) {
            try {
                GridColumn::text($sensitive, 'users.name', sortable: true);
                $this->fail("Expected sensitive key [{$sensitive}] to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                GridColumn::text('safe_key', 'users.'.strtoupper($sensitive), sortable: true);
                $this->fail("Expected sensitive dbColumn [users.{$sensitive}] to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['bad col', 'po-number', 'a.b', 'po;DROP', ''] as $badKey) {
            try {
                GridColumn::text($badKey, 'purchase_orders.po_number');
                $this->fail("Expected invalid key [{$badKey}] to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['a.b.c', 'purchase_orders.po_number DESC', '1=1; --', ''] as $badDbCol) {
            try {
                GridColumn::text('valid_key', $badDbCol);
                $this->fail("Expected invalid dbColumn [{$badDbCol}] to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_grid_column_map_enforces_default_deny_and_enum_validation(): void
    {
        $map = GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_orders.status',
                allowedValues: [PurchaseOrderStatus::ACTIVE, PurchaseOrderStatus::COMPLETED],
                sortable: true,
                filterable: true,
            ),
            GridColumn::number('total_idr', dbColumn: null, sortable: true, sortUsing: fn ($q, $d) => $q->orderBy('id', $d)),
        ]);

        $this->assertNotNull($map->sortable('po_number'));
        $this->assertNotNull($map->filterable('po_number'));
        $this->assertNull($map->sortable('undeclared'));
        $this->assertNull($map->filterable('undeclared'));
        $this->assertNull($map->filterable('total_idr')); // sortable-only, not filterable
        $this->assertCount(1, $map->searchableColumns());
        $this->assertSame(['active', 'completed'], $map->get('status')?->allowedValues);

        // Built-in filterable enum without allowedValues must fail fast.
        $this->expectException(InvalidArgumentException::class);
        GridColumn::enum('empty_enum', 'purchase_orders.status', allowedValues: [], filterable: true);
    }

    public function test_grid_column_rejects_incompatible_operator_for_built_in_column_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GridColumn::number(
            key: 'amount',
            dbColumn: 'local_invoices.invoice_amount',
            filterable: true,
            allowedOps: [GridFilterCriterion::OP_CONTAINS],
        );
    }

    public function test_grid_column_map_rejects_duplicate_keys(): void
    {
        try {
            GridColumnMap::make([
                GridColumn::text('po_number', 'purchase_orders.po_number'),
                GridColumn::text('po_number', 'purchase_orders.notes'),
            ]);
            $this->fail('Duplicate exact key must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Case-insensitive duplicates are also rejected so sort deduplication stays consistent.
        $this->expectException(InvalidArgumentException::class);
        GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number'),
            GridColumn::text('PO_NUMBER', 'purchase_orders.notes'),
        ]);
    }

    public function test_typed_cell_builders_emit_structured_zero_html_bcmath_safe_payloads(): void
    {
        $text = GridCells::text('<script>alert(1)</script>', tooltip: 'Raw note');
        $this->assertSame('text', $text['type']);
        $this->assertSame('<script>alert(1)</script>', $text['raw']);
        $this->assertSame('<script>alert(1)</script>', $text['formatted']);
        $this->assertSame('Raw note', $text['tooltip']);

        $emptyText = GridCells::text(null);
        $this->assertNull($emptyText['raw']);
        $this->assertSame('—', $emptyText['formatted']);

        $link = GridCells::link('PO/2026/0142', '/purchasing/purchase-orders/x8kP2m', target: '_self');
        $this->assertSame([
            'type' => 'link',
            'raw' => 'PO/2026/0142',
            'formatted' => 'PO/2026/0142',
            'href' => '/purchasing/purchase-orders/x8kP2m',
            'target' => '_self',
        ], $link);

        $status = GridCells::status('active', 'Active', 'info', 'truck');
        $this->assertSame([
            'type' => 'status',
            'raw' => 'active',
            'formatted' => 'Active',
            'label' => 'Active',
            'tone' => 'info',
            'icon' => 'truck',
        ], $status);

        // BCMath-safe 18-digit exact decimal preserved as string without float precision loss.
        $money = GridCells::money('123456789012345678.95', 'Rp 123.456.789.012.345.678,95', 'IDR', 2);
        $this->assertSame('123456789012345678.95', $money['raw']);
        $this->assertSame('Rp 123.456.789.012.345.678,95', $money['formatted']);
        $this->assertSame('IDR', $money['currency']);
        $this->assertFalse($money['unavailable']);

        $defaultFormattedMoney = GridCells::money('-125450000', null, 'IDR', 2);
        $this->assertSame('-125450000.00', $defaultFormattedMoney['raw']);
        $this->assertSame('IDR -125,450,000.00', $defaultFormattedMoney['formatted']);

        $unavailableMoney = GridCells::money(null, null, 'USD', 2, unavailable: true, unavailableLabel: '— (Rate unavailable)');
        $this->assertNull($unavailableMoney['raw']);
        $this->assertTrue($unavailableMoney['unavailable']);
        $this->assertSame('— (Rate unavailable)', $unavailableMoney['formatted']);

        $number = GridCells::number('987654321098765432.1250', null, 4, 'kg');
        $this->assertSame('987654321098765432.1250', $number['raw']);
        $this->assertSame('987,654,321,098,765,432.125 kg', $number['formatted']);
        $this->assertSame('kg', $number['unit']);

        // Calendar date stays pure Y-m-d with zero timezone shift.
        $date = GridCells::date('2026-12-18', '18 Dec 2026');
        $this->assertSame([
            'type' => 'date',
            'raw' => '2026-12-18',
            'formatted' => '18 Dec 2026',
        ], $date);

        // Datetime converts UTC storage instant to Asia/Jakarta (WIB) via BusinessTime.
        config()->set('app.timezone', 'UTC');
        config()->set('app.business_timezone', 'Asia/Jakarta');
        $utcInstant = CarbonImmutable::parse('2026-08-14 17:30:00', 'UTC');
        $dt = GridCells::datetime($utcInstant);
        $this->assertSame('datetime', $dt['type']);
        $this->assertSame('2026-08-14T17:30:00Z', $dt['raw']);
        $this->assertSame('WIB', $dt['tz']);
        $this->assertStringContainsString('15 Aug 2026 00:30', $dt['formatted']);
        $this->assertStringContainsString('WIB', $dt['formatted']);

        $badges = GridCells::badgeList([
            'Invoice',
            ['label' => 'Verified', 'tone' => 'success', 'icon' => 'check'],
        ]);
        $this->assertSame('badge_list', $badges['type']);
        $this->assertSame(['Invoice', 'Verified'], $badges['raw']);
        $this->assertSame('Invoice, Verified', $badges['formatted']);
        $this->assertCount(2, $badges['items']);

        $boolTrue = GridCells::boolean(true, 'Active', 'Inactive');
        $this->assertSame(['type' => 'boolean', 'raw' => true, 'formatted' => 'Active', 'tone' => 'success'], $boolTrue);

        $boolNull = GridCells::boolean(null);
        $this->assertSame(['type' => 'boolean', 'raw' => null, 'formatted' => '—', 'tone' => 'neutral'], $boolNull);
    }

    public function test_dangerous_urls_are_strictly_rejected_across_links_actions_row_meta_and_totals(): void
    {
        $dangerousUrls = [
            'javascript:alert(1)',
            'JAVASCRIPT:alert(1)',
            '  javascript:alert(1)',
            "java\tscript:alert(1)",
            "java\nscript:alert(1)",
            'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)',
            '//evil.com/phish',
            '///evil.com/phish',
            '/\\evil.com/phish',
            '\\\\evil.com\\share',
            'https://trusted.adasi.co.id@evil.com/steal',
            'ftp://files.example.com/a',
            'relative/without-leading-slash',
            "/\u{0085}evil",
            "/path\u{00A0}space",
            '/path with spaces',
            "https://evil.com/a\u{202E}b",
            'https://evil.com:0/a',
            "/a\xFF/b",
            '',
            '   ',
        ];

        foreach ($dangerousUrls as $badUrl) {
            $this->assertFalse(GridUrl::isSafe($badUrl), "URL [{$badUrl}] must be rejected");

            try {
                GridCells::link('Bad', $badUrl);
                $this->fail("GridCells::link must reject [{$badUrl}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                GridAction::make('bad', 'Bad', $badUrl);
                $this->fail("GridAction::make must reject [{$badUrl}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                GridResponse::row('row-1', ['name' => GridCells::text('A')], mmtUrl: $badUrl);
                $this->fail("GridResponse::row mmtUrl must reject [{$badUrl}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                GridResponse::row('row-1', ['name' => GridCells::text('A')], smartPanelUrl: $badUrl);
                $this->fail("GridResponse::row smartPanelUrl must reject [{$badUrl}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Direct hand-crafted row array passed to GridResponse::fromPage() is also validated.
        $page = new GridPageResult(
            rows: new Collection([['id' => 'r1']]),
            total: 1,
            request: GridRequest::fromHttpRequest(Request::create('/grid', 'GET')),
        );

        try {
            GridResponse::fromPage($page, fn (): array => [
                'id' => 'r1',
                'cells' => ['po' => ['type' => 'link', 'raw' => 'PO', 'formatted' => 'PO', 'href' => 'javascript:alert(1)']],
            ]);
            $this->fail('GridResponse::fromPage must reject unsafe href in hand-crafted cell arrays');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Nested URL smuggling across cells (`url`, `items.*.href`), row `meta`, and top-level `extraMeta` is also blocked.
        $smuggledPayloads = [
            'cell url' => fn () => new GridResponse($page, [['id' => 'r1', 'cells' => ['c' => ['type' => 'custom', 'url' => 'javascript:alert(1)']]]]),
            'nested cell items href' => fn () => new GridResponse($page, [['id' => 'r1', 'cells' => ['c' => ['type' => 'badge_list', 'items' => [['label' => 'x', 'href' => 'data:text/html,x']]]]]]),
            'nested row meta url' => fn () => new GridResponse($page, [['id' => 'r1', 'cells' => [], 'meta' => ['nested' => ['evil_url' => 'vbscript:msgbox(1)']]]]),
            'nested top extraMeta url' => fn () => new GridResponse($page, [], [], ['links' => ['next_url' => '//evil.com/p']]),
        ];
        foreach ($smuggledPayloads as $label => $factory) {
            try {
                $factory();
                $this->fail("GridResponse must reject smuggled URL in [{$label}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid URLs with surrounding spaces in hand-crafted rows are trimmed/normalized.
        $trimmedResp = new GridResponse($page, [[
            'id' => 'r1',
            'cells' => ['po' => ['type' => 'link', 'raw' => 'PO', 'formatted' => 'PO', 'href' => '  /purchasing/po/x8k  ']],
        ]]);
        $this->assertSame('/purchasing/po/x8k', $trimmedResp->rows[0]['cells']['po']['href']);

        // Verified safe URLs pass cleanly.
        $safeUrls = [
            '/',
            '/purchasing/purchase-orders/x8kP2m',
            '/v2/ADASI_PRD/purchasing/po?page=2&sort=asc#top',
            'https://portal.adasi.co.id/purchasing/po/x8kP2m',
            'http://localhost:8000/purchasing/po/x8kP2m',
        ];
        foreach ($safeUrls as $safeUrl) {
            $this->assertTrue(GridUrl::isSafe($safeUrl), "URL [{$safeUrl}] should be accepted");
            $this->assertSame($safeUrl, GridCells::link('OK', $safeUrl)['href']);
        }
    }

    public function test_grid_response_paginated_and_infinite_json_contracts_match_section_5_1(): void
    {
        // 1. Paginated mode contract
        $paginatedReq = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'page' => 2,
            'per_page' => 25,
            'sort' => [['col' => 'po_number', 'dir' => 'asc']],
            'filters' => ['status' => ['op' => 'eq', 'val' => 'active']],
        ]));

        $paginatedPage = new GridPageResult(
            rows: new Collection([
                ['hash' => 'x8kP2m', 'po_number' => 'PO/2026/0142', 'total' => '125450000.00'],
            ]),
            total: 51,
            request: $paginatedReq,
            appliedSort: [['col' => 'po_number', 'dir' => 'asc']],
            appliedFilters: ['status' => new GridFilterCriterion('status', GridFilterCriterion::OP_EQ, 'active')],
        );

        $response = GridResponse::fromPage(
            page: $paginatedPage,
            rowMapper: fn (array $row): array => GridResponse::row(
                id: $row['hash'],
                cells: [
                    'po_number' => GridCells::link($row['po_number'], '/purchasing/purchase-orders/'.$row['hash']),
                    'status' => GridCells::status('active', 'Active', 'info', 'truck'),
                    'total_idr' => GridCells::money($row['total'], 'Rp 125.450.000', 'IDR'),
                ],
                actions: [
                    GridAction::make('view', 'Detail', '/purchasing/purchase-orders/'.$row['hash'], 'GET', primary: true),
                    GridAction::make('cancel', 'Cancel PO', '/purchasing/purchase-orders/'.$row['hash'].'/cancel', 'POST', tone: 'danger', confirm: true),
                ],
                mmtUrl: '/purchasing/purchase-orders/'.$row['hash'].'/satellite',
                mmtRef: $row['po_number'],
                smartPanelUrl: '/context-panel/purchase-order/'.$row['hash'],
                selectable: true,
            ),
            totals: [
                'total_idr' => GridCells::money('8450200000.00', 'Rp 8.450.200.000', 'IDR'),
            ],
        );

        $httpResponse = $response->toResponse(Request::create('/grid', 'GET'));
        $this->assertSame(200, $httpResponse->getStatusCode());
        $cacheControl = (string) $httpResponse->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        $payload = $httpResponse->getData(true);

        $this->assertSame(1, $payload['meta']['version']);
        $this->assertSame('paginated', $payload['meta']['mode']);
        $this->assertSame([['col' => 'po_number', 'dir' => 'asc']], $payload['meta']['sort']);
        $this->assertSame(['status' => ['op' => 'eq', 'val' => 'active']], $payload['meta']['active_filters']);
        $this->assertArrayNotHasKey('infinite', $payload);

        $this->assertSame([
            'page' => 2,
            'per_page' => 25,
            'total' => 51,
            'last_page' => 3,
            'from' => 26,
            'to' => 26,
        ], $payload['pagination']);

        $this->assertCount(1, $payload['data']);
        $this->assertSame('x8kP2m', $payload['data'][0]['id']);
        $this->assertSame('/purchasing/purchase-orders/x8kP2m/satellite', $payload['data'][0]['meta']['mmt_url']);
        $this->assertSame('PO/2026/0142', $payload['data'][0]['meta']['mmt_ref']);
        $this->assertSame('/context-panel/purchase-order/x8kP2m', $payload['data'][0]['meta']['smart_panel_url']);
        $this->assertTrue($payload['data'][0]['meta']['selectable']);
        $this->assertCount(2, $payload['data'][0]['actions']);
        $this->assertSame('125450000.00', $payload['data'][0]['cells']['total_idr']['raw']);
        $this->assertSame('8450200000.00', $payload['totals']['total_idr']['raw']);

        // 2. Infinite mode + empty active_filters & totals encode as JSON objects `{}` (not `[]`).
        $infiniteReq = GridRequest::fromHttpRequest(Request::create('/grid', 'GET', [
            'mode' => 'infinite',
            'start_row' => '50',
            'end_row' => '100',
        ]));
        $emptyInfinitePage = new GridPageResult(
            rows: new Collection,
            total: 0,
            request: $infiniteReq,
        );
        $infiniteRes = GridResponse::fromPage($emptyInfinitePage, fn ($r): array => $r);
        $rawJson = (string) $infiniteRes->toResponse(Request::create('/grid', 'GET'))->getContent();
        $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('"active_filters":{}', $rawJson);
        $this->assertStringContainsString('"totals":{}', $rawJson);
        $this->assertSame([
            'start_row' => 50,
            'end_row' => 100,
            'last_row' => 0,
        ], $decoded['infinite']);
        $this->assertSame([
            'page' => 3,
            'per_page' => 25,
            'total' => 0,
            'last_page' => 1,
            'from' => null,
            'to' => null,
        ], $decoded['pagination']);

        // 3. Empty row `cells` encodes as JSON object `{}` (never `[]`), and negative zero money normalizes to `'0.00'`.
        $emptyCellsPage = new GridPageResult(rows: new Collection([['id' => 'r1']]), total: 1, request: $paginatedReq);
        $emptyCellsRes = GridResponse::fromPage($emptyCellsPage, fn (): array => GridResponse::row('r1', []));
        $this->assertStringContainsString('"cells":{}', (string) $emptyCellsRes->toResponse(Request::create('/grid', 'GET'))->getContent());

        $negZeroMoney = GridCells::money('-0.004', null, 'IDR', 2);
        $this->assertSame('0.00', $negZeroMoney['raw']);
        $this->assertSame('IDR 0.00', $negZeroMoney['formatted']);

        // 4. Invalid numeric maxDecimals and invalid badge/action field types fail fast.
        foreach ([
            fn () => GridCells::number('1.5', null, -1),
            fn () => GridCells::number('1.5', null, 13),
            fn () => GridCells::badgeList([['label' => 'Bad', 'tone' => 123]]),
            fn () => GridResponse::row('r1', [], actions: [['key' => 'k', 'label' => 'L', 'url' => '/ok', 'icon' => ['bad']]]),
        ] as $invalidBuilder) {
            try {
                $invalidBuilder();
                $this->fail('Expected InvalidArgumentException for invalid builder argument.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

<?php

declare(strict_types=1);

/**
 * Synthetic PHP GridResponse serializer fixture for JS Search Zoom contract tests.
 *
 * Boots only Composer autoloading (no Laravel kernel, no database connection) and serializes
 * synthetic rows through the real `App\Support\Grid\GridResponse` contract so any backend JSON
 * key or shape drift immediately breaks the JS regression suite.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Support\Grid\GridCells;
use App\Support\Grid\GridPageResult;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use Illuminate\Support\Collection;

$scenario = $argv[1] ?? 'po';
$rawQuery = $argv[2] ?? '{}';
$query = json_decode($rawQuery, true, 16, JSON_THROW_ON_ERROR);
if (! is_array($query)) {
    $query = [];
}

$contains = static function (string $haystack, string $needle): bool {
    $clean = trim($needle);
    if ($clean === '') {
        return true;
    }

    return stripos($haystack, $clean) !== false;
};

$gridRequest = new GridRequest(
    mode: GridRequest::MODE_PAGINATED,
    page: 1,
    perPage: 100,
    startRow: 0,
    endRow: 100,
);

if ($scenario === 'po_empty') {
    $page = new GridPageResult(
        rows: new Collection([]),
        total: 0,
        request: $gridRequest,
    );
    $response = GridResponse::fromPage(
        page: $page,
        rowMapper: static fn (array $row): array => $row,
    );
    echo json_encode($response, JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($scenario === 'shipments') {
    $dataset = [
        [
            'id' => 'shpHash1',
            'shipment_number' => 'SHP/12/2026/001',
            'supplier_name' => 'PT Alfa',
            'shipment_date' => '2026-12-10',
            'shipment_date_fmt' => '10 Dec 2026',
            'status' => 'submitted',
            'status_label' => 'Submitted',
            'status_tone' => 'info',
            'status_icon' => 'info',
        ],
        [
            'id' => 'shpHash2',
            'shipment_number' => 'SHP/12/2026/002',
            'supplier_name' => 'PT Alfa',
            'shipment_date' => '2026-12-11',
            'shipment_date_fmt' => '11 Dec 2026',
            'status' => 'arrived',
            'status_label' => 'Arrived',
            'status_tone' => 'success',
            'status_icon' => 'circle-check',
        ],
        [
            'id' => 'shpHash3',
            'shipment_number' => 'SHP/12/2026/003',
            'supplier_name' => 'PT Gamma',
            'shipment_date' => '2026-12-12',
            'shipment_date_fmt' => '12 Dec 2026',
            'status' => 'draft',
            'status_label' => 'Draft',
            'status_tone' => 'neutral',
            'status_icon' => 'circle',
        ],
    ];

    $shipmentNeedle = (string) ($query['shipment_number'] ?? '');
    $supplierNeedle = (string) ($query['supplier_name'] ?? '');
    $searchNeedle = (string) ($query['search'] ?? '');

    $filtered = array_values(array_filter(
        $dataset,
        static fn (array $row): bool => $contains($row['shipment_number'], $shipmentNeedle)
            && $contains($row['supplier_name'], $supplierNeedle)
            && (
                trim($searchNeedle) === ''
                || $contains($row['shipment_number'], $searchNeedle)
                || $contains($row['supplier_name'], $searchNeedle)
            ),
    ));

    $page = new GridPageResult(
        rows: new Collection($filtered),
        total: count($filtered),
        request: $gridRequest,
    );

    $response = GridResponse::fromPage(
        page: $page,
        rowMapper: static fn (array $row): array => GridResponse::row(
            id: $row['id'],
            cells: [
                'shipment_number' => GridCells::link($row['shipment_number'], '/purchasing/shipments/'.$row['id']),
                'supplier_name' => GridCells::text($row['supplier_name'], $row['supplier_name']),
                'shipment_date' => GridCells::date($row['shipment_date'], $row['shipment_date_fmt']),
                'status' => GridCells::status($row['status'], $row['status_label'], $row['status_tone'], $row['status_icon']),
            ],
        ),
    );

    echo json_encode($response, JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    exit(0);
}

$dataset = [
    [
        'id' => 'poHash1',
        'po_number' => 'PO/12/2026/001',
        'supplier_name' => 'PT Alfa',
        'total_idr' => '250000',
        'total_idr_fmt' => 'Rp 250.000',
        'status' => 'active',
        'status_label' => 'Active',
        'status_tone' => 'success',
        'status_icon' => 'circle-check',
        'created_at' => '2026-12-01',
        'created_at_fmt' => '01 Dec 2026',
    ],
    [
        'id' => 'poHash2',
        'po_number' => 'PO/12/2026/002',
        'supplier_name' => 'PT Alfa',
        'total_idr' => '500000',
        'total_idr_fmt' => 'Rp 500.000',
        'status' => 'waiting_qc',
        'status_label' => 'Waiting QC',
        'status_tone' => 'warning',
        'status_icon' => 'triangle-alert',
        'created_at' => '2026-12-02',
        'created_at_fmt' => '02 Dec 2026',
    ],
    [
        'id' => 'poHash3',
        'po_number' => 'PO/12/2026/003',
        'supplier_name' => 'PT Beta',
        'total_idr' => '125000',
        'total_idr_fmt' => 'Rp 125.000',
        'status' => 'completed',
        'status_label' => 'Completed',
        'status_tone' => 'success',
        'status_icon' => 'circle-check',
        'created_at' => '2026-12-03',
        'created_at_fmt' => '03 Dec 2026',
    ],
];

$poNeedle = (string) ($query['po_number'] ?? '');
$supplierNeedle = (string) ($query['supplier_name'] ?? '');
$searchNeedle = (string) ($query['search'] ?? '');

$filtered = array_values(array_filter(
    $dataset,
    static fn (array $row): bool => $contains($row['po_number'], $poNeedle)
        && $contains($row['supplier_name'], $supplierNeedle)
        && (
            trim($searchNeedle) === ''
            || $contains($row['po_number'], $searchNeedle)
            || $contains($row['supplier_name'], $searchNeedle)
        ),
));

$page = new GridPageResult(
    rows: new Collection($filtered),
    total: count($filtered),
    request: $gridRequest,
);

$response = GridResponse::fromPage(
    page: $page,
    rowMapper: static fn (array $row): array => GridResponse::row(
        id: $row['id'],
        cells: [
            'po_number' => GridCells::link($row['po_number'], '/purchasing/purchase-orders/'.$row['id']),
            'supplier_name' => GridCells::text($row['supplier_name'], $row['supplier_name']),
            'total_idr' => GridCells::money($row['total_idr'], $row['total_idr_fmt'], 'IDR', 0),
            'status' => GridCells::status($row['status'], $row['status_label'], $row['status_tone'], $row['status_icon']),
            'created_at' => GridCells::date($row['created_at'], $row['created_at_fmt']),
        ],
    ),
);

echo json_encode($response, JSON_HEX_TAG | JSON_THROW_ON_ERROR);

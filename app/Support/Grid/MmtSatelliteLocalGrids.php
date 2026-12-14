<?php

namespace App\Support\Grid;

use App\Models\Attachment;
use App\Models\GaClaimDocument;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\MaterialClaim;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherDocument;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Services\RegionalDisplayFormatter;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Local-mode AG Grid payload builders for all 6 MMT satellite preview tabs
 * (Local PO ×3: goods-receipts, invoices, documents; Import PO ×3: items, shipments, claims).
 */
final class MmtSatelliteLocalGrids
{
    /**
     * @param  iterable<LocalGoodsReceipt>  $goodsReceipts
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function localGoodsReceipts(
        iterable $goodsReceipts,
        string $invoiceRoute,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('gr_number'),
            GridColumn::date('gr_date'),
            GridColumn::text('description'),
            GridColumn::number('qty'),
            GridColumn::text('status'),
            GridColumn::text('gr_invoice'),
            GridColumn::text('gr_document'),
        ]);

        $built = LocalGridRows::make($map, $goodsReceipts, static function (LocalGoodsReceipt $gr) use ($invoiceRoute, $formatter, $request): array {
            $invoice = $gr->currentInvoice;
            $canViewInvoice = $invoice !== null && Gate::allows('view', $invoice);
            $invoiceCell = $canViewInvoice
                ? GridCells::link(
                    raw: $invoice->invoice_number,
                    href: PortalPath::routePath($invoiceRoute, $invoice, $request),
                    formatted: $invoice->invoice_number,
                    subtitle: __('local_procurement.gr_table.view_invoice'),
                )
                : ($invoice !== null
                    ? GridCells::text($invoice->invoice_number, $invoice->invoice_number)
                    : GridCells::text(null, formatted: __('local_procurement.labels.not_invoiced')));

            $doc = $gr->latestGrDocument();
            $docCell = $doc !== null
                ? GridCells::link(
                    raw: $doc->file_name ?? 'PDF',
                    href: PortalPath::routePath('attachments.show', $doc, $request),
                    formatted: 'PDF',
                    target: '_blank',
                )
                : GridCells::text(null, formatted: __('local_procurement.gr_documents.empty'));

            $qtyFormatted = trim(LocalGoodsReceipt::formatQuantity($gr->qty).' '.($gr->uom ?? ''));

            return GridResponse::row(
                id: (string) ($gr->getRouteKey() ?: $gr->id),
                cells: [
                    'gr_number' => GridCells::text($gr->gr_number, $gr->gr_number),
                    'gr_date' => GridCells::date($gr->gr_date, formatted: $formatter->date($gr->gr_date, 'human') ?? '—'),
                    'description' => GridCells::text($gr->description, $gr->description ?: '—'),
                    'qty' => GridCells::number($gr->qty, formatted: $qtyFormatted),
                    'status' => GridCells::status(
                        raw: (string) $gr->status,
                        label: StatusHelper::localFinanceLabel($gr->status),
                        tone: StatusHelper::localFinanceTone($gr->status),
                    ),
                    'gr_invoice' => $invoiceCell,
                    'gr_document' => $docCell,
                ],
                mmtRef: (string) $gr->gr_number,
            );
        });

        return [
            'columns' => [
                ['field' => 'gr_number', 'headerName' => __('local_procurement.surface.gr_number'), 'type' => 'text', 'minWidth' => 130, 'width' => 145, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'gr_date', 'headerName' => __('local_procurement.labels.gr_date'), 'type' => 'date', 'minWidth' => 120, 'width' => 130, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'description', 'headerName' => __('local_procurement.labels.goods_description'), 'type' => 'text', 'minWidth' => 180, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'qty', 'headerName' => __('common.fields.qty'), 'type' => 'number', 'minWidth' => 105, 'width' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'minWidth' => 125, 'width' => 135, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'gr_invoice', 'headerName' => __('local_procurement.labels.gr_invoice'), 'type' => 'link', 'minWidth' => 150, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'gr_document', 'headerName' => __('local_procurement.gr_documents.column'), 'type' => 'link', 'minWidth' => 95, 'width' => 105, 'sortable' => false, 'filter' => 'text'],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<LocalInvoice>  $invoices
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function localInvoices(
        iterable $invoices,
        string $invoiceRoute,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('submission_number'),
            GridColumn::text('invoice_number'),
            GridColumn::date('invoice_date'),
            GridColumn::number('invoice_amount'),
            GridColumn::text('status'),
        ]);

        $built = LocalGridRows::make($map, $invoices, static function (LocalInvoice $invoice) use ($invoiceRoute, $formatter, $request): array {
            $canView = Gate::allows('view', $invoice);
            $showUrl = $canView ? PortalPath::routePath($invoiceRoute, $invoice, $request) : null;
            $actions = $showUrl !== null
                ? [GridAction::make(key: 'detail', label: __('common.actions.details'), url: $showUrl, primary: true)]
                : [];

            return GridResponse::row(
                id: (string) ($invoice->getRouteKey() ?: $invoice->id),
                cells: [
                    'submission_number' => GridCells::text($invoice->submission_number, $invoice->submission_number ?: '—'),
                    'invoice_number' => $showUrl !== null
                        ? GridCells::link($invoice->invoice_number, $showUrl)
                        : GridCells::text($invoice->invoice_number, $invoice->invoice_number),
                    'invoice_date' => GridCells::date($invoice->invoice_date, formatted: $formatter->date($invoice->invoice_date, 'human') ?? '—'),
                    'invoice_amount' => GridCells::money(raw: $invoice->invoice_amount, currency: 'IDR', formatted: 'Rp '.$formatter->money($invoice->invoice_amount, 2)),
                    'status' => GridCells::status(
                        raw: (string) $invoice->status,
                        label: StatusHelper::localInvoiceLabel($invoice->status),
                        tone: StatusHelper::localInvoiceTone($invoice->status),
                    ),
                ],
                actions: $actions,
                mmtRef: (string) $invoice->invoice_number,
            );
        });

        return [
            'columns' => [
                ['field' => 'submission_number', 'headerName' => __('local_procurement.mmt.fields.submission_number'), 'type' => 'text', 'minWidth' => 140, 'width' => 155, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'invoice_number', 'headerName' => __('local_procurement.mmt.fields.invoice_number'), 'type' => 'link', 'minWidth' => 160, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'invoice_date', 'headerName' => __('local_procurement.mmt.fields.invoice_date'), 'type' => 'date', 'minWidth' => 120, 'width' => 130, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'invoice_amount', 'headerName' => __('local_procurement.mmt.fields.invoice_amount'), 'type' => 'money', 'minWidth' => 145, 'width' => 155, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'minWidth' => 140, 'width' => 155, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 100, 'minWidth' => 90, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<Attachment>  $documents
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function localDocuments(
        iterable $documents,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('file_name'),
            GridColumn::datetime('uploaded_at'),
        ]);

        $built = LocalGridRows::make($map, $documents, static function (Attachment $attachment) use ($formatter, $request): array {
            $openUrl = PortalPath::routePath('attachments.show', $attachment, $request);

            return GridResponse::row(
                id: (string) ($attachment->getRouteKey() ?: $attachment->id),
                cells: [
                    'file_name' => GridCells::link($attachment->file_name, $openUrl, target: '_blank'),
                    'uploaded_at' => GridCells::datetime(
                        $attachment->created_at,
                        formatted: $attachment->created_at ? $formatter->timestamp($attachment->created_at, 'datetime_comma') : '—',
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('local_procurement.mmt.fields.open_pdf'),
                        url: $openUrl,
                        primary: true,
                        icon: 'file-text',
                        target: '_blank',
                    ),
                ],
                mmtRef: (string) $attachment->file_name,
            );
        });

        return [
            'columns' => [
                ['field' => 'file_name', 'headerName' => __('local_procurement.mmt.fields.document_file'), 'type' => 'link', 'minWidth' => 220, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'uploaded_at', 'headerName' => __('local_procurement.mmt.fields.uploaded_at'), 'type' => 'datetime', 'minWidth' => 170, 'width' => 190, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 110, 'minWidth' => 96, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * GA claim attachments as the Documents satellite of the claim record pages.
     *
     * @param  iterable<GaClaimDocument>  $documents
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function gaClaimDocuments(iterable $documents, RegionalDisplayFormatter $formatter): array
    {
        // Root-relative like every other grid URL: GridUrl rejects an absolute URL whose host has an underscore (our APP_URL).
        return self::recordDocuments($documents, $formatter, static fn (GaClaimDocument $doc): string => PortalPath::routePath('ga-claim-documents.show', $doc), withClaimColumns: true);
    }

    /**
     * Payment voucher attachments, opened through the portal-scoped voucher document route.
     *
     * @param  iterable<PaymentVoucherDocument>  $documents
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function voucherDocuments(iterable $documents, PaymentVoucher $voucher, string $routePrefix, RegionalDisplayFormatter $formatter): array
    {
        return self::recordDocuments($documents, $formatter, static fn (PaymentVoucherDocument $doc): string => PortalPath::routePath($routePrefix.'.documents.show', [$voucher, $doc]), withClaimColumns: false);
    }

    private static function recordDocuments(iterable $documents, RegionalDisplayFormatter $formatter, callable $openUrl, bool $withClaimColumns): array
    {
        $map = new GridColumnMap(array_values(array_filter([
            GridColumn::text('file_name'),
            $withClaimColumns ? GridColumn::text('document_type') : null,
            $withClaimColumns ? GridColumn::number('revision_number') : null,
            GridColumn::number('file_size'),
            GridColumn::datetime('uploaded_at'),
        ])));

        $built = LocalGridRows::make($map, $documents, static function (GaClaimDocument|PaymentVoucherDocument $doc) use ($formatter, $openUrl, $withClaimColumns): array {
            $url = $openUrl($doc);
            $cells = [
                'file_name' => GridCells::link((string) $doc->original_filename, $url, target: '_blank'),
                'file_size' => GridCells::number((int) $doc->file_size, number_format(((int) $doc->file_size) / 1024, 1).' KB', 0),
                'uploaded_at' => GridCells::datetime($doc->created_at, formatted: $doc->created_at ? $formatter->timestamp($doc->created_at, 'datetime_comma') : '—'),
            ];
            if ($withClaimColumns) {
                $cells['document_type'] = GridCells::text((string) $doc->document_type, match ($doc->document_type) {
                    'supporting' => __('ga.claims.document_supporting'),
                    'refund_proof' => __('ga.record.type_refund_proof'),
                    'settlement_receipt' => __('ga.record.type_receipt'),
                    default => (string) $doc->document_type,
                });
                $cells['revision_number'] = GridCells::number((int) $doc->revision_number, (string) $doc->revision_number, 0);
            }

            return GridResponse::row(
                id: (string) $doc->getRouteKey(),
                cells: $cells,
                actions: [
                    GridAction::make(key: 'detail', label: __('local_invoice.actions.download'), url: $url, primary: true, icon: 'download', target: '_blank'),
                ],
                mmtRef: (string) $doc->original_filename,
            );
        });

        return [
            'columns' => array_values(array_filter([
                ['field' => 'file_name', 'headerName' => __('local_procurement.mmt.fields.document_file'), 'type' => 'link', 'minWidth' => 220, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                $withClaimColumns ? ['field' => 'document_type', 'headerName' => __('ga.record.col_type'), 'type' => 'text', 'minWidth' => 140, 'width' => 180, 'sortable' => true, 'filter' => 'text'] : null,
                $withClaimColumns ? ['field' => 'revision_number', 'headerName' => __('local_invoice.labels.revision'), 'type' => 'number', 'minWidth' => 96, 'width' => 110, 'sortable' => true, 'filter' => 'number', 'align' => 'right'] : null,
                ['field' => 'file_size', 'headerName' => __('ga.record.col_size'), 'type' => 'number', 'minWidth' => 100, 'width' => 120, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'uploaded_at', 'headerName' => __('local_procurement.mmt.fields.uploaded_at'), 'type' => 'datetime', 'minWidth' => 160, 'width' => 190, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 110, 'minWidth' => 96, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ])),
            ...$built,
        ];
    }

    /**
     * @param  iterable<object>  $orderedLines
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function poItems(
        PurchaseOrder $po,
        iterable $orderedLines,
        RegionalDisplayFormatter $formatter,
    ): array {
        $map = new GridColumnMap([
            GridColumn::number('line_no'),
            GridColumn::text('material_name'),
            GridColumn::number('qty'),
            GridColumn::number('weight_kg'),
            GridColumn::number('price_kg'),
            GridColumn::number('amount'),
        ]);

        $built = LocalGridRows::make($map, $orderedLines, static function (object $line, int $idx) use ($po, $formatter): array {
            $item = $line->quotationItem;
            $currency = $item->quotation?->currency ?? $po->currency;
            $materialName = $item->prItem?->material_name ?? '-';
            $subtitle = $item->prItem?->shape ? (string) $item->available_dimension_label : null;

            return GridResponse::row(
                id: 'line-'.($idx + 1),
                cells: [
                    'line_no' => GridCells::number($idx + 1, formatted: (string) ($idx + 1), maxDecimals: 0),
                    'material_name' => GridCells::text($materialName, $materialName, subtitle: $subtitle),
                    'qty' => GridCells::number($line->qty, formatted: $line->qty.' pcs', maxDecimals: 0),
                    'weight_kg' => GridCells::number($line->kg, formatted: $formatter->number(NumberFormat::maxDecimals($line->kg), 'decimal').' kg'),
                    'price_kg' => $line->pricePerKg !== null
                        ? GridCells::money(raw: $line->pricePerKg, currency: $currency, formatted: $formatter->groupedDecimal($line->pricePerKg, 4).' '.$currency, scale: 4)
                        : GridCells::text(null, '—'),
                    'amount' => GridCells::money(raw: $line->amount, currency: $currency, formatted: $formatter->groupedDecimal($line->amount).' '.$currency),
                ],
                mmtRef: $materialName,
            );
        });

        return [
            'columns' => [
                ['field' => 'line_no', 'headerName' => __('purchasing.copy.no'), 'type' => 'number', 'width' => 64, 'minWidth' => 56, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'material_name', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'qty', 'headerName' => __('purchasing.copy.qty'), 'type' => 'number', 'width' => 100, 'minWidth' => 90, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'weight_kg', 'headerName' => __('purchasing.copy.total_weight'), 'type' => 'number', 'width' => 125, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'price_kg', 'headerName' => __('purchasing.copy.price_kg'), 'type' => 'money', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'amount', 'headerName' => __('purchasing.copy.amount'), 'type' => 'money', 'width' => 150, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number'],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<Shipment>  $shipments
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function poShipments(
        iterable $shipments,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('shipment_number'),
            GridColumn::date('shipment_date'),
            GridColumn::date('arrival_date'),
            GridColumn::text('status'),
        ]);

        $built = LocalGridRows::make($map, $shipments, static function (Shipment $shipment) use ($formatter, $request): array {
            $showUrl = PortalPath::routePath('purchasing.shipments.show', $shipment, $request);
            $arrivalRaw = $shipment->actual_arrival_date ?: $shipment->estimated_arrival_date;

            return GridResponse::row(
                id: (string) ($shipment->getRouteKey() ?: $shipment->id),
                cells: [
                    'shipment_number' => GridCells::link($shipment->shipment_number, $showUrl),
                    'shipment_date' => GridCells::date($shipment->shipment_date, formatted: $shipment->shipment_date ? $formatter->date($shipment->shipment_date, 'human') : '—'),
                    'arrival_date' => GridCells::date($arrivalRaw, formatted: $arrivalRaw ? $formatter->date($arrivalRaw, 'human') : '—'),
                    'status' => GridCells::status(
                        raw: (string) $shipment->status,
                        label: StatusHelper::shipmentLabel($shipment->status),
                        tone: StatusHelper::shipmentTone($shipment->status),
                    ),
                ],
                actions: [
                    GridAction::make(key: 'detail', label: __('common.actions.details'), url: $showUrl, primary: true),
                ],
                mmtRef: (string) $shipment->shipment_number,
            );
        });

        return [
            'columns' => [
                ['field' => 'shipment_number', 'headerName' => __('shipments.copy.shipment_no'), 'type' => 'link', 'minWidth' => 160, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'shipment_date', 'headerName' => __('shipments.copy.shipment_date'), 'type' => 'date', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'arrival_date', 'headerName' => __('shipments.copy.target_actual_arrival'), 'type' => 'date', 'width' => 150, 'minWidth' => 130, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'status', 'headerName' => __('shipments.copy.status'), 'type' => 'status', 'width' => 145, 'minWidth' => 130, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 100, 'minWidth' => 90, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<MaterialClaim>  $claims
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function poClaims(
        iterable $claims,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('claim_number'),
            GridColumn::text('expected_resolution'),
            GridColumn::date('deadline'),
            GridColumn::text('status'),
        ]);

        $built = LocalGridRows::make($map, $claims, static function (MaterialClaim $claim) use ($formatter, $request): array {
            $showUrl = PortalPath::routePath('purchasing.claims.show', $claim, $request);
            $resolutionFull = (string) ($claim->resolution_expected ?: $claim->description ?: '—');

            return GridResponse::row(
                id: (string) ($claim->getRouteKey() ?: $claim->id),
                cells: [
                    'claim_number' => GridCells::link($claim->claim_number, $showUrl),
                    'expected_resolution' => GridCells::text($resolutionFull, Str::limit($resolutionFull, 80), tooltip: $resolutionFull),
                    'deadline' => GridCells::date($claim->deadline, formatted: $claim->deadline ? $formatter->date($claim->deadline, 'human') : '—'),
                    'status' => GridCells::status(
                        raw: (string) $claim->status,
                        label: StatusHelper::claimLabel($claim->status),
                        tone: StatusHelper::claimTone($claim->status),
                    ),
                ],
                actions: [
                    GridAction::make(key: 'detail', label: __('common.actions.details'), url: $showUrl, primary: true),
                ],
                mmtRef: (string) $claim->claim_number,
            );
        });

        return [
            'columns' => [
                ['field' => 'claim_number', 'headerName' => __('claims.copy.claim_id'), 'type' => 'link', 'width' => 150, 'minWidth' => 135, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'expected_resolution', 'headerName' => __('claims.copy.expected_resolution'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'deadline', 'headerName' => __('claims.copy.response_deadline'), 'type' => 'date', 'width' => 145, 'minWidth' => 130, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'status', 'headerName' => __('claims.copy.status'), 'type' => 'status', 'width' => 140, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 100, 'minWidth' => 90, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }
}

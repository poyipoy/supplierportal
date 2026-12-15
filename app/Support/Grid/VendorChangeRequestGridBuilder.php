<?php

namespace App\Support\Grid;

use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class VendorChangeRequestGridBuilder
{
    public function __construct(
        private readonly UserPreferenceService $preferences,
        private readonly RegionalDisplayFormatter $regionalFormatter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, string $tableKey): array
    {
        $pendingCount = $this->baseQuery()->count();
        $user = $request->user();
        $prefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($prefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }

        return [
            'pendingRequestCount' => $pendingCount,
            'changeRequestColumns' => $this->columnDefinitions(),
            'changeRequestViewPayload' => TableViewRegistry::ssrPayload($user, $tableKey, $request),
            'changeRequestPageSize' => $pageSize,
        ];
    }

    public function gridResponse(
        Request $request,
        string $vendorShowRoute,
        string $approveRoute,
        string $rejectRoute,
    ): GridResponse {
        $query = $this->baseQuery()
            ->with([
                'supplier.supplier',
                'requester:id,name',
                'supplier.supplier.masterDocuments' => static fn ($q) => $q
                    ->where('document_type', SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING)
                    ->select(['id', 'supplier_id', 'document_type', 'original_filename']),
            ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: GridRequest::fromHttpRequest($request),
            columns: $this->columnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('supplier_change_requests.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('supplier_change_requests.id');
            },
        );

        return GridResponse::fromPage($page, function (SupplierChangeRequest $cr) use ($request, $vendorShowRoute, $approveRoute, $rejectRoute): array {
            $companyName = $cr->supplier?->supplier?->company_name ?: ($cr->supplier?->name ?? '—');
            $vendorShowUrl = $cr->supplier ? PortalPath::routePath($vendorShowRoute, $cr->supplier, $request) : null;
            $approveUrl = PortalPath::routePath($approveRoute, $cr, $request);
            $rejectUrl = PortalPath::routePath($rejectRoute, $cr, $request);

            $proposal = is_array($cr->proposed_data) ? $cr->proposed_data : [];
            $current = is_array($cr->current_data_snapshot) ? $cr->current_data_snapshot : [];

            $hasBankChange = ! empty($proposal['bank_name'])
                || ! empty($proposal['account_number'])
                || ! empty($proposal['account_holder_name']);

            $supplierBankDocs = $cr->supplier?->supplier?->masterDocuments
                ?->where('document_type', SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING) ?? collect();

            $selectedDocId = (int) ($proposal['bank_confirmation_document_id'] ?? 0);
            $selectedBankDoc = $selectedDocId > 0
                ? $supplierBankDocs->first(static fn ($doc): bool => (int) $doc->id === $selectedDocId)
                : null;

            $canApproveDirectly = ! $hasBankChange || $selectedBankDoc !== null;
            $canSelectDocToApprove = $hasBankChange && $selectedBankDoc === null && $supplierBankDocs->isNotEmpty();
            $isBlockedNoDoc = $hasBankChange && $selectedBankDoc === null && $supplierBankDocs->isEmpty();

            $typeLabel = match ($cr->change_type) {
                SupplierChangeRequest::TYPE_PROFILE => __('local_procurement.vendor_ui.change_profile'),
                SupplierChangeRequest::TYPE_BANK_ACCOUNT => __('local_procurement.vendor_ui.change_bank'),
                default => ucwords(str_replace('_', ' ', (string) $cr->change_type)),
            };

            $diffs = self::buildDiffs($proposal, $current);
            $summaryParts = [];
            if ($hasBankChange) {
                $summaryParts[] = __('finance.drp_ui.bank_details', [
                    'bank' => $proposal['bank_name'] ?? '-',
                    'account' => $proposal['account_number'] ?? '-',
                    'holder' => $proposal['account_holder_name'] ?? '-',
                ]);
            }
            foreach ($diffs as $diff) {
                if ($hasBankChange && in_array($diff['key'], ['bank_name', 'account_number', 'account_holder_name', 'bank_confirmation_document_id'], true)) {
                    continue;
                }
                if ($diff['key'] === 'bank_confirmation_document_id') {
                    continue;
                }
                $summaryParts[] = $diff['label'].': '.($diff['proposed'] ?? __('local_procurement.change_details.cleared'));
            }
            $summaryText = $summaryParts !== [] ? implode(' · ', array_slice($summaryParts, 0, 2)) : __('local_procurement.change_details.empty');
            $summaryFull = $summaryParts !== [] ? implode(' · ', $summaryParts) : null;

            if ($selectedBankDoc !== null) {
                $bankDocCell = GridCells::link(
                    raw: $selectedBankDoc->original_filename,
                    href: PortalPath::routePath('supplier-master-documents.show', $selectedBankDoc, $request),
                    formatted: $selectedBankDoc->original_filename,
                    target: '_blank',
                );
            } elseif ($canSelectDocToApprove) {
                $bankDocCell = GridCells::status(
                    raw: 'select',
                    label: __('finance_controls.bank_document_select_for_approval'),
                    tone: 'warning',
                );
            } elseif ($isBlockedNoDoc) {
                $bankDocCell = GridCells::status(
                    raw: 'missing',
                    label: __('finance_controls.bank_document_not_uploaded'),
                    tone: 'error',
                );
            } else {
                $bankDocCell = GridCells::text(null, '—');
            }

            $actions = [];
            if ($canApproveDirectly) {
                $actions[] = GridAction::make(
                    key: 'approve_direct',
                    label: __('local_procurement.vendor_ui.approve'),
                    url: $approveUrl,
                    method: 'POST',
                    primary: true,
                    tone: 'primary',
                    confirm: true,
                    confirmTitle: __('local_procurement.vendor_ui.approve_title'),
                    confirmMessage: __('local_procurement.vendor_ui.approve_help'),
                    icon: 'check',
                );
            } elseif ($canSelectDocToApprove) {
                $actions[] = GridAction::make(
                    key: 'approve_select_doc',
                    label: __('local_procurement.vendor_ui.approve'),
                    url: $approveUrl,
                    method: 'POST',
                    primary: true,
                    tone: 'primary',
                    icon: 'check',
                );
            } else {
                $actions[] = GridAction::make(
                    key: 'approve_blocked',
                    label: __('local_procurement.vendor_ui.approve'),
                    url: $approveUrl,
                    method: 'POST',
                    primary: true,
                    tone: 'default',
                    disabled: true,
                    tooltip: __('finance_controls.bank_document_missing_for_approval'),
                    icon: 'check',
                );
            }

            if ($vendorShowUrl !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $vendorShowUrl,
                    method: 'GET',
                    icon: 'building-2',
                );
            }

            $actions[] = GridAction::make(
                key: 'review_diff',
                label: __('common.labels_review.review'),
                url: $vendorShowUrl ?? $approveUrl,
                method: 'POST',
                icon: 'eye',
            );

            $actions[] = GridAction::make(
                key: 'reject_change',
                label: __('local_procurement.vendor_ui.reject'),
                url: $rejectUrl,
                method: 'POST',
                tone: 'danger',
                icon: 'x',
            );

            $bankDocOptions = $canSelectDocToApprove
                ? $supplierBankDocs->map(static fn ($doc): array => [
                    'id' => (int) $doc->id,
                    'name' => (string) $doc->original_filename,
                ])->values()->all()
                : [];

            return GridResponse::row(
                id: (string) $cr->getRouteKey(),
                cells: [
                    'company_name' => $vendorShowUrl !== null
                        ? GridCells::link(
                            raw: $companyName,
                            href: $vendorShowUrl,
                            subtitle: $cr->requester?->name ?? __('local_invoice.labels.supplier'),
                        )
                        : GridCells::text($companyName, subtitle: $cr->requester?->name),
                    'change_type' => GridCells::status(
                        raw: (string) $cr->change_type,
                        label: $typeLabel,
                        tone: 'warning',
                    ),
                    'proposed_summary' => GridCells::text(
                        raw: $summaryText,
                        formatted: $summaryText,
                        tooltip: $summaryFull,
                    ),
                    'bank_document' => $bankDocCell,
                    'requested_at' => GridCells::datetime(
                        raw: $cr->created_at,
                        formatted: $cr->created_at ? $this->regionalFormatter->timestamp($cr->created_at, 'datetime') : '—',
                    ),
                ],
                actions: $actions,
                mmtRef: $companyName,
                extraMeta: [
                    'change_request' => [
                        'company_name' => $companyName,
                        'change_type_label' => $typeLabel,
                        'approve_url' => $approveUrl,
                        'reject_url' => $rejectUrl,
                        'bank_doc_url' => $selectedBankDoc ? PortalPath::routePath('supplier-master-documents.show', $selectedBankDoc, $request) : null,
                        'bank_doc_name' => $selectedBankDoc?->original_filename,
                        'bank_docs' => $bankDocOptions,
                        'diffs' => $diffs,
                    ],
                ],
            );
        });
    }

    private function baseQuery(): Builder
    {
        return SupplierChangeRequest::query()
            ->where('supplier_change_requests.status', SupplierChangeRequest::STATUS_PENDING)
            ->excludingContact()
            ->whereHas('supplier', static fn (Builder $q) => $q->localEligible());
    }

    private function columnMap(): GridColumnMap
    {
        $companySql = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = supplier_change_requests.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = supplier_change_requests.supplier_id LIMIT 1))";

        return new GridColumnMap([
            GridColumn::text(
                key: 'company_name',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    $q->whereHas('supplier', static function (Builder $u) use ($search): void {
                        GridQueryApplier::applyLike($u, 'users.name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                        $u->orWhereHas('supplier', static function (Builder $s) use ($search): void {
                            GridQueryApplier::applyLike($s, 'suppliers.company_name', $search, GridFilterCriterion::OP_CONTAINS);
                        });
                    })->orWhereHas('requester', static function (Builder $r) use ($search): void {
                        GridQueryApplier::applyLike($r, 'users.name', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($companySql): void {
                    GridEloquentFilters::applySubqueryText($q, $companySql, $criterion);
                },
                sortUsing: static function (Builder $q, string $dir) use ($companySql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("{$companySql} {$direction}");
                },
            ),
            GridColumn::enum(
                key: 'change_type',
                dbColumn: 'supplier_change_requests.change_type',
                allowedValues: [SupplierChangeRequest::TYPE_PROFILE, SupplierChangeRequest::TYPE_BANK_ACCOUNT],
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'proposed_summary',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        "COALESCE(CAST(supplier_change_requests.proposed_data AS CHAR), '')",
                        $criterion,
                    );
                },
            ),
            GridColumn::enum(
                key: 'bank_document',
                allowedValues: ['has_doc', 'missing_doc'],
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $expr = 'CASE WHEN EXISTS ('
                        .'SELECT 1 FROM supplier_master_documents AS smd '
                        .'INNER JOIN suppliers AS sup ON sup.id = smd.supplier_id '
                        .'WHERE sup.user_id = supplier_change_requests.supplier_id AND smd.document_type = ?'
                        .") THEN 'has_doc' ELSE 'missing_doc' END";
                    GridEloquentFilters::applySubqueryEnum($q, $expr, $criterion, [SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING]);
                },
            ),
            GridColumn::datetime(
                key: 'requested_at',
                dbColumn: 'supplier_change_requests.created_at',
                sortable: true,
                filterable: true,
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function columnDefinitions(): array
    {
        return [
            [
                'field' => 'company_name',
                'headerName' => __('local_procurement.change_details.company'),
                'type' => 'link',
                'minWidth' => 210,
                'flex' => 1.2,
                'sortable' => true,
                'filter' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
            ],
            [
                'field' => 'change_type',
                'headerName' => __('common.fields.category'),
                'type' => 'status',
                'width' => 160,
                'minWidth' => 140,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => SupplierChangeRequest::TYPE_PROFILE, 'label' => __('local_procurement.vendor_ui.change_profile')],
                    ['value' => SupplierChangeRequest::TYPE_BANK_ACCOUNT, 'label' => __('local_procurement.vendor_ui.change_bank')],
                ],
            ],
            [
                'field' => 'proposed_summary',
                'headerName' => __('local_procurement.change_details.proposed'),
                'type' => 'text',
                'minWidth' => 240,
                'flex' => 1.6,
                'sortable' => false,
                'filter' => 'text',
            ],
            [
                'field' => 'bank_document',
                'headerName' => __('finance_controls.bank_document_label'),
                'type' => 'link',
                'minWidth' => 190,
                'flex' => 1,
                'sortable' => false,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'has_doc', 'label' => __('finance_controls.bank_document_label')],
                    ['value' => 'missing_doc', 'label' => __('finance_controls.bank_document_not_uploaded')],
                ],
            ],
            [
                'field' => 'requested_at',
                'headerName' => __('admin.copy.recorded_at'),
                'type' => 'datetime',
                'width' => 180,
                'minWidth' => 160,
                'sortable' => true,
                'filter' => 'date',
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'width' => 160,
                'minWidth' => 140,
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $current
     * @return list<array{key: string, label: string, current: string|null, proposed: string|null, status: string}>
     */
    public static function buildDiffs(array $proposed, array $current): array
    {
        $labels = [
            'company_name' => __('local_procurement.change_details.company'),
            'vendor_category' => __('local_invoice.labels.vendor_category'),
            'category' => __('common.fields.category'),
            'npwp' => 'NPWP',
            'is_pkp' => __('local_invoice.labels.tax_status'),
            'address' => __('local_invoice.labels.company_address'),
            'phone' => __('local_invoice.labels.company_phone'),
            'payment_term_days' => __('local_procurement.change_details.payment_term'),
            'pic_name' => __('local_procurement.change_details.pic'),
            'pic_email' => __('local_invoice.labels.pic_email'),
            'pic_phone' => __('local_procurement.vendor_ui.pic_phone'),
            'bank_name' => __('local_procurement.change_details.bank'),
            'account_number' => __('local_procurement.change_details.account_number'),
            'account_holder_name' => __('local_procurement.change_details.account_holder'),
        ];

        $format = static function (string $key, mixed $val): ?string {
            if ($val === null || $val === '') {
                return null;
            }
            if ($key === 'is_pkp') {
                return ((string) $val === '1' || $val === true || $val === 'true')
                    ? __('local_procurement.change_details.pkp')
                    : __('local_procurement.change_details.non_pkp');
            }
            if ($key === 'payment_term_days') {
                return trans_choice('local_invoice.table.term_days', (int) $val);
            }
            if (is_bool($val)) {
                return $val ? __('local_procurement.change_details.yes') : __('local_procurement.change_details.no');
            }

            return (string) $val;
        };

        $diffs = [];
        foreach ($proposed as $key => $newValRaw) {
            if ($key === 'bank_confirmation_document_id') {
                continue;
            }
            $oldValRaw = $current[$key] ?? null;
            $status = 'unchanged';
            if ($oldValRaw === null) {
                $status = 'new';
            } elseif ((string) $oldValRaw !== (string) $newValRaw) {
                $status = 'changed';
            }
            $diffs[] = [
                'key' => (string) $key,
                'label' => $labels[$key] ?? ucwords(str_replace('_', ' ', (string) $key)),
                'current' => $format((string) $key, $oldValRaw),
                'proposed' => $format((string) $key, $newValRaw),
                'status' => $status,
            ];
        }

        return $diffs;
    }
}

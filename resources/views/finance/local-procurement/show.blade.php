@extends('layouts.app')
@section('title', __('local_procurement.closure.po_detail_title', ['number' => $purchaseOrder->po_number]))
@section('page-title', __('local_procurement.list.detail'))

@php
    $activeGrCount = $purchaseOrder->active_gr_count;
    $invoicedTotal = \App\Support\Money::normalize($purchaseOrder->active_invoice_amount);
    $remainingPoAmount = \App\Support\Money::atLeastZero(\App\Support\Money::subtract($purchaseOrder->total_amount, $invoicedTotal));
    $invoicedPercent = bccomp($purchaseOrder->total_amount, '0', 2) > 0 ? bcdiv(bcmul($invoicedTotal, '100', 3), $purchaseOrder->total_amount, 1) : '0';
    $invoicedPercent = bccomp($invoicedPercent, '100', 1) > 0 ? '100' : $invoicedPercent;

    $supplierName = $purchaseOrder->supplier->supplier?->company_name ?: $purchaseOrder->supplier->name;
    $latestPoDocument = $purchaseOrder->latestPoDocument();
    $isOpen = $purchaseOrder->status === 'OPEN';

    // Satellite data for the Invoices and Documents tabs. The same invoice route rule as the MMT satellite
    // (purchasing sees its own invoice page, finance the finance one); per-row access still goes through Gate.
    $purchaseOrder->loadMissing([
        'invoices' => fn ($query) => $query->latest('invoice_date')->latest('id'),
        'attachments' => fn ($query) => $query->latest('id'),
    ]);
    $invoiceRoute = $routePrefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show';
    $invoiceGrid = $purchaseOrder->invoices->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::localInvoices($purchaseOrder->invoices, $invoiceRoute, $regionalFormatter, request());
    $documentGrid = $purchaseOrder->attachments->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::localDocuments($purchaseOrder->attachments, $regionalFormatter, request());

    // Top pane: the PO's own record (General | Control | Financial status).
    $topTabs = [['id' => 'lpo-record', 'label' => __('local_procurement.record.tab_order')]];

    // Bottom pane: satellites (1:N collections).
    $bottomTabs = [
        ['id' => 'lpo-goods-receipts', 'label' => __('local_procurement.mmt.tabs.goods_receipts'), 'count' => (int) $activeGrCount],
        ['id' => 'lpo-invoices', 'label' => __('local_procurement.mmt.tabs.invoices'), 'count' => $purchaseOrder->invoices->count()],
        ['id' => 'lpo-documents', 'label' => __('local_procurement.mmt.tabs.documents'), 'count' => $purchaseOrder->attachments->count()],
    ];
    $bottomActive = 'lpo-goods-receipts';
@endphp

@section('content')
<x-ui.record-workspace
    id="lpo-ws"
    storage-key="local-procurement.po"
    :top-tabs="$topTabs"
    top-active="lpo-record"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="'PO ' . $purchaseOrder->po_number"
            :description="$supplierName . ' · IDR ' . $regionalFormatter->money($purchaseOrder->total_amount)"
            :eyebrow="__('local_procurement.surface.local_audience')"
            :record-nav="$recordNav ?? null"
            menu-id="local-po-actions-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)">
                    {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_invoice.form.back_list') }}</span>
                </x-ui.button>

                @if($isOpen)
                    <x-ui.button type="button" size="sm" variant="primary" data-ui-modal-open="#addGrModal">
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('local_procurement.actions.add_gr') }}</span>
                    </x-ui.button>
                @elseif($purchaseOrder->status === 'CANCELLED')
                    @can('restore', $purchaseOrder)
                        <x-ui.button type="button" size="sm" variant="primary" data-ui-modal-open="#restorePoModal">{{ __('local_procurement.recovery.restore_po') }}</x-ui.button>
                    @endcan
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="local-po"
                    :data-entity-hash="$purchaseOrder->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-po', 'hash' => $purchaseOrder->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:menu>
                @if($latestPoDocument)
                    <x-ui.grid-command-item :href="route('attachments.show', $latestPoDocument)" target="_blank" rel="noopener" icon="file-text">
                        {{ __('local_procurement.labels.po_pdf') }}
                    </x-ui.grid-command-item>
                @endif
                @if($isOpen)
                    <x-ui.grid-command-item :href="route($routePrefix.'.edit', $purchaseOrder)" icon="file-pen">
                        {{ __('local_procurement.actions.edit_po') }}
                    </x-ui.grid-command-item>
                    <x-ui.grid-command-item modal="#closePoModal" icon="lock">
                        {{ __('local_procurement.actions.close_po') }}
                    </x-ui.grid-command-item>
                    <x-ui.grid-command-item separator />
                    <x-ui.grid-command-item modal="#cancelPoModal" icon="x-circle" class="tw:text-error">
                        {{ __('local_procurement.actions.cancel_po') }}
                    </x-ui.grid-command-item>
                @endif
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: PO record (General | Control | Financial status) --}}
    <x-ui.record-pane id="lpo-record" :active="true">
        <x-ui.record-columns :count="3" id="sec-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('local_procurement.record.po_number')" :value="$purchaseOrder->po_number" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.supplier')">
                    <strong class="tw:block">{{ $supplierName }}</strong>
                    <span class="tw:text-on-surface-variant">
                        {{ $purchaseOrder->supplier->email }} · {{ \App\Support\StatusHelper::vendorCategoryLabel($purchaseOrder->supplier->supplier?->vendor_category ?: $purchaseOrder->supplier->supplier?->category ?: __('local_invoice.labels.supplier')) }}
                    </span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.pr.label')" :numeric="true">
                    <span style="overflow-wrap: anywhere;">{{ filled($purchaseOrder->pr_number) ? $purchaseOrder->pr_number : __('local_procurement.pr.empty') }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.labels.po_notes')" :wide="true">
                    {{ $purchaseOrder->description === 'Imported via Infor ERP Purchase Order' ? __('local_procurement.provenance.imported_po') : ($purchaseOrder->description ?: __('local_procurement.closure.po_no_notes')) }}
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_invoice.labels.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.labels.po_date')" :value="$regionalFormatter->date($purchaseOrder->po_date, 'human') ?? '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.po_record.source')" :value="__('local_procurement.sources.'.strtolower($purchaseOrder->source ?: 'MANUAL'))" />
                <x-ui.record-field :label="__('local_procurement.po_record.active_gr_count')" :value="$activeGrCount.' GR'" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.labels.bill_status')">
                <x-ui.record-field :label="__('local_procurement.surface.po_ceiling_label')" :numeric="true">
                    <strong>Rp {{ $regionalFormatter->money($purchaseOrder->total_amount) }}</strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.surface.active_invoiced')" :numeric="true">
                    <strong class="tw:text-success">Rp {{ $regionalFormatter->money($invoicedTotal, 2) }}</strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.labels.remaining_ceiling')" :numeric="true">
                    <strong class="{{ \App\Support\Money::compare($remainingPoAmount, \App\Support\Money::ZERO) > 0 ? 'tw:text-primary' : 'tw:text-on-surface-variant' }}">
                        Rp {{ $regionalFormatter->money($remainingPoAmount, 2) }}
                    </strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.po_record.invoiced_percent')" :numeric="true">
                    <span class="tw:font-semibold">{{ $invoicedPercent }}%</span>
                    <div class="tw:mt-1 tw:w-full tw:bg-surface-high tw:rounded-full tw:h-2 tw:overflow-hidden" role="presentation">
                        <div class="tw:bg-primary tw:h-2 tw:rounded-full" style="width: {{ $invoicedPercent }}%"></div>
                    </div>
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: goods receipts (AG Grid records feed + row modals, shared with the supplier PO page) --}}
        <x-ui.record-pane id="lpo-goods-receipts" :active="true" :fill="true">
            @include('finance.local-procurement._gr_table', ['grHeight' => 'var(--ui-record-grid-height, 24rem)'])
        </x-ui.record-pane>

        {{-- Satellite: invoices linked to this PO --}}
        <x-ui.record-pane id="lpo-invoices">
            @if($invoiceGrid === null)
                <x-ui.empty-state icon="receipt" :title="__('local_procurement.mmt.empty.invoices')" class="tw:py-6" />
            @else
                <div class="ui-focus-ring" role="region" tabindex="0" aria-label="{{ __('local_procurement.mmt.table_regions.invoices') }}">
                    <x-ui.ag-grid
                        id="localPoInvoicesGrid"
                        variant="detail"
                        mode="local"
                        drill-action="detail"
                        :columns="$invoiceGrid['columns']"
                        :initial-rows="$invoiceGrid['rows']"
                        :local-total="$invoiceGrid['total']"
                        :local-truncated="$invoiceGrid['truncated']"
                        :aria-label="__('local_procurement.mmt.table_regions.invoices')"
                        :qbe-open="false"
                    />
                </div>
            @endif
        </x-ui.record-pane>

        {{-- Satellite: PO PDF documents --}}
        <x-ui.record-pane id="lpo-documents">
            @if($documentGrid === null)
                <x-ui.empty-state icon="file-text" :title="__('local_procurement.mmt.empty.documents')" class="tw:py-6" />
            @else
                <div class="ui-focus-ring" role="region" tabindex="0" aria-label="{{ __('local_procurement.mmt.table_regions.documents') }}">
                    <x-ui.ag-grid
                        id="localPoDocumentsGrid"
                        variant="detail"
                        mode="local"
                        drill-action="detail"
                        :columns="$documentGrid['columns']"
                        :initial-rows="$documentGrid['rows']"
                        :local-total="$documentGrid['total']"
                        :local-truncated="$documentGrid['truncated']"
                        :aria-label="__('local_procurement.mmt.table_regions.documents')"
                        :qbe-open="false"
                    />
                </div>
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

{{-- Modal Tambah GR Baru --}}
@if($purchaseOrder->status === 'OPEN')
    <dialog id="addGrModal" class="ui-native-dialog ui-infor-dialog local-po-gr-modal" aria-labelledby="addGrModalTitle" closedby="any" style="--ui-dialog-max-width: 42rem;">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($routePrefix.'.goods-receipts.store', $purchaseOrder) }}" enctype="multipart/form-data" class="modal-content">
                @csrf
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="addGrModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">
                        {{ __('local_procurement.actions.add_gr_full') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <x-ui.icon name="plus" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold">{{ __('local_procurement.actions.save_gr') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                        </button>
                    </div>
                </div>

                <div class="modal-body tw:min-w-0 tw:space-y-4">
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3.5 tw:py-2 tw:text-ui-xs tw:min-w-0">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:min-w-0">
                            <span class="tw:text-on-surface-variant">{{ __('terms.purchase_order') }}:</span>
                            <strong class="ui-tabular-nums tw:min-w-0 tw:text-on-surface tw:break-words" style="overflow-wrap: anywhere;">{{ $purchaseOrder->po_number }}</strong>
                        </div>
                    </div>

                    <div class="ui-infor-dialog__fields">
                        <label for="add_gr_number" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.surface.gr_number') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <input
                                id="add_gr_number"
                                name="gr_number"
                                maxlength="100"
                                value="{{ old('gr_number') }}"
                                class="ui-input ui-input--sm ui-tabular-nums @error('gr_number') is-invalid @enderror"
                                @error('gr_number') aria-invalid="true" aria-describedby="add_gr_number_error" @enderror
                                placeholder="{{ __('common.reference_example', ['reference' => 'GR-2026-09-001']) }}"
                                required
                            >
                            @error('gr_number')<div id="add_gr_number_error" class="ui-field-error">{{ $message }}</div>@enderror
                        </div>

                        <label for="add_new_gr_date" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.labels.gr_date') }} <span class="tw:text-error" aria-hidden="true">*</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.date-picker
                                id="add_new_gr_date"
                                name="gr_date"
                                :value="now()->format('Y-m-d')"
                                required="true"
                                size="sm"
                            />
                        </div>

                        <label for="add_gr_qty" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.closure.quantity') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control tw:grid tw:grid-cols-[minmax(0,1fr)_7.5rem] tw:gap-2">
                            <div>
                                <input
                                    id="add_gr_qty"
                                    name="qty"
                                    type="number"
                                    step="0.001"
                                    min="0.001"
                                    value="{{ old('qty') }}"
                                    class="ui-input ui-input--sm ui-tabular-nums @error('qty') is-invalid @enderror"
                                    @error('qty') aria-invalid="true" aria-describedby="add_gr_qty_error" @enderror
                                    placeholder="1.125"
                                    required
                                >
                                @error('qty')<div id="add_gr_qty_error" class="ui-field-error">{{ $message }}</div>@enderror
                            </div>
                            <div>
                                <select name="uom" id="gr_uom_new" aria-label="{{ __('local_procurement.labels.uom') }}" class="ui-select ui-select--sm @error('uom') is-invalid @enderror" @error('uom') aria-invalid="true" aria-describedby="gr_uom_new_error" @enderror required>
                                    <option value="">{{ __('local_procurement.labels.choose_uom') }}</option>
                                    @foreach(\App\Models\LocalGoodsReceipt::UOMS as $uom)
                                        <option value="{{ $uom }}" @selected(old('uom') === $uom)>{{ $uom }}</option>
                                    @endforeach
                                </select>
                                @error('uom')<div id="gr_uom_new_error" class="ui-field-error">{{ $message }}</div>@enderror
                            </div>
                        </div>

                        <label for="add_gr_description" class="ui-infor-dialog__label">{{ __('local_procurement.labels.goods_description_optional') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <input
                                id="add_gr_description"
                                name="description"
                                maxlength="2000"
                                value="{{ old('description') }}"
                                class="ui-input ui-input--sm @error('description') is-invalid @enderror"
                                @error('description') aria-invalid="true" aria-describedby="add_gr_description_error" @enderror
                                placeholder="{{ __('local_procurement.surface.material_placeholder') }}"
                            >
                            @error('description')<div id="add_gr_description_error" class="ui-field-error">{{ $message }}</div>@enderror
                        </div>

                        <label for="add_gr_notes" class="ui-infor-dialog__label">{{ __('local_procurement.surface.notes') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <input
                                id="add_gr_notes"
                                name="notes"
                                maxlength="2000"
                                value="{{ old('notes') }}"
                                class="ui-input ui-input--sm @error('notes') is-invalid @enderror"
                                @error('notes') aria-invalid="true" aria-describedby="add_gr_notes_error" @enderror
                                placeholder="{{ __('local_procurement.surface.physical_notes') }}"
                            >
                            @error('notes')<div id="add_gr_notes_error" class="ui-field-error">{{ $message }}</div>@enderror
                        </div>

                        <label for="addGrDocument" class="ui-infor-dialog__label">{{ __('local_procurement.gr_documents.optional_label') }}:</label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.file-upload
                                variant="infor"
                                name="document"
                                id="addGrDocument"
                                accept=".pdf"
                                :label="__('local_procurement.gr_documents.optional_label')"
                                :helper="__('local_procurement.gr_documents.optional_help')"
                                :max-size-mb="5"
                            />
                        </div>
                    </div>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('terms.purchase_order') }}: {{ $purchaseOrder->po_number }}</span>
                    <span>PDF (5 MB)</span>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Modal Konfirmasi Tutup PO --}}
    <dialog id="closePoModal" class="ui-native-dialog ui-infor-dialog" aria-labelledby="closePoModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($routePrefix.'.close', $purchaseOrder) }}" class="modal-content">
                @csrf
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="closePoModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_procurement.actions.close_po_full') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <x-ui.icon name="lock" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold">{{ __('local_procurement.surface.close_po_yes') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                        </button>
                    </div>
                    <div class="ui-infor-dialog__commands-group">
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.help') }}"
                            aria-expanded="false"
                            aria-controls="closePoModalHelp"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <p id="closePoModalHelp" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.surface.close_po_help') }}</p>

                <div class="modal-body tw:space-y-2">
                    <p class="tw:text-ui-sm tw:text-on-surface tw:m-0">
                        {{ __('local_procurement.surface.close_po', ['number' => $purchaseOrder->po_number]) }}
                    </p>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('local_procurement.actions.close_po_full') }}</span>
                    <span class="ui-tabular-nums">{{ $purchaseOrder->po_number }}</span>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Modal Konfirmasi Batal PO --}}
    <dialog id="cancelPoModal" class="ui-native-dialog ui-infor-dialog" aria-labelledby="cancelPoModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route($routePrefix.'.cancel', $purchaseOrder) }}" class="modal-content">
                @csrf
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="cancelPoModalTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-error">{{ __('local_procurement.actions.cancel_po_full') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                            <x-ui.icon name="trash-2" size="xs" class="tw:text-error" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold tw:text-error">{{ __('local_procurement.surface.cancel_po_yes') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                            <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                        </button>
                    </div>
                    <div class="ui-infor-dialog__commands-group">
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.help') }}"
                            aria-expanded="false"
                            aria-controls="cancelPoModalHelp"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <p id="cancelPoModalHelp" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.surface.cancel_po_help') }}</p>

                <div class="modal-body tw:space-y-2">
                    <p class="tw:text-ui-sm tw:text-on-surface tw:m-0">
                        {{ __('local_procurement.surface.cancel_po', ['number' => $purchaseOrder->po_number]) }}
                    </p>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('local_procurement.actions.cancel_po_full') }}</span>
                    <span class="ui-tabular-nums">{{ $purchaseOrder->po_number }}</span>
                </div>
            </form>
        </div>
    </dialog>
@endif
@if($purchaseOrder->status === 'CANCELLED')
    @can('restore', $purchaseOrder)
        @include('finance.local-procurement._restore_modal', ['recoveryKind' => 'po', 'recoveryTarget' => $purchaseOrder])
    @endcan
@endif
@endsection

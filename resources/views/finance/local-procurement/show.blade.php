@extends('layouts.app')
@section('title', __('local_procurement.closure.po_detail_title', ['number' => $purchaseOrder->po_number]))
@section('page-title', __('local_procurement.list.detail'))

@php
    $activeGrCount = $purchaseOrder->active_gr_count;
    $invoicedTotal = \App\Support\Money::normalize($purchaseOrder->active_invoice_amount);
    $remainingPoAmount = \App\Support\Money::atLeastZero(\App\Support\Money::subtract($purchaseOrder->total_amount, $invoicedTotal));
    $invoicedPercent = bccomp($purchaseOrder->total_amount, '0', 2) > 0 ? bcdiv(bcmul($invoicedTotal, '100', 3), $purchaseOrder->total_amount, 1) : '0';
    $invoicedPercent = bccomp($invoicedPercent, '100', 1) > 0 ? '100' : $invoicedPercent;
@endphp

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:min-w-0 tw:gap-6">
    {{-- Header --}}
    <x-ui.page-header
        :title="'PO ' . $purchaseOrder->po_number"
        :description="($purchaseOrder->supplier->supplier?->company_name ?: $purchaseOrder->supplier->name) . ' · IDR ' . $regionalFormatter->money($purchaseOrder->total_amount)"
        :eyebrow="__('local_procurement.surface.local_audience')"
        :record-nav="$recordNav ?? null">
        <x-slot:actions>
            <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('local_invoice.form.back_list') }}</span>
            </x-ui.button>

            <x-ui.button
                type="button"
                variant="outline"
                size="sm"
                data-smart-panel-trigger
                :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-po', 'hash' => $purchaseOrder->hashid])"
            >
                <x-ui.icon name="git-branch" size="sm" />
                <span>{{ __('smart_panel.trigger') }}</span>
            </x-ui.button>

            @if(! \App\Support\Ui\Surface::flush())
                @if($purchaseOrder->latestPoDocument())
                    <x-ui.button :href="route('attachments.show', $purchaseOrder->latestPoDocument())" target="_blank" variant="outline" size="sm">
                        <x-ui.icon name="file-text" size="sm" />
                        <span>{{ __('local_procurement.labels.po_pdf') }}</span>
                    </x-ui.button>
                @endif

                @if($purchaseOrder->status === 'OPEN')
                    <x-ui.button :href="route($routePrefix.'.edit', $purchaseOrder)" variant="outline" size="sm">
                        <x-ui.icon name="file-pen" size="sm" />
                        <span>{{ __('local_procurement.actions.edit_po') }}</span>
                    </x-ui.button>

                    <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#closePoModal">
                        <x-ui.icon name="lock" size="sm" />
                        <span>{{ __('local_procurement.actions.close_po') }}</span>
                    </x-ui.button>

                    <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#cancelPoModal">
                        <x-ui.icon name="x-circle" size="sm" />
                        <span>{{ __('local_procurement.actions.cancel_po') }}</span>
                    </x-ui.button>
                @endif
            @endif

            @if($purchaseOrder->status === 'OPEN')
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
        @if(\App\Support\Ui\Surface::flush() && ($purchaseOrder->latestPoDocument() || $purchaseOrder->status === 'OPEN'))
            <x-slot:menu>
                @if($purchaseOrder->latestPoDocument())
                    <x-ui.grid-command-item :href="route('attachments.show', $purchaseOrder->latestPoDocument())" target="_blank" rel="noopener" icon="file-text">
                        {{ __('local_procurement.labels.po_pdf') }}
                    </x-ui.grid-command-item>
                @endif
                @if($purchaseOrder->status === 'OPEN')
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
        @endif
    </x-ui.page-header>

    {{-- PO Information & Allocation Summary Card --}}
    <div class="tw:grid tw:grid-cols-1 tw:lg:grid-cols-3 tw:gap-4">
        <div class="tw:lg:col-span-2 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:p-4 tw:space-y-4">
            <div class="tw:flex tw:flex-col tw:sm:flex-row tw:sm:items-center tw:sm:justify-between tw:gap-3">
                <div class="tw:flex tw:items-center tw:gap-3">
                    <div class="tw:w-10 tw:h-10 tw:rounded-full tw:bg-primary/10 tw:text-primary tw:flex tw:items-center tw:justify-center tw:shrink-0">
                        <x-ui.icon name="file-text" size="md" />
                    </div>
                    <div>
                        <div class="tw:text-ui-base tw:font-bold ui-tabular-nums tw:text-on-surface">{{ $purchaseOrder->po_number }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('local_procurement.surface.created_source', ['date' => $regionalFormatter->date($purchaseOrder->po_date, 'human') ?? '-', 'source' => __('local_procurement.sources.'.strtolower($purchaseOrder->source ?: 'MANUAL'))]) }}
                        </div>
                    </div>
                </div>
                <div class="tw:flex tw:items-center tw:gap-2">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($purchaseOrder->status)">
                        {{ __('common.final_copy.status') }} {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                    </x-ui.status-chip>
                </div>
            </div>

            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3 tw:text-ui-xs">
                <div class="tw:sm:col-span-2 tw:min-w-0">
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.pr.label') }}:</span>
                    <span class="tw:block ui-tabular-nums tw:text-on-surface tw:mt-0.5" style="overflow-wrap: anywhere;">{{ filled($purchaseOrder->pr_number) ? $purchaseOrder->pr_number : __('local_procurement.pr.empty') }}</span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant">{{ __('local_invoice.labels.supplier') }}:</span>
                    <strong class="tw:block tw:text-ui-sm tw:text-on-surface tw:mt-0.5">
                        {{ $purchaseOrder->supplier->supplier?->company_name ?: $purchaseOrder->supplier->name }}
                    </strong>
                    <span class="tw:text-on-surface-variant">
                        {{ $purchaseOrder->supplier->email }} · {{ \App\Support\StatusHelper::vendorCategoryLabel($purchaseOrder->supplier->supplier?->vendor_category ?: $purchaseOrder->supplier->supplier?->category ?: __('local_invoice.labels.supplier')) }}
                    </span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.labels.po_notes') }}:</span>
                    <p class="tw:text-ui-xs tw:text-on-surface tw:mt-0.5 tw:mb-0">
                        {{ $purchaseOrder->description === 'Imported via Infor ERP Purchase Order' ? __('local_procurement.provenance.imported_po') : ($purchaseOrder->description ?: __('local_procurement.closure.po_no_notes')) }}
                    </p>
                </div>
            </div>
        </div>

        {{-- Financial & Invoiced Progress Card --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:p-4 tw:space-y-3">
            <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:uppercase tw:tracking-wider">
                {{ __('local_procurement.labels.bill_status') }}
            </div>

            <div class="tw:space-y-2 tw:text-ui-xs">
                <div class="tw:flex tw:items-center tw:justify-between">
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.surface.po_ceiling_label') }}</span>
                    <strong class="ui-tabular-nums tw:text-on-surface">Rp {{ $regionalFormatter->money($purchaseOrder->total_amount) }}</strong>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between">
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.surface.active_invoiced') }}</span>
                    <strong class="ui-tabular-nums tw:text-success">Rp {{ $regionalFormatter->money($invoicedTotal, 2) }}</strong>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between">
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.labels.gr_list') }}:</span>
                    <strong class="ui-tabular-nums tw:text-on-surface">{{ $activeGrCount }} GR</strong>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:border-t tw:border-outline-variant tw:pt-1.5">
                    <span class="tw:text-on-surface-variant">{{ __('local_procurement.labels.remaining_ceiling') }}:</span>
                    <strong class="ui-tabular-nums {{ \App\Support\Money::compare($remainingPoAmount, \App\Support\Money::ZERO) > 0 ? 'tw:text-primary' : 'tw:text-on-surface-variant' }}">
                        Rp {{ $regionalFormatter->money($remainingPoAmount, 2) }}
                    </strong>
                </div>
            </div>

            {{-- Progress bar --}}
            <div class="tw:space-y-1 tw:pt-1">
                <div class="tw:flex tw:items-center tw:justify-between tw:text-ui-xs tw:text-on-surface-variant">
                    <span>{{ __('local_procurement.surface.invoiced') }}</span>
                    <span class="tw:font-semibold tw:text-on-surface">{{ $invoicedPercent }}%</span>
                </div>
                <div class="tw:w-full tw:bg-surface-high tw:rounded-full tw:h-2 tw:overflow-hidden">
                    <div class="tw:bg-primary tw:h-2 tw:rounded-full tw:transition-all" style="width: {{ $invoicedPercent }}%"></div>
                </div>
            </div>
        </div>
    </div>

    @include('finance.local-procurement._gr_table')

</div>

{{-- Modal Tambah GR Baru --}}
@if($purchaseOrder->status === 'OPEN')
    <dialog id="addGrModal" class="ui-native-dialog local-po-gr-modal" aria-labelledby="addGrModalTitle" closedby="any">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" action="{{ route($routePrefix.'.goods-receipts.store', $purchaseOrder) }}" enctype="multipart/form-data" class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0 tw:overflow-hidden">
                    @csrf
                    <div class="modal-header">
                        <h2 id="addGrModalTitle" class="modal-title tw:text-ui-base tw:font-bold tw:text-on-surface tw:flex tw:items-center tw:gap-2">
                            <x-ui.icon name="plus-circle" size="sm" class="tw:text-primary tw:shrink-0" />
                            <span>{{ __('local_procurement.actions.add_gr_full') }}</span>
                        </h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:min-w-0 tw:space-y-4">
                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3.5 tw:py-2.5 tw:text-ui-xs tw:min-w-0">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:min-w-0">
                                <span class="tw:text-on-surface-variant">{{ __('terms.purchase_order') }}:</span>
                                <strong class="ui-tabular-nums tw:min-w-0 tw:text-on-surface tw:break-words" style="overflow-wrap: anywhere;">{{ $purchaseOrder->po_number }}</strong>
                            </div>
                        </div>

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3">
                            <div class="tw:grid tw:gap-1.5 tw:min-w-0 tw:content-start">
                                <label for="add_gr_number" class="ui-label tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('local_procurement.surface.gr_number') }}
                                    <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                                </label>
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

                            <div class="tw:min-w-0">
                                <x-ui.date-picker
                                    id="add_new_gr_date"
                                    name="gr_date"
                                    :label="__('local_procurement.labels.gr_date')"
                                    :value="now()->format('Y-m-d')"
                                    required="true"
                                    size="sm"
                                />
                            </div>

                            <div class="tw:grid tw:gap-1.5 tw:min-w-0 tw:content-start">
                                <label for="add_gr_qty" class="ui-label tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('local_procurement.closure.quantity') }}
                                    <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                                </label>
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

                            <div class="tw:grid tw:gap-1.5 tw:min-w-0 tw:content-start">
                                <label for="gr_uom_new" class="ui-label tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('local_procurement.labels.uom') }}
                                    <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                                </label>
                                <select name="uom" id="gr_uom_new" class="ui-select ui-select--sm @error('uom') is-invalid @enderror" @error('uom') aria-invalid="true" aria-describedby="gr_uom_new_error" @enderror required>
                                    <option value="">{{ __('local_procurement.labels.choose_uom') }}</option>
                                    @foreach(\App\Models\LocalGoodsReceipt::UOMS as $uom)
                                        <option value="{{ $uom }}" @selected(old('uom') === $uom)>{{ $uom }}</option>
                                    @endforeach
                                </select>
                                @error('uom')<div id="gr_uom_new_error" class="ui-field-error">{{ $message }}</div>@enderror
                            </div>

                            <div class="tw:grid tw:gap-1.5 tw:min-w-0 tw:content-start">
                                <label for="add_gr_description" class="ui-label tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.labels.goods_description_optional') }}</label>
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

                            <div class="tw:grid tw:gap-1.5 tw:min-w-0 tw:content-start">
                                <label for="add_gr_notes" class="ui-label tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.surface.notes') }}</label>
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
                        </div>

                        <div class="tw:min-w-0">
                            <x-ui.file-upload
                                name="document"
                                id="addGrDocument"
                                accept=".pdf"
                                :label="__('local_procurement.gr_documents.optional_label')"
                                :helper="__('local_procurement.gr_documents.optional_help')"
                                :max-size-mb="5"
                            />
                        </div>
                    </div>
                    <div class="modal-footer tw:flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="plus" size="sm" />
                            <span>{{ __('local_procurement.actions.save_gr') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>

    {{-- Modal Konfirmasi Tutup PO --}}
    <dialog id="closePoModal" class="ui-native-dialog" aria-labelledby="closePoModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route($routePrefix.'.close', $purchaseOrder) }}">
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="closePoModalTitle" class="modal-title tw:text-ui-lg tw:font-bold tw:text-on-surface tw:flex tw:items-center tw:gap-2">
                            <x-ui.icon name="lock" size="sm" class="tw:text-warning" />
                            <span>{{ __('local_procurement.actions.close_po_full') }}</span>
                        </h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-2">
                        <p class="tw:text-ui-sm tw:text-on-surface tw:mb-0">
                            {{ __('local_procurement.surface.close_po', ['number' => $purchaseOrder->po_number]) }}
                        </p>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-0">{{ __('local_procurement.surface.close_po_help') }}</p>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="lock" size="sm" />
                            <span>{{ __('local_procurement.surface.close_po_yes') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Modal Konfirmasi Batal PO --}}
    <dialog id="cancelPoModal" class="ui-native-dialog" aria-labelledby="cancelPoModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route($routePrefix.'.cancel', $purchaseOrder) }}">
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="cancelPoModalTitle" class="modal-title tw:text-ui-lg tw:font-bold tw:text-error tw:flex tw:items-center tw:gap-2">
                            <x-ui.icon name="alert-triangle" size="sm" />
                            <span>{{ __('local_procurement.actions.cancel_po_full') }}</span>
                        </h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-2">
                        <p class="tw:text-ui-sm tw:text-on-surface tw:mb-0">
                            {{ __('local_procurement.surface.cancel_po', ['number' => $purchaseOrder->po_number]) }}
                        </p>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-0">{{ __('local_procurement.surface.cancel_po_help') }}</p>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">
                            <x-ui.icon name="trash-2" size="sm" />
                            <span>{{ __('local_procurement.surface.cancel_po_yes') }}</span>
                        </x-ui.button>
                    </div>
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

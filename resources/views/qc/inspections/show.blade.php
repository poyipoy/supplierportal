@extends('layouts.app')

@section('title', __('qc.titles.detail', ['number' => $inspection->purchaseOrder->po_number ?? 'N/A']))
@section('page-title', __('qc.copy.qc_inspection_details'))

@php
    $returnUrl = request()->query('return_url') ?? request()->input('return_url');
    $isFromClaim = $returnUrl && (str_contains($returnUrl, '/claims') || str_contains($returnUrl, 'claims'));
    $safeReturnUrl = \App\Support\PurchasingNavigation::isSafeUrl($returnUrl) ? $returnUrl : null;

    $backUrl = $safeReturnUrl ?: (auth()->user()->role === 'purchasing'
        ? route('purchasing.purchase-orders.show', $inspection->purchaseOrder)
        : route('qc.inspections.index'));

    $backLabel = $isFromClaim
        ? __('qc.copy.back_to_material_claim')
        : (auth()->user()->role === 'purchasing' ? __('qc.copy.back_to_po') : __('qc.copy.back_to_list'));

    $breadcrumbDashboard = auth()->user()->role === 'purchasing' ? route('purchasing.dashboard') : route('qc.dashboard');
    $breadcrumbParentUrl = $isFromClaim
        ? ($safeReturnUrl ?: route('purchasing.claims.index'))
        : (auth()->user()->role === 'purchasing' ? route('purchasing.purchase-orders.index') : route('qc.inspections.index'));
    $breadcrumbParentLabel = $isFromClaim ? __('qc.copy.material_claims') : __('qc.copy.qc_inspections');
@endphp

@section('content')
@php
    $isOk = $inspection->status === 'ok';
    $isNg = $inspection->status === 'ng';
    $purchaseOrder = $inspection->purchaseOrder;
    $itemCount = $inspection->items->count();
    $ngCount = $inspection->items->where('status', 'ng')->count();
    $itemsGrid = \App\Support\Grid\QcLocalGrids::inspectionItems($inspection->items, $regionalFormatter);

    // Bottom pane: one satellite tab per 1:N collection of the inspection (Infor LN record pattern).
    $bottomTabs = [
        ['id' => 'qc-items', 'label' => __('qc.record.tab_items'), 'count' => $itemCount],
    ];
    if ($isNg) {
        $bottomTabs[] = ['id' => 'qc-ng-evidence', 'label' => __('qc.record.tab_ng_evidence'), 'count' => $inspection->attachments->count(), 'tone' => 'error'];
    }
    // A failed (non-async) upload re-renders the page: reopen the tab that shows the field errors.
    $bottomActive = ($isNg && ($errors->has('attachments') || $errors->has('attachments.*'))) ? 'qc-ng-evidence' : 'qc-items';
@endphp

<x-ui.record-workspace
    id="qc-inspection-ws"
    storage-key="qc.inspection"
    :default-ratio="34"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="qc-inspection-menu"
            :title="__('qc.page.report_title', ['po' => $purchaseOrder->po_number ?? 'N/A'])"
            :eyebrow="__('qc.copy.quality_control_inspection')"
            :description="__('qc.copy.technical_measurement_verification_tolerance_comparison_and_photographic_evidence')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => $breadcrumbDashboard,
                $breadcrumbParentLabel => $breadcrumbParentUrl,
                ('PO ' . ($purchaseOrder->po_number ?? 'N/A')) => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="$isOk ? 'success' : 'error'" size="md">
                    {{ $isOk ? __('qc.copy.outcome_ok_passed') : __('qc.copy.outcome_ng_defective') }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button
                    :href="$backUrl"
                    variant="outline"
                    size="sm"
                >
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ $backLabel }}</span>
                </x-ui.button>

                <x-ui.button
                    :href="route('shared.pdf.qc-inspection', $inspection)"
                    variant="outline"
                    size="sm"
                    :title="__('qc.copy.print_official_qc_inspection_report')"
                    data-pdf-preview
                >
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('qc.copy.print_pdf') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the inspection's own fields (General | Control). --}}
    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('qc.copy.po_number')" :value="$purchaseOrder->po_number ?? null" :numeric="true" />
            <x-ui.record-field :label="__('qc.copy.supplier')" :value="$purchaseOrder->supplier->company_name ?? $purchaseOrder->supplier->name ?? null" />
            <x-ui.record-field
                :label="__('qc.copy.shipment_package')"
                :value="$inspection->shipment ? $inspection->shipment->shipment_number : __('qc.copy.direct_delivery_legacy')"
                :numeric="true"
            />
            <x-ui.record-field
                :label="__('qc.copy.total_items')"
                :value="$ngCount > 0 ? __('qc.record.items_with_ng', ['total' => $itemCount, 'ng' => $ngCount]) : (string) $itemCount"
                :numeric="true"
            />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('qc.copy.status')">
                <x-ui.status-chip :tone="$isOk ? 'success' : 'error'" size="sm">
                    {{ \App\Support\StatusHelper::qcLabel($inspection->status) }}
                </x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field :label="__('qc.copy.inspected_by')" :value="$inspection->inspector->name ?? null" />
            <x-ui.record-field
                :label="__('qc.copy.inspection_timestamp')"
                :value="$inspection->inspected_at ? $regionalFormatter->timestamp($inspection->inspected_at, 'datetime_comma') : null"
                :numeric="true"
            />
            <x-ui.record-field
                :label="__('qc.copy.material_arrival_date')"
                :value="$purchaseOrder->actual_arrival ? $regionalFormatter->date($purchaseOrder->actual_arrival, 'human') : null"
                :numeric="true"
            />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- One row per material in a bounded grid: the page keeps its height however many materials arrived. --}}
        <x-ui.record-pane id="qc-items" :active="$bottomActive === 'qc-items'" :fill="true">
            <x-ui.ag-grid
                id="qcInspectionItemsGrid"
                variant="detail"
                mode="local"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$itemsGrid['columns']"
                :initial-rows="$itemsGrid['rows']"
                :local-total="$itemsGrid['total']"
                :local-truncated="$itemsGrid['truncated']"
                :aria-label="__('qc.record.tab_items')"
                :empty-title="__('qc.copy.no_inspection_records_available')"
            />
        </x-ui.record-pane>

        {{-- NG photographic evidence --}}
        @if($isNg)
            <x-ui.record-pane id="qc-ng-evidence" :active="$bottomActive === 'qc-ng-evidence'">
                <div>
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('qc.copy.ng_photographic_evidence') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('qc.copy.visual_documentation_attached_to_justify_defective_material_findings') }}</p>
                </div>

                @if($inspection->attachments->count() > 0)
                    <div class="tw:grid tw:grid-cols-12 tw:gap-3">
                        @foreach($inspection->attachments as $att)
                            <div class="tw:min-w-0 tw:col-span-6 tw:md:col-span-4 tw:lg:col-span-3">
                                <a
                                    href="{{ route('attachments.show', $att) }}"
                                    class="tw:relative tw:block tw:h-40 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:hover:opacity-95 image-preview-trigger"
                                    title="{{ $att->file_name }}"
                                >
                                    <img
                                        src="{{ route('attachments.show', $att) }}"
                                        alt="{{ $att->file_name }}"
                                        class="tw:h-full tw:w-full tw:object-cover"
                                    >
                                </a>
                                <div class="tw:mt-1 tw:truncate tw:text-ui-xs tw:text-on-surface-variant" data-ui-tooltip="{{ $att->file_name }}" data-ui-tooltip-when="overflow">
                                    {{ $att->file_name }}
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <x-ui.alert tone="warning">{{ __('qc.copy.no_ng_evidence_photos_have_been_uploaded_for_this_inspection_yet') }}</x-ui.alert>
                @endif

                {{-- Allow QC inspector to upload additional photos --}}
                @if(auth()->user()->role === 'qc')
                    <div class="tw:border-t tw:border-outline-variant tw:pt-3">
                        <form action="{{ route('qc.inspections.attachments.store', $inspection) }}" method="POST" enctype="multipart/form-data" data-async-submit data-async-summary-skip-file-errors="true">
                            @csrf
                            <h3 class="tw:m-0 tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('qc.copy.add_supplemental_ng_evidence_photos') }}</h3>
                            <div class="tw:flex tw:flex-col tw:items-stretch tw:gap-2 tw:sm:flex-row tw:sm:items-start">
                                <x-ui.file-upload
                                    variant="infor"
                                    multiple
                                    id="inspection-attachments"
                                    name="attachments[]"
                                    :label="__('qc.copy.ng_photographic_evidence')"
                                    :max-files="$photoLimit"
                                    :max-size-mb="10"
                                    accept=".jpg,.jpeg,.png"
                                    :allowed-extensions="['jpg', 'jpeg', 'png']"
                                    class="tw:flex-1"
                                />
                                <x-ui.button type="submit" size="sm">
                                    <x-ui.icon name="upload" size="sm" />
                                    <span>{{ __('qc.copy.upload_photos') }}</span>
                                </x-ui.button>
                            </div>
                        </form>
                    </div>
                @endif
            </x-ui.record-pane>
        @endif
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

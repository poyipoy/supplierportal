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
<div class="tw:grid tw:gap-4">
    {{-- Breadcrumb & Compact Page Header --}}
    <x-ui.breadcrumb :items="[
        __('purchasing.breadcrumbs.dashboard') => $breadcrumbDashboard,
        $breadcrumbParentLabel => $breadcrumbParentUrl,
        ('PO ' . ($inspection->purchaseOrder->po_number ?? 'N/A')) => null,
    ]" />

    <x-ui.page-header
        :title="__('qc.page.report_title', ['po' => $inspection->purchaseOrder->po_number ?? 'N/A'])"
        :eyebrow="__('qc.copy.quality_control_inspection')"
        :description="__('qc.copy.technical_measurement_verification_tolerance_comparison_and_photographic_evidence')"
    >
        <x-slot:actions>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                @if($inspection->status === 'ok')
                    <span class="ui-status-chip ui-status-chip--success">
                    <x-ui.icon name="circle-check" size="sm" />
                        <span>{{ __('qc.copy.outcome_ok_passed') }}</span>
                    </span>
                @else
                    <span class="ui-status-chip ui-status-chip--error">
                    <x-ui.icon name="circle-x" size="sm" />
                        <span>{{ __('qc.copy.outcome_ng_defective') }}</span>
                    </span>
                @endif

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
                    target="_blank"
                    :title="__('qc.copy.print_official_qc_inspection_report')"
                    data-pdf-confirm
                >
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('qc.copy.print_pdf') }}</span>
                </x-ui.button>
            </div>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Inspection Metadata & Order Overview --}}
    <x-ui.card :title="__('qc.copy.inspection_and_arrival_summary')">
        <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:lg:grid-cols-5">
            <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline tw:rounded-ui-sm">
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('qc.copy.supplier') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5">{{ $inspection->purchaseOrder->supplier->company_name ?? $inspection->purchaseOrder->supplier->name ?? '-' }}</div>
            </div>
            <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline tw:rounded-ui-sm">
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('qc.copy.shipment_package') }}</div>
                <div class="tw:font-bold tw:text-primary tw:text-ui-xs tw:mt-0.5">
                    {{ $inspection->shipment ? $inspection->shipment->shipment_number : __('qc.copy.direct_delivery_legacy') }}
                </div>
            </div>
            <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline tw:rounded-ui-sm">
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('qc.copy.inspected_by') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5">{{ $inspection->inspector->name ?? '-' }}</div>
            </div>
            <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline tw:rounded-ui-sm">
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('qc.copy.inspection_timestamp') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5 ui-tabular-nums">{{ $inspection->inspected_at ? $regionalFormatter->timestamp($inspection->inspected_at, 'datetime_comma') : '-' }}</div>
            </div>
            <div class="tw:p-2.5 tw:bg-surface-container tw:border tw:border-outline tw:rounded-ui-sm">
                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('qc.copy.material_arrival_date') }}</div>
                <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mt-0.5 ui-tabular-nums">{{ $inspection->purchaseOrder->actual_arrival ? $regionalFormatter->date($inspection->purchaseOrder->actual_arrival, 'human') : '-' }}</div>
            </div>
        </div>
    </x-ui.card>

    @php
        if (!function_exists('compareValues')) {
            function compareValues($actual, $expected) {
                if ($actual === null || $expected === null) return ['val' => $actual ?? '-', 'class' => ''];

                $act = (float) $actual;
                $exp = (float) $expected;
                if ($exp > 0) {
                    $diff = abs($act - $exp) / $exp;
                    if ($diff > 0.05) return ['val' => $actual, 'class' => 'tw:text-error tw:font-bold'];
                }
                return ['val' => $actual, 'class' => ''];
            }
        }
    @endphp

    {{-- Line Items Inspection Matrix --}}
    <div class="tw:grid tw:gap-4">
        @foreach($inspection->items as $index => $item)
            @php
                $prItem = $item->prItem;
                // QC-01: compare with the ordered spec (offer or requested); legacy rows without a
                // shipment line keep the PR value.
                $ordered = $item->shipmentItem?->quotationItem?->orderedSpecification() ?? [];
                $spec = fn (string $field) => array_key_exists($field, $ordered) ? $ordered[$field]['value'] : $prItem->{$field};

                $thick = compareValues($item->actual_thickness, $spec('thickness'));
                $dInner = compareValues($item->actual_d_inner, $spec('d_inner'));
                $dOuter = compareValues($item->actual_d_outer, $spec('d_outer'));
                $width = compareValues($item->actual_width, $spec('width'));
                $length = compareValues($item->actual_length, $spec('length'));
                $weight = compareValues($item->actual_weight, $prItem->weight_needed);
            @endphp

            <div class="tw:overflow-hidden tw:rounded-ui-sm tw:border tw:bg-surface {{ $item->status === 'ng' ? 'tw:border-error' : 'tw:border-outline' }}">
                <div class="tw:flex tw:items-center tw:justify-between tw:border-b tw:px-3.5 tw:py-2.5 {{ $item->status === 'ng' ? 'tw:border-error/30 tw:bg-error-container' : 'tw:border-outline-variant tw:bg-surface-container' }}">
                    <div class="tw:flex tw:items-center tw:gap-2 tw:text-ui-xs tw:font-bold {{ $item->status === 'ng' ? 'tw:text-error' : 'tw:text-on-surface' }}">
                        <span class="ui-status-chip {{ $item->status === 'ng' ? 'ui-status-chip--error' : 'ui-status-chip--info' }}">{{ __('common.final_copy.item_number', ['number' => $index + 1]) }}</span>
                        <span>{{ $prItem->material_name }}</span>
                        @if($item->shipmentItem)
                            <span class="ui-status-chip ui-status-chip--neutral">{{ __('common.final_copy.consignment_quantity', ['count' => number_format($item->shipmentItem->shipped_qty)]) }}</span>
                            <span class="ui-status-chip ui-status-chip--neutral">{{ __('qc.page.actual_weight', ['weight' => \App\Support\NumberFormat::maxDecimals($item->shipmentItem->actual_weight_kg)]) }}</span>
                        @endif
                    </div>
                    @if($item->status === 'ok')
                        <span class="ui-status-chip ui-status-chip--success">
                            <x-ui.icon name="circle-check" size="sm" />
                            <span>OK</span>
                        </span>
                    @else
                        <span class="ui-status-chip ui-status-chip--error">
                            <x-ui.icon name="circle-x" size="sm" />
                            <span>{{ __('qc.copy.ng_defective') }}</span>
                        </span>
                    @endif
                </div>

                <div class="tw:p-0">
                    <div class="ui-table-responsive tw:border-0 tw:rounded-none">
                        <table class="ui-table ui-table--bordered tw:align-middle tw:mb-0 tw:text-ui-xs tw:w-full">
                            <thead class="tw:text-center">
                                <tr>
                                    <th scope="col" class="tw:text-start" style="width: 110px;">{{ __('qc.copy.parameter') }}</th>
                                    <th scope="col">{{ __('qc.copy.shape') }}</th>
                                    <th scope="col">{{ __('qc.copy.thickness_mm') }}</th>
                                    <th scope="col">{{ __('qc.copy.inner_dia_mm') }}</th>
                                    <th scope="col">{{ __('qc.copy.outer_dia_mm') }}</th>
                                    <th scope="col">{{ __('qc.copy.width_mm') }}</th>
                                    <th scope="col">{{ __('qc.copy.length_mm') }}</th>
                                    <th scope="col">{{ __('qc.copy.qty') }}</th>
                                    <th scope="col">{{ __('qc.copy.weight_unit_kg') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {{-- Requested Specification Row --}}
                                <tr class="tw:text-center">
                                    <td class="tw:text-start tw:text-on-surface-variant tw:font-semibold tw:bg-surface-container">{{ __('qc.copy.requested') }}</td>
                                    <td class="tw:text-on-surface ui-col-data-name">{{ $prItem->shape ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->thickness ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->d_inner ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->d_outer ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->width ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->length ?? '-' }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ number_format($prItem->quantity_value, 0) }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ $prItem->weight_needed ?? '-' }}</td>
                                </tr>
                                {{-- Actual Inspected Row --}}
                                <tr class="tw:text-center">
                                    <td class="tw:text-start tw:font-bold tw:text-primary tw:bg-surface-container">{{ __('qc.copy.actual') }}</td>
                                    <td class="tw:text-on-surface ui-col-data-name">{{ $prItem->shape ?? '-' }}</td>
                                    <td class="ui-tabular-nums {{ $thick['class'] }}">{{ $thick['val'] }}</td>
                                    <td class="ui-tabular-nums {{ $dInner['class'] }}">{{ $dInner['val'] }}</td>
                                    <td class="ui-tabular-nums {{ $dOuter['class'] }}">{{ $dOuter['val'] }}</td>
                                    <td class="ui-tabular-nums {{ $width['class'] }}">{{ $width['val'] }}</td>
                                    <td class="ui-tabular-nums {{ $length['class'] }}">{{ $length['val'] }}</td>
                                    <td class="tw:text-on-surface ui-tabular-nums">{{ number_format($prItem->quantity_value, 0) }}</td>
                                    <td class="ui-tabular-nums {{ $weight['class'] }}">{{ $weight['val'] }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    @if($item->notes)
                        <div class="tw:p-3 tw:border-t tw:border-outline-variant tw:bg-surface-container">
                            <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase tw:mb-1">{{ __('qc.copy.inspector_notes') }}</div>
                            <p class="tw:mb-0 tw:text-on-surface tw:text-ui-xs">{{ $item->notes }}</p>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    {{-- NG Photographic Evidence Section --}}
    @if($inspection->status === 'ng')
        <x-ui.card
            :title="__('qc.copy.ng_photographic_evidence')"
            :description="__('qc.copy.visual_documentation_attached_to_justify_defective_material_findings')"
            class="tw:border-error"
        >
            <x-slot:actions>
                <span class="ui-status-chip ui-status-chip--error">{{ __('qc.copy.required_for_ng') }}</span>
            </x-slot:actions>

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
                <div class="tw:border-t tw:border-outline-variant tw:mt-4 tw:pt-3">
                    <form action="{{ route('qc.inspections.attachments.store', $inspection) }}" method="POST" enctype="multipart/form-data" data-async-submit>
                        @csrf
                        <label class="ui-label tw:text-on-surface tw:text-ui-sm tw:font-semibold tw:mb-1" for="inspection-attachments">{{ __('qc.copy.add_supplemental_ng_evidence_photos') }}</label>
                        <div class="tw:flex tw:flex-col tw:sm:flex-row tw:gap-2">
                            <div class="tw:flex-1 tw:min-w-0">
                                <input
                                    type="file"
                                    id="inspection-attachments"
                                    name="attachments[]"
                                    class="ui-input ui-input--sm @error('attachments') is-invalid @enderror @error('attachments.*') is-invalid @enderror"
                                    accept=".jpg,.jpeg,.png"
                                    multiple
                                    required
                                    aria-describedby="inspection-attachments-help"
                                >
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1" id="inspection-attachments-help">
                                    {{ __('qc.copy.jpg_jpeg_or_png_format_maximum_10mb_per_file') }}
                                </div>
                                @error('attachments')
                                    <div class="ui-field-error">{{ $message }}</div>
                                @enderror
                                @error('attachments.*')
                                    <div class="ui-field-error">{{ $message }}</div>
                                @enderror
                            </div>
                            <div>
                                <x-ui.button type="submit" variant="danger" size="sm" class="tw:w-full tw:sm:w-auto">
                                    <x-ui.icon name="upload" size="sm" />
                                    <span>{{ __('qc.copy.upload_photos') }}</span>
                                </x-ui.button>
                            </div>
                        </div>
                    </form>
                </div>
            @endif
        </x-ui.card>
    @endif
</div>
@endsection

@extends('layouts.app')

@section('title', __('qc.titles.start', ['number' => $po->po_number]))
@section('page-title', __('qc.copy.material_qc_inspection'))

@section('content')
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $pageTitle = __('qc.closure.inspect_title', ['number' => $po->po_number]);
    $listUrl = route('qc.inspections.index');
    $context = [
        __('qc.copy.po_number') => $po->po_number,
        __('qc.copy.supplier_company') => $po->supplier->company_name ?? $po->supplier->name,
        __('qc.copy.shipment_reference') => $shipment?->shipment_number ?? __('qc.copy.direct_po_delivery'),
        __('qc.copy.material_arrival_date') => $po->actual_arrival ? $regionalFormatter->date($po->actual_arrival, 'full_human') : '-',
    ];
@endphp

@if($isFlush)
<form action="{{ route('qc.inspections.store', $po) }}" method="POST" enctype="multipart/form-data" id="inspectionForm" class="ui-infor-form ui-flush-edge ui-qc-entry" data-qc-inspection-form data-async-submit data-async-inline-errors="off">
    @csrf
    @if($shipment)
        <input type="hidden" name="shipment_id" value="{{ $shipment->getRouteKey() }}">
    @endif

    <x-ui.grid-page-title :title="$pageTitle" />

    <div class="ui-infor-form__command-bar" role="toolbar" aria-label="{{ __('qc.entry.toolbar_label') }}">
        <button type="button" id="btnSubmit" class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--primary ui-focus-ring">
            <x-ui.icon name="save" size="sm" aria-hidden="true" />
            <span>{{ __('qc.entry.save') }}</span>
        </button>
        <span class="ui-infor-form__command-sep" aria-hidden="true"></span>
        <a href="{{ $listUrl }}" class="ui-infor-form__cmd-btn ui-focus-ring">
            <x-ui.icon name="arrow-left" size="sm" aria-hidden="true" />
            <span>{{ __('qc.copy.back_to_list') }}</span>
        </a>
    </div>

    <aside class="ui-record-line-context" aria-label="{{ __('qc.entry.context_label') }}">
        @foreach($context as $label => $value)
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ $label }}</span>
                <span class="ui-record-line-context__value">{{ $value }}</span>
            </div>
        @endforeach
    </aside>

    @include('qc.inspections._entry_lines')
</form>
@else
<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="$pageTitle"
        :eyebrow="__('qc.copy.quality_control_inspection')"
        :description="__('qc.copy.verify_dimensions_weight_and_visual_appearance_against_purchase_specifications_mark_ok_or_ng_per_ite')"
        :breadcrumbs="[
            __('purchasing.breadcrumbs.dashboard') => route('qc.dashboard'),
            __('purchasing.breadcrumbs.qc_inspections') => $listUrl,
            $pageTitle => null,
        ]"
    >
        <x-slot:actions>
            <x-ui.button :href="$listUrl" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" />
                <span>{{ __('qc.copy.back_to_list') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <form action="{{ route('qc.inspections.store', $po) }}" method="POST" enctype="multipart/form-data" id="inspectionForm" class="ui-qc-entry tw:grid tw:gap-4" data-qc-inspection-form data-async-submit data-async-inline-errors="off">
        @csrf
        @if($shipment)
            <input type="hidden" name="shipment_id" value="{{ $shipment->getRouteKey() }}">
        @endif

        <x-ui.form-section
            :title="__('qc.copy.purchase_order_and_shipment_arrival_context')"
            :description="__('qc.copy.verified_arrival_and_commercial_reference_information_for_this_shipment')"
        >
            <dl class="tw:m-0 tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:lg:grid-cols-4">
                @foreach($context as $label => $value)
                    <div>
                        <dt class="tw:text-ui-xs tw:font-normal tw:text-on-surface-variant">{{ $label }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-ui.form-section>

        <x-ui.form-section
            :title="__('qc.copy.material_quality_inspection')"
            :description="__('qc.copy.measure_each_parameter_against_requested_tolerances_mark_individual_outcome_as_ok_or_ng')"
        >
            @include('qc.inspections._entry_lines')
        </x-ui.form-section>

        <x-ui.action-bar>
            <x-slot:left>
                <x-ui.button :href="$listUrl" variant="ghost" size="sm">{{ __('qc.copy.cancel') }}</x-ui.button>
            </x-slot:left>
            <x-slot:right>
                <x-ui.button type="button" size="sm" id="btnSubmit">
                    <x-ui.icon name="save" size="sm" />
                    <span>{{ __('qc.entry.save') }}</span>
                </x-ui.button>
            </x-slot:right>
        </x-ui.action-bar>
    </form>
</div>
@endif
@endsection

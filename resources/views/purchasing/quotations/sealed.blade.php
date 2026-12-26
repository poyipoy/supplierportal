@extends('layouts.app')
@section('title', __('supplier.titles.quotation', ['number' => $quotation->purchaseRequisition->pr_number ?? '-']))
@section('page-title', __('purchasing.copy.quotation_details'))

{{--
    A quotation whose requisition is sealed. Only who answered and when may show here: never print
    items, currency, amounts, terms, notes or files from this view.
--}}
@section('content')
@php
    $pr = $quotation->purchaseRequisition;
    $supplierName = $quotation->supplier?->supplier?->company_name ?? $quotation->supplier?->name ?? __('purchasing.copy.supplier');
@endphp
<x-ui.page-header
    variant="toolbar"
    menu-id="purchasing-quotation-menu"
    :title="__('purchasing.closure.quotation_title', ['number' => $pr->pr_number ?? '-'])"
    :eyebrow="__('purchasing.copy.commercial_evaluation')"
    :breadcrumbs="[
        __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
        __('purchasing.breadcrumbs.quotation_list') => route('purchasing.quotations.index'),
        __('purchasing.breadcrumbs.quotation_details') => null,
    ]"
    :record-nav="$recordNav ?? null"
>
    <x-slot:status>
        <x-ui.status-chip tone="neutral" size="lg" icon="lock">{{ __('purchasing.sealed.status') }}</x-ui.status-chip>
    </x-slot:status>
    <x-slot:actions>
        <x-ui.button :href="route('purchasing.requisitions.show', $pr)" size="sm">
            <x-ui.icon name="arrow-right" size="sm" />
            <span>{{ __('purchasing.sealed.go_to_requisition') }}</span>
        </x-ui.button>
    </x-slot:actions>
</x-ui.page-header>

@if(\App\Support\Ui\Surface::flush())
    <section class="tw:mt-3 tw:grid tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3">
        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface">
            {{ \App\Support\Procurement\SealedOffers::statusText($pr) }} {{ __('purchasing.sealed.hidden_notice') }}
        </p>
        <x-ui.record-fields :title="__('purchasing.copy.quotation_details')">
            <x-ui.record-field :label="__('purchasing.copy.supplier')" :value="$supplierName" />
            <x-ui.record-field :label="__('purchasing.copy.pr_no')" :value="$pr->pr_number" />
            <x-ui.record-field :label="__('purchasing.copy.period')" :value="$pr->period?->display_label ?? $pr->period?->name" />
            <x-ui.record-field :label="__('purchasing.copy.date_submitted')" :numeric="true">
                @if($quotation->submitted_at)
                    {{ $regionalFormatter->zonedTimestamp($quotation->submitted_at, 'datetime_comma') }}
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('purchasing.sealed.field')" :value="__('purchasing.sealed.status')" />
        </x-ui.record-fields>
    </section>
@else
    <x-ui.card>
        <p class="tw:m-0 tw:mb-4 tw:text-ui-sm tw:text-on-surface">
            {{ \App\Support\Procurement\SealedOffers::statusText($pr) }} {{ __('purchasing.sealed.hidden_notice') }}
        </p>
        <x-ui.record-fields :title="__('purchasing.copy.quotation_details')">
            <x-ui.record-field :label="__('purchasing.copy.supplier')" :value="$supplierName" />
            <x-ui.record-field :label="__('purchasing.copy.pr_no')" :value="$pr->pr_number" />
            <x-ui.record-field :label="__('purchasing.copy.period')" :value="$pr->period?->display_label ?? $pr->period?->name" />
            <x-ui.record-field :label="__('purchasing.copy.date_submitted')">
                @if($quotation->submitted_at)
                    {{ $regionalFormatter->zonedTimestamp($quotation->submitted_at, 'datetime_comma') }}
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('purchasing.sealed.field')" :value="__('purchasing.sealed.status')" />
        </x-ui.record-fields>
    </x-ui.card>
@endif
@endsection

@extends('layouts.app')
@section('title', __('procurement.line_detail.contact_history_title', ['company' => $vendor->supplier?->company_name ?: $vendor->name]))
@section('page-title', __('procurement.line_detail.contact_history_heading'))

@section('content')
@php
    $companyName = $vendor->supplier?->company_name ?: $vendor->name;
    $proposed = $changeRequest->proposed_data ?? [];
    $current = $changeRequest->current_data_snapshot ?? [];
    $topTabs = [
        ['id' => 'contact-hist-general', 'label' => __('common.record_workspace.group_general')],
        ['id' => 'contact-hist-changes', 'label' => __('supplier_contact.common.proposed')],
    ];
    $fieldLabels = [
        'pic_name' => __('supplier_contact.fields.name'),
        'pic_email' => __('supplier_contact.fields.email'),
        'pic_phone' => __('supplier_contact.fields.phone'),
        'address' => __('supplier_contact.profile.address'),
        'phone' => __('supplier_contact.profile.phone'),
        'category' => __('supplier_contact.profile.category'),
    ];
@endphp

<x-ui.record-workspace
    id="import-supplier-history-ws"
    storage-key="purchasing.import-supplier.history"
    variant="single"
    :top-tabs="$topTabs"
    top-active="contact-hist-general"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="import-supplier-history-menu"
            :title="__('procurement.line_detail.contact_history_heading')"
            :eyebrow="$companyName"
            :breadcrumbs="[
                $companyName => $vendorUrl,
                __('supplier_contact.common.history_title') => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::contactRequestTone($changeRequest->status)" size="md">
                    {{ \App\Support\StatusHelper::contactRequestLabel($changeRequest->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$vendorUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('procurement.line_detail.back_to_supplier') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('procurement.line_detail.supplier_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('supplier_contact.profile.company_name') }}</span>
                <span class="ui-record-line-context__value">{{ $companyName }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('supplier_contact.profile.account_email') }}</span>
                <span class="ui-record-line-context__value">{{ $vendor->email }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('supplier_contact.common.submitted_at') }}</span>
                <span class="ui-record-line-context__value ui-tabular-nums">{{ $regionalFormatter->timestamp($changeRequest->requested_at ?? $changeRequest->created_at, 'datetime') }}</span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="contact-hist-general" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier_contact.common.submitted_at')" :value="$regionalFormatter->timestamp($changeRequest->requested_at ?? $changeRequest->created_at, 'datetime')" :numeric="true" />
                <x-ui.record-field :label="__('supplier_contact.common.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::contactRequestTone($changeRequest->status)" size="sm">
                        {{ \App\Support\StatusHelper::contactRequestLabel($changeRequest->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('supplier_contact.common.reviewed')">
                <x-ui.record-field :label="__('supplier_contact.common.reviewed')" :value="$changeRequest->reviewed_at ? $regionalFormatter->timestamp($changeRequest->reviewed_at, 'datetime') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.registration.reviewer')" :value="$changeRequest->reviewer?->name ?? '-'" />
                <x-ui.record-field :label="__('supplier_contact.common.notes')" :value="$changeRequest->review_notes ?: '-'" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="contact-hist-changes">
        <div class="ui-table-responsive">
            <table class="ui-table tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                <thead>
                    <tr>
                        <th scope="col">{{ __('local_procurement.change_details.field') }}</th>
                        <th scope="col">{{ __('supplier_contact.directory.current_title') }}</th>
                        <th scope="col">{{ __('supplier_contact.common.proposed') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($fieldLabels as $field => $label)
                        @continue(blank($proposed[$field] ?? null) && blank($current[$field] ?? null))
                        <tr>
                            <th scope="row" class="ui-col-data-name tw:font-normal tw:text-on-surface-variant">{{ $label }}</th>
                            <td>{{ $current[$field] ?? '-' }}</td>
                            <td class="tw:font-semibold">{{ $proposed[$field] ?? '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

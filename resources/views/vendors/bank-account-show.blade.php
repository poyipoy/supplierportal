@extends('layouts.app')
@section('title', __('local_procurement.line_detail.bank_account_title', ['number' => $account->account_number, 'vendor' => $vendor->supplier?->company_name ?: $vendor->name]))
@section('page-title', __('local_procurement.line_detail.bank_account_heading'))

@section('content')
@php
    $vendorName = $vendor->supplier?->company_name ?: $vendor->name;
    $topTabs = [
        ['id' => 'bank-account-info', 'label' => __('local_procurement.line_detail.tab_account')],
        ['id' => 'bank-account-audit', 'label' => __('local_procurement.line_detail.tab_verification')],
    ];
    if ($account->status === 'VERIFIED') {
        $activeLabel = $ownProfile ? __('local_procurement.vendor_ui.active_account') : __('local_invoice.labels.active');
        $activeTone = 'info';
    } elseif ($ownProfile && $account->status === 'PENDING') {
        $activeLabel = __('local_procurement.vendor_ui.pending_verification');
        $activeTone = 'neutral';
    } else {
        $activeLabel = $ownProfile ? __('local_procurement.vendor_ui.inactive_history') : __('local_procurement.vendor_ui.inactive');
        $activeTone = 'neutral';
    }
@endphp

<x-ui.record-workspace
    id="vendor-bank-line-ws"
    storage-key="vendor.bank.line"
    variant="single"
    :top-tabs="$topTabs"
    top-active="bank-account-info"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="vendor-bank-line-menu"
            :title="$account->bank_name.' '.$account->account_number"
            :eyebrow="$vendorName"
            :breadcrumbs="[
                $vendorName => $vendorUrl,
                $account->account_number => null,
            ]"
            :record-nav="$recordNav"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($account->status)" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($account->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$vendorUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ $ownProfile ? __('local_procurement.line_detail.back_to_profile') : __('local_procurement.line_detail.back_to_vendor') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        <aside class="ui-record-line-context" aria-label="{{ __('local_procurement.line_detail.vendor_context') }}">
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_procurement.vendor_ui.company') }}</span>
                <span class="ui-record-line-context__value">{{ $vendorName }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('local_procurement.vendor_ui.bank_name') }}</span>
                <span class="ui-record-line-context__value">{{ $account->bank_name }}</span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('ga.labels.active_status') }}</span>
                <span class="ui-record-line-context__value">
                    <x-ui.status-chip :tone="$activeTone" size="sm">{{ $activeLabel }}</x-ui.status-chip>
                </span>
            </div>
        </aside>
    </x-slot:header>

    <x-ui.record-pane id="bank-account-info" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_account')">
                <x-ui.record-field :label="__('local_procurement.vendor_ui.bank_name')" :value="$account->bank_name" />
                <x-ui.record-field :label="__('local_procurement.vendor_ui.bank_number')" :value="$account->account_number" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$account->account_holder_name" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_procurement.vendor_ui.verification_status')">
                <x-ui.record-field :label="__('local_procurement.vendor_ui.verification_status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($account->status)" size="sm">
                        {{ \App\Support\StatusHelper::localFinanceLabel($account->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.labels.active_status')">
                    <x-ui.status-chip :tone="$activeTone" size="sm">{{ $activeLabel }}</x-ui.status-chip>
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-ui.record-pane id="bank-account-audit">
        <x-ui.record-columns :count="1">
            <x-ui.record-fields :title="__('local_procurement.line_detail.tab_verification')">
                @if($includeVerifiedAt)
                    <x-ui.record-field :label="__('local_procurement.vendor_ui.verified_at')" :value="$account->verified_at ? $regionalFormatter->timestamp($account->verified_at, 'datetime') : '-'" :numeric="true" />
                    <x-ui.record-field :label="__('local_procurement.line_detail.verified_by')" :value="$account->verifier?->name ?? '-'" />
                @endif
                <x-ui.record-field :label="__('local_procurement.line_detail.activated_at')" :value="$account->activated_at ? $regionalFormatter->timestamp($account->activated_at, 'datetime') : '-'" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.line_detail.deactivated_at')" :value="$account->deactivated_at ? $regionalFormatter->timestamp($account->deactivated_at, 'datetime') : '-'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>
</x-ui.record-workspace>
@endsection

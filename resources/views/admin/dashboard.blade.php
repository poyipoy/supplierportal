@extends('layouts.app')
@section('title', __('admin.copy.admin_dashboard_adasi_portal'))
@section('page-title', __('admin.copy.admin_dashboard'))

@section('content')
@php
    $roleSummary = collect($usersByRole)
        ->map(fn ($count, $role) => (in_array($role, ['admin', 'purchasing', 'supplier', 'qc', 'finance', 'accounting', 'ga'], true) ? __('navigation.roles.'.$role) : ucfirst((string) $role)).' '.$regionalFormatter->number((string) $count, 'plain'))
        ->implode(' / ');

    $adminProcessGroups = [
        [
            'heading' => __('dashboard.infor.admin.shortcuts_accounts'),
            'links' => [
                ['href' => route('admin.users.index'), 'icon' => 'users', 'label' => __('admin.copy.users'), 'description' => __('admin.dashboard.account_shortcut')],
                ['href' => route('admin.auth-audit-logs.index'), 'icon' => 'shield-check', 'label' => __('admin.copy.authentication_audit'), 'description' => __('admin.copy.account_and_authentication_security_events')],
            ],
        ],
        [
            'heading' => __('dashboard.infor.admin.shortcuts_master'),
            'links' => [
                ['href' => route('admin.material-hs-code.index'), 'icon' => 'boxes', 'label' => __('admin.copy.materials_hs_code'), 'description' => __('admin.copy.material_mappings_rules_and_data_quality')],
                ['href' => route('admin.exchange-rates.index'), 'icon' => 'badge-dollar-sign', 'label' => __('admin.copy.exchange_rates'), 'description' => __('admin.copy.effective_rate_history_by_currency')],
            ],
        ],
        [
            'heading' => __('dashboard.infor.admin.shortcuts_comms'),
            'links' => [
                ['href' => route('admin.announcements.index'), 'icon' => 'megaphone', 'label' => __('admin.copy.announcements'), 'description' => __('admin.copy.portal_wide_notices_and_publication_state')],
            ],
        ],
    ];
@endphp

<div @class(['tw:grid', 'tw:gap-5' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('admin.copy.administration_overview')"
        :description="__('dashboard.infor.admin.description')"
        :eyebrow="__('admin.copy.admin')"
    >
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#kursModal">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('admin.copy.add_effective_rate') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('admin.users.index')" variant="outline" size="sm">
                <x-ui.icon name="users" size="sm" />
                <span>{{ __('admin.copy.manage_users') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('admin.material-hs-code.index')" size="sm">
                <x-ui.icon name="boxes" size="sm" />
                <span>{{ __('admin.copy.open_master_data') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    <div class="ui-infor-figures">
        <x-ui.dashboard-layout audience="admin">
            <x-slot:summary>
                <x-ui.infor-figure-group
                    id="admin-summary-title"
                    :title="__('dashboard.infor.admin.group_platform')"
                    :columns="4"
                    wide-list
                >
                    <x-ui.infor-figure-tile
                        :value="$regionalFormatter->number(number_format($totalUsersActive), 'international')"
                        :label="__('admin.copy.active_accounts')"
                        :detail="$roleSummary"
                        :href="route('admin.users.index')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$regionalFormatter->number(number_format($supplierCount), 'international')"
                        :label="__('admin.copy.registered_suppliers')"
                        :detail="__('admin.copy.review_supplier_accounts')"
                        :href="route('admin.users.index')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$regionalFormatter->number(number_format($transaksiBulanIni), 'international')"
                        :label="__('admin.copy.pos_created_this_month')"
                        :detail="__('admin.copy.current_calendar_month')"
                    />
                    <x-ui.infor-figure-tile
                        :value="$regionalFormatter->number(number_format($klaimAktif), 'international')"
                        :label="__('admin.copy.active_claims')"
                        :detail="__('admin.copy.pending_or_supplier_response_recorded')"
                        :tone="$klaimAktif > 0 ? 'warning' : 'neutral'"
                    />
                </x-ui.infor-figure-group>
            </x-slot:summary>

            <x-slot:rates>
                <div class="ui-infor-overview-stack tw:grid tw:gap-4">
                    @include('admin.exchange-rates._annual_matrix')
                    <x-ui.data-table :title="__('admin.copy.administrative_attention')" :description="__('admin.copy.current_exchange_rate_readiness_from_the_configured_currency_set')">
                        <x-slot:toolbar>
                            <x-ui.button type="button" size="sm" data-ui-modal-open="#kursModal">
                                <x-ui.icon name="plus" size="sm" />
                                <span>{{ __('admin.copy.add_effective_rate') }}</span>
                            </x-ui.button>
                        </x-slot:toolbar>
                        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:w-full tw:text-ui-sm">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('admin.copy.currency') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('admin.copy.current_rate_to_idr') }}</th>
                                    <th scope="col">{{ __('admin.copy.effective_date') }}</th>
                                    <th scope="col">{{ __('admin.copy.readiness') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach(\App\Models\ExchangeRate::CURRENCIES as $currency)
                                    @php($rate = $latestRates[$currency] ?? null)
                                    <tr>
                                        <td class="ui-tabular-nums tw:font-semibold tw:text-primary">{{ $currency }}</td>
                                        <td class="ui-tabular-nums tw:text-end tw:font-semibold">{{ $rate ? 'Rp '.$regionalFormatter->number(number_format($rate->rate_to_idr, 2, ',', '.'), 'indonesian') : '-' }}</td>
                                        <td class="ui-tabular-nums">{{ $rate?->valid_from ? $regionalFormatter->date($rate->valid_from, 'human') : '-' }}</td>
                                        <td><x-ui.status-chip :tone="$rate ? 'success' : 'warning'">{{ $rate ? __('admin.dashboard.available') : __('admin.copy.rate_required') }}</x-ui.status-chip></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <x-slot:pagination>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('admin.dashboard.rate_count', ['count' => $regionalFormatter->number(number_format($riwayatKursTotal), 'international')]) }}</span>
                                <x-ui.button :href="route('admin.exchange-rates.index')" variant="outline" size="sm">
                                    <span>{{ __('admin.copy.view_rate_history') }}</span>
                                    <x-ui.icon name="arrow-right" size="sm" />
                                </x-ui.button>
                            </div>
                        </x-slot:pagination>
                    </x-ui.data-table>
                </div>
            </x-slot:rates>

            <x-slot:shortcuts>
                <x-ui.infor-process-strip
                    id="admin-shortcuts-title"
                    :title="__('dashboard.infor.admin.group_shortcuts')"
                    :description="__('admin.copy.open_a_maintenance_workspace_directly')"
                    :label="__('admin.copy.administration_shortcuts')"
                    :groups="$adminProcessGroups"
                />
            </x-slot:shortcuts>

            <x-slot:notifications>
                <x-ui.data-table :title="__('admin.copy.recent_administrative_activity')" :description="__('admin.copy.latest_notifications_available_to_the_signed_in_administrator')">
                    <div class="tw:divide-y tw:divide-outline-variant">
                        @forelse($recentActivities as $act)
                            @php($activityUrl = $act->data['url'] ?? null)
                            <div class="tw:grid tw:gap-2 tw:p-4 tw:md:grid-cols-[minmax(0,1fr)_auto] tw:md:items-start tw:shell:px-5">
                                <div class="tw:min-w-0">
                                    <div class="tw:text-ui-sm tw:font-semibold">{{ $act->data['title'] ?? __('admin.copy.administrative_notification') }}</div>
                                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ $act->data['message'] ?? __('admin.copy.no_additional_details_were_provided') }}</p>
                                </div>
                                <div class="tw:flex tw:items-center tw:gap-3">
                                    <time class="tw:whitespace-nowrap tw:text-ui-xs tw:text-on-surface-variant" datetime="{{ $act->created_at->toIso8601String() }}">{{ $act->created_at->diffForHumans() }}</time>
                                    @if($activityUrl)
                                        <x-ui.icon-button icon="arrow-right" :label="__('admin.copy.open_activity')" :href="$activityUrl" variant="outline" size="sm" />
                                    @endif
                                </div>
                            </div>
                        @empty
                            <x-ui.empty-state icon="activity" :title="__('admin.copy.no_recent_activity')" :description="__('admin.copy.administrative_notifications_will_appear_here_when_available')" />
                        @endforelse
                    </div>
                </x-ui.data-table>
            </x-slot:notifications>
        </x-ui.dashboard-layout>
    </div>
</div>

<dialog class="ui-native-dialog" id="kursModal" aria-labelledby="kursModalTitle" closedby="any">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <form action="{{ route('admin.kurs.update') }}" method="POST" class="modal-content">
            @csrf
            <div class="modal-header">
                <div>
                    <h2 class="modal-title tw:text-ui-base tw:font-bold" id="kursModalTitle">{{ __('admin.copy.add_effective_rate') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('admin.copy.the_new_value_is_appended_to_rate_history') }}</p>
                </div>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('admin.copy.close')" data-ui-modal-close />
            </div>
            <div class="modal-body tw:grid tw:gap-4">
                <x-ui.select name="currency" :label="__('admin.copy.currency')" :options="\App\Models\ExchangeRate::currencyOptions()" required />
                <x-ui.input name="rate_to_idr" type="number" :label="__('admin.copy.rate_to_idr')" step="0.01" min="0.01" :placeholder="__('admin.copy.example_16500')" required />
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('admin.copy.cancel') }}</x-ui.button>
                <x-ui.button type="submit" variant="primary" size="sm"><x-ui.icon name="save" size="sm" /> {{ __('admin.copy.save_rate') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>
@endsection

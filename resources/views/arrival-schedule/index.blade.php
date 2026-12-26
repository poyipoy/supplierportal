@extends('layouts.app')
@section('title', __('arrival_schedule.title'))
@section('page-title', __('arrival_schedule.title'))

@section('content')
<div id="arrivalScheduleContainer" class="ui-arrival" data-server-tabs-container>
    <x-ui.grid-page-title :title="__('arrival_schedule.title')" />

    <div class="ui-arrival__filters">
        <x-ui.filter-bar
            id="arrivalScheduleFilters"
            :action="route($portal.'.arrival-schedule.index')"
            :server-tabs="true"
            :has-active-filters="false"
        >
            <x-slot:hidden>
                <input type="hidden" name="tab" value="{{ $tab }}" data-arrival-hidden-tab>
                <input type="hidden" name="month" value="{{ $month->format('Y-m') }}" data-arrival-hidden-month>
            </x-slot:hidden>
            <x-slot:search>
                <label for="arrivalSearch" class="tw:sr-only">{{ __('arrival_schedule.filters.number') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    type="search"
                    name="search"
                    id="arrivalSearch"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    placeholder="{{ __('arrival_schedule.filters.number') }}"
                    value="{{ $search }}"
                    maxlength="100"
                    autocomplete="off"
                >
            </x-slot:search>
            @if($portal === 'purchasing')
                <x-slot:filters>
                    <div class="ui-arrival__supplier">
                        <x-ui.browse-field
                            entity="suppliers"
                            name="supplier"
                            id="arrivalSupplier"
                            mode="select"
                            context="import"
                            value-key="hash"
                            :value="$supplierFilter?->hash ?? ''"
                            :display-value="$supplierFilter?->supplier?->company_name ?: $supplierFilter?->name"
                            :placeholder="__('arrival_schedule.filters.all_suppliers')"
                            :aria-label="__('arrival_schedule.filters.supplier')"
                        />
                    </div>
                </x-slot:filters>
            @endif
            <x-slot:actions>
                <x-ui.button
                    :href="$resetUrl"
                    variant="ghost"
                    size="sm"
                    data-filter-bar-reset
                    data-arrival-reset
                    class="ui-filter-bar__reset"
                    :hidden="! $hasFilters"
                >
                    <x-ui.icon name="rotate-ccw" size="sm" />
                    <span>{{ __('common.filters.reset') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.filter-bar>
    </div>

    <div class="ui-arrival__tabs">
        <x-ui.server-tab-nav :label="__('arrival_schedule.views')">
            @include('arrival-schedule._nav')
        </x-ui.server-tab-nav>
    </div>

    <div id="arrivalScheduleContent" data-server-tabs-content>
        @include('arrival-schedule._content')
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const container = document.getElementById('arrivalScheduleContainer');
        if (!container) return;

        const resetLink = () => container.querySelector('a[data-filter-bar-reset]');

        container.addEventListener('adasi:server-tabs:updated', function (event) {
            const payload = event.detail?.data || {};
            const tab = event.detail?.tab || payload.tab;
            const hiddenTab = container.querySelector('input[data-arrival-hidden-tab]');
            if (hiddenTab && tab) hiddenTab.value = tab;

            const hiddenMonth = container.querySelector('input[data-arrival-hidden-month]');
            if (hiddenMonth && typeof payload.month === 'string' && payload.month !== '') {
                hiddenMonth.value = payload.month;
            }

            const reset = resetLink();
            if (!reset) return;
            if (typeof payload.resetUrl === 'string' && payload.resetUrl !== '') {
                reset.href = payload.resetUrl;
            } else if (tab) {
                const url = new URL(reset.href, window.location.origin);
                url.searchParams.set('tab', tab);
                reset.href = url.toString();
            }
            if (typeof payload.hasFilters === 'boolean') {
                reset.hidden = !payload.hasFilters;
            }
        });

        container.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            const link = event.target.closest?.('a[data-arrival-bucket-link], a[data-arrival-month-link], a[data-arrival-reset]');
            if (!link || !container.contains(link) || typeof window.AdasiServerTabs?.navigate !== 'function') {
                return;
            }
            event.preventDefault();
            if (link.hasAttribute('data-arrival-reset')) {
                const searchInput = container.querySelector('#arrivalSearch');
                if (searchInput) searchInput.value = '';
                container.querySelectorAll('[data-ui-browse-field]').forEach((fieldEl) => {
                    const valueInput = fieldEl.querySelector('[data-ui-browse-value]');
                    if (valueInput) {
                        valueInput.value = '';
                        valueInput.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    const displayInput = fieldEl.querySelector('[data-ui-browse-display]');
                    if (displayInput) {
                        displayInput.value = '';
                        displayInput.removeAttribute('data-ui-tooltip');
                    }
                    const clearBtn = fieldEl.querySelector('[data-ui-browse-clear]');
                    if (clearBtn) clearBtn.hidden = true;
                });
            }
            window.AdasiServerTabs.navigate('#arrivalScheduleContainer', link.href);
        });

        const boot = function () {
            if (typeof AdasiServerTabs !== 'undefined') {
                AdasiServerTabs.init('#arrivalScheduleContainer', { cacheTtlMs: 0 });
            }
        };
        if (typeof AdasiServerTabs !== 'undefined') {
            boot();
        } else {
            document.addEventListener('DOMContentLoaded', boot);
        }
    })();
</script>
@endpush

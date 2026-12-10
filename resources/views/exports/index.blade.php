@extends('layouts.app')

@section('title', __('navigation.export_history').' - ADASI Portal')
@section('page-title', __('navigation.export_history'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('navigation.quick.exports')">
        <x-slot:status>
            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:px-3 tw:py-1.5 tw:text-ui-xs tw:text-on-surface-variant">
                <span>{{ __('common.export_history.status_help') }}</span>
                <span
                    id="exportPollingState"
                    class="ui-status-chip {{ $hasPending ? 'ui-status-chip--info' : 'ui-status-chip--neutral' }}"
                    role="status"
                    aria-live="polite"
                >
                    @if($hasPending)
                        <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />{{ __('common.export_history.refreshing') }}
                    @else
                        {{ __('common.export_history.none_active') }}
                    @endif
                </span>
            </div>
        </x-slot:status>
    </x-ui.grid-page-title>

    <x-ui.ag-grid
        id="exportHistoryGrid"
        variant="index"
        table-key="exports.history"
        :title="__('common.export_history.generated')"
        :data-url="route('exports.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('common.export_history.empty')"
        :empty-description="__('common.export_history.empty_help')"
        command-bar
        searchable
        :search-placeholder="__('table.search.exports_placeholder')"
        :search-label="__('table.search.exports_label')"
    >
        <x-slot:help>{{ __('common.export_history.description') }}</x-slot:help>
    </x-ui.ag-grid>

    <template data-export-icon="refresh-cw"><x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" /></template>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const grid = document.getElementById('exportHistoryGrid');
    const stateEl = document.getElementById('exportPollingState');
    if (!grid || !stateEl) return;

    const copy = @js([
        'refreshing' => __('common.export_history.refreshing'),
        'none_active' => __('common.export_history.none_active'),
    ]);

    let hasPending = @json($hasPending);
    let pollTimer = null;

    const cloneRefreshIcon = () => {
        const tpl = document.querySelector('template[data-export-icon="refresh-cw"]');
        return tpl?.content ? tpl.content.cloneNode(true) : null;
    };

    const renderPollingState = (pending) => {
        stateEl.className = pending ? 'ui-status-chip ui-status-chip--info' : 'ui-status-chip ui-status-chip--neutral';
        if (pending) {
            const icon = cloneRefreshIcon();
            if (icon) {
                stateEl.replaceChildren(icon, document.createTextNode(copy.refreshing));
                return;
            }
            stateEl.textContent = copy.refreshing;
            return;
        }
        stateEl.textContent = copy.none_active;
    };

    const clearPollTimer = () => {
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
    };

    const schedulePoll = () => {
        clearPollTimer();
        if (!hasPending || document.visibilityState !== 'visible') {
            return;
        }
        pollTimer = window.setTimeout(() => {
            pollTimer = null;
            if (!hasPending || document.visibilityState !== 'visible') {
                return;
            }
            grid.dispatchEvent(new CustomEvent('adasi:ag-grid:refresh', { detail: { resetPage: false } }));
        }, 5000);
    };

    grid.addEventListener('adasi:ag-grid:loaded', (event) => {
        const payload = event?.detail?.payload || {};
        const rows = Array.isArray(payload.data) ? payload.data : [];
        const metaPending = typeof payload.meta?.has_pending === 'boolean' ? payload.meta.has_pending : null;
        hasPending = metaPending !== null
            ? metaPending
            : rows.some((row) => row?.cells?.status?.raw === 'queued' || row?.cells?.status?.raw === 'processing');
        renderPollingState(hasPending);
        schedulePoll();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            schedulePoll();
        } else {
            clearPollTimer();
        }
    });

    window.AdasiExportCenter = Object.freeze({
        refresh: () => grid.dispatchEvent(new CustomEvent('adasi:ag-grid:refresh', { detail: { resetPage: false } })),
    });

    schedulePoll();
});
</script>
@endpush

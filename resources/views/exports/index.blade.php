@extends('layouts.app')

@section('title', __('navigation.export_history').' - ADASI Portal')
@section('page-title', __('navigation.export_history'))

@section('content')
<div class="tw:grid tw:gap-5">
    <x-ui.page-header
        :title="__('navigation.quick.exports')"
        :description="__('common.export_history.description')"
        :eyebrow="__('common.export_history.eyebrow')">
        <x-slot:meta>
            @if($hasPending)
                <x-ui.status-chip tone="info" id="exportPollingState"><x-ui.icon name="refresh-cw" size="sm" />{{ __('common.export_history.refreshing') }}</x-ui.status-chip>
            @else
                <x-ui.status-chip tone="neutral" id="exportPollingState">{{ __('common.export_history.none_active') }}</x-ui.status-chip>
            @endif
        </x-slot:meta>
    </x-ui.page-header>

    @php
        $exportHasFilters = ($statusFilter ?? null) !== null || ($formatFilter ?? null) !== null;
    @endphp

    <x-ui.data-table
        :title="__('common.export_history.generated')"
        :description="__('common.export_history.status_help')"
        density="compact"
        :sticky="true"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="exportHistoryFilterForm"
                :action="route('exports.index')"
                variant="embedded"
                :aria-label="__('common.filters.controls')"
                :has-active-filters="$exportHasFilters"
                :reset-url="route('exports.index')"
                :reset-label="__('common.filters.reset')"
                :submit-label="__('common.filters.apply')"
            >
                <x-slot:filters>
                    <label for="export-filter-status" class="tw:sr-only">{{ __('common.export_history.filter_status') }}</label>
                    <select id="export-filter-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                        <option value="">{{ __('common.export_history.filter_all_statuses') }}</option>
                        @foreach(['queued', 'processing', 'completed', 'failed', 'cancelled'] as $statusOption)
                            <option value="{{ $statusOption }}" @selected(($statusFilter ?? null) === $statusOption)>{{ __('common.export_history.'.$statusOption) }}</option>
                        @endforeach
                    </select>

                    <label for="export-filter-format" class="tw:sr-only">{{ __('common.export_history.filter_format') }}</label>
                    <select id="export-filter-format" name="format" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-36">
                        <option value="">{{ __('common.export_history.filter_all_formats') }}</option>
                        <option value="xlsx" @selected(($formatFilter ?? null) === 'xlsx')>XLSX</option>
                        <option value="csv" @selected(($formatFilter ?? null) === 'csv')>CSV</option>
                    </select>
                </x-slot:filters>
            </x-ui.filter-bar>
        </x-slot:filters>

        <p id="exportCenterLiveStatus" class="tw:sr-only" role="status" aria-live="polite"></p>
        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:w-full tw:text-ui-sm">
                <thead>
                    <tr>
                        <th scope="col">{{ __('common.export_history.export') }}</th>
                        <th scope="col">{{ __('common.fields.status') }}</th>
                        <th scope="col">{{ __('common.export_history.created') }}</th>
                        <th scope="col">{{ __('common.export_history.completed_expires') }}</th>
                        <th scope="col" class="tw:text-end">{{ __('common.export_history.actions') }}</th>
                    </tr>
                </thead>
                <tbody id="exportJobsTableBody">
                    @forelse($items as $item)
                        <tr>
                            <td>
                                <div class="tw:font-semibold">{{ $item['label'] }}</div>
                                <span class="tw:text-ui-xs tw:font-semibold">{{ strtoupper($item['format']) }}</span>
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:break-all">{{ $item['file_name'] }}</div>
                            </td>
                            <td>
                                @php
                                    $tone = match($item['status']) {
                                        'queued' => 'neutral',
                                        'processing' => 'info',
                                        'completed' => 'success',
                                        'cancelled' => 'warning',
                                        default => 'error',
                                    };
                                    $isPendingRow = in_array($item['status'], ['queued', 'processing'], true);
                                    $progressVal = is_numeric($item['progress'] ?? null) ? max(0, min(100, (int) $item['progress'])) : null;
                                    $processedRows = max(0, (int) ($item['processed_rows'] ?? 0));
                                    $totalRows = max(0, (int) ($item['total_rows'] ?? 0));
                                @endphp
                                <x-ui.status-chip :tone="$tone">{{ __('common.export_history.'.$item['status']) }}</x-ui.status-chip>
                                @if($isPendingRow)
                                    <div class="tw:mt-1.5 tw:grid tw:gap-1" data-export-progress-block>
                                        <progress
                                            class="ui-export-progress"
                                            max="100"
                                            @if($progressVal !== null) value="{{ $progressVal }}" @endif
                                            aria-label="{{ __('common.export_history.progress_label') }}"></progress>
                                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                            @if($progressVal !== null)
                                                <span>{{ $progressVal }}%</span>
                                            @endif
                                            @if($totalRows > 0)
                                                <span>{{ __('common.export_history.rows_progress', ['processed' => number_format($processedRows), 'total' => number_format($totalRows)]) }}</span>
                                            @endif
                                        </div>
                                    </div>
                                @elseif($item['status'] === 'failed' && !empty($item['failure_message']))
                                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-error">{{ $item['failure_message'] }}</p>
                                @endif
                            </td>
                            <td class="tw:text-ui-xs tw:text-on-surface-variant tw:whitespace-nowrap">{{ $item['created_at'] ? $regionalFormatter->timestamp(\Carbon\Carbon::parse($item['created_at']), 'datetime') : '-' }}</td>
                            <td class="tw:text-ui-xs tw:text-on-surface-variant">
                                @if($item['completed_at'])
                                    <span>{{ __('common.export_history.completed_at', ['date' => $regionalFormatter->timestamp(\Carbon\Carbon::parse($item['completed_at']), 'datetime')]) }}</span><br>
                                @endif
                                @if($item['expires_at'])
                                    <span>{{ __('common.export_history.expires_at', ['date' => $regionalFormatter->timestamp(\Carbon\Carbon::parse($item['expires_at']), 'datetime')]) }}</span>
                                @else
                                    -
                                @endif
                            </td>
                            <td class="tw:text-end">
                                <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-1.5">
                                    @if($item['download_url'])
                                        <a href="{{ $item['download_url'] }}" class="ui-data-action ui-data-action--success ui-focus-ring">
                                            <x-ui.icon name="download" size="xs" />{{ __('common.actions.download') }}
                                        </a>
                                    @endif
                                    @if(!empty($item['cancel_url']))
                                        <form method="POST" action="{{ $item['cancel_url'] }}" class="tw:inline" data-export-action-form="cancel">
                                            @csrf
                                            <button type="submit" data-export-action="cancel" data-action-url="{{ $item['cancel_url'] }}" class="ui-data-action ui-data-action--danger ui-focus-ring">
                                                <x-ui.icon name="x" size="xs" />{{ __('common.export_history.cancel') }}
                                            </button>
                                        </form>
                                    @endif
                                    @if(!empty($item['rerun_url']))
                                        <form method="POST" action="{{ $item['rerun_url'] }}" class="tw:inline" data-export-action-form="rerun">
                                            @csrf
                                            <button type="submit" data-export-action="rerun" data-action-url="{{ $item['rerun_url'] }}" class="ui-data-action ui-focus-ring">
                                                <x-ui.icon name="rotate-cw" size="xs" />{{ __('common.export_history.rerun') }}
                                            </button>
                                        </form>
                                    @endif
                                    @if(!$item['download_url'] && empty($item['cancel_url']) && empty($item['rerun_url']))
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="tw:py-12 tw:text-center">
                                <x-empty-state icon="inbox" :title="__('common.export_history.empty')" :text="__('common.export_history.empty_help')" />
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        @if($jobs->hasPages())
            <x-slot:pagination>
                {{ $jobs->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>

    <template data-export-icon="download"><x-ui.icon name="download" size="xs" aria-hidden="true" /></template>
    <template data-export-icon="x"><x-ui.icon name="x" size="xs" aria-hidden="true" /></template>
    <template data-export-icon="rotate-cw"><x-ui.icon name="rotate-cw" size="xs" aria-hidden="true" /></template>
    <template data-export-icon="inbox"><x-ui.icon name="inbox" class="tw:mb-2" aria-hidden="true" /></template>
    <template data-export-icon="refresh-cw"><x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" /></template>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const body = document.getElementById('exportJobsTableBody');
    const state = document.getElementById('exportPollingState');
    const liveStatus = document.getElementById('exportCenterLiveStatus');
    const statusUrl = @json(\App\Support\PortalPath::routePath('exports.index', request()->query()));
    let hasPending = @json($hasPending);
    let pollTimer = null;
    let refreshAbortController = null;
    let refreshSeq = 0;
    const FETCH_TIMEOUT_MS = 15000;
    const copy = @js([
        'queued' => __('common.export_history.queued'),
        'processing' => __('common.export_history.processing'),
        'completed' => __('common.export_history.completed'),
        'cancelled' => __('common.export_history.cancelled'),
        'failed' => __('common.export_history.failed'),
        'unknown' => __('common.export_history.unknown'),
        'empty' => __('common.export_history.empty'),
        'refreshing' => __('common.export_history.refreshing'),
        'none_active' => __('common.export_history.none_active'),
        'refresh_error' => __('common.export_history.refresh_error'),
        'refresh_failed' => __('common.export_history.refresh_failed'),
        'download' => __('common.actions.download'),
        'completed_at' => __('common.export_history.completed_at'),
        'expires_at' => __('common.export_history.expires_at'),
        'progress_label' => __('common.export_history.progress_label'),
        'rows_progress' => __('common.export_history.rows_progress'),
        'cancel' => __('common.export_history.cancel'),
        'cancelling' => __('common.export_history.cancelling'),
        'rerun' => __('common.export_history.rerun'),
        'rerunning' => __('common.export_history.rerunning'),
        'cancel_failed' => __('common.export_history.cancel_failed'),
        'rerun_failed' => __('common.export_history.rerun_failed'),
        'cancelled_notice' => __('common.export_history.cancelled_notice'),
        'rerun_notice' => __('common.export_history.rerun_notice'),
    ]);
    const datedLabel = (key, date) => copy[key].replace(':date', regionalTimestamp(date));

    if (!body || !state) {
        return;
    }

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'
    })[character]);
    const formatDate = (value) => value
        ? new Intl.DateTimeFormat(document.documentElement?.lang === 'id' ? 'id-ID' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value))
        : '-';
    const regionalTimestamp = (value) => window.AdasiPreferences.displayTimestamp(value, formatDate);
    const formatCount = (value) => {
        const numeric = Math.max(0, Number(value) || 0);
        return new Intl.NumberFormat(document.documentElement?.lang === 'id' ? 'id-ID' : 'en-US').format(numeric);
    };
    const isSafeExportUrl = (rawUrl) => {
        if (typeof rawUrl !== 'string') return false;
        const trimmed = rawUrl.trim();
        if (!trimmed || /[\u0000-\u001f\u007f]/.test(trimmed)) return false;
        if (trimmed.startsWith('//')) return false;
        if (/^(?:javascript|data|vbscript|blob|file):/i.test(trimmed)) return false;
        try {
            const origin = window.location?.origin;
            if (!origin) {
                return trimmed.startsWith('/') || /^https?:\/\//i.test(trimmed);
            }
            const parsed = new URL(trimmed, origin);
            if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return false;
            return parsed.origin === origin;
        } catch {
            return false;
        }
    };
    const supportsDom = typeof document.createElement === 'function' && typeof body.replaceChildren === 'function';
    const cloneExportIcon = (name) => {
        const tpl = document.querySelector?.(`template[data-export-icon="${name}"]`);
        return tpl?.content ? tpl.content.cloneNode(true) : null;
    };
    const formatItemTimestamp = (value) => regionalTimestamp(value);
    const formatItemDatedLabel = (key, value) => datedLabel(key, value);
    const fetchWithTimeout = async (url, options = {}, externalSignal = null) => {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        let timedOut = false;
        let callerAborted = Boolean(externalSignal?.aborted);
        const onExternalAbort = () => {
            callerAborted = true;
            controller?.abort();
        };
        if (externalSignal && controller) {
            if (externalSignal.aborted) {
                controller.abort();
            } else if (typeof externalSignal.addEventListener === 'function') {
                externalSignal.addEventListener('abort', onExternalAbort, { once: true });
            }
        }
        const timeoutId = controller
            ? window.setTimeout?.(() => {
                timedOut = true;
                controller.abort();
            }, FETCH_TIMEOUT_MS)
            : null;
        try {
            const response = await fetch(url, {
                ...options,
                ...(controller ? { signal: controller.signal } : {}),
            });
            return { response, aborted: false, timedOut: false };
        } catch (error) {
            if (timedOut) {
                throw new Error(copy.refresh_failed);
            }
            if (callerAborted || error?.name === 'AbortError' || externalSignal?.aborted) {
                return { response: null, aborted: true, timedOut: false };
            }
            throw error;
        } finally {
            if (timeoutId !== null && timeoutId !== undefined) {
                window.clearTimeout?.(timeoutId);
            }
            if (externalSignal && typeof externalSignal.removeEventListener === 'function') {
                externalSignal.removeEventListener('abort', onExternalAbort);
            }
        }
    };
    const csrfToken = () => document.querySelector?.('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const badgeClass = (status) => ({
        queued: 'ui-status-chip ui-status-chip--neutral',
        processing: 'ui-status-chip ui-status-chip--info',
        completed: 'ui-status-chip ui-status-chip--success',
        cancelled: 'ui-status-chip ui-status-chip--warning',
        failed: 'ui-status-chip ui-status-chip--error',
    })[status] || 'ui-status-chip ui-status-chip--neutral';
    const statusLabel = (status) => ({
        queued: copy.queued,
        processing: copy.processing,
        completed: copy.completed,
        cancelled: copy.cancelled,
        failed: copy.failed,
    })[status] || String(status || copy.unknown);

    const announce = (message) => {
        if (liveStatus) {
            liveStatus.textContent = message;
        }
    };
    const notify = (type, message) => {
        announce(message);
        if (window.AdasiToast?.show) {
            window.AdasiToast.show({ type, message });
        }
    };

    const buildStatusDetailDom = (item) => {
        if (item.status === 'queued' || item.status === 'processing') {
            const hasProgress = item.progress !== null && item.progress !== undefined && Number.isFinite(Number(item.progress));
            const progress = hasProgress ? Math.max(0, Math.min(100, Math.round(Number(item.progress)))) : null;
            const totalRows = Math.max(0, Number(item.total_rows) || 0);
            const processedRows = Math.max(0, Number(item.processed_rows) || 0);

            const block = document.createElement('div');
            block.className = 'tw:mt-1.5 tw:grid tw:gap-1';
            block.setAttribute('data-export-progress-block', '');

            const progEl = document.createElement('progress');
            progEl.className = 'ui-export-progress';
            progEl.max = 100;
            if (progress !== null) progEl.value = progress;
            progEl.setAttribute('aria-label', copy.progress_label);
            block.appendChild(progEl);

            const meta = document.createElement('div');
            meta.className = 'tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums';
            if (progress !== null) {
                const pct = document.createElement('span');
                pct.textContent = `${progress}%`;
                meta.appendChild(pct);
            }
            if (totalRows > 0) {
                const rowsSpan = document.createElement('span');
                rowsSpan.textContent = copy.rows_progress
                    .replace(':processed', formatCount(processedRows))
                    .replace(':total', formatCount(totalRows));
                meta.appendChild(rowsSpan);
            }
            block.appendChild(meta);
            return block;
        }

        if (item.status === 'failed' && item.failure_message) {
            const msg = document.createElement('p');
            msg.className = 'tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-error';
            msg.textContent = String(item.failure_message);
            return msg;
        }

        return null;
    };

    const buildActionsDom = (item) => {
        const wrap = document.createElement('div');
        wrap.className = 'tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-1.5';
        let count = 0;

        if (item.download_url && isSafeExportUrl(item.download_url)) {
            const link = document.createElement('a');
            link.href = item.download_url;
            link.className = 'ui-data-action ui-data-action--success ui-focus-ring';
            const icon = cloneExportIcon('download');
            if (icon) link.appendChild(icon);
            link.appendChild(document.createTextNode(copy.download));
            wrap.appendChild(link);
            count += 1;
        }
        if (item.cancel_url && isSafeExportUrl(item.cancel_url)) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.dataset.exportAction = 'cancel';
            btn.dataset.actionUrl = item.cancel_url;
            btn.className = 'ui-data-action ui-data-action--danger ui-focus-ring';
            const icon = cloneExportIcon('x');
            if (icon) btn.appendChild(icon);
            btn.appendChild(document.createTextNode(copy.cancel));
            wrap.appendChild(btn);
            count += 1;
        }
        if (item.rerun_url && isSafeExportUrl(item.rerun_url)) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.dataset.exportAction = 'rerun';
            btn.dataset.actionUrl = item.rerun_url;
            btn.className = 'ui-data-action ui-focus-ring';
            const icon = cloneExportIcon('rotate-cw');
            if (icon) btn.appendChild(icon);
            btn.appendChild(document.createTextNode(copy.rerun));
            wrap.appendChild(btn);
            count += 1;
        }

        if (count === 0) {
            const dash = document.createElement('span');
            dash.className = 'tw:text-ui-xs tw:text-on-surface-variant';
            dash.textContent = '-';
            return dash;
        }

        return wrap;
    };

    const renderRowsDom = (items) => {
        const frag = document.createDocumentFragment();
        if (!items.length) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 5;
            td.className = 'tw:py-12 tw:text-center';
            const box = document.createElement('div');
            box.className = 'tw:text-on-surface-variant';
            const icon = cloneExportIcon('inbox');
            if (icon) box.appendChild(icon);
            const label = document.createElement('div');
            label.className = 'tw:text-ui-sm tw:font-semibold';
            label.textContent = copy.empty;
            box.appendChild(label);
            td.appendChild(box);
            tr.appendChild(td);
            frag.appendChild(tr);
            body.replaceChildren(frag);
            return;
        }

        for (const item of items) {
            const tr = document.createElement('tr');

            const tdInfo = document.createElement('td');
            const title = document.createElement('div');
            title.className = 'tw:font-semibold';
            title.textContent = String(item.label ?? '');
            const fmt = document.createElement('span');
            fmt.className = 'tw:text-ui-xs tw:font-semibold';
            fmt.textContent = String(item.format || 'xlsx').toUpperCase();
            const file = document.createElement('div');
            file.className = 'tw:text-ui-xs tw:text-on-surface-variant tw:break-all';
            file.textContent = String(item.file_name ?? '');
            tdInfo.append(title, fmt, file);

            const tdStatus = document.createElement('td');
            const chip = document.createElement('span');
            chip.className = badgeClass(item.status);
            chip.textContent = statusLabel(item.status);
            tdStatus.appendChild(chip);
            const detail = buildStatusDetailDom(item);
            if (detail) tdStatus.appendChild(detail);

            const tdCreated = document.createElement('td');
            tdCreated.className = 'tw:text-ui-xs tw:text-on-surface-variant tw:whitespace-nowrap';
            tdCreated.textContent = formatItemTimestamp(item.created_at);

            const tdDates = document.createElement('td');
            tdDates.className = 'tw:text-ui-xs tw:text-on-surface-variant';
            if (item.completed_at) {
                const completedSpan = document.createElement('span');
                completedSpan.textContent = formatItemDatedLabel('completed_at', item.completed_at);
                tdDates.appendChild(completedSpan);
                tdDates.appendChild(document.createElement('br'));
            }
            if (item.expires_at) {
                const expirySpan = document.createElement('span');
                expirySpan.textContent = formatItemDatedLabel('expires_at', item.expires_at);
                tdDates.appendChild(expirySpan);
            } else {
                tdDates.appendChild(document.createTextNode('-'));
            }

            const tdActions = document.createElement('td');
            tdActions.className = 'tw:text-end';
            tdActions.appendChild(buildActionsDom(item));

            tr.append(tdInfo, tdStatus, tdCreated, tdDates, tdActions);
            frag.appendChild(tr);
        }

        body.replaceChildren(frag);
    };

    const renderStatusDetail = (item) => {
        if (item.status === 'queued' || item.status === 'processing') {
            const hasProgress = item.progress !== null && item.progress !== undefined && Number.isFinite(Number(item.progress));
            const progress = hasProgress ? Math.max(0, Math.min(100, Math.round(Number(item.progress)))) : null;
            const totalRows = Math.max(0, Number(item.total_rows) || 0);
            const processedRows = Math.max(0, Number(item.processed_rows) || 0);
            const valueAttr = progress !== null ? ` value="${progress}"` : '';
            const percentHtml = progress !== null ? `<span>${progress}%</span>` : '';
            const rowsHtml = totalRows > 0
                ? `<span>${escapeHtml(copy.rows_progress.replace(':processed', formatCount(processedRows)).replace(':total', formatCount(totalRows)))}</span>`
                : '';

            return `<div class="tw:mt-1.5 tw:grid tw:gap-1" data-export-progress-block><progress class="ui-export-progress" max="100"${valueAttr} aria-label="${escapeHtml(copy.progress_label)}"></progress><div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">${percentHtml}${rowsHtml}</div></div>`;
        }

        if (item.status === 'failed' && item.failure_message) {
            return `<p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-error">${escapeHtml(item.failure_message)}</p>`;
        }

        return '';
    };

    const renderActions = (item) => {
        const parts = [];
        if (item.download_url && isSafeExportUrl(item.download_url)) {
            parts.push(`<a href="${escapeHtml(item.download_url)}" class="ui-data-action ui-data-action--success ui-focus-ring"><x-ui.icon name="download" size="xs" />${escapeHtml(copy.download)}</a>`);
        }
        if (item.cancel_url && isSafeExportUrl(item.cancel_url)) {
            parts.push(`<button type="button" data-export-action="cancel" data-action-url="${escapeHtml(item.cancel_url)}" class="ui-data-action ui-data-action--danger ui-focus-ring"><x-ui.icon name="x" size="xs" />${escapeHtml(copy.cancel)}</button>`);
        }
        if (item.rerun_url && isSafeExportUrl(item.rerun_url)) {
            parts.push(`<button type="button" data-export-action="rerun" data-action-url="${escapeHtml(item.rerun_url)}" class="ui-data-action ui-focus-ring"><x-ui.icon name="rotate-cw" size="xs" />${escapeHtml(copy.rerun)}</button>`);
        }
        if (!parts.length) {
            return '<span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>';
        }

        return `<div class="tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-1.5">${parts.join('')}</div>`;
    };

    const renderRows = (items) => {
        if (supportsDom) {
            renderRowsDom(items);
            return;
        }
        if (!items.length) {
            body.innerHTML = `<tr><td colspan="5" class="tw:py-12 tw:text-center"><div class="tw:text-on-surface-variant"><x-ui.icon name="inbox" class="tw:mb-2" /><div class="tw:text-ui-sm tw:font-semibold">${escapeHtml(copy.empty)}</div></div></td></tr>`;
            return;
        }

        body.innerHTML = items.map((item) => {
            const completed = item.completed_at ? `<span>${escapeHtml(datedLabel('completed_at', item.completed_at))}</span><br>` : '';
            const expiry = item.expires_at ? `<span>${escapeHtml(datedLabel('expires_at', item.expires_at))}</span>` : '-';
            const statusDetail = renderStatusDetail(item);
            const action = renderActions(item);

            return `<tr>
                <td><div class="tw:font-semibold">${escapeHtml(item.label)}</div><span class="tw:text-ui-xs tw:font-semibold">${escapeHtml(String(item.format || 'xlsx').toUpperCase())}</span><div class="tw:text-ui-xs tw:text-on-surface-variant tw:break-all">${escapeHtml(item.file_name)}</div></td>
                <td><span class="${badgeClass(item.status)}">${escapeHtml(statusLabel(item.status))}</span>${statusDetail}</td>
                <td class="tw:text-ui-xs tw:text-on-surface-variant tw:whitespace-nowrap">${escapeHtml(regionalTimestamp(item.created_at))}</td>
                <td class="tw:text-ui-xs tw:text-on-surface-variant">${completed}${expiry}</td>
                <td class="tw:text-end">${action}</td>
            </tr>`;
        }).join('');
    };

    const renderPollingState = (pending) => {
        state.className = pending ? 'ui-status-chip ui-status-chip--info' : 'ui-status-chip ui-status-chip--neutral';
        if (typeof state.replaceChildren === 'function' && typeof document.createTextNode === 'function') {
            if (pending) {
                const icon = cloneExportIcon('refresh-cw');
                if (icon) {
                    state.replaceChildren(icon, document.createTextNode(copy.refreshing));
                } else {
                    state.textContent = copy.refreshing;
                }
            } else {
                state.textContent = copy.none_active;
            }
            return;
        }
        state.innerHTML = pending
            ? `<x-ui.icon name="refresh-cw" size="sm" />${escapeHtml(copy.refreshing)}`
            : copy.none_active;
    };

    const schedulePoll = () => {
        if (pollTimer !== null) {
            window.clearTimeout?.(pollTimer);
            pollTimer = null;
        }
        if (hasPending) {
            pollTimer = window.setTimeout(poll, 5000);
        }
    };

    const refreshTable = async (force = false) => {
        if (!force && !hasPending) {
            return;
        }
        if (!isSafeExportUrl(statusUrl)) {
            return;
        }

        if (refreshAbortController) {
            refreshAbortController.abort();
        }
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        refreshAbortController = controller;
        const seq = ++refreshSeq;

        try {
            const { response, aborted } = await fetchWithTimeout(statusUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            }, controller?.signal || null);

            if (aborted || seq !== refreshSeq || controller?.signal?.aborted) {
                return;
            }

            if (response.status === 401 || response.status === 419) {
                hasPending = false;
                window.AdasiSessionSync?.handleActionResponse?.(response);
                return;
            }

            if (!response.ok) {
                throw new Error(copy.refresh_error);
            }

            const payload = await response.json();
            if (seq !== refreshSeq || controller?.signal?.aborted) {
                return;
            }
            renderRows(payload.data || []);
            hasPending = Boolean(payload.has_pending);
            renderPollingState(hasPending);
        } catch (error) {
            if (seq !== refreshSeq || controller?.signal?.aborted) {
                return;
            }
            state.className = 'ui-status-chip ui-status-chip--warning';
            state.textContent = copy.refresh_failed;
        } finally {
            if (refreshAbortController === controller) {
                refreshAbortController = null;
            }
        }

        if (seq === refreshSeq) {
            schedulePoll();
        }
    };

    const poll = () => refreshTable(false);

    const setButtonBusy = (button, actionType, busy, snapshot = null) => {
        if (busy) {
            const saved = supportsDom && typeof button.replaceChildren === 'function'
                ? [...(button.childNodes || [])].map((n) => n.cloneNode(true))
                : button.innerHTML;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            const label = actionType === 'cancel' ? copy.cancelling : copy.rerunning;
            if (supportsDom && typeof button.replaceChildren === 'function') {
                const spinner = document.createElement('span');
                spinner.className = 'ui-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                button.replaceChildren(spinner, document.createTextNode(label));
            } else {
                button.innerHTML = `<span class="ui-spinner" aria-hidden="true"></span>${escapeHtml(label)}`;
            }
            return saved;
        }

        button.disabled = false;
        button.removeAttribute('aria-busy');
        if (Array.isArray(snapshot) && typeof button.replaceChildren === 'function') {
            button.replaceChildren(...snapshot);
        } else if (typeof snapshot === 'string') {
            button.innerHTML = snapshot;
        }
        return null;
    };

    const runAction = async (button, actionType, url) => {
        if (!button || button.disabled || !url || !isSafeExportUrl(url)) {
            return;
        }

        const originalSnapshot = setButtonBusy(button, actionType, true);

        try {
            const { response, aborted } = await fetchWithTimeout(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                credentials: 'same-origin',
                cache: 'no-store',
            });

            if (aborted || !response) {
                setButtonBusy(button, actionType, false, originalSnapshot);
                return;
            }

            if (response.status === 401 || response.status === 419) {
                setButtonBusy(button, actionType, false, originalSnapshot);
                window.AdasiSessionSync?.handleActionResponse?.(response);
                return;
            }

            let payload = null;
            try { payload = await response.json(); } catch {}

            if (!response.ok) {
                const detail = payload && payload.errors && typeof payload.errors === 'object'
                    ? Object.values(payload.errors).flat().join(' ')
                    : (payload?.message || (actionType === 'cancel' ? copy.cancel_failed : copy.rerun_failed));
                throw new Error(detail);
            }

            if (actionType === 'rerun') {
                hasPending = true;
                notify('success', payload?.message || copy.rerun_notice);
            } else {
                notify('info', payload?.message || copy.cancelled_notice);
            }

            await refreshTable(true);
        } catch (error) {
            setButtonBusy(button, actionType, false, originalSnapshot);
            notify('error', error instanceof Error ? error.message : (actionType === 'cancel' ? copy.cancel_failed : copy.rerun_failed));
        }
    };

    window.AdasiExportCenter = Object.freeze({
        refresh: (force = true) => refreshTable(Boolean(force)),
        isSafeUrl: isSafeExportUrl,
    });

    body.addEventListener?.('submit', (event) => {
        const form = event.target?.closest?.('[data-export-action-form]');
        if (!form) {
            return;
        }
        event.preventDefault();
        const button = form.querySelector('[data-export-action]');
        runAction(button, form.dataset.exportActionForm, form.action);
    });

    body.addEventListener?.('click', (event) => {
        const button = event.target?.closest?.('button[type="button"][data-export-action]');
        if (!button) {
            return;
        }
        runAction(button, button.dataset.exportAction, button.dataset.actionUrl);
    });

    if (hasPending) {
        pollTimer = window.setTimeout(poll, 5000);
    }
});
</script>
@endpush

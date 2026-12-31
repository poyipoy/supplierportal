/**
 * Background Jobs & Downloads slide-over pane.
 * Fetches on demand (zero background polling that touches session lifetime)
 * from existing authorized JSON endpoints:
 * - Async Exports: GET /exports (Accept: application/json)
 * - Local PO/GR Imports: GET /{finance|purchasing}/local-procurement/imports?active=1&include_recoverable=1
 */
import { isSameOriginHttpUrl } from '../origin-validator.js';

export const PENDING_EXPORT_STORAGE_KEY = 'adasi:pending-export-jobs:v1';

const TERMINAL_EXPORT_STATUSES = new Set(['completed', 'failed', 'cancelled']);
const ACTIVE_IMPORT_STATUSES = new Set(['queued', 'reading', 'validating', 'importing']);

export function countPendingExportRecords(records) {
    if (!Array.isArray(records)) return 0;
    return records.filter((record) => {
        if (!record || typeof record !== 'object') return false;
        const status = String(record.status || 'queued').toLowerCase();
        return !TERMINAL_EXPORT_STATUSES.has(status);
    }).length;
}

export function readStoredPendingExportCount(storage = globalThis.window?.localStorage) {
    try {
        const parsed = JSON.parse(storage?.getItem(PENDING_EXPORT_STORAGE_KEY) || '[]');
        return countPendingExportRecords(parsed);
    } catch {
        return 0;
    }
}

function statusMeta(rawStatus, statusCopy = {}) {
    const key = String(rawStatus || '').toLowerCase();
    const label = statusCopy[key] || rawStatus || '-';
    if (key === 'completed' || key === 'ready') {
        return { label, tone: 'success', icon: 'circle-check' };
    }
    if (key === 'failed' || key === 'cancelled' || key === 'expired') {
        return { label, tone: 'error', icon: 'circle-x' };
    }
    if (key === 'validation_failed') {
        return { label, tone: 'warning', icon: 'triangle-alert' };
    }
    if (key === 'queued' || key === 'processing' || key === 'reading' || key === 'validating' || key === 'importing') {
        return { label, tone: 'info', icon: 'info' };
    }
    return { label, tone: 'neutral', icon: 'info' };
}

function buildStatusChip(documentRef, drawer, rawStatus, statusCopy) {
    const meta = statusMeta(rawStatus, statusCopy);
    const chip = documentRef.createElement('span');
    chip.className = `ui-status-chip ui-status-chip--${meta.tone} tw:shrink-0`;
    const icon = drawer.cloneIcon(meta.icon);
    if (icon) chip.appendChild(icon);
    const span = documentRef.createElement('span');
    span.textContent = meta.label;
    chip.appendChild(span);
    return chip;
}

async function fetchJson(url, signal, windowRef) {
    const response = await windowRef.fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }
    return response.json();
}

export function renderJobsPane({
    drawer,
    config,
    copy,
    onActiveCountChange = null,
    triggerEl = null,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    const jobsCopy = copy?.drawer?.jobs || {};
    const statusCopy = jobsCopy.status || {};
    const origin = windowRef.location?.origin || 'http://localhost';
    const exportsUrl = config?.urls?.exportsJson && isSameOriginHttpUrl(config.urls.exportsJson, origin)
        ? config.urls.exportsJson
        : null;
    const importsUrl = config?.urls?.localImportsJson && isSameOriginHttpUrl(config.urls.localImportsJson, origin)
        ? config.urls.localImportsJson
        : null;

    let controller = null;

    const abortInFlight = () => {
        if (controller) {
            controller.abort();
            controller = null;
        }
    };

    const navigateTo = (url) => {
        if (!url || !isSameOriginHttpUrl(url, origin)) return;
        drawer.close({ restoreFocus: false });
        if (typeof windowRef.AdasiNavigateUrl === 'function') {
            windowRef.AdasiNavigateUrl(url);
        } else {
            windowRef.location.assign(url);
        }
    };

    const buildFooterLinks = () => {
        const links = [];
        if (config?.urls?.exportsPage && isSameOriginHttpUrl(config.urls.exportsPage, origin)) {
            const btn = documentRef.createElement('a');
            btn.href = config.urls.exportsPage;
            btn.className = 'shell-drawer-footer-link ui-focus-ring';
            const icon = drawer.cloneIcon('external-link');
            if (icon) btn.appendChild(icon);
            const span = documentRef.createElement('span');
            span.textContent = jobsCopy.view_all_exports || 'Open Export History';
            btn.appendChild(span);
            btn.addEventListener('click', (event) => {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                navigateTo(config.urls.exportsPage);
            });
            links.push(btn);
        }
        if (config?.urls?.localImportsPage && isSameOriginHttpUrl(config.urls.localImportsPage, origin)) {
            const btn = documentRef.createElement('a');
            btn.href = config.urls.localImportsPage;
            btn.className = 'shell-drawer-footer-link ui-focus-ring';
            const icon = drawer.cloneIcon('file-spreadsheet');
            if (icon) btn.appendChild(icon);
            const span = documentRef.createElement('span');
            span.textContent = jobsCopy.view_local_procurement || 'Open Local PO & GR';
            btn.appendChild(span);
            btn.addEventListener('click', (event) => {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                navigateTo(config.urls.localImportsPage);
            });
            links.push(btn);
        }
        return links;
    };

    const renderExportSection = (items, error) => {
        const section = documentRef.createElement('section');
        section.className = 'shell-drawer-section';

        const heading = documentRef.createElement('h3');
        heading.className = 'shell-drawer-section__heading';
        heading.textContent = jobsCopy.exports_heading || 'Exports';
        section.appendChild(heading);

        if (error) {
            section.appendChild(drawer.buildError({
                message: jobsCopy.error_exports || 'Could not load export history.',
                onRetry: () => void load(),
            }));
            return section;
        }

        if (!items.length) {
            const p = documentRef.createElement('p');
            p.className = 'tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:py-1';
            p.textContent = jobsCopy.empty_exports || 'No recent export jobs.';
            section.appendChild(p);
            return section;
        }

        const ul = documentRef.createElement('ul');
        ul.className = 'shell-drawer-list';

        items.slice(0, 12).forEach((job) => {
            const li = documentRef.createElement('li');
            li.className = 'shell-drawer-row tw:items-start';

            const main = documentRef.createElement('div');
            main.className = 'tw:flex tw:flex-1 tw:flex-col tw:gap-1 tw:min-w-0';

            const top = documentRef.createElement('div');
            top.className = 'tw:flex tw:items-center tw:justify-between tw:gap-2';

            const title = documentRef.createElement('span');
            title.className = 'shell-drawer-row__title';
            title.textContent = String(job.label || job.file_name || 'Export');
            top.append(title, buildStatusChip(documentRef, drawer, job.status, statusCopy));

            const metaParts = [];
            if (job.format) metaParts.push(String(job.format).toUpperCase());
            if (Number.isFinite(Number(job.total_rows)) && Number(job.total_rows) > 0) {
                const tpl = jobsCopy.rows_progress || ':processed / :total rows';
                metaParts.push(tpl
                    .replace(':processed', String(job.processed_rows ?? 0))
                    .replace(':total', String(job.total_rows)));
            } else if (Number.isFinite(Number(job.progress)) && Number(job.progress) > 0 && job.status !== 'completed') {
                metaParts.push(`${job.progress}%`);
            }
            if (job.failure_message) {
                metaParts.push(String(job.failure_message));
            }

            main.appendChild(top);
            if (metaParts.length) {
                const meta = documentRef.createElement('span');
                meta.className = 'shell-drawer-row__meta ui-tabular-nums';
                meta.textContent = metaParts.join(' · ');
                main.appendChild(meta);
            }

            li.appendChild(main);

            if (job.download_url && isSameOriginHttpUrl(job.download_url, origin)) {
                const dl = documentRef.createElement('a');
                dl.href = job.download_url;
                dl.setAttribute('download', '');
                dl.className = 'shell-drawer-row__action shell-drawer-row__action--primary ui-focus-ring';
                dl.setAttribute('aria-label', `${jobsCopy.download || 'Download'}: ${job.label || job.file_name || 'Export'}`);
                const icon = drawer.cloneIcon('download');
                if (icon) dl.appendChild(icon);
                li.appendChild(dl);
            }

            ul.appendChild(li);
        });

        section.appendChild(ul);
        return section;
    };

    const renderImportSection = (items, error) => {
        const section = documentRef.createElement('section');
        section.className = 'shell-drawer-section';

        const heading = documentRef.createElement('h3');
        heading.className = 'shell-drawer-section__heading';
        heading.textContent = jobsCopy.imports_heading || 'Local PO & GR Imports';
        section.appendChild(heading);

        if (error) {
            section.appendChild(drawer.buildError({
                message: jobsCopy.error_imports || 'Could not load local import jobs.',
                onRetry: () => void load(),
            }));
            return section;
        }

        if (!items.length) {
            const p = documentRef.createElement('p');
            p.className = 'tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:py-1';
            p.textContent = jobsCopy.empty_imports || 'No active or recoverable local import jobs.';
            section.appendChild(p);
            return section;
        }

        const ul = documentRef.createElement('ul');
        ul.className = 'shell-drawer-list';

        items.slice(0, 12).forEach((imp) => {
            const li = documentRef.createElement('li');
            li.className = 'shell-drawer-row tw:items-start';

            const main = documentRef.createElement('div');
            main.className = 'tw:flex tw:flex-1 tw:flex-col tw:gap-1 tw:min-w-0';

            const top = documentRef.createElement('div');
            top.className = 'tw:flex tw:items-center tw:justify-between tw:gap-2';

            const title = documentRef.createElement('span');
            title.className = 'shell-drawer-row__title';
            title.textContent = `${imp.kind || 'IMPORT'} · ${imp.filename || imp.id}`;
            top.append(title, buildStatusChip(documentRef, drawer, imp.status, statusCopy));

            const metaParts = [];
            if (Number.isFinite(Number(imp.queue_position)) && Number(imp.queue_position) > 0) {
                metaParts.push((jobsCopy.queue_position || 'Queue #:pos').replace(':pos', String(imp.queue_position)));
            }
            const sourceRows = Number(imp.progress?.total_rows ?? imp.summary?.source_rows ?? 0);
            const processedRows = Number(imp.progress?.processed_rows ?? imp.processed_rows ?? 0);
            if (sourceRows > 0) {
                metaParts.push((jobsCopy.rows_progress || ':processed / :total rows')
                    .replace(':processed', String(processedRows))
                    .replace(':total', String(sourceRows)));
            }
            if (imp.created_at) {
                metaParts.push(String(imp.created_at));
            }

            main.appendChild(top);
            if (metaParts.length) {
                const meta = documentRef.createElement('span');
                meta.className = 'shell-drawer-row__meta ui-tabular-nums';
                meta.textContent = metaParts.join(' · ');
                main.appendChild(meta);
            }

            li.appendChild(main);
            ul.appendChild(li);
        });

        section.appendChild(ul);
        return section;
    };

    async function load() {
        abortInFlight();
        controller = typeof AbortController === 'function' ? new AbortController() : null;
        const signal = controller?.signal;

        drawer.setBody(drawer.buildSkeleton(4));

        let exportsData = [];
        let exportsErr = null;
        let importsData = [];
        let importsErr = null;

        const tasks = [];
        if (exportsUrl) {
            tasks.push(
                fetchJson(exportsUrl, signal, windowRef)
                    .then((json) => { exportsData = Array.isArray(json?.data) ? json.data : []; })
                    .catch((err) => { if (err?.name !== 'AbortError') exportsErr = err; }),
            );
        }
        if (importsUrl) {
            tasks.push(
                fetchJson(importsUrl, signal, windowRef)
                    .then((json) => { importsData = Array.isArray(json) ? json : []; })
                    .catch((err) => { if (err?.name !== 'AbortError') importsErr = err; }),
            );
        }

        await Promise.all(tasks);
        if (signal?.aborted || !drawer.isOpen() || drawer.activeTool() !== 'jobs') return;

        const activeExports = exportsData.filter((job) => !TERMINAL_EXPORT_STATUSES.has(String(job?.status || '').toLowerCase())).length;
        const activeImports = importsData.filter((imp) => ACTIVE_IMPORT_STATUSES.has(String(imp?.status || '').toLowerCase())).length;
        if (!exportsErr && !importsErr) {
            onActiveCountChange?.(activeExports + activeImports);
        }

        if (!exportsErr && !importsErr && exportsData.length === 0 && importsData.length === 0) {
            drawer.setBody(drawer.buildEmpty({
                icon: 'download',
                title: jobsCopy.title || 'Background Jobs & Downloads',
                body: jobsCopy.empty || 'No recent background jobs yet.',
            }));
            return;
        }

        const nodes = [];
        if (exportsUrl) nodes.push(renderExportSection(exportsData, exportsErr));
        if (importsUrl) nodes.push(renderImportSection(importsData, importsErr));
        drawer.setBody(nodes);
    }

    drawer.open({
        tool: 'jobs',
        title: jobsCopy.title || 'Background Jobs & Downloads',
        subtitle: jobsCopy.subtitle || '',
        onRefresh: () => void load(),
        onClose: abortInFlight,
        triggerEl,
    });
    drawer.setFooter(buildFooterLinks());
    void load();
}


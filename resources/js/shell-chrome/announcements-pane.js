/**
 * ADASI Announcements slide-over pane (Import Supplier, Local Supplier, Admin).
 * Reuses existing authorized GridResponse JSON endpoints on demand with
 * AbortController cancellation and strict same-origin URL checks.
 */
import { isSameOriginHttpUrl } from '../origin-validator.js';

export function renderAnnouncementsPane({
    drawer,
    config,
    copy,
    triggerEl = null,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    const annCopy = copy?.drawer?.announcements || {};
    const origin = windowRef.location?.origin || 'http://localhost';
    const feedUrl = config?.urls?.announcementsFeed && isSameOriginHttpUrl(config.urls.announcementsFeed, origin)
        ? config.urls.announcementsFeed
        : null;
    const pageUrl = config?.urls?.announcementsPage && isSameOriginHttpUrl(config.urls.announcementsPage, origin)
        ? config.urls.announcementsPage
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

    const buildFooter = () => {
        if (!pageUrl) return null;
        const link = documentRef.createElement('a');
        link.href = pageUrl;
        link.className = 'shell-drawer-footer-link ui-focus-ring';
        const icon = drawer.cloneIcon('external-link');
        if (icon) link.appendChild(icon);
        const label = documentRef.createElement('span');
        label.textContent = config?.role === 'admin'
            ? (annCopy.manage_all || 'Manage announcements')
            : (annCopy.view_all || 'Open all announcements');
        link.appendChild(label);
        link.addEventListener('click', (event) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            navigateTo(pageUrl);
        });
        return link;
    };

    async function load() {
        abortInFlight();
        if (!feedUrl) {
            drawer.setBody(drawer.buildEmpty({
                icon: 'megaphone',
                title: annCopy.title || 'ADASI Announcements',
                body: annCopy.empty || 'No announcements have been published yet.',
            }));
            return;
        }

        controller = typeof AbortController === 'function' ? new AbortController() : null;
        const signal = controller?.signal;
        drawer.setBody(drawer.buildSkeleton(4));

        try {
            const response = await windowRef.fetch(feedUrl, {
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
            const json = await response.json();
            if (signal?.aborted || !drawer.isOpen() || drawer.activeTool() !== 'announcements') return;

            const rows = Array.isArray(json?.rows) ? json.rows : [];
            if (rows.length === 0) {
                drawer.setBody(drawer.buildEmpty({
                    icon: 'megaphone',
                    title: annCopy.title || 'ADASI Announcements',
                    body: annCopy.empty || 'No announcements have been published yet.',
                }));
                return;
            }

            const ul = documentRef.createElement('ul');
            ul.className = 'shell-drawer-list';

            rows.forEach((row) => {
                const cells = row?.cells || {};
                const titleCell = cells.title || {};
                const titleText = String(titleCell.formatted || titleCell.raw || '').trim();
                const excerpt = String(titleCell.subtitle || '').trim();
                const href = titleCell.href && isSameOriginHttpUrl(titleCell.href, origin)
                    ? titleCell.href
                    : null;
                const publishedText = String(cells.published_at?.formatted || '').trim();
                const statusCell = cells.status || null;

                const li = documentRef.createElement('li');
                li.className = 'shell-drawer-row tw:items-start';

                const wrapper = href ? documentRef.createElement('a') : documentRef.createElement('div');
                wrapper.className = 'shell-drawer-row__main ui-focus-ring';
                if (href) {
                    wrapper.href = href;
                    wrapper.setAttribute('aria-label', `${annCopy.read_more || 'Read notice'}: ${titleText}`);
                    wrapper.addEventListener('click', (event) => {
                        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                        event.preventDefault();
                        navigateTo(href);
                    });
                }

                const headRow = documentRef.createElement('div');
                headRow.className = 'tw:flex tw:items-center tw:justify-between tw:gap-2';

                const titleEl = documentRef.createElement('span');
                titleEl.className = 'shell-drawer-row__title';
                titleEl.textContent = titleText || '-';
                headRow.appendChild(titleEl);

                if (statusCell?.label) {
                    const tone = statusCell.tone === 'success' ? 'success' : 'neutral';
                    const chip = documentRef.createElement('span');
                    chip.className = `ui-status-chip ui-status-chip--${tone} tw:shrink-0`;
                    const sIcon = drawer.cloneIcon(tone === 'success' ? 'circle-check' : 'info');
                    if (sIcon) chip.appendChild(sIcon);
                    const sLabel = documentRef.createElement('span');
                    sLabel.textContent = String(statusCell.label);
                    chip.appendChild(sLabel);
                    headRow.appendChild(chip);
                }

                wrapper.appendChild(headRow);

                if (excerpt) {
                    const excerptEl = documentRef.createElement('p');
                    excerptEl.className = 'shell-drawer-row__excerpt';
                    excerptEl.textContent = excerpt;
                    wrapper.appendChild(excerptEl);
                }

                if (publishedText && publishedText !== '—' && publishedText !== '-') {
                    const meta = documentRef.createElement('span');
                    meta.className = 'shell-drawer-row__meta ui-tabular-nums tw:mt-0.5';
                    meta.textContent = publishedText;
                    wrapper.appendChild(meta);
                }

                li.appendChild(wrapper);
                ul.appendChild(li);
            });

            drawer.setBody(ul);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            if (!drawer.isOpen() || drawer.activeTool() !== 'announcements') return;
            drawer.setBody(drawer.buildError({
                message: annCopy.error || 'Could not load announcements right now.',
                onRetry: () => void load(),
            }));
        }
    }

    drawer.open({
        tool: 'announcements',
        title: annCopy.title || 'ADASI Announcements',
        subtitle: annCopy.subtitle || '',
        onRefresh: () => void load(),
        onClose: abortInFlight,
        triggerEl,
    });
    drawer.setFooter(buildFooter());
    void load();
}


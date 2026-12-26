// Timeline tab of the Smart Panel, imported on the first time the tab is opened.

function node(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined && text !== null) element.textContent = String(text);
    return element;
}

export function createTimelineView(pane, { normalizeTone, setElementHidden }) {
    const loadingEl = pane.querySelector('[data-timeline-loading]');
    const errorEl = pane.querySelector('[data-timeline-error]');
    const contentEl = pane.querySelector('[data-timeline-content]');

    let shownUrl = null;
    let pendingUrl = null;
    let controller = null;

    function entryItem(entry) {
        const tone = normalizeTone(entry.tone);
        const item = node('li', 'ui-smart-panel-timeline__item');
        const marker = node('span', 'ui-smart-panel-timeline__marker'
            + (tone === 'neutral' ? '' : ` ui-smart-panel-timeline__marker--${tone}`));
        marker.setAttribute('aria-hidden', 'true');

        const card = node('div', 'ui-smart-panel-node tw:flex tw:flex-col tw:gap-1 tw:break-words');
        const heading = node('h3', 'tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface');
        heading.append(node('span', '', entry.title));
        if (entry.reference) {
            heading.append(node('span', 'tw:font-normal tw:text-on-surface-variant', ` · ${entry.reference}`));
        }
        card.append(heading);
        if (entry.status_text) {
            card.append(node('p', 'tw:m-0 tw:text-ui-xs tw:text-on-surface', entry.status_text));
        }

        const meta = node('p', 'tw:m-0 tw:flex tw:flex-wrap tw:gap-x-2 tw:text-ui-xs tw:text-on-surface-variant');
        const time = node('time', 'ui-tabular-nums', entry.time_text);
        time.setAttribute('datetime', entry.datetime || '');
        meta.append(node('span', '', entry.actor_text), time);
        card.append(meta);

        if (entry.reason) {
            card.append(node('p', 'tw:m-0 tw:whitespace-pre-line tw:text-ui-xs tw:text-on-surface', entry.reason));
        }

        item.append(marker, card);
        return item;
    }

    function render(data) {
        contentEl.replaceChildren();
        (data.notices || []).forEach((notice) => {
            contentEl.append(node('p', 'tw:m-0 tw:text-ui-xs tw:text-on-surface-variant', notice));
        });

        if (!data.entries.length) {
            const empty = node('p', 'tw:m-0 tw:text-ui-sm tw:text-on-surface-variant', data.empty);
            empty.setAttribute('role', 'status');
            contentEl.append(empty);
            return;
        }

        const list = node('ol', 'ui-smart-panel-timeline');
        list.setAttribute('aria-label', pane.dataset?.timelineLabel || '');
        data.entries.forEach((entry) => list.append(entryItem(entry)));
        contentEl.append(list);
    }

    function reset() {
        controller?.abort();
        controller = null;
        shownUrl = null;
        pendingUrl = null;
        contentEl?.replaceChildren();
        setElementHidden(loadingEl, true);
        setElementHidden(errorEl, true);
    }

    async function show(url) {
        if (!contentEl || url === shownUrl || url === pendingUrl) return;
        reset();
        pendingUrl = url;
        const request = new AbortController();
        controller = request;
        setElementHidden(loadingEl, false);

        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: request.signal,
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();
            if (request !== controller) return;
            if (!Array.isArray(data?.entries)) throw new Error('Unexpected timeline response');

            render(data);
            shownUrl = url;
        } catch (error) {
            if (request !== controller) return;
            setElementHidden(errorEl, false);
        }

        pendingUrl = null;
        controller = null;
        setElementHidden(loadingEl, true);
    }

    return { show, reset };
}

import { createLucideIcon, el, formatDecimalString } from './format.js';

const DEFAULT_COMPARE_LABELS = Object.freeze({
    locale: 'en',
    title: 'Offer Version Comparison',
    unchanged: 'Unchanged',
    added: 'Added',
    removed: 'Removed',
    updated: 'Updated',
    up: 'Up',
    down: 'Down',
    notSet: 'Not set',
    notAvailable: 'Not available',
    baselineNote: 'Starting offer when negotiation began',
    fromVersion: 'From version',
    toVersion: 'To version',
    onlyChanged: 'Only changed',
    termsHeading: 'Commercial terms',
    linesHeading: 'Item comparison',
    colField: 'Term',
    colMaterial: 'Material',
    colChange: 'Change',
    colQty: 'Qty',
    colPrice: 'Price / kg',
    colAmount: 'Amount',
    colOld: 'Previous',
    colNew: 'Current',
    colDelta: 'Difference',
    noChanges: 'No differences between the selected versions.',
    loading: 'Loading comparison...',
    error: 'Unable to load version comparison.',
    compareWith: 'Compare with v:version',
    counterTitle: 'Counter v:version',
    offerTitle: 'Offer v:version',
    counterAcceptedTitle: 'Counter accepted as v:version',
    offerHeldTitle: 'Offer held as v:version',
    baselineTitle: 'Baseline v:version',
    fromParty: 'from :name',
    previousTotal: 'Previous total',
    newTotal: 'New total',
    linesChangedSingle: '1 line changed',
    linesChangedPlural: ':count lines changed',
    dueLabel: 'Reply by :date',
    validUntilLabel: 'Valid until :date',
    partyLabels: {
        BUYER: 'Purchasing',
        SUPPLIER: 'Supplier',
    },
    kindLabels: {
        baseline: 'Baseline',
        offer: 'Offer',
        revision: 'Revision',
        counter: 'Counter-offer',
        counter_accepted: 'Counter accepted',
        offer_held: 'Offer held',
    },
    termLabels: {
        currency: 'Currency',
        payment_terms: 'Payment terms',
        estimated_delivery: 'Estimated delivery',
        validity_period: 'Validity period',
        response_due_date: 'Response deadline',
        total_amount: 'Total amount',
        total_amount_idr: 'Total (IDR)',
    },
});

function mergeLabels(custom) {
    return {
        ...DEFAULT_COMPARE_LABELS,
        ...(custom || {}),
        termLabels: {
            ...DEFAULT_COMPARE_LABELS.termLabels,
            ...(custom?.termLabels || {}),
        },
        partyLabels: {
            ...DEFAULT_COMPARE_LABELS.partyLabels,
            ...(custom?.partyLabels || {}),
        },
        kindLabels: {
            ...DEFAULT_COMPARE_LABELS.kindLabels,
            ...(custom?.kindLabels || {}),
        },
    };
}

function formatVersionOptionLabel(ver, labels) {
    const party = labels.partyLabels[ver.party] || ver.party || '';
    const kind = labels.kindLabels[ver.kind] || ver.kind || '';
    const meta = [party, kind].filter(Boolean).join(' · ');
    return meta ? `v${ver.offer_version} · ${meta}` : `v${ver.offer_version}`;
}

function interpolate(template, params = {}) {
    let out = String(template ?? '');
    for (const [key, value] of Object.entries(params)) {
        out = out.replaceAll(`:${key}`, String(value ?? ''));
    }
    return out;
}

/**
 * Maps a server BCMath comparator field ({ change, delta, delta_percent }) to non-color text.
 * Never assigns red/green sentiment to price increases or decreases.
 */
export function formatChangeLabel(field, labels = {}) {
    const l = mergeLabels(labels);
    const change = field?.change ?? 'same';
    if (change === 'same') return l.unchanged;
    if (change === 'added') return l.added;
    if (change === 'removed') return l.removed;

    const delta = field?.delta;
    if (delta !== null && delta !== undefined && String(delta).trim() !== '') {
        const deltaStr = String(delta).trim();
        if (/^-?0+(?:\.0+)?$/.test(deltaStr)) {
            return l.unchanged;
        }
        const isDown = deltaStr.startsWith('-');
        const dirWord = isDown ? l.down : l.up;
        const absDelta = isDown ? deltaStr.slice(1) : deltaStr;

        const pct = field?.delta_percent;
        if (pct !== null && pct !== undefined && String(pct).trim() !== '') {
            const pctStr = String(pct).trim();
            const absPct = pctStr.startsWith('-') ? pctStr.slice(1) : pctStr;
            const formattedPct = formatDecimalString(absPct, { decimals: 2, trimTrailingZeros: true, locale: l.locale });
            return `${dirWord} ${formattedPct}%`;
        }

        const formattedDelta = formatDecimalString(absDelta, { decimals: 2, trimTrailingZeros: false, locale: l.locale });
        return `${dirWord} ${formattedDelta}`;
    }

    return l.updated;
}

export function formatDisplayValue(value, { unavailable = false, numeric = false, decimals = 2, currency = null, labels = {} } = {}) {
    const l = mergeLabels(labels);
    if (unavailable) return l.notAvailable;
    if (value === null || value === undefined || value === '') return l.notSet;
    if (numeric) {
        const formatted = formatDecimalString(value, { decimals, locale: l.locale });
        return currency ? `${currency} ${formatted}` : formatted;
    }
    if (typeof value === 'object') {
        return Object.entries(value)
            .filter(([, v]) => v !== null && v !== undefined && v !== '')
            .map(([k, v]) => `${k}: ${v}`)
            .join(', ') || l.notSet;
    }
    return String(value);
}

export function countChangedLines(version, basisVersion) {
    const curLines = Array.isArray(version?.lines) ? version.lines : [];
    const prevLines = Array.isArray(basisVersion?.lines) ? basisVersion.lines : [];
    if (!prevLines.length) return 0;

    const prevMap = new Map(prevLines.map((line) => [Number(line.pr_item_id), line]));
    const curMap = new Map(curLines.map((line) => [Number(line.pr_item_id), line]));
    const allIds = new Set([...prevMap.keys(), ...curMap.keys()]);

    let changed = 0;
    for (const id of allIds) {
        const a = prevMap.get(id);
        const b = curMap.get(id);
        if (!a || !b) {
            changed += 1;
            continue;
        }
        if (
            Boolean(a.is_available) !== Boolean(b.is_available)
            || Number(a.qty ?? 0) !== Number(b.qty ?? 0)
            || String(a.price_per_kg ?? '') !== String(b.price_per_kg ?? '')
            || String(a.amount ?? '') !== String(b.amount ?? '')
        ) {
            changed += 1;
        }
    }
    return changed;
}

/**
 * Builds an accessible structured timeline card for a message linked to an offer/counter version.
 */
export function createOfferCardElement(doc, { version, basisVersion = null, onCompare = null, labels = {} } = {}) {
    const l = mergeLabels(labels);
    const wrap = el(doc, 'div', 'neg-offer-card');
    wrap.setAttribute('data-negotiation-offer-card', String(version?.offer_version ?? ''));

    const kind = version?.kind ?? 'offer';
    const titleTemplate = kind === 'counter'
        ? l.counterTitle
        : kind === 'counter_accepted'
            ? l.counterAcceptedTitle
            : kind === 'offer_held'
                ? l.offerHeldTitle
                : kind === 'baseline'
                    ? l.baselineTitle
                    : l.offerTitle;

    let headingText = interpolate(titleTemplate, { version: version?.offer_version ?? '?' });
    if (version?.created_by_name) {
        headingText = `${headingText} ${interpolate(l.fromParty, { name: version.created_by_name })}`;
    }

    const head = el(doc, 'div', 'neg-offer-card__head');
    head.append(el(doc, 'strong', 'neg-offer-card__title', headingText));
    if (kind === 'baseline') {
        head.append(el(doc, 'span', 'neg-offer-card__badge', l.baselineNote));
    }
    wrap.append(head);

    const grid = el(doc, 'dl', 'neg-offer-card__metrics');
    const currency = version?.currency || basisVersion?.currency || '';

    if (basisVersion && basisVersion.total_amount !== undefined) {
        const pair = el(doc, 'div', 'neg-offer-card__metric');
        pair.append(
            el(doc, 'dt', 'neg-offer-card__metric-label', l.previousTotal),
            el(
                doc,
                'dd',
                'neg-offer-card__metric-value ui-tabular-nums',
                formatDisplayValue(basisVersion.total_amount, { numeric: true, currency: basisVersion.currency || currency, labels: l }),
            ),
        );
        grid.append(pair);
    }

    if (version?.total_amount !== undefined) {
        const pair = el(doc, 'div', 'neg-offer-card__metric');
        pair.append(
            el(doc, 'dt', 'neg-offer-card__metric-label', l.newTotal),
            el(
                doc,
                'dd',
                'neg-offer-card__metric-value neg-offer-card__metric-value--new ui-tabular-nums',
                formatDisplayValue(version.total_amount, { numeric: true, currency, labels: l }),
            ),
        );
        grid.append(pair);
    }
    wrap.append(grid);

    const metaRow = el(doc, 'div', 'neg-offer-card__footer');
    const summaryParts = [];
    const changedCount = countChangedLines(version, basisVersion);
    if (changedCount === 1) {
        summaryParts.push(l.linesChangedSingle);
    } else if (changedCount > 1) {
        summaryParts.push(interpolate(l.linesChangedPlural, { count: changedCount }));
    }
    if (version?.response_due_date) {
        summaryParts.push(interpolate(l.dueLabel, { date: version.response_due_date }));
    } else if (version?.validity_period) {
        summaryParts.push(interpolate(l.validUntilLabel, { date: version.validity_period }));
    }
    if (summaryParts.length > 0) {
        metaRow.append(el(doc, 'span', 'neg-offer-card__meta-text ui-tabular-nums', summaryParts.join(' · ')));
    }

    const basisNum = Number(version?.basis_offer_version ?? basisVersion?.offer_version ?? 0);
    const verNum = Number(version?.offer_version ?? 0);
    if (basisNum > 0 && verNum > 0 && basisNum !== verNum) {
        const btn = el(doc, 'button', 'ui-button ui-button--outline-primary ui-button--sm neg-offer-card__compare-btn ui-focus-ring');
        const cmpIcon = createLucideIcon(doc, 'git-compare-arrows', 14);
        if (cmpIcon) btn.append(cmpIcon);
        btn.append(el(doc, 'span', '', interpolate(l.compareWith, { version: basisNum })));
        btn.setAttribute('type', 'button');
        btn.setAttribute('data-negotiation-compare-jump', '');
        btn.setAttribute('data-compare-from', String(basisNum));
        btn.setAttribute('data-compare-to', String(verNum));
        btn.addEventListener('click', () => {
            onCompare?.(basisNum, verNum);
        });
        metaRow.append(btn);
    }

    if (metaRow.children.length > 0) {
        wrap.append(metaRow);
    }

    return wrap;
}

/**
 * Mounts the two-version comparison workspace inside `[data-negotiation-comparison-mount]`.
 */
export function mountNegotiationComparison(mountEl, {
    versionsUrl = null,
    compareUrl = null,
    initialVersions = [],
    labels = {},
    fetchImpl = (...args) => globalThis.fetch(...args),
    documentObj = typeof document !== 'undefined' ? document : null,
} = {}) {
    if (!mountEl || !documentObj) return null;
    const l = mergeLabels(labels);
    const doc = documentObj;

    let destroyed = false;
    let versions = Array.isArray(initialVersions) ? [...initialVersions] : [];
    let selectedFrom = null;
    let selectedTo = null;
    let onlyChanged = true;
    let lastDiff = null;
    let activeAbort = null;
    let compareSeq = 0;

    mountEl.replaceChildren();

    const header = el(doc, 'div', 'neg-pane-header');
    header.append(el(doc, 'h2', 'neg-pane-header__title', l.title));

    const controls = el(doc, 'div', 'neg-compare__controls');
    const fromWrap = el(doc, 'label', 'neg-compare__field');
    fromWrap.append(el(doc, 'span', 'neg-compare__field-label', l.fromVersion));
    const fromSelect = el(doc, 'select', 'ui-select ui-select--sm');
    fromSelect.setAttribute('data-compare-from-select', '');
    fromSelect.setAttribute('aria-label', l.fromVersion);
    fromWrap.append(fromSelect);

    const toWrap = el(doc, 'label', 'neg-compare__field');
    toWrap.append(el(doc, 'span', 'neg-compare__field-label', l.toVersion));
    const toSelect = el(doc, 'select', 'ui-select ui-select--sm');
    toSelect.setAttribute('data-compare-to-select', '');
    toSelect.setAttribute('aria-label', l.toVersion);
    toWrap.append(toSelect);

    const filterWrap = el(doc, 'label', 'neg-compare__toggle');
    const onlyChangedBox = el(doc, 'input', 'ui-check');
    onlyChangedBox.setAttribute('type', 'checkbox');
    onlyChangedBox.setAttribute('data-compare-only-changed', '');
    onlyChangedBox.checked = true;
    filterWrap.append(onlyChangedBox, el(doc, 'span', 'tw:text-ui-sm', l.onlyChanged));

    controls.append(fromWrap, toWrap, filterWrap);

    const baselineBanner = el(doc, 'div', 'neg-compare__notice');
    const baselineIcon = createLucideIcon(doc, 'info', 14);
    if (baselineIcon) baselineBanner.append(baselineIcon);
    baselineBanner.append(el(doc, 'span', '', l.baselineNote));
    baselineBanner.setAttribute('data-compare-baseline-note', '');
    baselineBanner.setAttribute('role', 'note');
    baselineBanner.hidden = true;

    const statusLine = el(doc, 'p', 'neg-compare__status');
    statusLine.setAttribute('data-compare-status', '');
    statusLine.setAttribute('role', 'status');
    statusLine.setAttribute('aria-live', 'polite');
    statusLine.hidden = true;

    const resultsContainer = el(doc, 'div', 'neg-compare__results');
    mountEl.append(header, controls, baselineBanner, statusLine, resultsContainer);

    const findVersion = (verNum) => versions.find((v) => Number(v.offer_version) === Number(verNum)) || null;

    const renderVersionOptions = () => {
        const sorted = [...versions].sort((a, b) => Number(a.offer_version) - Number(b.offer_version));
        fromSelect.replaceChildren();
        toSelect.replaceChildren();

        for (const ver of sorted) {
            const label = formatVersionOptionLabel(ver, l);
            const optFrom = el(doc, 'option', '', label);
            optFrom.value = String(ver.offer_version);
            optFrom.setAttribute('value', String(ver.offer_version));
            fromSelect.append(optFrom);

            const optTo = el(doc, 'option', '', label);
            optTo.value = String(ver.offer_version);
            optTo.setAttribute('value', String(ver.offer_version));
            toSelect.append(optTo);
        }

        if (sorted.length > 0) {
            const latest = Number(sorted[sorted.length - 1].offer_version);
            const prev = sorted.length > 1 ? Number(sorted[sorted.length - 2].offer_version) : latest;
            if (!selectedFrom || !findVersion(selectedFrom)) selectedFrom = prev;
            if (!selectedTo || !findVersion(selectedTo)) selectedTo = latest;
            fromSelect.value = String(selectedFrom);
            toSelect.value = String(selectedTo);
        }
    };

    const updateBaselineVisibility = () => {
        const vFrom = findVersion(selectedFrom);
        const vTo = findVersion(selectedTo);
        baselineBanner.hidden = !(vFrom?.kind === 'baseline' || vTo?.kind === 'baseline');
    };

    const renderDiff = (diff) => {
        resultsContainer.replaceChildren();
        if (!diff) return;

        updateBaselineVisibility();
        const fromVer = findVersion(diff.from);
        const toVer = findVersion(diff.to);
        const fromCurr = diff.terms?.currency?.from || fromVer?.currency || '';
        const toCurr = diff.terms?.currency?.to || toVer?.currency || fromCurr;

        // 1. Commercial Terms table
        const termEntries = Object.entries(diff.terms || {}).filter(([, field]) => !onlyChanged || field.change !== 'same');
        if (termEntries.length > 0) {
            const termsSection = el(doc, 'section', 'neg-compare__section');
            const termsHeading = el(doc, 'h3', 'neg-compare__subheading', l.termsHeading);
            termsHeading.setAttribute('id', 'neg-compare-terms-caption');
            const termsScroll = el(doc, 'div', 'neg-table-scroll neg-table-scroll--flush');
            termsScroll.setAttribute('role', 'region');
            termsScroll.setAttribute('tabindex', '0');
            termsScroll.setAttribute('aria-labelledby', 'neg-compare-terms-caption');

            const termsTable = el(doc, 'table', 'ui-table neg-compare-table');
            const thead = el(doc, 'thead');
            const htr = el(doc, 'tr');
            htr.append(
                el(doc, 'th', '', l.colField),
                el(doc, 'th', 'tw:text-right', `${l.colOld} (v${diff.from})`),
                el(doc, 'th', 'tw:text-right', `${l.colNew} (v${diff.to})`),
                el(doc, 'th', 'tw:text-right', l.colDelta),
            );
            thead.append(htr);

            const tbody = el(doc, 'tbody');
            for (const [key, field] of termEntries) {
                const isMoney = key === 'total_amount' || key === 'total_amount_idr';
                const rowCurrFrom = key === 'total_amount_idr' ? 'IDR' : fromCurr;
                const rowCurrTo = key === 'total_amount_idr' ? 'IDR' : toCurr;
                const tr = el(doc, 'tr', field.change !== 'same' ? 'neg-compare-row--changed' : '');
                tr.setAttribute('data-compare-term-row', key);
                tr.append(
                    el(doc, 'th', 'ui-col-data-name', l.termLabels[key] || key),
                    el(doc, 'td', isMoney ? 'tw:text-right ui-tabular-nums' : 'tw:text-right', formatDisplayValue(field.from, { numeric: isMoney, currency: rowCurrFrom, labels: l })),
                    el(doc, 'td', isMoney ? 'tw:text-right ui-tabular-nums' : 'tw:text-right', formatDisplayValue(field.to, { numeric: isMoney, currency: rowCurrTo, labels: l })),
                );
                const deltaTd = el(doc, 'td', 'tw:text-right neg-compare-delta ui-tabular-nums', formatChangeLabel(field, l));
                deltaTd.setAttribute('data-compare-delta', key);
                tr.append(deltaTd);
                tbody.append(tr);
            }
            termsTable.append(thead, tbody);
            termsScroll.append(termsTable);
            termsSection.append(termsHeading, termsScroll);
            resultsContainer.append(termsSection);
        }

        // 2. Line Items comparison table (2-row grouped Infor LN header + sticky Material column)
        const linesSection = el(doc, 'section', 'neg-compare__section');
        const linesHeading = el(doc, 'h3', 'neg-compare__subheading', l.linesHeading);
        linesHeading.setAttribute('id', 'neg-compare-lines-caption');
        const linesScroll = el(doc, 'div', 'neg-table-scroll neg-table-scroll--flush');
        linesScroll.setAttribute('role', 'region');
        linesScroll.setAttribute('tabindex', '0');
        linesScroll.setAttribute('aria-labelledby', 'neg-compare-lines-caption');

        const allLines = Array.isArray(diff.lines) ? diff.lines : [];
        const visibleLines = onlyChanged ? allLines.filter((row) => row.change !== 'same') : allLines;

        const linesTable = el(doc, 'table', 'ui-table neg-compare-table neg-compare-table--grouped');
        const lHead = el(doc, 'thead');
        const groupRow = el(doc, 'tr');

        const matHeader = el(doc, 'th', 'neg-compare-sticky-col', l.colMaterial);
        matHeader.setAttribute('rowspan', '2');
        matHeader.setAttribute('scope', 'col');

        const changeHeader = el(doc, 'th', '', l.colChange);
        changeHeader.setAttribute('rowspan', '2');
        changeHeader.setAttribute('scope', 'col');

        groupRow.append(matHeader, changeHeader);
        for (const groupTitle of [l.colQty, l.colPrice, l.colAmount]) {
            const gTh = el(doc, 'th', 'neg-compare-group-head', groupTitle);
            gTh.setAttribute('colspan', '3');
            gTh.setAttribute('scope', 'colgroup');
            groupRow.append(gTh);
        }

        const subRow = el(doc, 'tr');
        for (let g = 0; g < 3; g += 1) {
            for (const [idx, subLabel] of [l.colOld, l.colNew, l.colDelta].entries()) {
                const sTh = el(
                    doc,
                    'th',
                    `tw:text-right neg-compare-group-sub${idx === 0 ? ' neg-compare-group-start' : ''}`,
                    subLabel,
                );
                sTh.setAttribute('scope', 'col');
                subRow.append(sTh);
            }
        }
        lHead.append(groupRow, subRow);

        const lBody = el(doc, 'tbody');
        if (visibleLines.length === 0) {
            const emptyTr = el(doc, 'tr');
            const emptyTd = el(doc, 'td', 'tw:text-on-surface-variant', l.noChanges);
            emptyTd.setAttribute('colspan', '11');
            emptyTr.append(emptyTd);
            lBody.append(emptyTr);
        } else {
            for (const row of visibleLines) {
                const tr = el(doc, 'tr', row.change !== 'same' ? 'neg-compare-row--changed' : '');
                tr.setAttribute('data-compare-line-row', String(row.pr_item_id));
                tr.setAttribute('data-compare-change', row.change);

                const fields = row.fields || {};
                const oldUnavailable = fields.is_available?.from === false;
                const newUnavailable = fields.is_available?.to === false;

                const matTh = el(doc, 'th', 'ui-col-data-name neg-compare-sticky-col', row.material_name ?? l.notSet);
                matTh.setAttribute('scope', 'row');
                const statusTd = el(doc, 'td', 'neg-compare-change-badge');
                const changePill = el(doc, 'span', 'neg-compare-change-pill', formatChangeLabel({ change: row.change }, l));
                changePill.setAttribute('data-change', String(row.change || 'same'));
                statusTd.append(changePill);

                const qtyOld = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-group-start', formatDisplayValue(fields.qty?.from, { unavailable: oldUnavailable, numeric: true, decimals: 0, labels: l }));
                const qtyNew = el(doc, 'td', 'tw:text-right ui-tabular-nums', formatDisplayValue(fields.qty?.to, { unavailable: newUnavailable, numeric: true, decimals: 0, labels: l }));
                const qtyDelta = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-delta', formatChangeLabel(fields.qty, l));
                qtyDelta.setAttribute('data-compare-delta', 'qty');

                const priceOld = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-group-start', formatDisplayValue(fields.price_per_kg?.from, { unavailable: oldUnavailable, numeric: true, decimals: 4, labels: l }));
                const priceNew = el(doc, 'td', 'tw:text-right ui-tabular-nums', formatDisplayValue(fields.price_per_kg?.to, { unavailable: newUnavailable, numeric: true, decimals: 4, labels: l }));
                const priceDelta = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-delta', formatChangeLabel(fields.price_per_kg, l));
                priceDelta.setAttribute('data-compare-delta', 'price_per_kg');

                const amtOld = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-group-start', formatDisplayValue(fields.amount?.from, { unavailable: oldUnavailable, numeric: true, decimals: 2, currency: fromCurr, labels: l }));
                const amtNew = el(doc, 'td', 'tw:text-right ui-tabular-nums', formatDisplayValue(fields.amount?.to, { unavailable: newUnavailable, numeric: true, decimals: 2, currency: toCurr, labels: l }));
                const amtDelta = el(doc, 'td', 'tw:text-right ui-tabular-nums neg-compare-delta', formatChangeLabel(fields.amount, l));
                amtDelta.setAttribute('data-compare-delta', 'amount');

                tr.append(matTh, statusTd, qtyOld, qtyNew, qtyDelta, priceOld, priceNew, priceDelta, amtOld, amtNew, amtDelta);
                lBody.append(tr);
            }
        }
        linesTable.append(lHead, lBody);
        linesScroll.append(linesTable);
        linesSection.append(linesHeading, linesScroll);
        resultsContainer.append(linesSection);
    };

    const fetchComparison = async (fromNum, toNum) => {
        if (destroyed || !compareUrl || !fromNum || !toNum) return null;
        activeAbort?.abort();
        const abort = new AbortController();
        activeAbort = abort;
        const seq = ++compareSeq;

        selectedFrom = Number(fromNum);
        selectedTo = Number(toNum);
        fromSelect.value = String(selectedFrom);
        toSelect.value = String(selectedTo);
        updateBaselineVisibility();

        statusLine.textContent = l.loading;
        statusLine.hidden = false;

        try {
            const url = new URL(compareUrl, doc.baseURI || 'http://localhost/');
            url.searchParams.set('from', String(selectedFrom));
            url.searchParams.set('to', String(selectedTo));
            const res = await fetchImpl(url.toString(), {
                method: 'GET',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: abort.signal,
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const diff = await res.json();
            if (destroyed || seq !== compareSeq) return null;
            lastDiff = diff;
            statusLine.hidden = true;
            renderDiff(diff);
            return diff;
        } catch (err) {
            if (err?.name === 'AbortError' || destroyed) return null;
            statusLine.textContent = l.error;
            statusLine.hidden = false;
            return null;
        }
    };

    const refreshVersions = async () => {
        if (destroyed || !versionsUrl) {
            renderVersionOptions();
            return versions;
        }

        const collected = new Map();
        for (const existing of versions) {
            collected.set(Number(existing.offer_version), existing);
        }

        let cursor = 0;
        let hasMore = false;
        let guard = 0;
        try {
            do {
                const url = new URL(versionsUrl, doc.baseURI || 'http://localhost/');
                if (cursor > 0) url.searchParams.set('cursor', String(cursor));
                const res = await fetchImpl(url.toString(), {
                    method: 'GET',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) break;
                const payload = await res.json();
                const batch = Array.isArray(payload?.versions) ? payload.versions : [];
                for (const item of batch) {
                    const prev = collected.get(Number(item.offer_version)) || {};
                    collected.set(Number(item.offer_version), { ...prev, ...item });
                }
                const nextCursor = Number(payload?.next_cursor ?? 0);
                hasMore = Boolean(payload?.has_more) && nextCursor > cursor;
                cursor = nextCursor;
                guard += 1;
            } while (hasMore && guard < 100 && !destroyed);
        } catch {
            // Keep SSR versions intact on transient network failure.
        }

        versions = [...collected.values()].sort((a, b) => Number(a.offer_version) - Number(b.offer_version));
        renderVersionOptions();
        return versions;
    };

    const onFromChange = () => {
        selectedFrom = Number(fromSelect.value);
        void fetchComparison(selectedFrom, selectedTo);
    };
    const onToChange = () => {
        selectedTo = Number(toSelect.value);
        void fetchComparison(selectedFrom, selectedTo);
    };
    const onOnlyChangedToggle = () => {
        onlyChanged = Boolean(onlyChangedBox.checked);
        if (lastDiff) renderDiff(lastDiff);
    };

    fromSelect.addEventListener('change', onFromChange);
    toSelect.addEventListener('change', onToChange);
    onlyChangedBox.addEventListener('change', onOnlyChangedToggle);

    renderVersionOptions();

    return Object.freeze({
        refreshVersions,
        openComparison: (fromNum, toNum) => fetchComparison(fromNum ?? selectedFrom, toNum ?? selectedTo),
        getVersions: () => versions.map((v) => ({ ...v })),
        destroy() {
            destroyed = true;
            activeAbort?.abort();
            fromSelect.removeEventListener('change', onFromChange);
            toSelect.removeEventListener('change', onToChange);
            onlyChangedBox.removeEventListener('change', onOnlyChangedToggle);
        },
    });
}


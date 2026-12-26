import { formatIdrCents, parseDecimalToCents, OPTIONAL_SUPPORTING_TYPES, requiresSupportingAttachment } from './payment-voucher-form.js';
import { readAlpineConfig } from './alpine/config-reader.js';

export const ENTERTAINMENT_TYPE = 'Entertainment Sales';
export const ADVANCE_TYPE = 'Advance Payment';
export const UPD_TYPES = ['UPD Employee', 'UPD Sales'];
export const UPD_CLAIM_SUGGESTIONS = ['BENSIN', 'TOL', 'PARKIR', 'MAKAN', 'PENGINAPAN', 'TRANSPORTASI'];
// Types whose voucher is issued at submission (Entertainment Sales, Advance Payment, UPD Employee, UPD Sales).
export const IMMEDIATE_TYPES = [ENTERTAINMENT_TYPE, ADVANCE_TYPE, ...UPD_TYPES];
export { OPTIONAL_SUPPORTING_TYPES, requiresSupportingAttachment };

const RELATION_FIELDS = ['name', 'position', 'company', 'business_type'];

const filled = (value) => (typeof value === 'string' ? value.trim() !== '' : value !== null && value !== undefined);

let nextItemUid = 1;

export function emptyRelation() {
    return Object.fromEntries(RELATION_FIELDS.map((key) => [key, '']));
}

export function emptyEntertainmentItem(seed = {}) {
    const rawRelations = Array.isArray(seed.relations) && seed.relations.length > 0
        ? seed.relations.map((row) => ({ ...emptyRelation(), ...(row || {}) }))
        : [emptyRelation()];

    const parsedPerson = Number.parseInt(String(seed.total_person ?? ''), 10);
    const totalPerson = Number.isFinite(parsedPerson) && parsedPerson >= 1
        ? String(parsedPerson)
        : String(Math.max(1, rawRelations.length));

    return {
        _uid: nextItemUid++,
        given_on: String(seed.given_on ?? ''),
        type: String(seed.type ?? ''),
        type_note: String(seed.type_note ?? ''),
        venue_name: String(seed.venue_name ?? ''),
        venue_address: String(seed.venue_address ?? ''),
        amount: String(seed.amount ?? ''),
        total_person: totalPerson,
        relations: rawRelations,
        _searchQuery: '',
        _searchOpen: false,
        _searchLoading: false,
        _searchResults: [],
        _searchHighlighted: -1,
    };
}

export function emptyUpdItem(seed = {}) {
    return {
        _uid: nextItemUid++,
        item_date: String(seed.item_date ?? ''),
        claim_description: String(seed.claim_description ?? ''),
        destination: String(seed.destination ?? ''),
        eligibility_code: String(seed.eligibility_code || 'E').toUpperCase() === 'NE' ? 'NE' : 'E',
        km_over_60: String(seed.km_over_60 ?? ''),
        km_before: seed.km_before !== null && seed.km_before !== undefined ? String(seed.km_before) : '',
        km_after: seed.km_after !== null && seed.km_after !== undefined ? String(seed.km_after) : '',
        km_net: seed.km_net !== null && seed.km_net !== undefined ? String(seed.km_net) : '',
        amount: String(seed.amount ?? ''),
    };
}

function parseKmHundredths(value) {
    if (value === null || value === undefined) {
        return null;
    }
    const raw = String(value).trim();
    if (raw === '' || !/^\d{1,8}(?:\.\d{1,2})?$/.test(raw)) {
        return null;
    }
    const [wholePart, fracPart = ''] = raw.split('.');
    const paddedFrac = `${fracPart}00`.slice(0, 2);
    const whole = Number.parseInt(wholePart, 10);
    const frac = Number.parseInt(paddedFrac, 10);
    if (!Number.isSafeInteger(whole) || !Number.isSafeInteger(frac)) {
        return null;
    }

    return whole * 100 + frac;
}

export function computeUpdKmSummary(row = {}) {
    const before = parseKmHundredths(row?.km_before);
    const after = parseKmHundredths(row?.km_after);
    if (before === null || after === null) {
        return { invalidOrder: false, text: '' };
    }
    if (after < before) {
        return { invalidOrder: true, text: '' };
    }
    const diff = after - before;
    const whole = Math.floor(diff / 100);
    const frac = String(diff % 100).padStart(2, '0');

    return { invalidOrder: false, text: `${whole}.${frac}` };
}

/**
 * Sum all UPD line item amounts into exact integer cents.
 *
 * @param {Array<{amount?: string|number}>} items
 * @returns {number}
 */
export function sumUpdCents(items) {
    if (!Array.isArray(items) || items.length === 0) {
        return 0;
    }

    return items.reduce((sum, item) => sum + parseDecimalToCents(item?.amount), 0);
}

/**
 * Sum all entertainment event amounts into exact integer cents.
 *
 * @param {Array<{amount?: string|number}>} items
 * @returns {number}
 */
export function sumEntertainmentCents(items) {
    if (!Array.isArray(items) || items.length === 0) {
        return 0;
    }

    return items.reduce((sum, item) => sum + parseDecimalToCents(item?.amount), 0);
}

/**
 * Convert integer cents to a plain 2-decimal string suitable for numeric inputs (e.g. "1080400.00").
 *
 * @param {number} cents
 * @returns {string}
 */
export function centsToDecimalString(cents) {
    if (!Number.isFinite(cents) || cents <= 0) {
        return '';
    }
    const whole = Math.floor(Math.trunc(cents) / 100);
    const frac = String(Math.trunc(cents) % 100).padStart(2, '0');

    return `${whole}.${frac}`;
}

/**
 * Live completeness across all ten daftar nominatif SE-27/PJ.22/1986 columns.
 * Supports both multi-event `{ items, other_type }` and legacy single-event shape.
 * Server validation remains authoritative.
 *
 * @param {Record<string, any>} values
 */
export function nominativeCompleteness(values = {}) {
    const otherType = String(values.other_type ?? 'other');
    const eventItems = Array.isArray(values.items)
        ? values.items
        : [{
            given_on: values.given_on,
            venue_name: values.venue_name,
            venue_address: values.venue_address,
            type: values.type,
            type_note: values.type_note,
            amount: values.value ?? values.amount,
            total_person: values.total_person ?? Math.max(1, Array.isArray(values.relations) ? values.relations.length : 1),
            relations: values.relations,
        }];

    const hasItems = eventItems.length > 0;
    const everyItem = (predicate) => hasItems && eventItems.every((item) => predicate(item || {}));
    const everyRelationField = (field) => everyItem((item) => {
        const rows = Array.isArray(item.relations) ? item.relations : [];

        return rows.length > 0 && rows.every((row) => filled(row?.[field]));
    });

    const items = {
        given_on: everyItem((item) => filled(item.given_on)),
        venue: everyItem((item) => filled(item.venue_name)),
        address: everyItem((item) => filled(item.venue_address)),
        type: everyItem((item) => filled(item.type) && (item.type !== otherType || filled(item.type_note))),
        value: everyItem((item) => parseDecimalToCents(item.amount) > 0),
        total_person: everyItem((item) => {
            const totalPerson = Number.parseInt(String(item.total_person ?? ''), 10);
            const relCount = Array.isArray(item.relations) ? item.relations.length : 0;

            return Number.isFinite(totalPerson) && totalPerson >= Math.max(1, relCount);
        }),
        relation: everyRelationField('name'),
        position: everyRelationField('position'),
        company: everyRelationField('company'),
        business_type: everyRelationField('business_type'),
    };

    const filledCount = Object.values(items).filter(Boolean).length;

    return { items, filledCount, total: Object.keys(items).length };
}

/**
 * Outcome derived from the realization (decision K2). Empty input means "not yet known".
 *
 * @param {number} advanceCents
 * @param {string} realizationText
 */
export function settlementOutcome(advanceCents, realizationText) {
    const raw = String(realizationText ?? '').trim();
    if (raw === '' || !/^\d+(?:\.\d{1,2})?$/.test(raw)) {
        return { outcome: null, differenceCents: 0 };
    }
    const cents = parseDecimalToCents(raw);
    if (cents < advanceCents) return { outcome: 'REFUND', differenceCents: advanceCents - cents };
    if (cents > advanceCents) return { outcome: 'SHORTFALL', differenceCents: cents - advanceCents };

    return { outcome: 'BALANCED', differenceCents: 0 };
}

/**
 * Rewrite template placeholder IDs inside a dynamically rendered repeater card
 * so every input, label, and ARIA control reference stays globally unique.
 *
 * @param {HTMLElement|null} rootEl
 * @param {string} fromPrefix
 * @param {string} toPrefix
 */
export function stampRepeaterIds(rootEl, fromPrefix, toPrefix) {
    if (!rootEl || !fromPrefix || !toPrefix || fromPrefix === toPrefix) {
        return;
    }

    const attrs = ['id', 'for', 'aria-controls', 'aria-labelledby', 'aria-describedby'];
    const selector = attrs.map((attr) => `[${attr}]`).join(',');
    const nodes = [rootEl, ...rootEl.querySelectorAll(selector)];

    nodes.forEach((node) => {
        attrs.forEach((attr) => {
            const current = node.getAttribute?.(attr);
            if (current && current.includes(fromPrefix)) {
                node.setAttribute(attr, current.split(fromPrefix).join(toPrefix));
            }
        });
    });
}

function hydrateInitialItems(config) {
    if (Array.isArray(config.items) && config.items.length > 0) {
        return config.items.map((item) => emptyEntertainmentItem(item));
    }

    if (config.entertainment || (Array.isArray(config.relations) && config.relations.length > 0)) {
        const legacy = config.entertainment || {};

        return [emptyEntertainmentItem({
            ...legacy,
            relations: Array.isArray(config.relations) ? config.relations : [],
        })];
    }

    return [emptyEntertainmentItem()];
}

/** Multi-event + nested relation editor shared by claim, payment voucher, and settlement forms. */
function entertainmentItemsEditor(config) {
    const searchTimers = new Map();
    const searchControllers = new Map();

    return {
        items: hydrateInitialItems(config),
        maxItems: Number(config.maxItems) || 25,
        maxRelations: Number(config.maxRelations) || 20,
        otherType: String(config.otherType || 'other'),
        relationSearchUrl: String(config.relationSearchUrl || ''),
        relationAllowCustom: Boolean(config.relationAllowCustom),
        labels: config.labels || {},
        announcement: '',

        get relations() {
            return this.items[0]?.relations ?? [];
        },

        set relations(rows) {
            if (!this.items[0]) {
                this.items.push(emptyEntertainmentItem({ relations: rows }));
            } else {
                this.items[0].relations = rows;
            }
        },

        get totalAmountCents() {
            return sumEntertainmentCents(this.items);
        },

        get totalAmountDecimal() {
            return centsToDecimalString(this.totalAmountCents);
        },

        get formattedTotalAmount() {
            return `Rp ${formatIdrCents(this.totalAmountCents)}`;
        },

        get totalRelationsCount() {
            return this.items.reduce((sum, item) => sum + (Array.isArray(item.relations) ? item.relations.length : 0), 0);
        },

        addItem() {
            if (this.items.length >= this.maxItems) return;
            this.items.push(emptyEntertainmentItem());
            const index = this.items.length - 1;
            this.announce(this.labels.eventAdded, index + 1);
            this.$nextTick?.(() => {
                const card = this.$root?.querySelector?.(`[data-entertainment-item="${index}"]`);
                const focusTarget = card?.querySelector?.('[data-calendar-trigger], input:not([type="hidden"]), select');
                focusTarget?.focus?.();
            });
            this.refresh?.();
        },

        removeItem(itemIdx) {
            globalThis.window?.AdasiCalendar?.closeActive?.();
            if (this.items.length <= 1) {
                this.items[0] = emptyEntertainmentItem();
            } else {
                this.items.splice(itemIdx, 1);
            }
            this.announce(this.labels.eventRemoved, itemIdx + 1);
            this.$nextTick?.(() => {
                const targetIdx = Math.min(itemIdx, this.items.length - 1);
                const card = this.$root?.querySelector?.(`[data-entertainment-item="${targetIdx}"]`);
                (card?.querySelector?.('input:not([type="hidden"]), select') || this.$root?.querySelector?.('[data-entertainment-item-add]'))?.focus?.();
            });
            this.refresh?.();
        },

        addRelation(itemIdxOrPrefill = 0, maybePrefill = null) {
            let itemIdx = 0;
            let prefill = null;
            if (typeof itemIdxOrPrefill === 'number') {
                itemIdx = itemIdxOrPrefill;
                prefill = maybePrefill;
            } else if (itemIdxOrPrefill && typeof itemIdxOrPrefill === 'object') {
                prefill = itemIdxOrPrefill;
            }

            const item = this.items[itemIdx];
            if (!item || item.relations.length >= this.maxRelations) return;

            const blankIndex = prefill
                ? item.relations.findIndex((row) => RELATION_FIELDS.every((key) => !filled(row[key])))
                : -1;

            if (blankIndex >= 0) {
                item.relations[blankIndex] = { ...emptyRelation(), ...prefill };
            } else {
                item.relations.push({ ...emptyRelation(), ...(prefill || {}) });
            }

            // Keep total_person at least equal to relation count (never decrease a higher user-entered total).
            const currentTotal = Number.parseInt(String(item.total_person ?? '0'), 10);
            if (!Number.isFinite(currentTotal) || currentTotal < item.relations.length) {
                item.total_person = String(item.relations.length);
            }

            const relIndex = blankIndex >= 0 ? blankIndex : item.relations.length - 1;
            this.announce(this.labels.relationAdded, relIndex + 1);
            this.$nextTick?.(() => {
                const card = this.$root?.querySelector?.(`[data-entertainment-item="${itemIdx}"]`);
                if (card) {
                    globalThis.window?.AdasiFormA11y?.syncContainer?.(card);
                }
                card?.querySelector?.(`[data-relation-row="${relIndex}"] input`)?.focus?.();
            });
            this.refresh?.();
        },

        removeRelation(itemIdxOrRelIdx, maybeRelIdx) {
            const itemIdx = typeof maybeRelIdx === 'number' ? itemIdxOrRelIdx : 0;
            const relIdx = typeof maybeRelIdx === 'number' ? maybeRelIdx : itemIdxOrRelIdx;
            const item = this.items[itemIdx];
            if (!item) return;

            if (item.relations.length <= 1) {
                item.relations[0] = emptyRelation();
            } else {
                item.relations.splice(relIdx, 1);
            }
            this.announce(this.labels.relationRemoved, relIdx + 1);
            this.$nextTick?.(() => {
                const nextRel = Math.min(relIdx, item.relations.length - 1);
                const next = this.$root?.querySelector?.(`[data-entertainment-item="${itemIdx}"] [data-relation-row="${nextRel}"] input`);
                (next || this.$root?.querySelector?.(`[data-entertainment-item="${itemIdx}"] [data-relation-add]`))?.focus?.();
            });
            this.refresh?.();
        },

        /** Legacy & select-based suggestion handler (supports pickSuggestion(event) and pickSuggestion(itemIdx, event)). */
        pickSuggestion(itemIdxOrEvent, maybeEvent) {
            const itemIdx = typeof itemIdxOrEvent === 'number' ? itemIdxOrEvent : 0;
            const event = typeof itemIdxOrEvent === 'number' ? maybeEvent : itemIdxOrEvent;
            const value = String(event?.target?.value ?? '').trim();
            if (!value) return;
            const data = event.target.selectedOptions?.[0]?.dataset || {};
            if (filled(data.name) || filled(data.company)) {
                this.addRelation(itemIdx, {
                    name: data.name || '',
                    position: data.position || '',
                    company: data.company || '',
                    business_type: data.businessType || '',
                });
            } else {
                this.addRelation(itemIdx, { name: value, position: '', company: '', business_type: '' });
            }
            event.target.value = '';
        },

        openRelationSearch(itemIdx) {
            const item = this.items[itemIdx];
            if (!item || !this.relationSearchUrl) return;
            item._searchOpen = true;
            const term = String(item._searchQuery || '').trim();
            if (term.length >= 2 || this.relationAllowCustom) {
                this.scheduleRelationSearch(itemIdx);
            }
        },

        scheduleRelationSearch(itemIdx) {
            const item = this.items[itemIdx];
            if (!item || !this.relationSearchUrl) return;

            const uid = item._uid;
            if (searchTimers.has(uid)) {
                clearTimeout(searchTimers.get(uid));
            }

            const term = String(item._searchQuery || '').trim();
            if (term.length < 2 && !this.relationAllowCustom) {
                item._searchResults = [];
                item._searchLoading = false;
                item._searchHighlighted = -1;
                return;
            }

            item._searchOpen = true;
            item._searchLoading = true;

            const timer = setTimeout(async () => {
                searchTimers.delete(uid);
                searchControllers.get(uid)?.abort?.();
                const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
                if (controller) {
                    searchControllers.set(uid, controller);
                }

                try {
                    const url = new URL(this.relationSearchUrl, window.location.origin);
                    url.searchParams.set('q', term);
                    const response = await fetch(url.toString(), {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                        signal: controller?.signal,
                    });
                    if (!response.ok) {
                        item._searchResults = [];
                    } else {
                        const json = await response.json();
                        item._searchResults = Array.isArray(json?.data) ? json.data : [];
                        item._searchHighlighted = item._searchResults.length > 0 ? 0 : -1;
                    }
                } catch (err) {
                    if (err?.name !== 'AbortError') {
                        item._searchResults = [];
                    }
                } finally {
                    item._searchLoading = false;
                }
            }, 220);

            searchTimers.set(uid, timer);
        },

        selectRelationOption(itemIdx, option) {
            const item = this.items[itemIdx];
            if (!item || !option) return;
            const data = option.dataset || {};
            if (filled(data.name) || filled(data.company)) {
                this.addRelation(itemIdx, {
                    name: data.name || '',
                    position: data.position || '',
                    company: data.company || '',
                    business_type: data.businessType || data.business_type || '',
                });
            } else if (filled(option.label)) {
                this.addRelation(itemIdx, { name: String(option.label), position: '', company: '', business_type: '' });
            }
            item._searchQuery = '';
            item._searchOpen = false;
            item._searchResults = [];
            item._searchHighlighted = -1;
        },

        useCustomRelationSearch(itemIdx) {
            const item = this.items[itemIdx];
            if (!item) return;
            const value = String(item._searchQuery || '').trim();
            if (!value) return;
            this.addRelation(itemIdx, { name: value, position: '', company: '', business_type: '' });
            item._searchQuery = '';
            item._searchOpen = false;
            item._searchResults = [];
            item._searchHighlighted = -1;
        },

        navigateRelationSearch(itemIdx, delta) {
            const item = this.items[itemIdx];
            if (!item) return;
            const count = item._searchResults.length;
            if (count === 0) return;
            item._searchOpen = true;
            const next = item._searchHighlighted + delta;
            item._searchHighlighted = next < 0 ? count - 1 : (next >= count ? 0 : next);
        },

        confirmRelationSearch(itemIdx, event = null) {
            if (event && (event.isComposing || event.keyCode === 229)) {
                return;
            }
            const item = this.items[itemIdx];
            if (!item) return;
            const hasSelection = item._searchHighlighted >= 0 && item._searchResults[item._searchHighlighted];
            const canCustom = this.relationAllowCustom && filled(item._searchQuery);
            if (!hasSelection && !canCustom) {
                return;
            }
            event?.preventDefault?.();
            if (hasSelection) {
                this.selectRelationOption(itemIdx, item._searchResults[item._searchHighlighted]);
            } else {
                this.useCustomRelationSearch(itemIdx);
            }
        },

        closeRelationSearch(itemIdx) {
            const item = this.items[itemIdx];
            if (!item) return;
            item._searchOpen = false;
            item._searchHighlighted = -1;
        },

        initEventCard(cardEl, item, idPrefix) {
            if (!cardEl || !item) return;
            stampRepeaterIds(cardEl, `${idPrefix}-tpl`, `${idPrefix}-${item._uid}`);
            const nativeDate = cardEl.querySelector('[data-calendar-native-input]');
            if (nativeDate) {
                nativeDate.value = item.given_on || '';
            }
            globalThis.window?.AdasiCalendar?.initialize?.(cardEl);
            globalThis.window?.AdasiFormA11y?.syncContainer?.(cardEl);
        },

        initEventCardFromEl(cardEl, item) {
            const prefix = cardEl?.dataset?.idPrefix || 'ent';
            this.$nextTick?.(() => this.initEventCard(cardEl, item, prefix));
        },

        eventHeadingText(itemIdx) {
            const idx = itemIdx + 1;
            return this.labels.eventHeading
                ? String(this.labels.eventHeading).replace(':index', idx)
                : `Kegiatan #${idx}`;
        },

        removeEventAriaLabel(itemIdx) {
            const idx = itemIdx + 1;
            return String(this.labels.removeEvent || 'Hapus kegiatan #:index').replace(':index', idx);
        },

        get summaryCountText() {
            return `(${this.items.length} ${this.labels.eventsUnit || ''} · ${this.totalRelationsCount} ${this.labels.relationsUnit || ''})`;
        },

        get canRemoveItem() {
            return this.items.length > 1;
        },

        get addItemDisabled() {
            return this.items.length >= this.maxItems;
        },

        hasItemAmount(item) {
            return item?.amount !== '';
        },

        formattedItemAmount(item) {
            return `Rp ${item?.amount ?? ''}`;
        },

        isOtherEntertainmentType(item) {
            return item?.type === this.otherType;
        },

        isNotOtherEntertainmentType(item) {
            return item?.type !== this.otherType;
        },

        isMealType(item) {
            return item?.type === 'meal';
        },

        itemFieldId(prefix, item, suffix) {
            return `${prefix}-${item?._uid}-${suffix}`;
        },

        itemFieldName(itemIdx, field) {
            return `entertainment_items[${itemIdx}][${field}]`;
        },

        relationFieldName(itemIdx, relIdx, field) {
            return `entertainment_items[${itemIdx}][relations][${relIdx}][${field}]`;
        },

        relationAriaLabel(fieldLabel, relIdx) {
            return String(this.labels.rowLabel || ':field (baris :row)')
                .replace(':field', fieldLabel)
                .replace(':row', relIdx + 1);
        },

        removeRelationAriaLabel(relIdx) {
            return String(this.labels.removeRelation || 'Hapus baris :row').replace(':row', relIdx + 1);
        },

        itemMinTotalPerson(item) {
            return Math.max(1, Array.isArray(item?.relations) ? item.relations.length : 0);
        },

        itemAddRelationDisabled(item) {
            return (Array.isArray(item?.relations) ? item.relations.length : 0) >= this.maxRelations;
        },

        itemSearchExpanded(item) {
            return item?._searchOpen ? 'true' : 'false';
        },

        itemActiveDescendant(prefix, item) {
            return item?._searchOpen && item?._searchHighlighted >= 0
                ? `${prefix}-${item._uid}-rel-opt-${item._searchHighlighted}`
                : null;
        },

        itemSearchBoxVisible(item) {
            return Boolean(
                item?._searchOpen
                && (item._searchLoading || (item._searchResults?.length > 0) || (this.relationAllowCustom && String(item._searchQuery || '').trim().length > 0))
            );
        },

        itemCustomOptionVisible(item) {
            return Boolean(this.relationAllowCustom && String(item?._searchQuery || '').trim().length > 0);
        },

        itemTrimmedQuery(item) {
            return String(item?._searchQuery || '').trim();
        },

        itemOptId(prefix, item, optIdx) {
            return `${prefix}-${item?._uid}-rel-opt-${optIdx}`;
        },

        itemOptSelected(item, optIdx) {
            return item?._searchHighlighted === optIdx ? 'true' : 'false';
        },

        itemOptClass(item, optIdx) {
            return item?._searchHighlighted === optIdx
                ? 'tw:bg-primary-container tw:text-on-primary-container'
                : 'tw:bg-transparent tw:text-on-surface tw:hover:bg-surface-container-high';
        },

        handleRelationSearchInput(itemIdx, event) {
            this.scheduleRelationSearch(itemIdx);
        },

        handleRelationSearchChange(event) {
            if (event?.target?.name === 'relation_lookup') {
                this.pickSuggestion(event);
                return;
            }
            this.refresh?.();
        },

        get completenessCountText() {
            return String(this.labels.completenessCount || '')
                .replace(':filled', String(this.completeness?.filledCount ?? 0))
                .replace(':total', String(this.completeness?.total ?? 10));
        },

        isCompletenessFilled(column) {
            return Boolean(this.completeness?.items?.[column]);
        },

        isCompletenessMissing(column) {
            return !this.completeness?.items?.[column];
        },

        emitTotalChange() {
            if (typeof CustomEvent === 'undefined' || !this.$el?.dispatchEvent) return;
            this.$el.dispatchEvent(new CustomEvent('adasi:entertainment-total-change', {
                bubbles: true,
                detail: {
                    totalCents: this.totalAmountCents,
                    totalDecimal: this.totalAmountDecimal,
                },
            }));
        },

        announce(template, row) {
            this.announcement = String(template || '').replace(':row', String(row));
        },
    };
}

function mergeDescriptors(...sources) {
    const target = {};
    for (const source of sources) {
        Object.defineProperties(target, Object.getOwnPropertyDescriptors(source));
    }

    return target;
}

function hydrateInitialUpdItems(config) {
    if (Array.isArray(config.updItems) && config.updItems.length > 0) {
        return config.updItems.map((item) => emptyUpdItem(item));
    }

    return [emptyUpdItem({ item_date: config.defaultDate || '' })];
}

function updItemsEditor(config) {
    const initialPeriod = String(config.updPeriod || '').trim();
    const match = /^(\d{4})-(0[1-9]|1[0-2])$/.exec(initialPeriod);
    const fallbackDate = String(config.defaultDate || '');
    const fallbackMatch = /^(\d{4})-(0[1-9]|1[0-2])/.exec(fallbackDate);

    return {
        updItems: hydrateInitialUpdItems(config),
        maxUpdItems: Number(config.maxUpdItems) || 50,
        updSuggestions: Array.isArray(config.updSuggestions) && config.updSuggestions.length > 0
            ? config.updSuggestions.map(String)
            : [...UPD_CLAIM_SUGGESTIONS],
        updSuggestOpen: false,
        updSuggestRowUid: null,
        updSuggestActiveIdx: -1,
        updSuggestShowAll: false,
        updPeriodYear: match ? match[1] : (fallbackMatch ? fallbackMatch[1] : String(new Date().getFullYear())),
        updPeriodMonth: match ? match[2] : (fallbackMatch ? fallbackMatch[2] : String(new Date().getMonth() + 1).padStart(2, '0')),
        updNpk: String(config.updNpk ?? ''),

        get updPeriod() {
            return `${this.updPeriodYear}-${this.updPeriodMonth}`;
        },

        get updActiveSuggestRow() {
            if (this.updSuggestRowUid === null) return null;
            return this.updItems.find((row) => row._uid === this.updSuggestRowUid) ?? null;
        },

        get filteredUpdSuggestions() {
            const row = this.updActiveSuggestRow;
            if (!row) return [];
            if (this.updSuggestShowAll) return this.updSuggestions;
            const query = String(row.claim_description ?? '').trim().toLocaleLowerCase();
            if (query === '') {
                return this.updSuggestions;
            }
            return this.updSuggestions.filter((opt) => opt.toLocaleLowerCase().includes(query));
        },

        positionUpdSuggestPopover(popover, anchorEl) {
            if (!popover || !anchorEl) return;
            const supportsAnchor = Boolean(globalThis.CSS?.supports?.('position-area', 'block-end'));
            if (supportsAnchor) {
                popover.style.removeProperty('position');
                popover.style.removeProperty('left');
                popover.style.removeProperty('top');
                popover.style.removeProperty('width');
                return;
            }
            const rect = anchorEl.getBoundingClientRect();
            const gap = 4;
            const menuHeight = Math.min(popover.scrollHeight || 240, 288);
            const spaceBelow = (globalThis.window?.innerHeight ?? 800) - rect.bottom;
            const flipUp = spaceBelow < menuHeight + gap && rect.top > menuHeight + gap;
            popover.style.position = 'fixed';
            popover.style.left = `${Math.max(8, rect.left)}px`;
            popover.style.width = `${rect.width}px`;
            popover.style.top = `${flipUp ? Math.max(8, rect.top - menuHeight - gap) : rect.bottom + gap}px`;
        },

        openUpdSuggestions(row, anchorEl, { showAll = false } = {}) {
            if (!row) return;
            this.updSuggestRowUid = row._uid;
            this.updSuggestShowAll = showAll;
            const matches = this.filteredUpdSuggestions;
            if (matches.length === 0) {
                this.closeUpdSuggestions();
                return;
            }
            this.updSuggestOpen = true;
            this.updSuggestActiveIdx = -1;
            const syncPopover = () => {
                const popover = this.$root?.querySelector?.('[data-upd-suggest-popover]');
                if (!popover) return;
                if (typeof popover.showPopover === 'function') {
                    try {
                        if (!popover.matches?.(':popover-open')) {
                            popover.showPopover();
                        }
                    } catch {
                        popover.classList?.add('is-open');
                    }
                } else {
                    popover.classList?.add('is-open');
                }
                this.positionUpdSuggestPopover(popover, anchorEl);
            };
            if (typeof this.$nextTick === 'function') {
                this.$nextTick(syncPopover);
            } else {
                syncPopover();
            }
        },

        toggleUpdSuggestions(row, inputEl, anchorEl) {
            if (!row) return;
            if (this.updSuggestOpen && this.updSuggestRowUid === row._uid) {
                this.closeUpdSuggestions();
                return;
            }
            inputEl?.focus?.();
            this.openUpdSuggestions(row, anchorEl || inputEl, { showAll: true });
        },

        onUpdClaimInput(row, anchorEl) {
            this.openUpdSuggestions(row, anchorEl, { showAll: false });
        },

        closeUpdSuggestions() {
            this.updSuggestOpen = false;
            this.updSuggestActiveIdx = -1;
            const popover = this.$root?.querySelector?.('[data-upd-suggest-popover]');
            if (!popover) return;
            popover.classList?.remove('is-open');
            if (typeof popover.hidePopover === 'function') {
                try {
                    if (popover.matches?.(':popover-open')) {
                        popover.hidePopover();
                    }
                } catch {
                    // Ignore when popover is already closed or disconnected.
                }
            }
        },

        navigateUpdSuggestions(row, anchorEl, delta) {
            if (!row) return;
            if (!this.updSuggestOpen || this.updSuggestRowUid !== row._uid) {
                this.openUpdSuggestions(row, anchorEl, { showAll: true });
                const len = this.filteredUpdSuggestions.length;
                if (len > 0) {
                    this.updSuggestActiveIdx = delta > 0 ? 0 : len - 1;
                }
                return;
            }
            const len = this.filteredUpdSuggestions.length;
            if (len === 0) return;
            this.updSuggestActiveIdx = this.updSuggestActiveIdx < 0
                ? (delta > 0 ? 0 : len - 1)
                : (this.updSuggestActiveIdx + delta + len) % len;
            this.$nextTick?.(() => {
                const popover = this.$root?.querySelector?.('[data-upd-suggest-popover]');
                popover?.querySelectorAll?.('[role="option"]')?.[this.updSuggestActiveIdx]?.scrollIntoView?.({ block: 'nearest' });
            });
        },

        onUpdClaimEnter(row, event) {
            if (event?.isComposing || event?.keyCode === 229) return;
            if (!this.updSuggestOpen || this.updSuggestRowUid !== row?._uid || this.updSuggestActiveIdx < 0) return;
            const option = this.filteredUpdSuggestions[this.updSuggestActiveIdx];
            if (option !== undefined) {
                event?.preventDefault?.();
                this.selectUpdSuggestion(option);
            }
        },

        selectUpdSuggestion(option) {
            const row = this.updActiveSuggestRow;
            if (!row) return;
            row.claim_description = String(option);
            this.closeUpdSuggestions();
            this.refresh?.();
        },

        get updTotalCents() {
            return sumUpdCents(this.updItems);
        },

        get updTotalDecimal() {
            return centsToDecimalString(this.updTotalCents);
        },

        get formattedUpdTotal() {
            return `Rp ${formatIdrCents(this.updTotalCents)}`;
        },

        addUpdItem() {
            if (this.updItems.length >= this.maxUpdItems) return;
            const lastDate = this.updItems[this.updItems.length - 1]?.item_date || config.defaultDate || '';
            this.updItems.push(emptyUpdItem({ item_date: lastDate }));
            const index = this.updItems.length - 1;
            this.announce(this.labels.updRowAdded, index + 1);
            this.$nextTick?.(() => {
                const scrollRegion = this.$root?.querySelector?.('[data-upd-scroll-region]');
                const isScrollable = Boolean(
                    scrollRegion
                    && typeof scrollRegion.scrollTo === 'function'
                    && scrollRegion.scrollHeight > scrollRegion.clientHeight
                );
                if (isScrollable) {
                    const reducedMotion = Boolean(
                        globalThis.window?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches
                    );
                    scrollRegion.scrollTo({
                        top: scrollRegion.scrollHeight,
                        behavior: reducedMotion ? 'auto' : 'smooth',
                    });
                }
                const row = this.$root?.querySelector?.(`[data-upd-row="${index}"]`);
                const focusTarget = row?.querySelector?.('[data-calendar-trigger], input:not([type="hidden"]), select');
                if (focusTarget?.focus) {
                    try {
                        focusTarget.focus({ preventScroll: isScrollable });
                    } catch {
                        focusTarget.focus();
                    }
                }
            });
            this.refresh?.();
        },

        removeUpdItem(rowIdx) {
            this.closeUpdSuggestions();
            globalThis.window?.AdasiCalendar?.closeActive?.();
            if (this.updItems.length <= 1) {
                this.updItems[0] = emptyUpdItem({ item_date: config.defaultDate || '' });
            } else {
                this.updItems.splice(rowIdx, 1);
            }
            this.announce(this.labels.updRowRemoved, rowIdx + 1);
            this.$nextTick?.(() => {
                const targetIdx = Math.min(rowIdx, this.updItems.length - 1);
                const row = this.$root?.querySelector?.(`[data-upd-row="${targetIdx}"]`);
                (row?.querySelector?.('input:not([type="hidden"]), select') || this.$root?.querySelector?.('[data-upd-row-add]'))?.focus?.();
            });
            this.refresh?.();
        },

        initUpdRow(rowEl, item, idPrefix) {
            if (!rowEl || !item) return;
            stampRepeaterIds(rowEl, `${idPrefix}-tpl`, `${idPrefix}-${item._uid}`);
            const nativeDate = rowEl.querySelector('[data-calendar-native-input]');
            if (nativeDate) {
                nativeDate.value = item.item_date || '';
            }
            globalThis.window?.AdasiCalendar?.initialize?.(rowEl);
            globalThis.window?.AdasiFormA11y?.syncContainer?.(rowEl);
        },

        initUpdRowFromEl(rowEl, item) {
            const prefix = rowEl?.dataset?.idPrefix || 'upd-row';
            this.$nextTick?.(() => this.initUpdRow(rowEl, item, prefix));
        },

        get updLineCountText() {
            const tpl = String(this.labels?.updLineCount || '(:count)');
            return `(${tpl.replace(':count', String(this.updItems.length))})`;
        },

        get updScrollTabIndex() {
            return this.updItems.length >= 3 ? '0' : null;
        },

        get updScrollClass() {
            return this.updItems.length >= 3
                ? 'ui-upd-lines-scroll--bounded tw:md:rounded-ui-md tw:md:border tw:md:border-outline-variant tw:md:bg-surface-low tw:md:p-3'
                : '';
        },

        get updCanScrollHint() {
            return this.updItems.length >= 3;
        },

        get updCanRemoveRow() {
            return this.updItems.length > 1;
        },

        get updAddDisabled() {
            return this.updItems.length >= this.maxUpdItems;
        },

        updRowHeadingText(rowIdx) {
            return String(this.labels?.updRowHeading || '#:index').replace(':index', String(rowIdx + 1));
        },

        updRemoveRowAriaLabel(rowIdx) {
            return String(this.labels?.updRemoveRow || 'Remove line :row').replace(':row', String(rowIdx + 1));
        },

        updHasRowAmount(row) {
            return row?.amount !== '';
        },

        updFormattedRowAmount(row) {
            return `Rp ${row?.amount ?? ''}`;
        },

        updRowFieldId(prefix, row, suffix) {
            return `${prefix}-${suffix}-${row?._uid}`;
        },

        updRowFieldName(rowIdx, field) {
            return `upd_items[${rowIdx}][${field}]`;
        },

        onUpdDateChange(row, event) {
            if (row) {
                row.item_date = String(event?.target?.value ?? '');
            }
            this.refresh?.();
        },

        handleUpdWindowPointerDown(event) {
            if (
                this.updSuggestOpen
                && !event?.target?.closest?.('[data-upd-suggest-anchor]')
                && !event?.target?.closest?.('[data-upd-suggest-popover]')
            ) {
                this.closeUpdSuggestions();
            }
        },

        handleUpdDismissOverlays() {
            if (this.updSuggestOpen) {
                this.closeUpdSuggestions();
            }
        },

        handleUpdScroll() {
            if (this.updSuggestOpen) {
                this.closeUpdSuggestions();
            }
        },

        updSuggestIsOpenFor(row) {
            return (this.updSuggestOpen && this.updSuggestRowUid === row?._uid) ? 'true' : null;
        },

        updSuggestExpandedFor(row) {
            return (this.updSuggestOpen && this.updSuggestRowUid === row?._uid) ? 'true' : 'false';
        },

        updSuggestActiveDescendantFor(prefix, row) {
            return (this.updSuggestOpen && this.updSuggestRowUid === row?._uid && this.updSuggestActiveIdx >= 0)
                ? `${prefix}-claim-opt-${this.updSuggestActiveIdx}`
                : null;
        },

        updKmOrderClass(row) {
            return this.isUpdKmOrderInvalid(row) ? 'is-invalid' : '';
        },

        updKmOrderInvalidAttr(row) {
            return this.isUpdKmOrderInvalid(row) ? 'true' : null;
        },

        updKmOrderDescribedBy(prefix, row) {
            return this.isUpdKmOrderInvalid(row) ? `${prefix}-km-order-err-${row?._uid}` : null;
        },

        updComputedNetKmLabel(row) {
            const val = this.computedUpdNetKm(row);
            return val !== '' ? `${val} km` : '—';
        },

        updHasLegacyKm60(row) {
            return row?.km_over_60 !== '';
        },

        updOptId(prefix, optIdx) {
            return `${prefix}-claim-opt-${optIdx}`;
        },

        updOptSelected(opt) {
            return (this.updActiveSuggestRow && String(this.updActiveSuggestRow.claim_description || '').trim().toUpperCase() === opt)
                ? 'true'
                : 'false';
        },

        updOptCheckVisible(opt) {
            return Boolean(this.updActiveSuggestRow && String(this.updActiveSuggestRow.claim_description || '').trim().toUpperCase() === opt);
        },

        updOptActiveClass(optIdx) {
            return { 'ui-custom-select__option--active': this.updSuggestActiveIdx === optIdx };
        },

        handleUpdClaimFocus(row, event) {
            this.openUpdSuggestions(row, event?.target?.parentElement, { showAll: true });
        },

        handleUpdClaimInput(row, event) {
            this.onUpdClaimInput(row, event?.target?.parentElement);
        },

        handleUpdClaimArrowDown(row, event) {
            this.navigateUpdSuggestions(row, event?.target?.parentElement, 1);
        },

        handleUpdClaimArrowUp(row, event) {
            this.navigateUpdSuggestions(row, event?.target?.parentElement, -1);
        },

        handleUpdClaimEscape(row, event) {
            if (this.updSuggestOpen && this.updSuggestRowUid === row?._uid) {
                event?.preventDefault?.();
                event?.stopPropagation?.();
                this.closeUpdSuggestions();
            }
        },

        handleUpdClaimTab() {
            if (this.updSuggestOpen) {
                this.closeUpdSuggestions();
            }
        },

        handleUpdClaimBlur(row) {
            if (this.updSuggestOpen && this.updSuggestRowUid === row?._uid) {
                this.closeUpdSuggestions();
            }
        },

        handleUpdToggleClick(row, event) {
            const btn = event?.currentTarget;
            this.toggleUpdSuggestions(row, btn?.previousElementSibling, btn?.parentElement);
        },

        setUpdSuggestActiveIdx(idx) {
            this.updSuggestActiveIdx = idx;
        },

        emitUpdTotalChange() {
            if (typeof CustomEvent === 'undefined' || !this.$el?.dispatchEvent) return;
            this.$el.dispatchEvent(new CustomEvent('adasi:upd-total-change', {
                bubbles: true,
                detail: {
                    totalCents: this.updTotalCents,
                    totalDecimal: this.updTotalDecimal,
                },
            }));
        },

        updKmSummary(row) {
            return computeUpdKmSummary(row);
        },

        isUpdKmOrderInvalid(row) {
            return computeUpdKmSummary(row).invalidOrder;
        },

        computedUpdNetKm(row) {
            return computeUpdKmSummary(row).text;
        },
    };
}

export function gaClaimForm(initialConfig = null) {
    const config = initialConfig || {};
    const deptHeadRequiredTypes = Array.isArray(config.deptHeadRequiredTypes)
        ? config.deptHeadRequiredTypes.map((v) => String(v))
        : [ADVANCE_TYPE];

    return mergeDescriptors(entertainmentItemsEditor(config), updItemsEditor(config), {
        claimType: String(config.claimType || ''),
        deptHeadRequiredTypes,
        completeness: { items: {}, filledCount: 0, total: 10 },
        confirmed: false,

        get isEntertainment() { return this.claimType === ENTERTAINMENT_TYPE; },
        get isNotEntertainment() { return !this.isEntertainment; },
        get isAdvance() { return this.claimType === ADVANCE_TYPE; },
        get isNotAdvance() { return !this.isAdvance; },
        get isUpd() { return UPD_TYPES.includes(this.claimType); },
        get isNotUpd() { return !this.isUpd; },
        get isStandardFieldsVisible() { return !this.isEntertainment && !this.isUpd; },
        get isStandardFieldsDisabled() { return this.isEntertainment || this.isUpd; },
        get isImmediate() { return IMMEDIATE_TYPES.includes(this.claimType); },
        get isNotImmediate() { return !this.isImmediate; },
        get isEntertainmentOrUpd() { return this.isEntertainment || this.isUpd; },
        get isAdvanceWithDeptHead() { return this.isAdvance && this.requiresDeptHead; },
        get isSupportingOptional() { return !requiresSupportingAttachment(this.claimType); },
        get requiresDeptHead() { return this.deptHeadRequiredTypes.includes(this.claimType); },
        get entertainmentColClass() { return this.isEntertainment ? 'tw:min-w-0 tw:lg:col-span-8' : 'tw:min-w-0 tw:lg:col-span-12'; },
        get updHiddenClass() { return this.isUpd ? 'tw:hidden' : ''; },
        get supportingOptionalNote() {
            return this.isAdvance
                ? (this.labels.supportingAdvanceOptionalNote || '')
                : (this.labels.supportingOptionalNote || '');
        },

        closeApprovalEditPanel() {
            const tab = document.getElementById('gaa-record-tab');
            tab?.click?.();
            tab?.focus?.();
        },

        init() {
            if (!initialConfig) {
                const cfg = readAlpineConfig(this.$el, {});
                this.claimType = String(cfg.claimType || '');
                this.deptHeadRequiredTypes = Array.isArray(cfg.deptHeadRequiredTypes)
                    ? cfg.deptHeadRequiredTypes.map((v) => String(v))
                    : [ADVANCE_TYPE];
                this.otherType = String(cfg.otherType || 'other');
                this.items = hydrateInitialItems(cfg);
                this.maxItems = Number(cfg.maxItems) || 25;
                this.maxRelations = Number(cfg.maxRelations) || 20;
                this.relationSearchUrl = String(cfg.relationSearchUrl || '');
                this.relationAllowCustom = Boolean(cfg.relationAllowCustom);
                this.labels = cfg.labels || {};
                this.updItems = hydrateInitialUpdItems(cfg);
                this.maxUpdItems = Number(cfg.maxUpdItems) || 50;
                this.updNpk = String(cfg.updNpk ?? '');
                const periodMatch = /^(\d{4})-(0[1-9]|1[0-2])$/.exec(String(cfg.updPeriod || '').trim());
                const fallbackMatch = /^(\d{4})-(0[1-9]|1[0-2])/.exec(String(cfg.defaultDate || ''));
                if (periodMatch) {
                    this.updPeriodYear = periodMatch[1];
                    this.updPeriodMonth = periodMatch[2];
                } else if (fallbackMatch) {
                    this.updPeriodYear = fallbackMatch[1];
                    this.updPeriodMonth = fallbackMatch[2];
                }
            }
            this.refresh();
        },

        refresh() {
            this.completeness = nominativeCompleteness({
                items: this.items,
                other_type: this.otherType,
            });
            this.emitTotalChange();
            this.emitUpdTotalChange();
        },

        /** Confirm before submitting a type whose voucher is issued immediately (Escape cancels). */
        confirmSubmit(event) {
            if (!this.isImmediate || this.confirmed || !window.AdasiAlert?.confirm) return;
            event.preventDefault();
            const button = event.currentTarget;
            const title = this.isAdvance ? (this.labels.confirmAdvanceTitle || this.labels.confirmTitle) : this.labels.confirmTitle;
            const text = this.isAdvance ? (this.labels.confirmAdvanceText || this.labels.confirmText) : this.labels.confirmText;
            const confirmText = this.isAdvance ? (this.labels.confirmAdvanceYes || this.labels.confirmYes) : this.labels.confirmYes;
            window.AdasiAlert.confirm({
                title,
                text,
                confirmText,
                cancelText: this.labels.confirmNo,
            }).then((result) => {
                if (!result?.isConfirmed) return;
                this.confirmed = true;
                button.form?.requestSubmit(button);
                this.confirmed = false;
            });
        },
    });
}

export function gaSettlementForm(initialConfig = null) {
    const config = initialConfig || {};
    let advanceCents = parseDecimalToCents(config.advanceAmount);
    const isEntertainment = Boolean(config.isEntertainment);
    const editor = entertainmentItemsEditor(config);
    const initialRealization = isEntertainment && sumEntertainmentCents(editor.items) > 0
        ? centsToDecimalString(sumEntertainmentCents(editor.items))
        : String(config.realization || '');

    return mergeDescriptors(editor, {
        isEntertainment,
        hasRefundProof: Boolean(config.hasRefundProof),
        realization: initialRealization,
        completeness: { items: {}, filledCount: 0, total: 10 },
        confirmed: false,

        get result() { return settlementOutcome(advanceCents, this.realization); },
        get outcome() { return this.result.outcome; },
        get isRefund() { return this.outcome === 'REFUND'; },
        get isNotRefund() { return this.outcome !== 'REFUND'; },
        get isShortfall() { return this.outcome === 'SHORTFALL'; },
        get isNotShortfall() { return this.outcome !== 'SHORTFALL'; },
        get showRefundReturnButton() { return this.outcome === 'REFUND' && !this.hasRefundProof; },
        get differenceText() { return `Rp ${formatIdrCents(this.result.differenceCents)}`; },
        get outcomeMessage() {
            const map = { REFUND: this.labels.outcomeRefund, SHORTFALL: this.labels.outcomeShortfall, BALANCED: this.labels.outcomeBalanced };
            return String(map[this.outcome] || this.labels.outcomePending || '').replace(':amount', this.differenceText);
        },

        closeApprovalEditPanel() {
            const tab = document.getElementById('gaa-record-tab');
            tab?.click?.();
            tab?.focus?.();
        },

        init() {
            if (!initialConfig) {
                const cfg = readAlpineConfig(this.$el, {});
                advanceCents = parseDecimalToCents(cfg.advanceAmount);
                this.isEntertainment = Boolean(cfg.isEntertainment);
                this.hasRefundProof = Boolean(cfg.hasRefundProof);
                this.otherType = String(cfg.otherType || 'other');
                this.items = hydrateInitialItems(cfg);
                this.maxItems = Number(cfg.maxItems) || 25;
                this.maxRelations = Number(cfg.maxRelations) || 20;
                this.relationSearchUrl = String(cfg.relationSearchUrl || '');
                this.relationAllowCustom = Boolean(cfg.relationAllowCustom);
                this.labels = cfg.labels || {};
                this.realization = this.isEntertainment && sumEntertainmentCents(this.items) > 0
                    ? centsToDecimalString(sumEntertainmentCents(this.items))
                    : String(cfg.realization || '');
            }
            this.refresh();
        },

        refresh() {
            if (!this.isEntertainment) return;
            this.realization = this.totalAmountCents > 0 ? this.totalAmountDecimal : '';
            this.completeness = nominativeCompleteness({
                items: this.items,
                other_type: this.otherType,
            });
        },

        confirmSubmit(event) {
            if (!this.isEntertainment || this.outcome !== 'SHORTFALL' || this.confirmed || !window.AdasiAlert?.confirm) return;
            event.preventDefault();
            const button = event.currentTarget;
            window.AdasiAlert.confirm({
                title: this.labels.confirmTitle,
                text: this.labels.confirmText,
                confirmText: this.labels.confirmYes,
                cancelText: this.labels.confirmNo,
            }).then((result) => {
                if (!result?.isConfirmed) return;
                this.confirmed = true;
                button.form?.requestSubmit(button);
                this.confirmed = false;
            });
        },
    });
}

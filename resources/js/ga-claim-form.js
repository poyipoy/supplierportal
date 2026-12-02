import { formatIdrCents, parseDecimalToCents } from './payment-voucher-form.js';

export const ENTERTAINMENT_TYPE = 'Entertainment Sales';
export const ADVANCE_TYPE = 'Advance Payment';
// Types whose voucher is issued at submission (business decision 30 Nov 2026).
export const IMMEDIATE_TYPES = [ENTERTAINMENT_TYPE, ADVANCE_TYPE];

const RELATION_FIELDS = ['name', 'position', 'company', 'business_type'];

const filled = (value) => (typeof value === 'string' ? value.trim() !== '' : value !== null && value !== undefined);

/**
 * The ten daftar nominatif columns, in panel order. Server validation stays authoritative.
 *
 * @param {{given_on?: string, venue_name?: string, venue_address?: string, type?: string, type_note?: string,
 *   other_type?: string, value?: string, purpose?: string, relations?: Array<Record<string, string>>}} values
 */
export function nominativeCompleteness(values) {
    const rows = Array.isArray(values.relations) ? values.relations : [];
    const allRows = (key) => rows.length > 0 && rows.every((row) => filled(row?.[key]));
    const typeOk = filled(values.type) && (values.type !== values.other_type || filled(values.type_note));
    const items = {
        given_on: filled(values.given_on),
        venue: filled(values.venue_name),
        address: filled(values.venue_address),
        type: typeOk,
        value: parseDecimalToCents(values.value) > 0,
        relation: allRows('name'),
        position: allRows('position'),
        company: allRows('company'),
        business_type: allRows('business_type'),
        purpose: filled(values.purpose),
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

export function emptyRelation() {
    return Object.fromEntries(RELATION_FIELDS.map((key) => [key, '']));
}

/** Relation rows editor shared by the claim and settlement forms. */
function relationsEditor(config) {
    const rows = Array.isArray(config.relations) && config.relations.length > 0
        ? config.relations.map((row) => ({ ...emptyRelation(), ...row }))
        : [emptyRelation()];

    return {
        relations: rows,
        maxRelations: Number(config.maxRelations) || 20,
        labels: config.labels || {},
        announcement: '',

        addRelation(prefill = null) {
            if (this.relations.length >= this.maxRelations) return;
            const blankIndex = prefill ? this.relations.findIndex((row) => RELATION_FIELDS.every((key) => !filled(row[key]))) : -1;
            if (blankIndex >= 0) {
                this.relations[blankIndex] = { ...emptyRelation(), ...prefill };
            } else {
                this.relations.push({ ...emptyRelation(), ...(prefill || {}) });
            }
            const index = blankIndex >= 0 ? blankIndex : this.relations.length - 1;
            this.announce(this.labels.relationAdded, index + 1);
            this.$nextTick?.(() => this.$root?.querySelector(`[data-relation-row="${index}"] input`)?.focus());
            this.refresh?.();
        },

        removeRelation(index) {
            if (this.relations.length <= 1) {
                this.relations[0] = emptyRelation();
            } else {
                this.relations.splice(index, 1);
            }
            this.announce(this.labels.relationRemoved, index + 1);
            this.$nextTick?.(() => {
                const next = this.$root?.querySelector(`[data-relation-row="${Math.min(index, this.relations.length - 1)}"] input`);
                (next || this.$root?.querySelector('[data-relation-add]'))?.focus();
            });
            this.refresh?.();
        },

        /** A remote suggestion from the user's own history was chosen in the lookup. */
        pickSuggestion(event) {
            const value = String(event?.target?.value ?? '').trim();
            if (!value) return;
            const data = event.target.selectedOptions?.[0]?.dataset || {};
            if (filled(data.name) || filled(data.company)) {
                // History row fills every column; a Local Supplier from the master fills the company only.
                this.addRelation({ name: data.name || '', position: data.position || '', company: data.company || '', business_type: data.businessType || '' });
            } else {
                // Free text typed by the user when no previous relation exists.
                this.addRelation({ name: value, position: '', company: '', business_type: '' });
            }
            event.target.value = '';
        },

        announce(template, row) {
            this.announcement = String(template || '').replace(':row', String(row));
        },
    };
}

function readEntertainment(form) {
    if (!form) return {};
    const data = new FormData(form);
    const get = (key) => String(data.get(key) ?? '');

    return {
        given_on: get('entertainment[given_on]'),
        type: get('entertainment[type]'),
        type_note: get('entertainment[type_note]'),
        venue_name: get('entertainment[venue_name]'),
        venue_address: get('entertainment[venue_address]'),
        purpose: get('entertainment[business_purpose]'),
    };
}

export function gaClaimForm(config = {}) {
    return {
        ...relationsEditor(config),
        claimType: String(config.claimType || ''),
        otherType: String(config.otherType || 'other'),
        entertainmentType: String(config.entertainmentType || ''),
        completeness: { items: {}, filledCount: 0, total: 10 },
        confirmed: false,

        get isEntertainment() { return this.claimType === ENTERTAINMENT_TYPE; },
        get isAdvance() { return this.claimType === ADVANCE_TYPE; },
        get isImmediate() { return IMMEDIATE_TYPES.includes(this.claimType); },

        init() { this.refresh(); },

        refresh() {
            const form = this.$root?.closest?.('form') || this.$root;
            const values = readEntertainment(form);
            const amount = form?.querySelector?.('[data-entertainment-value]')?.value ?? '';
            this.completeness = nominativeCompleteness({ ...values, other_type: this.otherType, value: amount, relations: this.relations });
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
    };
}

export function gaSettlementForm(config = {}) {
    const advanceCents = parseDecimalToCents(config.advanceAmount);

    return {
        ...relationsEditor(config),
        isEntertainment: Boolean(config.isEntertainment),
        otherType: String(config.otherType || 'other'),
        realization: String(config.realization || ''),
        completeness: { items: {}, filledCount: 0, total: 10 },
        confirmed: false,

        get result() { return settlementOutcome(advanceCents, this.realization); },
        get outcome() { return this.result.outcome; },
        get differenceText() { return `Rp ${formatIdrCents(this.result.differenceCents)}`; },
        get outcomeMessage() {
            const map = { REFUND: this.labels.outcomeRefund, SHORTFALL: this.labels.outcomeShortfall, BALANCED: this.labels.outcomeBalanced };
            return String(map[this.outcome] || this.labels.outcomePending || '').replace(':amount', this.differenceText);
        },

        init() { this.refresh(); },

        refresh() {
            if (!this.isEntertainment) return;
            const form = this.$root?.closest?.('form') || this.$root;
            this.completeness = nominativeCompleteness({ ...readEntertainment(form), other_type: this.otherType, value: this.realization, relations: this.relations });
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
    };
}

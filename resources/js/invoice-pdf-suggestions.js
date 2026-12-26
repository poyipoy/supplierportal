/**
 * Local invoice form: shows what was read from the chosen invoice and tax invoice PDF under each field.
 * Nothing is filled without a click, and nothing read from a file is sent, stored or logged.
 * Markup: resources/views/local-invoices/partials/pdf-*.blade.php.
 */
import { createLatestRead } from './invoice-pdf-reader.js';
import {
    candidatesFor,
    digitsRequiredByTaxFileName,
    formatRupiah,
    numberRequiredByFileName,
    resolveSuggestions,
    toCents,
} from './invoice-pdf-parse.js';

const SOURCES = [
    { key: 'invoice', parser: 'invoice', input: 'file_invoice' },
    { key: 'tax_invoice', parser: 'tax', input: 'file_tax_invoice' },
];
// Characters no file name may contain, so such a number can never equal one.
const NOT_IN_FILE_NAMES = /[\\/:*?"<>|]/;
// One rupiah, the rounding the portal tolerates between its VAT estimate and the invoice.
const VAT_TOLERANCE_CENTS = 100n;

const digits = (value) => value.replace(/\D/g, '');

const fill = (template, values) => template.replace(/:(\w+)/g, (token, name) => values[name] ?? token);

const sameAmount = (left, right) => toCents(left) !== null && toCents(left) === toCents(right);

/** `createReader` and `view` are the seams the tests use. */
export function bootInvoicePdfSuggestions(root = document, { createReader = createLatestRead, view = window } = {}) {
    const marker = root.querySelector('[data-invoice-pdf-reading]');
    const form = marker?.closest('form');
    if (!form) return;

    const messagesIn = (source) => {
        const node = source?.querySelector('[data-invoice-pdf-messages]');

        return node ? JSON.parse(node.textContent) : null;
    };
    // Day first in both languages, as the date picker next to it shows it.
    const dateFormatFor = (language) => new Intl.DateTimeFormat(language.startsWith('id') ? 'id-ID' : 'en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });

    let messages = messagesIn(marker);
    let dateFormat = dateFormatFor(root.documentElement.lang);
    const announcer = marker.querySelector('[data-invoice-pdf-announcer]');
    const byId = (id) => form.querySelector(`#${id}`);
    let suggestions = resolveSuggestions();

    const fields = {
        invoiceNumber: {
            input: () => byId('invoice-number'),
            display: (value) => value,
            matches: (current, value) => current.trim() === value,
        },
        invoiceDate: {
            input: () => form.querySelector('input[name="invoice_date"]'),
            display: (value) => {
                const preferred = view?.AdasiPreferences?.displayDate?.(value, 'human');
                if (typeof preferred === 'string' && preferred.trim() !== '') return preferred;

                return dateFormat.format(new Date(`${value}T00:00:00Z`));
            },
            matches: (current, value) => current === value,
        },
        dpp: {
            input: () => byId('invoice-amount'),
            display: formatRupiah,
            matches: sameAmount,
        },
        vat: {
            input: () => byId('tax-amount'),
            display: formatRupiah,
            // The portal has calculated nothing before a DPP is entered.
            matches: (current, value) => {
                const calculated = toCents(current);
                const read = toCents(value);
                if (!toCents(byId('invoice-amount').value) || calculated === null) return false;
                const difference = calculated > read ? calculated - read : read - calculated;

                return difference <= VAT_TOLERANCE_CENTS;
            },
            differs: (value) => toCents(byId('invoice-amount').value)
                ? fill(messages.vat_differs, { value: formatRupiah(value) })
                : null,
        },
        taxInvoiceNumber: {
            input: () => byId('tax_invoice_number'),
            display: (value) => value,
            matches: (current, value) => digits(current) === digits(value),
        },
    };

    const chosenName = (id) => byId(id)?.files?.[0]?.name;

    /**
     * Both numbers are tied to a file name by the server. Says whether "Use" may be offered, and what to say
     * when the chosen file or a readonly field forbids it.
     */
    const numberRules = {
        invoiceNumber(input, value) {
            const fileName = chosenName('file_invoice');
            const required = fileName ? numberRequiredByFileName(fileName) : null;
            const conflicting = required !== null && required !== value;

            if (input.readOnly) {
                const current = input.value.trim();
                if (!conflicting && current === value) return { usable: false, warning: null };

                return { usable: false, warning: fill(messages.number_locked, { number: current, file: `${current}.pdf` }) };
            }
            if (!conflicting) return { usable: true, warning: null };

            return {
                usable: false,
                warning: NOT_IN_FILE_NAMES.test(value)
                    ? messages.number_file_name_unfit
                    : fill(messages.number_file_name, { file: `${value}.pdf` }),
            };
        },
        taxInvoiceNumber(input, value) {
            const fileName = chosenName('file_tax_invoice');
            const required = fileName ? digitsRequiredByTaxFileName(fileName) : null;
            const conflicting = required !== null && required !== digits(value);

            if (input.readOnly) {
                if (!conflicting && digits(input.value) === digits(value)) return { usable: false, warning: null };

                return { usable: false, warning: fill(messages.tax_number_locked, { number: input.value.trim() }) };
            }

            return conflicting
                ? { usable: false, warning: fill(messages.tax_number_file_name, { file: `${value}.pdf` }) }
                : { usable: true, warning: null };
        },
    };

    function render() {
        for (const [name, field] of Object.entries(fields)) {
            const slot = form.querySelector(`[data-pdf-suggestion="${name}"]`);
            const input = field.input();
            if (!slot || !input) continue;

            const value = suggestions[name]?.value ?? null;
            slot.hidden = value === null;
            if (value === null) continue;

            const matches = field.matches(input.value, value);
            const rule = numberRules[name]?.(input, value) ?? { usable: true, warning: null };
            const text = matches
                ? messages.matches
                : field.differs?.(value) ?? fill(messages.suggestion, { value: field.display(value) });
            const textNode = slot.querySelector('[data-pdf-suggestion-text]');
            if (textNode.textContent !== text) textNode.textContent = text;

            const button = slot.querySelector('[data-pdf-suggestion-use]');
            if (button) button.hidden = matches || !rule.usable;

            const warning = slot.querySelector('[data-pdf-suggestion-warning]');
            if (warning) {
                warning.hidden = rule.warning === null;
                warning.querySelector('span:last-child').textContent = rule.warning ?? '';
            }
        }
    }

    // Field listeners of the form (tax estimate, ceiling check, date picker) run before this renders.
    const renderSoon = () => queueMicrotask(render);

    let announcement = null;
    const unsaid = new Set();
    // Two files can finish within the delay: their sentences are said together, neither replaces the other.
    function announce(message) {
        unsaid.add(message);
        clearTimeout(announcement);
        announcer.textContent = '';
        announcement = setTimeout(() => {
            announcer.textContent = [...unsaid].join(' ');
            unsaid.clear();
        }, 100);
    }

    const slots = SOURCES.map((source) => ({
        ...source,
        file: null,
        candidates: null,
        state: 'idle',
        reader: createReader(),
        status: form.querySelector(`[data-pdf-reading-status="${source.key}"]`),
    }));
    const step2Notice = form.querySelector('[data-pdf-step2-notice]');

    const stateMessageFor = (state) => {
        if (state === 'reading') return messages.reading ?? '';
        if (state === 'unreadable') return messages.unreadable ?? '';
        if (state === 'none') return messages.none ?? '';

        return '';
    };

    function syncStep2Notice() {
        if (!step2Notice) return;
        const textNode = step2Notice.querySelector?.('[data-pdf-step2-notice-text]') || step2Notice;
        const hasAnySuggestion = Object.values(suggestions).some((entry) => entry?.value !== undefined && entry?.value !== null);
        const readingSlot = slots.find((slot) => slot.state === 'reading');
        const unreadableSlot = slots.find((slot) => slot.state === 'unreadable');
        const noneSlot = !hasAnySuggestion ? slots.find((slot) => slot.state === 'none') : null;
        const activeState = readingSlot?.state ?? unreadableSlot?.state ?? noneSlot?.state ?? 'idle';
        const copy = stateMessageFor(activeState);

        textNode.textContent = copy;
        step2Notice.hidden = copy === '';
        step2Notice.setAttribute?.('aria-busy', String(activeState === 'reading'));
    }

    function setSlotStatus(slot, state) {
        slot.state = state;
        const copy = stateMessageFor(state);
        if (slot.status) {
            const textNode = slot.status.querySelector?.('[data-pdf-reading-status-text]') || slot.status;
            textNode.textContent = copy;
            slot.status.hidden = copy === '';
            slot.status.setAttribute?.('aria-busy', String(state === 'reading'));
            slot.status.setAttribute?.('data-pdf-state', state);
        }
        syncStep2Notice();
    }

    function publish() {
        suggestions = resolveSuggestions(...slots.map((slot) => slot.candidates));
        render();
        syncStep2Notice();
    }

    async function read(slot) {
        const chosen = byId(slot.input)?.files?.[0] ?? null;
        const file = chosen && /\.pdf$/i.test(chosen.name) ? chosen : null;
        if (file === slot.file) {
            renderSoon();
            return;
        }

        slot.file = file;
        slot.candidates = null;
        setSlotStatus(slot, 'idle');
        publish();
        if (!file) {
            slot.reader.cancel();
            return;
        }

        setSlotStatus(slot, 'reading');

        let candidates;
        try {
            const result = await slot.reader.read(file);
            // A newer file or a removal took over while this one was being read.
            if (!result) return;
            candidates = candidatesFor(slot.parser, result.pages);
        } catch {
            // Scanned, locked, damaged, too large or too slow: one sentence, and the form works as usual.
            setSlotStatus(slot, 'unreadable');
            announce(messages.unreadable);
            return;
        }

        slot.candidates = candidates;
        publish();
        const found = Object.keys(fields).filter((name) => suggestions[name] && candidates[name]?.length);
        setSlotStatus(slot, found.length ? 'found' : 'none');
        announce(found.length
            ? fill(messages.found, { fields: found.map((name) => messages.fields[name]).join(', ') })
            : messages.none);
    }

    // The upload component reports removals and drops with its own event; the picker also fires `change`.
    // Deferred so the component has updated the input's file list first.
    const fileChanged = (id) => {
        const slot = slots.find((candidate) => candidate.input === id);
        if (slot) setTimeout(() => read(slot), 0);

        return Boolean(slot);
    };

    form.addEventListener('adasi:files-changed', (event) => fileChanged(event.detail?.id));
    form.addEventListener('change', (event) => {
        if (!fileChanged(event.target.id)) renderSoon();
    });
    form.addEventListener('input', renderSoon);

    form.addEventListener('click', (event) => {
        const button = event.target.closest('[data-pdf-suggestion-use]');
        if (!button) return;

        const name = button.closest('[data-pdf-suggestion]').dataset.pdfSuggestion;
        const input = fields[name].input();
        const value = suggestions[name]?.value;
        if (!input || input.readOnly || value === undefined) return;

        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        // The date picker shows its own button in place of the native input.
        const trigger = input.closest('[data-adasi-date-picker]')?.querySelector('[data-calendar-trigger]');
        (trigger?.offsetParent ? trigger : input).focus();
    });

    // The language switch rewrites the page in place but skips <script>, so take the new texts
    // from the page the server rendered for it.
    view.addEventListener('adasi:locale-changed', (event) => {
        const next = messagesIn(event.detail?.document);
        if (!next) return;

        messages = next;
        dateFormat = dateFormatFor(event.detail.locale);
        for (const slot of slots) {
            setSlotStatus(slot, slot.state);
        }
        render();
    });

    view.addEventListener('pagehide', () => {
        for (const slot of slots) slot.reader.cancel();
    });

    slots.forEach(read);
}

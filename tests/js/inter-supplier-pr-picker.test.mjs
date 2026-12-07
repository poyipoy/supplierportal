import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

// Inter-supplier PR picker (resources/js/inter-supplier-comparison.js + _inter_supplier_content.blade.php).
// - PR item material names come from Material Master codes that Purchasing and Admin type freely,
//   so the suggestion list must show them as text and never parse them as HTML (audit F-01).
// - The picker is a WAI-ARIA combobox with list autocomplete: focus stays in the search box,
//   the arrow keys move aria-activedescendant, Enter selects, Escape and Tab close the list.
const view = await readFile(new URL('../../resources/js/inter-supplier-comparison.js', import.meta.url), 'utf8');
const markup = await readFile(new URL('../../resources/views/purchasing/comparison/_inter_supplier_content.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('const normalizeComparisonKeyword');
const end = view.indexOf("comparisonFilterForm.addEventListener('submit'");
assert.ok(start > 0 && end > start, 'PR picker block present');

// The empty-state copy comes from the server config (`#interSupplierConfig` → i18n.noMatchingPr).
const EMPTY_COPY = 'No matching PR';
const block = view.slice(start, end);
assert.ok(!block.includes('@json(') && !block.includes('{{'), 'no Blade left in the PR picker block');
assert.ok(block.includes('comparisonCopy.noMatchingPr'), 'the empty-state copy is server-provided');

const PAYLOAD = '<img src=x onerror=alert(document.domain)>';
const ICON = '<svg class="ui-icon" aria-hidden="true" focusable="false"></svg>';

class FakeText {
    constructor(data) {
        this.data = String(data);
    }

    get textContent() {
        return this.data;
    }
}

// Markup handed to innerHTML stays unparsed: it is recorded and contributes no text.
class FakeMarkup {
    constructor(html) {
        this.html = String(html);
    }

    get textContent() {
        return '';
    }
}

class FakeElement {
    constructor(tagName) {
        this.tagName = tagName.toUpperCase();
        this.childNodes = [];
        this.className = '';
        this.style = {};
        this.type = '';
        this.id = '';
        this.tabIndex = 0;
        this.attributes = {};
        this.listeners = {};
        this.scrolled = 0;
        const classes = new Set();
        this.classList = {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            toggle: (name, force) => ((force ?? !classes.has(name)) ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        };
    }

    set innerHTML(html) {
        this.childNodes = [new FakeMarkup(html)];
    }

    get textContent() {
        return this.childNodes.map((node) => node.textContent).join('');
    }

    set textContent(text) {
        this.childNodes = [new FakeText(text ?? '')];
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return this.attributes[name] ?? null;
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    scrollIntoView() {
        this.scrolled += 1;
    }

    append(...nodes) {
        nodes.forEach((node) => this.childNodes.push(typeof node === 'string' ? new FakeText(node) : node));
    }

    appendChild(node) {
        this.childNodes.push(node);

        return node;
    }

    replaceChildren(...nodes) {
        this.childNodes = [];
        this.append(...nodes);
    }

    addEventListener(type, listener) {
        (this.listeners[type] ||= []).push(listener);
    }

    dispatch(type, init = {}) {
        const event = {
            type,
            key: '',
            isComposing: false,
            keyCode: 0,
            ...init,
            defaultPrevented: false,
            propagationStopped: false,
            preventDefault() { this.defaultPrevented = true; },
            stopPropagation() { this.propagationStopped = true; },
        };
        (this.listeners[type] || []).forEach((listener) => listener(event));

        return event;
    }
}

function markupIn(node) {
    if (node instanceof FakeMarkup) return [node.html];

    return (node.childNodes || []).flatMap(markupIn);
}

function loadPicker(options, { open = true } = {}) {
    const suggestions = new FakeElement('div');
    suggestions.classList.add('tw:hidden');
    const search = new FakeElement('input');
    search.value = '';
    const status = new FakeElement('span');
    const prId = { value: '' };
    const submitted = [];
    const context = {
        document: {
            createElement: (tagName) => new FakeElement(tagName),
            createTextNode: (data) => new FakeText(data),
        },
        Event: class {
            constructor(type) {
                this.type = type;
            }
        },
        eligiblePrOptions: options,
        comparisonIcons: { package: ICON },
        comparisonCopy: { noMatchingPr: EMPTY_COPY },
        comparisonPrSuggestions: suggestions,
        comparisonPrSearch: search,
        comparisonPrStatus: status,
        comparisonPrId: prId,
        comparisonPrClear: null,
        comparisonFilterForm: { dispatchEvent: (event) => submitted.push(event.type) },
    };
    vm.runInNewContext(`${block}\nthis.renderComparisonPrSuggestions = renderComparisonPrSuggestions;`, context);
    if (open) context.renderComparisonPrSuggestions();

    const press = (key, init = {}) => search.dispatch('keydown', { key, ...init });
    const selected = () => suggestions.childNodes.filter((node) => node.getAttribute?.('aria-selected') === 'true');
    const isOpen = () => !suggestions.classList.contains('tw:hidden');

    return { suggestions, search, status, prId, submitted, press, selected, isOpen, get buttons() { return suggestions.childNodes; } };
}

const option = (previewMaterials, number = 1) => ({
    id: `pr-hash-${number}`,
    label: `REQ/10/2026/00${number} - Oct 2026 (2 quotations)`,
    prNumber: `REQ/10/2026/00${number}`,
    period: 'Oct 2026',
    quotationCountLabel: '2 quotations',
    previewMaterials,
    search: `req/10/2026/00${number} - oct 2026 (2 quotations)`,
});

const threeOptions = () => [option('S45C', 1), option('SKD11', 2), option('SUJ2', 3)];

test('material names in a PR suggestion render as text, never as HTML', () => {
    const { buttons } = loadPicker([option(`${PAYLOAD}, SKD11`)]);
    assert.equal(buttons.length, 1);

    const html = markupIn(buttons[0]);
    assert.ok(
        html.every((fragment) => !fragment.includes('<img') && !fragment.includes('onerror')),
        `a material name reached innerHTML: ${html.join(' | ')}`,
    );
    assert.ok(buttons[0].textContent.includes(`${PAYLOAD}, SKD11`), 'the name is displayed literally');
    assert.ok(html.includes(ICON), 'the trusted package icon still renders');
});

test('a regular preview keeps its exact text, and a missing one adds none', () => {
    const [regular] = loadPicker([option('S45C, SKD11, SUJ2 (+2 more)')]).buttons;
    assert.equal(regular.textContent, 'REQ/10/2026/001Oct 2026 - 2 quotationsS45C, SKD11, SUJ2 (+2 more)');

    const [missing] = loadPicker([option(undefined)]).buttons;
    assert.equal(missing.textContent, 'REQ/10/2026/001Oct 2026 - 2 quotations');
});

test('a pointer press keeps focus in the search box and a click selects once', () => {
    const { buttons, prId, submitted, isOpen } = loadPicker([option('S45C')]);

    const press = buttons[0].dispatch('mousedown');
    assert.equal(press.defaultPrevented, true, 'a pointer press keeps focus in the search box');
    assert.equal(prId.value, '', 'a press alone does not select, so one mouse click selects once');

    buttons[0].dispatch('click');
    assert.equal(prId.value, 'pr-hash-1');
    assert.deepEqual(submitted, ['submit']);
    assert.equal(isOpen(), false, 'the list closes after selection');
});

test('the markup declares an ARIA combobox that controls a labelled listbox and a status region', () => {
    const input = markup.match(/<input type="text"[^>]*id="comparisonPrSearch"[^>]*>/s)?.[0] ?? '';
    assert.match(input, /role="combobox"/);
    assert.match(input, /aria-autocomplete="list"/);
    assert.match(input, /aria-expanded="false"/);
    assert.match(input, /aria-controls="comparisonPrSuggestions"/);
    assert.match(input, /aria-describedby="comparisonPrHelp"/);

    const listbox = markup.match(/<div[^>]*id="comparisonPrSuggestions"[^>]*>/s)?.[0] ?? '';
    assert.match(listbox, /role="listbox"/);
    assert.match(listbox, /aria-labelledby="comparisonPrLabel"/);
    assert.match(markup, /<label for="comparisonPrSearch" id="comparisonPrLabel"/);
    assert.match(markup, /id="comparisonPrStatus"[^>]*role="status"/);
});

test('options are listbox options that never take keyboard focus, and the expanded state follows the list', () => {
    const picker = loadPicker(threeOptions());
    assert.equal(picker.search.getAttribute('aria-expanded'), 'true');
    assert.deepEqual(picker.buttons.map((button) => button.getAttribute('role')), ['option', 'option', 'option']);
    assert.deepEqual(picker.buttons.map((button) => button.tabIndex), [-1, -1, -1]);
    assert.deepEqual(picker.buttons.map((button) => button.id), ['comparisonPrOption-0', 'comparisonPrOption-1', 'comparisonPrOption-2']);
    assert.equal(picker.selected().length, 0, 'nothing is active until the user moves');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);
});

test('arrow keys move the active option, wrap around, and keep exactly one option selected', () => {
    const picker = loadPicker(threeOptions());

    assert.equal(picker.press('ArrowDown').defaultPrevented, true, 'arrows do not move the caret');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-0');
    picker.press('ArrowDown');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-1');
    picker.press('ArrowDown');
    picker.press('ArrowDown');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-0', 'down from the last wraps to the first');
    picker.press('ArrowUp');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-2', 'up from the first wraps to the last');

    assert.deepEqual(picker.selected().map((button) => button.id), ['comparisonPrOption-2']);
    assert.ok(picker.buttons[2].scrolled > 0, 'the active option is scrolled into view');
    assert.equal(picker.prId.value, '', 'moving does not select');
});

test('ArrowUp from a fresh list starts at the last option, and ArrowDown opens a closed list', () => {
    const up = loadPicker(threeOptions());
    up.press('ArrowUp');
    assert.equal(up.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-2');

    const closed = loadPicker(threeOptions(), { open: false });
    assert.equal(closed.isOpen(), false);
    closed.press('ArrowDown');
    assert.equal(closed.isOpen(), true);
    assert.equal(closed.search.getAttribute('aria-expanded'), 'true');
    assert.equal(closed.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-0');
});

test('Enter selects the active option; without one it is left to the form', () => {
    const picker = loadPicker(threeOptions());
    assert.equal(picker.press('Enter').defaultPrevented, false, 'no active option: the form handles Enter');
    assert.equal(picker.prId.value, '');

    picker.press('ArrowDown');
    picker.press('ArrowDown');
    assert.equal(picker.press('Enter').defaultPrevented, true);
    assert.equal(picker.prId.value, 'pr-hash-2');
    assert.equal(picker.search.value, 'REQ/10/2026/002 - Oct 2026 (2 quotations)');
    assert.deepEqual(picker.submitted, ['submit']);
    assert.equal(picker.isOpen(), false);
    assert.equal(picker.search.getAttribute('aria-expanded'), 'false');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);
});

test('Escape closes an open list without leaking to outer handlers; Tab closes it and moves on', () => {
    const picker = loadPicker(threeOptions());
    picker.press('ArrowDown');

    const escape = picker.press('Escape');
    assert.equal(escape.defaultPrevented, true);
    assert.equal(escape.propagationStopped, true);
    assert.equal(picker.isOpen(), false);
    assert.equal(picker.search.getAttribute('aria-expanded'), 'false');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);
    assert.equal(picker.selected().length, 0);

    const again = picker.press('Escape');
    assert.equal(again.propagationStopped, false, 'a closed list leaves Escape to the page');

    const tabbed = loadPicker(threeOptions());
    tabbed.press('ArrowDown');
    const tab = tabbed.press('Tab');
    assert.equal(tab.defaultPrevented, false, 'Tab still moves focus');
    assert.equal(tabbed.isOpen(), false);
    assert.equal(tabbed.search.getAttribute('aria-activedescendant'), null);
});

test('keys during IME composition are ignored, and typing resets the active option', () => {
    const picker = loadPicker(threeOptions());
    assert.equal(picker.press('ArrowDown', { isComposing: true }).defaultPrevented, false);
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);

    picker.press('ArrowDown');
    picker.search.value = 'req/10/2026/003';
    picker.search.dispatch('input');
    assert.equal(picker.buttons.length, 1);
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);
    assert.equal(picker.press('Enter').defaultPrevented, false, 'Enter after typing does not pick a stale option');
});

test('the pointer highlights the option under it without scrolling', () => {
    const picker = loadPicker(threeOptions());
    picker.buttons[1].dispatch('mouseenter');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), 'comparisonPrOption-1');
    assert.equal(picker.buttons[1].scrolled, 0);
});

test('an empty result is a disabled option, is announced, and cannot be selected', () => {
    const picker = loadPicker(threeOptions());
    assert.equal(picker.status.textContent, '');

    picker.search.value = 'nothing-matches';
    picker.search.dispatch('input');
    const [empty] = picker.buttons;
    assert.equal(empty.getAttribute('role'), 'option');
    assert.equal(empty.getAttribute('aria-disabled'), 'true');
    assert.equal(picker.status.textContent, EMPTY_COPY);
    assert.equal(picker.isOpen(), true);

    picker.press('ArrowDown');
    assert.equal(picker.search.getAttribute('aria-activedescendant'), null);
    assert.equal(picker.press('Enter').defaultPrevented, false);
    assert.equal(picker.prId.value, '');

    picker.search.value = 'req';
    picker.search.dispatch('input');
    assert.equal(picker.status.textContent, '', 'the announcement clears once results return');
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import { bootFormLabelGuard, shouldIgnoreLabelClick } from '../../resources/js/form-label-guard.js';

function createMockNode(tagName, { id = '', type = '', attrs = {}, classes = [], parent = null, control = null } = {}) {
    const attrMap = new Map(Object.entries(attrs));
    if (id) attrMap.set('id', id);
    if (type) attrMap.set('type', type);
    const classSet = new Set(classes);
    const children = [];

    const node = {
        nodeType: 1,
        tagName: tagName.toUpperCase(),
        id,
        type,
        control,
        parentNode: parent,
        children,
        classList: {
            contains: (cls) => classSet.has(cls),
        },
        getAttribute: (name) => (attrMap.has(name) ? attrMap.get(name) : null),
        hasAttribute: (name) => attrMap.has(name),
        setAttribute: (name, value) => {
            attrMap.set(name, String(value));
            if (name === 'id') node.id = String(value);
            if (name === 'type') node.type = String(value);
        },
        append(child) {
            child.parentNode = node;
            children.push(child);
        },
        matches(selector) {
            return selector.split(',').map((s) => s.trim()).some((part) => {
                if (part === 'label') return node.tagName === 'LABEL';
                if (part === 'input') return node.tagName === 'INPUT';
                if (part === 'textarea') return node.tagName === 'TEXTAREA';
                if (part === 'select') return node.tagName === 'SELECT';
                if (part === 'button') return node.tagName === 'BUTTON';
                if (part === 'summary') return node.tagName === 'SUMMARY';
                if (part === 'a[href]') return node.tagName === 'A' && attrMap.has('href');
                if (part === '[contenteditable]:not([contenteditable="false"])') {
                    return attrMap.has('contenteditable') && attrMap.get('contenteditable') !== 'false';
                }
                if (part.startsWith('.')) return classSet.has(part.slice(1));
                const attrEq = part.match(/^\[([a-z0-9-]+)="([^"]+)"\]$/i);
                if (attrEq) return attrMap.get(attrEq[1]) === attrEq[2];
                const attrOnly = part.match(/^\[([a-z0-9-]+)\]$/i);
                if (attrOnly) return attrMap.has(attrOnly[1]);
                return false;
            });
        },
        closest(selector) {
            let cur = node;
            while (cur) {
                if (cur.nodeType === 1 && cur.matches(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelector(selector) {
            for (const child of children) {
                if (child.matches(selector)) return child;
                const found = child.querySelector(selector);
                if (found) return found;
            }
            return null;
        },
    };

    if (parent) parent.append(node);
    return node;
}

function createMockDoc(elementsById = {}) {
    const listeners = [];
    return {
        listeners,
        getElementById: (id) => elementsById[id] || null,
        querySelector: (sel) => (sel.startsWith('#') ? elementsById[sel.slice(1)] || null : null),
        addEventListener(type, fn, capture) {
            listeners.push({ type, fn, capture });
        },
    };
}

function makeClickEvent(target) {
    const event = {
        type: 'click',
        target,
        cancelable: true,
        defaultPrevented: false,
        preventDefault() {
            this.defaultPrevented = true;
        },
    };
    return event;
}

test('ignores clicks on external labels for text, textarea, date-picker, time-picker, browse-field, select, and button controls', () => {
    const controls = {
        'neg-counter-payment-terms': createMockNode('input', { id: 'neg-counter-payment-terms', type: 'text' }),
        'neg-counter-note': createMockNode('textarea', { id: 'neg-counter-note' }),
        'neg-counter-estimated-delivery': createMockNode('input', { id: 'neg-counter-estimated-delivery', type: 'date' }),
        'neg-counter-estimated-delivery-trigger': createMockNode('button', { id: 'neg-counter-estimated-delivery-trigger', attrs: { 'data-calendar-trigger': '' } }),
        'extendDeadlineTime': createMockNode('input', { id: 'extendDeadlineTime', type: 'text', attrs: { 'data-time-input': '' } }),
        'vendorBrowse': createMockNode('input', { id: 'vendorBrowse', type: 'text', attrs: { 'data-ui-browse-display': '', readonly: '' } }),
        'holiday-type': createMockNode('select', { id: 'holiday-type' }),
    };
    const doc = createMockDoc(controls);
    bootFormLabelGuard(doc);
    bootFormLabelGuard(doc);
    assert.equal(doc.listeners.length, 1, 'guard installs once per document in capture phase');
    assert.equal(doc.listeners[0].capture, true);

    const onClick = doc.listeners[0].fn;
    for (const [forId, control] of Object.entries(controls)) {
        const label = createMockNode('label', { attrs: { for: forId }, control });
        const evt = makeClickEvent(label);
        onClick(evt);
        assert.equal(evt.defaultPrevented, true, `click on label for #${forId} must be ignored`);
    }
});

test('allows clicks directly inside active controls, checkbox/radio labels, and explicit hidden-file button labels', () => {
    const textInput = createMockNode('input', { id: 'txt', type: 'text' });
    const wrapLabel = createMockNode('label', { control: textInput });
    wrapLabel.append(textInput);

    const checkbox = createMockNode('input', { id: 'chk', type: 'checkbox' });
    const checkboxLabel = createMockNode('label', { attrs: { for: 'chk' }, control: checkbox });

    const radio = createMockNode('input', { id: 'rad', type: 'radio' });
    const radioLabel = createMockNode('label', { attrs: { for: 'rad' }, control: radio });

    const fileInput = createMockNode('input', { id: 'file_hidden', type: 'file', classes: ['tw:sr-only'] });
    const composerFileLabel = createMockNode('label', { attrs: { for: 'file_hidden' }, classes: ['neg-composer__file-trigger'], control: fileInput });
    const explicitFileLabel = createMockNode('label', { attrs: { for: 'file_hidden' }, control: fileInput });
    explicitFileLabel.setAttribute('data-file-trigger', '');
    const mtcFileLabel = createMockNode('label', { attrs: { for: 'file_hidden' }, classes: ['mtc-file-label'], control: fileInput });

    const fileRowHeading = createMockNode('label', { attrs: { for: 'file_hidden' }, classes: ['ui-file-row__label'], control: fileInput });
    const visibleFileInput = createMockNode('input', { id: 'file_visible', type: 'file' });
    const visibleFileLabel = createMockNode('label', { attrs: { for: 'file_visible' }, control: visibleFileInput });

    const doc = createMockDoc({
        txt: textInput,
        chk: checkbox,
        rad: radio,
        file_hidden: fileInput,
        file_visible: visibleFileInput,
    });

    assert.equal(shouldIgnoreLabelClick(makeClickEvent(textInput), doc), false, 'clicking directly inside input must pass through');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(wrapLabel), doc), true, 'clicking wrapping label text outside text input must be ignored');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(checkboxLabel), doc), false, 'checkbox label must remain clickable');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(radioLabel), doc), false, 'radio label must remain clickable');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(composerFileLabel), doc), false, 'composer attach label must remain clickable');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(explicitFileLabel), doc), false, 'data-file-trigger label must remain clickable');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(mtcFileLabel), doc), false, 'mtc-file-label must remain clickable');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(fileRowHeading), doc), true, 'file-row heading label outside browse button must be ignored');
    assert.equal(shouldIgnoreLabelClick(makeClickEvent(visibleFileLabel), doc), true, 'visible file input label outside input must be ignored');
});

test('calendar syncExternalLabels never retargets external label[for] to the trigger button', () => {
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    const Controller = runInNewContext(`${classSource}; CalendarController`, { Date, t: () => '', CSS: { escape: (v) => v } });

    const labelAttrs = { for: 'neg-counter-estimated-delivery' };
    const extLabel = {
        id: '',
        getAttribute: (n) => labelAttrs[n] ?? null,
        setAttribute: (n, v) => { labelAttrs[n] = v; },
    };
    const triggerAttrs = {};
    const trigger = {
        id: 'neg-counter-estimated-delivery-trigger',
        hasAttribute: (n) => Object.hasOwn(triggerAttrs, n),
        setAttribute: (n, v) => { triggerAttrs[n] = v; },
    };
    const controller = Object.create(Controller.prototype);
    controller.native = [{ id: 'neg-counter-estimated-delivery' }];
    controller.nativeContainer = { contains: () => false };
    controller.trigger = trigger;
    controller.wrapper = {
        closest: () => ({
            querySelectorAll: (sel) => (sel === 'label[for="neg-counter-estimated-delivery"]' ? [extLabel] : []),
        }),
    };

    controller.syncExternalLabels();
    assert.equal(labelAttrs.for, 'neg-counter-estimated-delivery', 'label[for] must stay on hidden native input so clicking it never opens the calendar button');
    assert.equal(triggerAttrs['aria-labelledby'], 'neg-counter-estimated-delivery-external-label-0', 'trigger gets aria-labelledby when it lacks an accessible name');
});

test('portal entry points wire up form-label-guard and remove focus-on-label handlers from select components', () => {
    const appJs = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
    const authJs = readFileSync(new URL('../../resources/js/auth.js', import.meta.url), 'utf8');
    const searchable = readFileSync(new URL('../../resources/views/components/ui/searchable-select.blade.php', import.meta.url), 'utf8');
    const multi = readFileSync(new URL('../../resources/views/components/ui/multi-select.blade.php', import.meta.url), 'utf8');

    assert.match(appJs, /bootFormLabelGuard\(document\)/);
    assert.match(authJs, /bootFormLabelGuard\(document\)/);
    assert.doesNotMatch(searchable, /@click\.prevent="focusTrigger\(\)"/);
    assert.doesNotMatch(multi, /@click\.prevent="focusTrigger\(\)"/);
});

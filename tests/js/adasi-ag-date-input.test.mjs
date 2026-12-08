import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createAdasiAgDateInputClass,
    formatGridIsoDate,
    parseGridDateInput,
} from '../../resources/js/grid/adasi-ag-date-input.js';

function createFakeDom({ lang = 'en', regionalDisplayDate = null } = {}) {
    let activeElement = null;

    class El {
        constructor(tagName) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.disabled = false;
            this.hidden = false;
            this.tabIndex = 0;
            this.type = '';
            this.id = '';
            this.style = {};
            this.classList = {
                add: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.add(n));
                    this.className = [...set].join(' ');
                },
                remove: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.delete(n));
                    this.className = [...set].join(' ');
                },
                toggle: (name, force) => {
                    if (force === true) this.classList.add(name);
                    else if (force === false) this.classList.remove(name);
                    else if (this.classList.contains(name)) this.classList.remove(name);
                    else this.classList.add(name);
                },
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) {
            this.attrs.set(String(k), String(v));
            if (k === 'id') this.id = String(v);
        }
        getAttribute(k) { return this.attrs.has(String(k)) ? this.attrs.get(String(k)) : null; }
        hasAttribute(k) { return this.attrs.has(String(k)); }
        removeAttribute(k) { this.attrs.delete(String(k)); }
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            child.parentNode = null;
        }
        remove() {
            this.parentNode?.removeChild(this);
        }
        replaceChildren(...nodes) {
            this.children = [];
            for (const n of nodes) this.appendChild(n);
        }
        contains(target) {
            let cur = target;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        focus() {
            activeElement = this;
        }
        getBoundingClientRect() {
            return { top: 120, bottom: 146, left: 200, right: 360, width: 160, height: 26 };
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const list = this.listeners.get(type);
            if (!list) return;
            this.listeners.set(type, list.filter((f) => f !== fn));
        }
        dispatchEvent(evt) {
            const event = {
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() { this.propagationStopped = true; },
                stopImmediatePropagation() { this.immediateStopped = true; },
                defaultPrevented: false,
                propagationStopped: false,
                immediateStopped: false,
                target: this,
                ...evt,
            };
            let cur = this;
            while (cur) {
                for (const fn of cur.listeners.get(event.type) || []) {
                    fn(event);
                }
                if (event.propagationStopped) break;
                cur = cur.parentNode;
            }
            return event;
        }
        cloneNode() {
            const copy = new El(this.tagName);
            copy.className = this.className;
            copy.textContent = this.textContent;
            for (const [k, v] of this.attrs.entries()) copy.setAttribute(k, v);
            return copy;
        }
        matches(selector) {
            return selector.split(',').some((part) => {
                const s = part.trim();
                if (!s) return false;
                if (s.includes(':not([disabled])')) {
                    if (this.disabled) return false;
                    return this.matches(s.replace(':not([disabled])', ''));
                }
                if (s.includes('.')) {
                    const tokens = s.split('.').filter(Boolean);
                    return tokens.every((tok) => {
                        if (tok.startsWith('[')) return this.matches(tok);
                        return this.classList.contains(tok);
                    });
                }
                if (s.startsWith('[') && s.endsWith(']')) {
                    const inner = s.slice(1, -1);
                    const eq = inner.indexOf('=');
                    if (eq === -1) return this.hasAttribute(inner);
                    const k = inner.slice(0, eq);
                    const v = inner.slice(eq + 1).replace(/^["']|["']$/g, '');
                    return this.getAttribute(k) === v;
                }
                if (s.startsWith('#')) return this.id === s.slice(1);
                return this.tagName === s.toUpperCase();
            });
        }
        closest(selector) {
            let cur = this;
            while (cur) {
                if (cur.matches(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        querySelectorAll(selector) {
            const out = [];
            const walk = (node) => {
                for (const c of node.children) {
                    if (c.matches(selector)) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        }
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        }
    }

    const icons = new Map();
    for (const name of ['calendar-days', 'x', 'chevron-left', 'chevron-right']) {
        const svg = new El('svg');
        svg.setAttribute('data-icon-name', name);
        icons.set(name, { content: { firstElementChild: svg } });
    }

    const body = new El('body');
    const docListeners = new Map();
    const winListeners = new Map();

    const doc = {
        documentElement: { lang },
        body,
        get activeElement() { return activeElement; },
        createElement: (tag) => new El(tag),
        createTextNode: (text) => ({ nodeType: 3, textContent: String(text), parentNode: null, matches: () => false, children: [] }),
        querySelector: (sel) => {
            const m = sel.match(/^template\[data-adasi-grid-icon="([^"]+)"\]$/);
            if (m) return icons.get(m[1]) || null;
            return body.querySelector(sel);
        },
        querySelectorAll: (sel) => body.querySelectorAll(sel),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            docListeners.set(type, (docListeners.get(type) || []).filter((f) => f !== fn));
        },
        emitDoc: (type, evt = {}) => {
            const event = {
                type,
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() { this.propagationStopped = true; },
                stopImmediatePropagation() { this.immediateStopped = true; },
                defaultPrevented: false,
                propagationStopped: false,
                immediateStopped: false,
                ...evt,
            };
            for (const fn of [...(docListeners.get(type) || [])]) fn(event);
            return event;
        },
    };

    const win = {
        innerWidth: 1366,
        innerHeight: 768,
        requestAnimationFrame: (fn) => fn(),
        AdasiPreferences: regionalDisplayDate ? { displayDate: regionalDisplayDate } : undefined,
        addEventListener: (type, fn) => {
            if (!winListeners.has(type)) winListeners.set(type, []);
            winListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            winListeners.set(type, (winListeners.get(type) || []).filter((f) => f !== fn));
        },
    };

    doc.defaultView = win;
    return { doc, win, body, El, getActiveElement: () => activeElement };
}

test('parseGridDateInput and formatGridIsoDate handle calendar dates safely without timezone drift', () => {
    const parsed = parseGridDateInput('2026-12-08 00:00:00');
    assert.ok(parsed);
    assert.equal(parsed.iso, '2026-12-08');
    assert.equal(parsed.date.getFullYear(), 2026);
    assert.equal(parsed.date.getMonth(), 11);
    assert.equal(parsed.date.getDate(), 8);

    assert.equal(parseGridDateInput('2026-02-30'), null, 'Invalid calendar date must be rejected');
    assert.equal(parseGridDateInput('not-a-date'), null);
    assert.equal(parseGridDateInput(null), null);

    const formatted = formatGridIsoDate('2026-12-08', {
        doc: { documentElement: { lang: 'en' } },
        win: { AdasiPreferences: { displayDate: (iso, profile) => `${iso}|${profile}` } },
    });
    assert.equal(formatted, '2026-12-08|human');
});

test('AdasiAgDateInput renders zero native date inputs, opens ADASI calendar popup, selects/clears dates, and supports year picker & keyboard navigation', () => {
    const { doc, win, body, getActiveElement } = createFakeDom({
        lang: 'en',
        regionalDisplayDate: (iso) => {
            const map = { '2026-12-08': '08 Dec 2026', '2026-12-15': '15 Dec 2026', '2026-11-30': '30 Nov 2026' };
            return map[iso] || iso;
        },
    });

    const DateCompClass = createAdasiAgDateInputClass({
        i18n: {
            qbe: { date_placeholder: 'Select date', clear_date: 'Clear date' },
            calendar: {
                choose_date: 'Choose date',
                close: 'Close calendar',
                previous_month: 'Previous month',
                next_month: 'Next month',
                toggle_year: 'Toggle year selection',
                days: 'Calendar days',
                today: 'Today',
                clear: 'Clear',
                weekdays: ['M', 'T', 'W', 'T', 'F', 'S', 'S'],
                months: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
            },
        },
        doc,
        win,
    });

    let changedCount = 0;
    let clearedCount = 0;
    const comp = new DateCompClass();
    comp.init({
        location: 'floatingFilter',
        filterParams: {},
        onDateChanged: () => { changedCount += 1; },
        onDateCleared: () => { clearedCount += 1; },
    });

    const gui = comp.getGui();
    body.appendChild(gui);

    // Zero <input type="date"> anywhere in trigger or panel!
    assert.equal(gui.querySelectorAll('input').length, 0);
    assert.equal(comp.panel.querySelectorAll('input').length, 0);
    assert.ok(comp.panel.classList.contains('ui-calendar-panel--single'));
    assert.ok(comp.panel.classList.contains('ag-custom-component-popup'));

    // Placeholder ignores AG Grid's raw yyyy-mm-dd fallback
    comp.setInputPlaceholder('yyyy-mm-dd');
    assert.equal(comp.valueSpan.textContent, 'Select date');
    assert.equal(comp.clearBtn.hidden, true);

    // Set initial date programmatically (should NOT fire onDateChanged)
    comp.setDate(new Date(2026, 11, 8));
    assert.equal(changedCount, 0);
    assert.equal(comp.valueSpan.textContent, '08 Dec 2026');
    assert.equal(comp.clearBtn.hidden, false);
    const returnedDate = comp.getDate();
    assert.equal(returnedDate.getFullYear(), 2026);
    assert.equal(returnedDate.getMonth(), 11);
    assert.equal(returnedDate.getDate(), 8);
    // Mutating returned Date must not mutate internal state (immutability)
    returnedDate.setDate(1);
    assert.equal(comp.getDate().getDate(), 8);

    // Open calendar via trigger click -> mounted on body, panel open
    comp.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(comp.panel.hidden, false);
    assert.equal(comp.panel.parentNode, body);
    assert.equal(comp.triggerBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(getActiveElement()?.getAttribute('data-calendar-day'), '2026-12-08');

    // Keyboard navigation: ArrowDown (+7 days -> 2026-12-15) + Enter selects it
    const dec8Btn = comp.daysGridEl.querySelector('[data-calendar-day="2026-12-08"]');
    dec8Btn.dispatchEvent({ type: 'keydown', key: 'ArrowDown' });
    const dec15Btn = getActiveElement();
    assert.equal(dec15Btn?.getAttribute('data-calendar-day'), '2026-12-15');
    dec15Btn.dispatchEvent({ type: 'keydown', key: 'Enter' });

    assert.equal(changedCount, 1);
    assert.equal(comp.valueSpan.textContent, '15 Dec 2026');
    assert.equal(comp.panel.hidden, true);
    assert.equal(getActiveElement(), comp.triggerBtn);

    // Open again, toggle 9-year quick picker, step -9 years, Escape closes year panel FIRST without closing calendar
    comp.triggerBtn.dispatchEvent({ type: 'click' });
    comp.yearToggleBtn.dispatchEvent({ type: 'click' });
    assert.equal(comp.yearPanelEl.hidden, false);
    assert.equal(comp.yearPanelEl.querySelectorAll('[data-calendar-pick-year]').length, 9);

    const esc1 = doc.emitDoc('keydown', { key: 'Escape' });
    assert.equal(esc1.propagationStopped, true);
    assert.equal(comp.yearPanelEl.hidden, true);
    assert.equal(comp.panel.hidden, false, 'First Escape closes year panel only');

    // Second Escape closes calendar panel with stopPropagation (protecting parent AG Grid operator popup)
    const esc2 = doc.emitDoc('keydown', { key: 'Escape' });
    assert.equal(esc2.propagationStopped, true);
    assert.equal(comp.panel.hidden, true);
    assert.equal(getActiveElement(), comp.triggerBtn);

    // Inline clear × resets value & invokes onDateCleared
    comp.clearBtn.dispatchEvent({ type: 'click' });
    assert.equal(clearedCount, 1);
    assert.equal(comp.getDate(), null);
    assert.equal(comp.clearBtn.hidden, true);
    assert.equal(comp.valueSpan.textContent, 'Select date');

    // Two instances (inRange From & To): opening To closes From automatically
    const fromComp = new DateCompClass();
    fromComp.init({ location: 'filter', filterParams: {}, onDateChanged: () => {} });
    const toComp = new DateCompClass();
    toComp.init({ location: 'filter', filterParams: {}, onDateChanged: () => {} });
    body.appendChild(fromComp.getGui());
    body.appendChild(toComp.getGui());

    fromComp.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(fromComp.panel.hidden, false);
    toComp.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(fromComp.panel.hidden, true, 'Opening second calendar must close first');
    assert.equal(toComp.panel.hidden, false);

    // Disabled state closes open panel and hides clear
    toComp.setDate(new Date(2026, 11, 8));
    toComp.setDisabled(true);
    assert.equal(toComp.panel.hidden, true);
    assert.equal(toComp.triggerBtn.disabled, true);
    assert.equal(toComp.clearBtn.hidden, true);

    comp.destroy();
    fromComp.destroy();
    toComp.destroy();
    assert.equal(body.querySelectorAll('[data-adasi-ag-calendar-panel="true"]').length, 0, 'destroy() must remove calendar panels from document.body');
});

test('AdasiAgDateInput satisfies WCAG 2.2 ARIA structure, Label-in-Name, roving tabindex, bounds clamping, and orphan-close guards', () => {
    const { doc, win, body, El, getActiveElement } = createFakeDom({
        lang: 'en',
        regionalDisplayDate: (iso) => {
            const map = { '2026-12-08': '08 Dec 2026', '2026-12-15': '15 Dec 2026', '2027-03-10': '10 Mar 2027' };
            return map[iso] || iso;
        },
    });

    const DateCompClass = createAdasiAgDateInputClass({
        i18n: {
            qbe: { date_placeholder: 'Select date', clear_date: 'Clear date' },
            calendar: {
                choose_date: 'Choose date',
                close: 'Close calendar',
                previous_month: 'Previous month',
                next_month: 'Next month',
                toggle_year: 'Toggle year selection',
                days: 'Calendar days',
                today: 'Today',
                clear: 'Clear',
                weekdays: ['M', 'T', 'W', 'T', 'F', 'S', 'S'],
                months: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
            },
        },
        doc,
        win,
    });

    const comp = new DateCompClass();
    comp.init({ location: 'floatingFilter', filterParams: {}, onDateChanged: () => {} });
    const headerEl = new El('div');
    headerEl.className = 'ag-header';
    headerEl.getBoundingClientRect = () => ({ left: 20, right: 800, top: 80, bottom: 160, width: 780, height: 80 });
    const leftPinned = new El('div');
    leftPinned.className = 'ag-grid-pinned-left-cells';
    leftPinned.getBoundingClientRect = () => ({ left: 20, right: 200, top: 80, bottom: 160, width: 180, height: 80 });
    const rightPinned = new El('div');
    rightPinned.className = 'ag-grid-pinned-right-cells';
    rightPinned.getBoundingClientRect = () => ({ left: 660, right: 800, top: 80, bottom: 160, width: 140, height: 80 });
    const scrollingCells = new El('div');
    scrollingCells.className = 'ag-grid-scrolling-cells';
    headerEl.appendChild(leftPinned);
    headerEl.appendChild(scrollingCells);
    headerEl.appendChild(rightPinned);
    body.appendChild(headerEl);
    scrollingCells.appendChild(comp.getGui());

    // 1. ARIA structure: role="group" (never invalid role="grid" with bare buttons) and panel tabIndex=-1
    assert.equal(comp.daysGridEl.getAttribute('role'), 'group');
    assert.equal(comp.panel.tabIndex, -1);

    // 2. Label-in-Name when empty & data-adasi-base-label preservation across setDate/setInputAriaLabel
    comp.setInputAriaLabel('Due Date Filter Input');
    assert.equal(comp.triggerBtn.getAttribute('aria-label'), 'Due Date Filter Input: Select date');
    comp.triggerBtn.setAttribute('data-adasi-base-label', 'Filter Due Date, Equals');
    comp.setDate(new Date(2026, 11, 8));
    assert.equal(comp.triggerBtn.getAttribute('aria-label'), 'Filter Due Date, Equals: 08 Dec 2026');
    comp.setInputAriaLabel('Due Date Filter Input');
    assert.equal(comp.triggerBtn.getAttribute('aria-label'), 'Filter Due Date, Equals: 08 Dec 2026');

    // 3. Open -> roving tabindex has EXACTLY 1 day with tabIndex=0, aria-pressed instead of aria-selected, yearToggle includes month+year
    comp.triggerBtn.dispatchEvent({ type: 'click' });
    const dayBtns = comp.daysGridEl.querySelectorAll('[data-calendar-day]');
    const tabZeroDays = dayBtns.filter((b) => b.tabIndex === 0);
    assert.equal(tabZeroDays.length, 1, 'WAI-ARIA roving tabindex must expose exactly 1 focusable day');
    assert.equal(tabZeroDays[0].getAttribute('data-calendar-day'), '2026-12-08');
    assert.equal(tabZeroDays[0].getAttribute('aria-pressed'), 'true');
    assert.equal(tabZeroDays[0].getAttribute('aria-selected'), null, 'button role must not carry aria-selected');
    assert.equal(comp.yearToggleBtn.getAttribute('aria-label'), 'December 2026, Toggle year selection');
    const yearToggleText = comp.yearToggleBtn.children.map((c) => c.textContent).join('');
    assert.equal(yearToggleText, 'December 2026', 'month and year spans must be separated by whitespace for WCAG 2.5.3 Label in Name');
    assert.ok(comp.yearToggleBtn.getAttribute('aria-label').includes(yearToggleText));

    // Moving within same month updates roving tabindex to target day
    tabZeroDays[0].dispatchEvent({ type: 'keydown', key: 'ArrowDown' });
    assert.equal(getActiveElement()?.getAttribute('data-calendar-day'), '2026-12-15');
    assert.equal(comp.daysGridEl.querySelectorAll('[data-calendar-day]').filter((b) => b.tabIndex === 0).length, 1);
    assert.equal(comp.daysGridEl.querySelector('[data-calendar-day="2026-12-15"]').tabIndex, 0);

    // 4. External setDate(null) (e.g. AG Grid Reset button) closes open calendar so it is never orphaned
    comp.setDate(null);
    assert.equal(comp.panel.hidden, true, 'External setDate(null) must close an open calendar panel');
    assert.equal(comp.triggerBtn.getAttribute('aria-label'), 'Filter Due Date, Equals: Select date');

    // 5. Focus moving outside panel/gui closes open calendar cleanly
    comp.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(comp.panel.hidden, false);
    const outsideBtn = new El('button');
    body.appendChild(outsideBtn);
    doc.emitDoc('focusin', { target: outsideBtn });
    assert.equal(comp.panel.hidden, true, 'Focusing an element outside the calendar must close it');

    // 6. Horizontal scroll clipping trigger behind pinned columns closes open calendar
    comp.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(comp.panel.hidden, false);
    comp.triggerBtn.getBoundingClientRect = () => ({ left: 665, right: 810, top: 120, bottom: 146, width: 145, height: 26 });
    comp.reposition();
    assert.equal(comp.panel.hidden, true, 'Scrolling trigger behind pinned-right header must close calendar');

    // 7. Bounds clamping on open() when minValidDate excludes today + year picker disables out-of-range years
    const bounded = new DateCompClass();
    bounded.init({
        location: 'filter',
        filterParams: { minValidDate: '2027-03-10', maxValidDate: '2028-06-15' },
        onDateChanged: () => {},
    });
    body.appendChild(bounded.getGui());
    bounded.triggerBtn.dispatchEvent({ type: 'click' });
    assert.equal(bounded.viewYear, 2027);
    assert.equal(bounded.viewMonth, 2, 'open() must clamp initial month to minValidDate when today is out of bounds');
    assert.equal(bounded.daysGridEl.querySelector('[data-calendar-day="2027-03-10"]').tabIndex, 0);

    bounded.yearToggleBtn.dispatchEvent({ type: 'click' });
    assert.equal(bounded.yearPanelEl.querySelector('[data-calendar-pick-year="2026"]').disabled, true);
    assert.equal(bounded.yearPanelEl.querySelector('[data-calendar-pick-year="2027"]').disabled, false);
    assert.equal(bounded.yearPanelEl.querySelector('[data-calendar-pick-year="2029"]').disabled, true);
    assert.equal(bounded.yearToggleBtn.getAttribute('aria-label'), 'March 2027, Toggle year selection');

    comp.destroy();
    bounded.destroy();
});

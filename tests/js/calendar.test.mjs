import { installI18n } from './i18n-fixture.mjs';
globalThis.window = installI18n(globalThis.window || {});
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import {
    addLocalDays,
    addLocalMonths,
    compareIso,
    formatDateDisplay,
    formatMonthDisplay,
    isIsoDate,
    isIsoMonth,
    rangePresets,
} from '../../resources/js/calendar-core.js';

test('day range year selection clamps leap day without changing the selected range', () => {
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    const Controller = runInNewContext(`${classSource}; CalendarController`, { Date, t: () => '' });
    const controller = Object.create(Controller.prototype);
    const label = {};
    controller.dayGrid = { focusedDate: '2024-02-29', querySelector: (selector) => selector === '[data-calendar-year-label]' ? label : null };
    controller.draft = { start: '2024-02-29', end: '2024-03-02' };
    controller.toggleDayYearPanel = () => {};
    controller.announce = () => {};

    controller.selectDayYear(2025);
    assert.equal(controller.dayGrid.focusedDate, '2025-02-28');
    assert.equal(label.textContent, '2025');
    assert.deepEqual(controller.draft, { start: '2024-02-29', end: '2024-03-02' });

    controller.dayGrid.focusedDate = '2024-02-29';
    controller.selectDayYear(2028);
    assert.equal(controller.dayGrid.focusedDate, '2028-02-29');
});

test('error described-by sync reads the native inputs the controller actually owns', () => {
    // Regression: syncErrorDescribedBy() iterated undefined this.nativeInputs/this.nativeInput, so clearError()
    // threw at the top of open() and no range or single calendar panel could ever appear.
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    assert.doesNotMatch(source, /this\.nativeInputs?\b/);

    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    const Controller = runInNewContext(`${classSource}; CalendarController`, { Date, t: () => '' });
    const makeEl = () => ({ attrs: {}, getAttribute(n) { return this.attrs[n] ?? null; }, setAttribute(n, v) { this.attrs[n] = v; }, removeAttribute(n) { delete this.attrs[n]; } });
    const triggerEl = makeEl();
    const inputs = [makeEl(), makeEl()];
    const controller = Object.create(Controller.prototype);
    controller.type = 'range';
    controller.native = inputs;
    controller.error = { id: 'err' };
    controller.wrapper = { querySelector: () => triggerEl };

    controller.syncErrorDescribedBy(true);
    assert.equal(triggerEl.attrs['aria-describedby'], 'err');
    assert.equal(inputs[1].attrs['aria-describedby'], 'err');
    controller.syncErrorDescribedBy(false);
    assert.equal(inputs[0].getAttribute('aria-describedby'), null);
});

test('calendar core validates ISO day and month values without accepting invalid local dates', () => {
    assert.equal(isIsoDate('2026-02-28'), true);
    assert.equal(isIsoDate('2026-02-30'), false);
    assert.equal(isIsoMonth('2026-12'), true);
    assert.equal(isIsoMonth('2026-13'), false);
});

test('calendar core uses local arithmetic across a month and year boundary', () => {
    assert.equal(addLocalDays('2026-01-01', -1), '2025-12-31');
    assert.equal(addLocalMonths('2026-01', -1), '2025-12');
    assert.equal(addLocalMonths('2026-12', 1), '2027-01');
});

test('calendar core formats display values independently from submitted ISO values', () => {
    assert.match(formatDateDisplay('2026-08-14'), /14 Aug 2026/);
    assert.match(formatMonthDisplay('2026-08'), /Aug 2026/);
});

test('calendar presets remain correct across month and year boundaries', () => {
    const date = new Date(2026, 0, 2);
    const dayPresets = rangePresets('day', date);
    const monthPresets = rangePresets('month', date);

    assert.deepEqual(dayPresets.find((preset) => preset.id === 'last-7-days'), {
        id: 'last-7-days', label: 'Last 7 days', start: '2025-12-27', end: '2026-01-02',
    });
    assert.deepEqual(monthPresets.find((preset) => preset.id === 'last-3-months'), {
        id: 'last-3-months', label: 'Last 3 months', start: '2025-11', end: '2026-01',
    });
});

test('every caller of bootAdasiCalendars waits for the single in-flight engine load', async () => {
    // Regression: app.js starts the engine import at startup, then the price comparison page calls
    // AdasiCalendar.initialize() on DOMContentLoaded while that import is still pending. initializeAdasiCalendars()
    // retries through `bootAdasiCalendars().then(...)`, so a second boot call must not settle before the first.
    // It used to return an already-resolved promise, so the retry re-entered itself on every microtask, the import
    // could never complete, and the page loaded forever.
    const { spawnSync } = await import('node:child_process');
    const calendarUrl = new URL('../../resources/js/calendar.js', import.meta.url).href;
    // calendar.js uses extensionless Vite-style imports, which plain Node cannot resolve.
    const hook = "export async function resolve(specifier, context, next) { try { return await next(specifier, context); } catch (error) { if (specifier.startsWith('.') && !/\\.[a-z]+$/.test(specifier)) return next(specifier + '.js', context); throw error; } }";
    const script = `
        import { register } from 'node:module';
        register('data:text/javascript,' + encodeURIComponent(${JSON.stringify(hook)}));
        globalThis.window = globalThis;
        window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
        globalThis.document = { querySelectorAll: () => [] };
        const { bootAdasiCalendars } = await import(${JSON.stringify(calendarUrl)});
        const order = [];
        const first = bootAdasiCalendars();
        const second = bootAdasiCalendars();
        first.then(() => order.push('first'));
        second.then(() => order.push('second'));
        await Promise.all([first, second]);
        console.log(order.join(','));
    `;
    const result = spawnSync(process.execPath, ['--input-type=module', '--eval', script], { encoding: 'utf8', timeout: 5000, killSignal: 'SIGKILL' });

    assert.equal(result.error?.code, undefined, 'boot must not spin forever: ' + (result.error?.message ?? ''));
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout.trim(), 'first,second');
});

test('calendar reposition clears stale desktop coordinates in mobile sheet mode and clamps narrow desktop popovers', () => {
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    let mobile = false;
    const windowMock = { innerWidth: 280, innerHeight: 400 };
    const Controller = runInNewContext(`${classSource}; CalendarController`, {
        Date,
        t: () => '',
        window: windowMock,
        getComputedStyle: () => ({ getPropertyValue: () => '8' }),
        MOBILE_BREAKPOINT: { get matches() { return mobile; } },
    });

    const controller = Object.create(Controller.prototype);
    const panelClasses = new Set();
    const attrs = new Map();
    const triggerAttrs = new Map();
    controller.isOpen = true;
    controller.type = 'single';
    controller.panel = {
        hidden: false,
        style: { maxWidth: '', top: '', left: '', right: '' },
        classList: { toggle: (name, force) => (force ? panelClasses.add(name) : panelClasses.delete(name)) },
        setAttribute: (name, value) => attrs.set(name, String(value)),
        getBoundingClientRect: () => ({ width: 264, height: 320 }),
    };
    controller.trigger = {
        getBoundingClientRect: () => ({ left: 220, bottom: 260, top: 220 }),
        setAttribute: (name, value) => triggerAttrs.set(name, String(value)),
    };
    controller.wrapper = { querySelector: () => null };
    controller.boundaryTriggers = [];
    controller.dayGrid = { setAttribute() {} };

    // Narrow desktop viewport (e.g. direct/non-embedded frame): never produce negative left or clip right.
    controller.reposition();
    assert.equal(panelClasses.has('ui-calendar-panel--popover'), true);
    assert.equal(panelClasses.has('ui-calendar-panel--sheet'), false);
    assert.equal(controller.panel.style.maxWidth, '264px');
    assert.equal(controller.panel.style.left, '8px');
    assert.equal(controller.panel.style.top, '72px');
    assert.equal(attrs.get('aria-modal'), 'false');
    assert.equal(triggerAttrs.get('aria-expanded'), 'true');

    // Entering mobile sheet mode (e.g. narrow workspace iframe < 992px): clear stale desktop coords.
    mobile = true;
    controller.reposition();
    assert.equal(panelClasses.has('ui-calendar-panel--sheet'), true);
    assert.equal(panelClasses.has('ui-calendar-panel--popover'), false);
    assert.equal(controller.panel.style.top, '');
    assert.equal(controller.panel.style.left, '');
    assert.equal(controller.panel.style.right, '');
    assert.equal(controller.panel.style.maxWidth, '');
    assert.equal(attrs.get('aria-modal'), 'true');

    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(appCss, /\.ui-calendar-panel--sheet\s*\{[^}]*inset-inline:\s*0;[^}]*left:\s*0;[^}]*right:\s*0;[^}]*top:\s*auto;/s);
    assert.match(appCss, /\.ui-calendar-panel--single\s*\{[^}]*width:\s*min\(312px,\s*calc\(100vw\s*-\s*1rem\)\)/s);
});

test('required date validation skips formnovalidate submitters and dates inside a disabled fieldset', () => {
    // Regression: the payment voucher form keeps a required Entertainment date inside a hidden, disabled
    // fieldset. Its submit listener ignored both the disabled ancestor and formnovalidate, so Save draft
    // and Submit for every other claim type were silently cancelled.
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    const Controller = runInNewContext(`${classSource}; CalendarController`, { Date, t: (key) => key });

    const build = ({ fieldsetDisabled = false, connected = true } = {}) => {
        const listeners = [];
        const form = { noValidate: false, addEventListener: (type, fn) => listeners.push(fn) };
        const controller = Object.create(Controller.prototype);
        const errors = [];
        controller.type = 'single';
        controller.wrapper = {
            isConnected: connected,
            classList: { contains: () => false },
            dataset: { calendarRequired: 'true' },
            closest: () => form,
            scrollIntoView: () => { controller.revealed = true; },
        };
        controller.trigger = { disabled: false, focus: () => {} };
        controller.native = [{ value: '', min: '', max: '', matches: (selector) => selector === ':disabled' && fieldsetDisabled }];
        controller.setError = (message) => errors.push(message);
        controller.installFormValidation();
        const submit = (submitter = {}) => {
            const event = { submitter, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
            listeners.forEach((fn) => fn(event));
            return event.defaultPrevented;
        };
        return { controller, errors, submit };
    };

    const hidden = build({ fieldsetDisabled: true });
    assert.equal(hidden.submit({ formNoValidate: false }), false, 'disabled fieldset date must not block submit');
    assert.deepEqual(hidden.errors, []);

    const draft = build();
    assert.equal(draft.submit({ formNoValidate: true }), false, 'formnovalidate (Save draft) must not be blocked');
    assert.deepEqual(draft.errors, []);

    const visible = build();
    assert.equal(visible.submit({ formNoValidate: false }), true, 'an empty visible required date still blocks submit');
    assert.deepEqual(visible.errors, ['js.calendar.required']);
    assert.equal(visible.controller.revealed, true, 'the blocking date is scrolled into view');

    const detached = build({ connected: false });
    assert.equal(detached.submit({ formNoValidate: false }), false, 'removed repeater date-picker must not block submit');
    assert.deepEqual(detached.errors, []);
});

const closedDayHarness = ({ native = '', today = '2027-03-03', closed = { '2027-03-10': 'Idul <b>Fitri</b>', '2027-03-11': 'Cuti Bersama' } } = {}) => {
    const source = readFileSync(new URL('../../resources/js/calendar.js', import.meta.url), 'utf8');
    const classSource = source.slice(source.indexOf('class CalendarController'), source.indexOf('export function initializeAdasiCalendars'));
    const element = (tag) => ({
        tag, attrs: {}, children: [], className: '', textContent: '', dataset: {}, disabled: false, tabIndex: 0, hidden: false,
        setAttribute(name, value) { this.attrs[name] = String(value); },
        getAttribute(name) { return this.attrs[name] ?? null; },
        removeAttribute(name) { delete this.attrs[name]; },
        append(...nodes) { this.children.push(...nodes); },
        appendChild(node) { this.children.push(node); return node; },
        replaceChildren(...nodes) { this.children = nodes.flatMap((node) => (node.tag === '#fragment' ? node.children : [node])); },
        classList: { toggle() {}, add() {}, remove() {} },
    });
    const document = { createElement: element, createDocumentFragment: () => element('#fragment') };
    const Controller = runInNewContext(`${classSource}; CalendarController`, {
        Date, t: (key) => key, document, isIsoDate, compareIso, formatDateDisplay, localToday: () => today,
    });

    const controller = Object.create(Controller.prototype);
    Object.assign(controller, {
        type: 'single',
        draft: native,
        native: [{ value: native, min: '', max: '' }],
        allowedDays: [3],
        allowedDaysMessage: 'Wednesday only',
        viewDate: new Date(2027, 2, 1),
        closedDates: closed === null ? null : controller.parseClosedDates(JSON.stringify(closed)),
        closedMessage: 'Closed on :date (:name).',
        closedDayLabel: 'closed: :name',
        closedListLabel: 'Closed:',
        daysGrid: element('div'),
        calendarBody: element('div'),
        todayBtn: element('button'),
    });
    controller.errors = [];
    controller.messages = [];
    controller.setError = (message) => controller.errors.push(message);
    controller.announce = (message) => controller.messages.push(message);
    controller.commits = 0;
    controller.commitSingle = () => { controller.commits += 1; };
    const day = (iso) => controller.daysGrid.children.find((button) => button.dataset.calendarDay === iso);
    const closedLine = () => controller.calendarBody.children[0];

    return { controller, day, closedLine };
};

test('a closed day stays focusable, is marked disabled and names the holiday', () => {
    const { controller, day } = closedDayHarness();
    controller.renderSingleCalendar();

    const closed = day('2027-03-10');
    assert.equal(closed.getAttribute('aria-disabled'), 'true');
    assert.equal(closed.disabled, false);
    assert.equal(closed.tabIndex, 0);
    assert.match(closed.className, /is-closed/);
    assert.equal(closed.getAttribute('aria-label'), '10 js.calendar.month_3 2027, closed: Idul <b>Fitri</b>');
    assert.equal(controller.isDayDisallowed('2027-03-10'), true);

    assert.equal(day('2027-03-17').getAttribute('aria-disabled'), null);
    assert.equal(day('2027-03-17').disabled, false);

    // A holiday on a day the picker never offers stays an ordinary disabled day.
    assert.equal(day('2027-03-11').disabled, true);
    assert.doesNotMatch(day('2027-03-11').className, /is-closed/);
});

test('the panel lists the closed days of the shown month as plain text', () => {
    const { controller, closedLine } = closedDayHarness();
    controller.renderSingleCalendar();

    assert.equal(closedLine().hidden, false);
    assert.equal(closedLine().textContent, `Closed: ${formatDateDisplay('2027-03-10')} (Idul <b>Fitri</b>)`);
    assert.equal(closedLine().children.length, 0);

    controller.viewDate = new Date(2027, 3, 1);
    controller.renderSingleCalendar();
    assert.equal(closedLine().hidden, true);
    assert.equal(closedLine().textContent, '');
    assert.equal(controller.calendarBody.children.length, 1, 'the line is reused, not appended again');

    controller.closedDates = {
        '2027-03-10': 'Nyepi',
        '2027-03-24': 'Idul Fitri',
    };
    controller.viewDate = new Date(2027, 2, 1);
    controller.renderSingleCalendar();
    assert.equal(
        closedLine().textContent,
        `Closed: ${formatDateDisplay('2027-03-10')} (Nyepi), ${formatDateDisplay('2027-03-24')} (Idul Fitri)`,
    );
    assert.equal(closedLine().textContent.includes(';'), false);
});

test('clicking a closed day selects nothing and says why', () => {
    const { controller, day } = closedDayHarness();
    let click;
    controller.daysGrid.addEventListener = (type, listener) => { click = listener; };
    controller.installSingleCalendar();
    controller.renderSingleCalendar();

    click({ target: { closest: () => day('2027-03-10') } });
    assert.equal(controller.commits, 0);
    assert.equal(controller.draft, '');
    assert.deepEqual(controller.messages, [`Closed on ${formatDateDisplay('2027-03-10')} (Idul <b>Fitri</b>).`]);

    click({ target: { closest: () => day('2027-03-17') } });
    assert.equal(controller.commits, 1);
});

test('Today on a closed day explains the holiday instead of selecting it', () => {
    const { controller } = closedDayHarness({ today: '2027-03-10' });
    controller.renderSingleCalendar();
    assert.equal(controller.todayBtn.disabled, false);

    controller.onTodayClick();
    assert.equal(controller.commits, 0);
    assert.deepEqual(controller.errors, [`Closed on ${formatDateDisplay('2027-03-10')} (Idul <b>Fitri</b>).`]);
});

test('a stored value on a closed day is reported with the holiday name', () => {
    const { controller } = closedDayHarness({ native: '2027-03-10' });
    assert.equal(controller.validationError(), `Closed on ${formatDateDisplay('2027-03-10')} (Idul <b>Fitri</b>).`);

    controller.native[0].value = '2027-03-17';
    assert.equal(controller.validationError(), '');
});

test('without closed dates, or with unreadable data, every Wednesday stays selectable', () => {
    const { controller, day } = closedDayHarness({ closed: null });
    controller.renderSingleCalendar();
    assert.equal(day('2027-03-10').getAttribute('aria-disabled'), null);
    assert.equal(controller.isDayDisallowed('2027-03-10'), false);
    assert.equal(controller.calendarBody.children.length, 0);

    for (const raw of [undefined, '', 'not json', '[]', '"x"']) {
        assert.equal(controller.parseClosedDates(raw), null, String(raw));
    }
});

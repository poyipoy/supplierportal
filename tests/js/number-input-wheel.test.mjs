import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function bootNumberHelper({ withPopover = false, innerHeight = 768 } = {}) {
    const listeners = [];
    const docRoot = { clientWidth: 1280, clientHeight: innerHeight };
    let createdBadge = null;
    const documentMock = {
        readyState: 'complete',
        activeElement: null,
        documentElement: docRoot,
        body: { appendChild() {} },
        addEventListener(type, handler, options) {
            listeners.push({ type, handler, options });
        },
        createElement(tag) {
            if (tag === 'span') {
                return { className: '', textContent: '' };
            }
            const classes = new Set();
            const attrs = new Map();
            let popoverOpen = false;
            const badge = {
                className: '',
                children: [],
                offsetWidth: 160,
                offsetHeight: 26,
                style: {},
                classList: {
                    add(c) { classes.add(c); },
                    remove(c) { classes.delete(c); },
                    contains(c) { return classes.has(c); },
                },
                setAttribute(k, v) { attrs.set(k, String(v)); },
                getAttribute(k) { return attrs.get(k) ?? null; },
                replaceChildren(...nodes) { this.children = nodes; },
                matches(sel) { return sel === ':popover-open' ? popoverOpen : false; },
            };
            if (withPopover) {
                badge.popover = 'manual';
                badge.showPopover = () => { popoverOpen = true; };
                badge.hidePopover = () => { popoverOpen = false; };
            }
            createdBadge = badge;
            return badge;
        },
        querySelector() {
            return null;
        },
    };
    const windowMock = {
        AdasiI18n: { t: (k, r) => (r ? `${k}:${r.value}` : k) },
        addEventListener() {},
        requestAnimationFrame: (cb) => { cb(); return 1; },
        scrollY: 0,
        scrollX: 0,
        innerWidth: 1280,
        innerHeight,
    };

    const source = readFileSync(new URL('../../resources/js/number-input-helper.js', import.meta.url), 'utf8');
    vm.runInNewContext(source, { window: windowMock, document: documentMock });

    return { listeners, documentMock, getBadge: () => createdBadge };
}

test('wheel blurs only focused editable number inputs in capture passive mode', () => {
    const { listeners, documentMock } = bootNumberHelper();
    const wheelEntry = listeners.find((entry) => entry.type === 'wheel');
    assert.ok(wheelEntry, 'wheel listener should be registered');
    assert.equal(wheelEntry.options?.capture, true);
    assert.equal(wheelEntry.options?.passive, true);

    let blurred = 0;
    const focusedNumberInput = {
        tagName: 'INPUT',
        type: 'number',
        readOnly: false,
        disabled: false,
        blur() {
            blurred++;
            documentMock.activeElement = null;
        },
    };
    documentMock.activeElement = focusedNumberInput;
    wheelEntry.handler({ target: focusedNumberInput });
    assert.equal(blurred, 1, 'focused number input must blur on wheel');

    // Unfocused number input should not trigger blur.
    let unfocusedBlurred = 0;
    const unfocusedNumberInput = {
        tagName: 'INPUT',
        type: 'number',
        readOnly: false,
        disabled: false,
        blur() { unfocusedBlurred++; },
    };
    documentMock.activeElement = null;
    wheelEntry.handler({ target: unfocusedNumberInput });
    assert.equal(unfocusedBlurred, 0);

    // Focused text input or readonly number input should not blur.
    let textBlurred = 0;
    const textInput = {
        tagName: 'INPUT',
        type: 'text',
        readOnly: false,
        disabled: false,
        blur() { textBlurred++; },
    };
    documentMock.activeElement = textInput;
    wheelEntry.handler({ target: textInput });
    assert.equal(textBlurred, 0);

    let readonlyBlurred = 0;
    const readonlyNumber = {
        tagName: 'INPUT',
        type: 'number',
        readOnly: true,
        disabled: false,
        blur() { readonlyBlurred++; },
    };
    documentMock.activeElement = readonlyNumber;
    wheelEntry.handler({ target: readonlyNumber });
    assert.equal(readonlyBlurred, 0);
});

test('decimal IDR inputs show formatted preview badge >= 1000, flip below near top edge, and dismiss on Escape', () => {
    const { listeners, getBadge } = bootNumberHelper({ withPopover: true, innerHeight: 768 });
    const focusin = listeners.find((entry) => entry.type === 'focusin').handler;
    const inputEvt = listeners.find((entry) => entry.type === 'input').handler;
    const keydown = listeners.find((entry) => entry.type === 'keydown').handler;

    const makeDecimalInput = (value, rectTop = 200) => ({
        tagName: 'INPUT',
        type: 'text',
        value,
        isConnected: true,
        dataset: { formatNumber: 'true', minThreshold: '1000', unit: 'IDR' },
        classList: { contains: () => false },
        getAttribute: () => '',
        getBoundingClientRect: () => ({
            top: rectTop,
            bottom: rectTop + 40,
            left: 100,
            right: 340,
        }),
    });

    // Below threshold (< 1000): badge must stay hidden.
    const smallInput = makeDecimalInput('500');
    focusin({ target: smallInput });
    assert.equal(getBadge(), null);

    // At >= 1000: shows formatted value + IDR + compact label via Top-Layer popover.
    const bigInput = makeDecimalInput('1500000', 200);
    inputEvt({ target: bigInput });
    const badge = getBadge();
    assert.ok(badge);
    assert.equal(badge.getAttribute('popover'), 'manual');
    assert.equal(badge.matches(':popover-open'), true);
    assert.equal(badge.classList.contains('is-visible'), true);
    assert.equal(badge.children[0].textContent, '1,500,000 IDR');
    assert.equal(badge.children[1].textContent, '(js.number.million:1.5)');
    assert.equal(badge.style.top, '168px', 'renders above input when space permits');

    // Near top viewport edge: flips below input so focused control is never obscured (WCAG 2.4.11).
    const topEdgeInput = makeDecimalInput('250000', 12);
    focusin({ target: topEdgeInput });
    assert.equal(badge.style.top, '58px', 'flips below rect.bottom + 6 near top edge');

    // Pressing Escape dismisses badge cleanly (WCAG 1.4.13).
    keydown({ key: 'Escape' });
    assert.equal(badge.classList.contains('is-visible'), false);
    assert.equal(badge.matches(':popover-open'), false);
});

test('Payment Voucher and Claim/Settlement Blade views attach IDR tooltip metadata to all nominal inputs', () => {
    const read = (relPath) => readFileSync(new URL(`../../${relPath}`, import.meta.url), 'utf8');

    const pvCreate = read('resources/views/payment-vouchers/create.blade.php');
    for (const name of ['dpp_amount', 'ppn_amount', 'pph_amount', 'bank_fee']) {
        assert.match(pvCreate, new RegExp(`name="${name}"[\\s\\S]{0,400}data-unit="IDR"`), `payment-vouchers/create ${name} must carry data-unit="IDR"`);
    }

    const entFields = read('resources/views/ga/claims/partials/entertainment-fields.blade.php');
    assert.match(entFields, /itemFieldName\(itemIdx,\s*'amount'\)[\s\S]{0,300}data-format-number="true"[\s\S]{0,120}data-min-threshold="1000"[\s\S]{0,120}data-unit="IDR"/);

    const claimCreate = read('resources/views/employee/claims/create.blade.php');
    assert.match(claimCreate, /name="amount"[\s\S]{0,300}data-format-number="true"[\s\S]{0,120}data-min-threshold="1000"[\s\S]{0,120}data-unit="IDR"/);

    const settlementForm = read('resources/views/ga/settlements/form.blade.php');
    assert.match(settlementForm, /name="realization_amount"[\s\S]{0,300}data-format-number="true"[\s\S]{0,120}data-min-threshold="1000"[\s\S]{0,120}data-unit="IDR"/);

    for (const resubmitView of ['resources/views/employee/claims/show.blade.php', 'resources/views/finance/ga-claims/show.blade.php']) {
        assert.match(read(resubmitView), /name="amount"[\s\S]{0,500}data-unit="IDR"/);
    }
});

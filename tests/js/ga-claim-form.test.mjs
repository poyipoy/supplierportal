import test from 'node:test';
import assert from 'node:assert/strict';
import {
    gaClaimForm,
    gaSettlementForm,
    nominativeCompleteness,
    settlementOutcome,
    sumEntertainmentCents,
    sumUpdCents,
    emptyUpdItem,
    centsToDecimalString,
    requiresSupportingAttachment,
    computeUpdKmSummary,
} from '../../resources/js/ga-claim-form.js';

const completeEvent = {
    given_on: '2026-08-03',
    venue_name: 'Segoorih',
    venue_address: 'Semarang',
    type: 'dinner',
    amount: '226500',
    total_person: '6',
    relations: [
        { name: 'Doddy', position: 'Purchasing', company: 'PT. Nerangi Sarana Karya', business_type: 'Workshop' },
        { name: 'Iddo', position: 'Engineering', company: 'PT. Nerangi Sarana Karya', business_type: 'Workshop' },
    ],
};

test('completeness checks all ten nominative columns across multiple events', () => {
    const ok = nominativeCompleteness({
        items: [completeEvent],
        other_type: 'other',
    });
    assert.equal(ok.filledCount, 10);
    assert.equal(ok.total, 10);

    const missing = nominativeCompleteness({
        items: [
            completeEvent,
            {
                ...completeEvent,
                type: 'other',
                type_note: '',
                amount: '0',
                total_person: '1', // less than 2 relations
                relations: [
                    { name: 'Budi', position: '', company: 'PT X', business_type: '' },
                    { name: 'Maya', position: 'Staff', company: 'PT X', business_type: 'Workshop' },
                ],
            },
        ],
        other_type: 'other',
    });

    assert.equal(missing.items.type, false, 'Other requires a note');
    assert.equal(missing.items.value, false, 'Zero amount is incomplete');
    assert.equal(missing.items.total_person, false, 'total_person must be >= relations length');
    assert.equal(missing.items.position, false);
    assert.equal(missing.items.business_type, false);
    assert.equal(missing.filledCount, 5);
});

test('settlement outcome is derived from the realization in exact cents', () => {
    assert.deepEqual(settlementOutcome(100000000, '750000.50'), { outcome: 'REFUND', differenceCents: 24999950 });
    assert.deepEqual(settlementOutcome(100000000, '1250000'), { outcome: 'SHORTFALL', differenceCents: 25000000 });
    assert.deepEqual(settlementOutcome(100000000, '1000000.00'), { outcome: 'BALANCED', differenceCents: 0 });
    assert.equal(settlementOutcome(100000000, '').outcome, null);
    assert.equal(settlementOutcome(100000000, '1.000.000').outcome, null);
});

test('multi-event editor sums exact cents, caps events and relations, and bumps total_person safely', () => {
    const form = gaClaimForm({
        claimType: 'Entertainment Sales',
        maxItems: 2,
        maxRelations: 2,
        labels: {
            eventAdded: 'event :row added',
            eventRemoved: 'event :row removed',
            relationAdded: 'row :row added',
            relationRemoved: 'row :row removed',
        },
    });

    assert.equal(form.items.length, 1);
    form.items[0].amount = '226500';
    form.items[0].total_person = '6';

    // Adding a second relation must not decrease an already higher total_person (6).
    form.addRelation(0);
    assert.equal(form.items[0].relations.length, 2);
    assert.equal(form.items[0].total_person, '6');

    // Adding beyond maxRelations is capped.
    form.addRelation(0);
    assert.equal(form.items[0].relations.length, 2);

    // Adding a second event works up to maxItems and aggregates totals cleanly.
    form.addItem();
    assert.equal(form.items.length, 2);
    assert.equal(form.announcement, 'event 2 added');
    form.items[1].amount = '187000';
    form.items[1].total_person = '1';
    form.addRelation(1);
    assert.equal(form.items[1].total_person, '2', 'total_person auto-bumps when relations exceed it');

    assert.equal(form.totalAmountCents, 41350000);
    assert.equal(form.totalAmountDecimal, '413500.00');
    assert.equal(form.formattedTotalAmount, 'Rp 413.500,00');
    assert.equal(sumEntertainmentCents(form.items), 41350000);
    assert.equal(centsToDecimalString(41350000), '413500.00');

    // Removing down to 1 relation keeps one empty row; suggestion fills a blank row.
    form.removeRelation(0, 1);
    form.removeRelation(0, 0);
    assert.equal(form.items[0].relations.length, 1);
    form.pickSuggestion(0, {
        target: {
            value: 'x',
            selectedOptions: [{ dataset: { name: 'Maya', position: 'Supervisor', company: 'PT Y', businessType: 'Manufaktur' } }],
        },
    });
    assert.deepEqual(form.items[0].relations, [{ name: 'Maya', position: 'Supervisor', company: 'PT Y', business_type: 'Manufaktur' }]);
    assert.equal(form.isImmediate, true);

    form.removeItem(1);
    assert.equal(form.items.length, 1);
    assert.equal(form.isSupportingOptional, true);
    assert.equal(requiresSupportingAttachment('Entertainment Sales'), false);
    assert.equal(requiresSupportingAttachment('UPD Employee'), false);
    assert.equal(requiresSupportingAttachment('UPD Sales'), false);
    assert.equal(requiresSupportingAttachment('Advance Payment'), false);
    assert.equal(requiresSupportingAttachment('Business Travel'), true);
    assert.equal(requiresSupportingAttachment('Reimburse/Claim'), true);
});

test('computeUpdKmSummary computes decimal odometer difference, accepts zero, and flags km_after < km_before', () => {
    assert.deepEqual(computeUpdKmSummary({ km_before: '1200.50', km_after: '1265.75' }), { invalidOrder: false, text: '65.25' });
    assert.deepEqual(computeUpdKmSummary({ km_before: '0', km_after: '0' }), { invalidOrder: false, text: '0.00' });
    assert.deepEqual(computeUpdKmSummary({ km_before: '100', km_after: '99.50' }), { invalidOrder: true, text: '' });
    assert.deepEqual(computeUpdKmSummary({ km_before: '100', km_after: '' }), { invalidOrder: false, text: '' });
});

test('settlement form auto-derives realization and outcome from multi-event entertainment totals', () => {
    const personalForm = gaSettlementForm({
        advanceAmount: '1000000.00',
        realization: '750000',
        isEntertainment: false,
        labels: { outcomeRefund: 'Sisa :amount' },
    });
    assert.equal(personalForm.outcome, 'REFUND');
    assert.equal(personalForm.outcomeMessage, 'Sisa Rp 250.000,00');

    const entForm = gaSettlementForm({
        advanceAmount: '300000.00',
        isEntertainment: true,
        items: [
            { ...completeEvent, amount: '226500' },
            { ...completeEvent, venue_name: 'Kopi Nako', amount: '187000' },
        ],
        labels: { outcomeShortfall: 'Kurang :amount' },
    });
    entForm.refresh();
    assert.equal(entForm.realization, '413500.00');
    assert.equal(entForm.outcome, 'SHORTFALL');
    assert.equal(entForm.outcomeMessage, 'Kurang Rp 113.500,00');
});

test('initEventCard clears stale date values, syncs form a11y, and combobox Enter respects IME composition', () => {
    const prevWindow = globalThis.window;
    let calendarInitCount = 0;
    let calendarCloseCount = 0;
    let a11ySyncedEl = null;

    globalThis.window = {
        AdasiCalendar: {
            initialize() { calendarInitCount += 1; },
            closeActive() { calendarCloseCount += 1; },
        },
        AdasiFormA11y: {
            syncContainer(el) { a11ySyncedEl = el; },
        },
    };

    try {
        const form = gaClaimForm({ claimType: 'Entertainment Sales' });
        const nativeDate = { value: '2026-08-03' };
        const fakeCard = {
            querySelector: (sel) => (sel === '[data-calendar-native-input]' ? nativeDate : null),
            querySelectorAll: () => [],
            getAttribute: () => null,
            setAttribute: () => {},
        };

        // Blank event item must wipe any stale template value before AdasiCalendar initializes.
        form.initEventCard(fakeCard, form.items[0], 'ss-ent');
        assert.equal(nativeDate.value, '');
        assert.equal(calendarInitCount, 1);
        assert.equal(a11ySyncedEl, fakeCard);

        // IME composing Enter must NOT preventDefault or select an option.
        form.items[0]._searchOpen = true;
        form.items[0]._searchResults = [{ label: 'Doddy', dataset: { name: 'Doddy', position: 'Purchasing', company: 'PT X', businessType: 'Workshop' } }];
        form.items[0]._searchHighlighted = 0;

        let prevented = false;
        form.confirmRelationSearch(0, { isComposing: true, preventDefault() { prevented = true; } });
        assert.equal(prevented, false);
        assert.equal(form.items[0].relations[0].name, '');

        form.confirmRelationSearch(0, { isComposing: false, keyCode: 229, preventDefault() { prevented = true; } });
        assert.equal(prevented, false);
        assert.equal(form.items[0].relations[0].name, '');

        // Normal Enter selects the highlighted option and prevents form submission.
        form.confirmRelationSearch(0, { isComposing: false, keyCode: 13, preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        assert.equal(form.items[0].relations[0].name, 'Doddy');

        // Removing an event closes any open calendar layer so popups are never orphaned.
        form.addItem();
        form.removeItem(1);
        assert.equal(calendarCloseCount, 1);
    } finally {
        globalThis.window = prevWindow;
    }
});

test('UPD multi-row editor computes exact cents, composes YYYY-MM period, and evaluates dynamic requiresDeptHead', () => {
    const form = gaClaimForm({
        claimType: 'UPD Employee',
        updPeriod: '2026-12',
        updNpk: '5391',
        updItems: [
            { item_date: '2026-11-24', claim_description: 'BENSIN', destination: 'SPBU LIPPO', eligibility_code: 'E', amount: '400010' },
            { item_date: '2026-11-25', claim_description: 'TOL KARAWANG', eligibility_code: 'NE', km_over_60: '70 km', amount: '27000' },
        ],
        deptHeadRequiredTypes: ['Advance Payment', 'UPD Employee'],
        labels: {
            updRowAdded: 'Line :row added',
            updRowRemoved: 'Line :row removed',
        },
    });

    assert.equal(form.isUpd, true);
    assert.equal(form.isImmediate, true);
    assert.equal(form.requiresDeptHead, true);
    assert.equal(form.updPeriod, '2026-12');
    assert.equal(form.updNpk, '5391');
    assert.equal(form.updTotalCents, 42701000);
    assert.equal(form.updTotalDecimal, '427010.00');
    assert.equal(form.formattedUpdTotal, 'Rp 427.010,00');
    assert.equal(sumUpdCents(form.updItems), 42701000);

    form.addUpdItem();
    assert.equal(form.updItems.length, 3);
    assert.equal(form.updItems[2].item_date, '2026-11-25', 'New UPD line inherits previous line date');
    assert.equal(form.announcement, 'Line 3 added');

    form.removeUpdItem(2);
    assert.equal(form.updItems.length, 2);
    assert.equal(emptyUpdItem({ eligibility_code: 'invalid' }).eligibility_code, 'E');

    form.claimType = 'Reimburse/Claim';
    assert.equal(form.isUpd, false);
    assert.equal(form.requiresDeptHead, false);
});

test('addUpdItem scrolls bounded UPD container to the newly added row and focuses without outer page jump', () => {
    let scrolledArgs = null;
    let focusOpts = null;

    const fakeFocusTarget = {
        focus(opts) {
            focusOpts = opts;
        },
    };
    const fakeScrollRegion = {
        scrollHeight: 920,
        clientHeight: 480,
        scrollTo(args) {
            scrolledArgs = args;
        },
    };
    const fakeRoot = {
        querySelector(selector) {
            if (selector === '[data-upd-scroll-region]') return fakeScrollRegion;
            if (selector === '[data-upd-row="3"]') {
                return { querySelector: () => fakeFocusTarget };
            }
            return null;
        },
    };

    const form = gaClaimForm({
        claimType: 'UPD Employee',
        updItems: [
            { item_date: '2026-11-24', claim_description: 'BENSIN', amount: '100000' },
            { item_date: '2026-11-25', claim_description: 'TOL 1', amount: '27000' },
            { item_date: '2026-11-26', claim_description: 'TOL 2', amount: '27000' },
        ],
    });
    form.$root = fakeRoot;
    form.$nextTick = (cb) => cb();

    form.addUpdItem();

    assert.equal(form.updItems.length, 4);
    assert.deepEqual(scrolledArgs, { top: 920, behavior: 'smooth' });
    assert.deepEqual(focusOpts, { preventScroll: true });
});

test('UPD claim combobox filters suggestions, honors IME Enter guard, selects preset, and closes cleanly', () => {
    let popoverShown = false;
    let popoverHidden = false;
    const fakePopover = {
        style: { removeProperty() {} },
        classList: { add() {}, remove() {} },
        matches: (sel) => sel === ':popover-open' && popoverShown && !popoverHidden,
        showPopover() { popoverShown = true; popoverHidden = false; },
        hidePopover() { popoverHidden = true; },
    };
    const form = gaClaimForm({
        claimType: 'UPD Employee',
        updItems: [{ item_date: '2026-11-24', claim_description: '', amount: '50000' }],
    });
    form.$root = {
        querySelector: (sel) => (sel === '[data-upd-suggest-popover]' ? fakePopover : null),
    };
    const row = form.updItems[0];

    // Focus opens full suggestion list (6 presets)
    form.openUpdSuggestions(row, { getBoundingClientRect: () => ({ left: 10, top: 20, bottom: 60, width: 300 }) }, { showAll: true });
    assert.equal(form.updSuggestOpen, true);
    assert.equal(form.filteredUpdSuggestions.length, 6);
    assert.equal(popoverShown, true);

    // Typing filters live
    row.claim_description = 'tol';
    form.onUpdClaimInput(row, { getBoundingClientRect: () => ({ left: 10, top: 20, bottom: 60, width: 300 }) });
    assert.deepEqual(form.filteredUpdSuggestions, ['TOL']);

    // ArrowDown highlights first match; IME Enter must NOT select; confirmed Enter selects and closes
    form.navigateUpdSuggestions(row, null, 1);
    assert.equal(form.updSuggestActiveIdx, 0);
    let prevented = false;
    form.onUpdClaimEnter(row, { isComposing: true, keyCode: 13, preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
    assert.equal(row.claim_description, 'tol');

    form.onUpdClaimEnter(row, { isComposing: false, keyCode: 13, preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(row.claim_description, 'TOL');
    assert.equal(form.updSuggestOpen, false);
    assert.equal(popoverHidden, true);

    // Free-text with zero preset matches keeps popover closed
    row.claim_description = 'TOL KARAWANG TIMUR 2';
    form.onUpdClaimInput(row, null);
    assert.deepEqual(form.filteredUpdSuggestions, []);
    assert.equal(form.updSuggestOpen, false);
});

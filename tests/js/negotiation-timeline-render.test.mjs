import assert from 'node:assert/strict';
import test from 'node:test';
import { createTimelineRenderer } from '../../resources/js/negotiation/workspace.js';

function createDocument() {
    const doc = { baseURI: 'https://portal.example.test/' };
    doc.createElement = (tag) => {
        const attrs = {};
        return {
            tag,
            ownerDocument: doc,
            dataset: {},
            className: '',
            textContent: '',
            hidden: false,
            children: [],
            setAttribute(name, value) {
                attrs[name] = value;
                if (name === 'hidden') this.hidden = true;
            },
            getAttribute(name) { return attrs[name]; },
            append(...nodes) { this.children.push(...nodes); },
            insertBefore(node, next) {
                if (next === null) this.append(node);
                else this.children.splice(this.children.indexOf(next), 0, node);
            },
            querySelectorAll(selector) {
                const matches = (node) => {
                    if (selector === '[data-message-id]') return node.dataset.messageId !== undefined;
                    if (selector === '[data-business-date]') return node.dataset.businessDate !== undefined;
                    if (selector === '[data-read-receipt-id]') return node.dataset.readReceiptId !== undefined;
                    if (selector === 'time') return node.tag === 'time';
                    return String(node.className || '').split(/\s+/).includes(selector.slice(1));
                };
                return this.children.flatMap((node) => [...(matches(node) ? [node] : []), ...node.querySelectorAll(selector)]);
            },
            querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; },
        };
    };
    return doc;
}

test('supplier timeline renders 130 messages once, sorted, with internal notes excluded', () => {
    const doc = createDocument();
    const timeline = doc.createElement('ol');
    const render = createTimelineRenderer(timeline, { role: 'supplier' });
    const messages = Array.from({ length: 130 }, (_, index) => ({
        id: index + 1,
        business_date: '2026-12-18',
        visibility: 'external',
        sender_name: 'Buyer',
        body: '<img onerror=example>',
    }));
    render(messages.slice(50));
    render(messages);
    render([{ ...messages[0], id: 131, visibility: 'internal' }]);
    const cards = timeline.querySelectorAll('[data-message-id]');
    assert.deepEqual(cards.map((node) => Number(node.dataset.messageId)), messages.map((message) => message.id));
    assert.equal(cards[0].querySelector('.neg-msg-card__body')?.textContent, '<img onerror=example>');
});

test('timeline renderer displays compact time inside bubble and preserves full regional timestamp in tooltip and aria-label', () => {
    const doc = createDocument();
    const timeline = doc.createElement('ol');
    const render = createTimelineRenderer(timeline, { role: 'purchasing', labels: { systemSender: 'System', internalNote: 'Internal' } });
    render([{
        id: 1,
        business_date: '2026-12-25',
        business_date_label: 'Today, Friday, 25 Dec 2026',
        created_at: '2026-12-25T07:30:00+00:00',
        time: 'Fri, 25 Dec 2026, 14:30 WIB',
        visibility: 'external',
        sender_name: 'Buyer',
        body: 'Confirm schedule',
    }]);

    const times = timeline.querySelectorAll('time');
    assert.equal(times.length, 2);
    assert.equal(times[0].textContent, 'Today, Friday, 25 Dec 2026');
    assert.equal(times[0].getAttribute('datetime'), '2026-12-25');
    assert.equal(times[1].textContent, '14:30 WIB');
    assert.equal(times[1].getAttribute('datetime'), '2026-12-25T07:30:00+00:00');
    assert.equal(times[1].getAttribute('data-ui-tooltip'), 'Fri, 25 Dec 2026, 14:30 WIB');
    assert.equal(times[1].getAttribute('aria-label'), 'Fri, 25 Dec 2026, 14:30 WIB');
});

test('timeline renderer renders two-sided bubbles with read receipts on own external messages and amber lock badge on internal notes', () => {
    const doc = createDocument();
    const timeline = doc.createElement('ol');
    const render = createTimelineRenderer(timeline, {
        role: 'purchasing',
        labels: {
            systemSender: 'System',
            internalNote: 'Internal note',
            youBadge: 'You',
            readReceiptSent: 'Sent, unread',
            readReceiptRead: 'Read',
            readReceiptReadAt: 'Read :time',
        },
    });

    render([
        {
            id: 10,
            business_date: '2026-12-25',
            visibility: 'external',
            is_me: true,
            is_read: true,
            read_at_display: 'Fri, 25 Dec 2026, 14:35 WIB',
            sender_key: 'buyer-a',
            sender_name: 'ADASI Buyer',
            time: 'Fri, 25 Dec 2026, 14:30 WIB',
            time_short: '14:30 WIB',
            body: 'External reply from buyer',
        },
        {
            id: 11,
            business_date: '2026-12-25',
            visibility: 'internal',
            is_me: true,
            sender_key: 'buyer-a',
            sender_name: 'ADASI Buyer',
            body: 'Private buyer margin note',
        },
    ]);

    const cards = timeline.querySelectorAll('[data-message-id]');
    assert.equal(cards.length, 2);
    assert.equal(cards[0].className.includes('neg-msg-card--own'), true);
    assert.equal(cards[0].querySelector('.neg-msg-card__role'), null, 'Own external bubble must not repeat visual You badge');
    const receipt = cards[0].querySelector('[data-read-receipt-id]');
    assert.ok(receipt);
    assert.equal(receipt.className.includes('is-read'), true);
    assert.equal(receipt.getAttribute('aria-label'), 'Read Fri, 25 Dec 2026, 14:35 WIB');

    assert.equal(cards[1].className.includes('neg-msg-card--own'), true);
    assert.equal(cards[1].className.includes('neg-msg-card--internal'), true);
    assert.equal(cards[1].className.includes('neg-msg-card--grouped'), false, 'Visibility change must break burst grouping');
    assert.equal(cards[1].querySelector('[data-read-receipt-id]'), null, 'Internal notes must not render supplier read receipts');
    const internalBadge = cards[1].querySelector('.neg-msg-card__internal-label');
    assert.ok(internalBadge);
    assert.match(internalBadge.children.map((child) => child.textContent).join(''), /Internal note/);
});

test('timeline renderer groups consecutive messages by sender and visibility, recomputes on prepend, and centers pure system pills', () => {
    const doc = createDocument();
    const timeline = doc.createElement('ol');
    const render = createTimelineRenderer(timeline, {
        role: 'purchasing',
        labels: { systemSender: 'System', internalNote: 'Internal note' },
    });

    render([
        { id: 2, business_date: '2026-12-25', visibility: 'external', is_me: false, sender_key: 'sup-1', sender_name: 'PT Baja', body: 'Second incoming' },
        { id: 3, business_date: '2026-12-25', visibility: 'external', is_me: false, sender_key: 'buyer-2', sender_name: 'Colleague', body: 'Other colleague' },
        { id: 4, business_date: '2026-12-25', type: 'system', visibility: 'external', is_me: false, sender_key: 'system', sender_name: 'System', time: 'Fri, 25 Dec 2026, 14:40 WIB', body: 'Negotiation opened' },
        { id: 5, business_date: '2026-12-25', visibility: 'external', is_me: false, sender_key: 'buyer-2', sender_name: 'Colleague', body: 'After system pill' },
    ]);
    // Prepend an earlier message from the same supplier to test dynamic regrouping on loadOlder.
    render([
        { id: 1, business_date: '2026-12-25', visibility: 'external', is_me: false, sender_key: 'sup-1', sender_name: 'PT Baja', body: 'First incoming' },
    ]);

    const cards = timeline.querySelectorAll('[data-message-id]');
    assert.deepEqual(cards.map((node) => Number(node.dataset.messageId)), [1, 2, 3, 4, 5]);
    assert.equal(cards[0].className.includes('neg-msg-card--grouped'), false);
    assert.equal(cards[0].querySelector('.neg-msg-card__avatar-visual')?.hidden, false);
    assert.equal(cards[1].className.includes('neg-msg-card--grouped'), true);
    assert.equal(cards[1].querySelector('.neg-msg-card__avatar-visual')?.hidden, true);
    assert.equal(cards[1].querySelector('.neg-msg-card__header-visible')?.hidden, true);
    assert.equal(cards[2].className.includes('neg-msg-card--grouped'), false, 'Different colleague sender_key must break grouping');
    assert.equal(cards[3].className.includes('neg-msg-card--system'), true);
    assert.ok(cards[3].querySelector('.neg-msg-system-pill'));
    assert.equal(cards[4].className.includes('neg-msg-card--grouped'), false, 'System pill must break grouping');
});

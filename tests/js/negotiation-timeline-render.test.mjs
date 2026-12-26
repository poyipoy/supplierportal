import assert from 'node:assert/strict';
import test from 'node:test';
import { createTimelineRenderer } from '../../resources/js/negotiation/workspace.js';

function createDocument() {
    const doc = { baseURI: 'https://portal.example.test/' };
    doc.createElement = () => ({
        ownerDocument: doc,
        dataset: {},
        className: '',
        textContent: '',
        children: [],
        append(...nodes) { this.children.push(...nodes); },
        insertBefore(node, next) {
            if (next === null) this.append(node);
            else this.children.splice(this.children.indexOf(next), 0, node);
        },
        querySelectorAll(selector) {
            const matches = (node) => selector === '[data-message-id]'
                ? node.dataset.messageId !== undefined
                : selector === '[data-business-date]'
                    ? node.dataset.businessDate !== undefined
                    : node.className.split(' ').includes(selector.slice(1));
            return this.children.flatMap((node) => [...(matches(node) ? [node] : []), ...node.querySelectorAll(selector)]);
        },
        querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; },
    });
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
    assert.equal(cards[0].children[1].textContent, '<img onerror=example>');
});

test('timeline renderer outputs semantic time elements with datetime attributes and full date text', () => {
    const doc = { baseURI: 'https://portal.example.test/' };
    doc.createElement = (tag) => {
        const attrs = {};
        return {
            tag,
            ownerDocument: doc,
            dataset: {},
            className: '',
            textContent: '',
            children: [],
            setAttribute(name, value) { attrs[name] = value; },
            getAttribute(name) { return attrs[name]; },
            append(...nodes) { this.children.push(...nodes); },
            insertBefore(node, next) {
                if (next === null) this.append(node);
                else this.children.splice(this.children.indexOf(next), 0, node);
            },
            querySelectorAll(selector) {
                const matches = (node) => selector === '[data-message-id]'
                    ? node.dataset.messageId !== undefined
                    : selector === '[data-business-date]'
                        ? node.dataset.businessDate !== undefined
                        : selector === 'time'
                            ? node.tag === 'time'
                            : node.className.split(' ').includes(selector.slice(1));
                return this.children.flatMap((node) => [...(matches(node) ? [node] : []), ...node.querySelectorAll(selector)]);
            },
            querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; },
        };
    };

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
    assert.equal(times[1].textContent, 'Fri, 25 Dec 2026, 14:30 WIB');
    assert.equal(times[1].getAttribute('datetime'), '2026-12-25T07:30:00+00:00');
});

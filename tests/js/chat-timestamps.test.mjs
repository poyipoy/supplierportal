import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { installI18n } from './i18n-fixture.mjs';
import { createTimelineRenderer } from '../../resources/js/negotiation/workspace.js';

const drawerSource = readFileSync(new URL('../../resources/views/partials/chat-drawer.blade.php', import.meta.url), 'utf8');
const showSource = readFileSync(new URL('../../resources/views/conversations/show.blade.php', import.meta.url), 'utf8');

function replaceBladeTimeTokens(code) {
    return code
        .replaceAll("@js(\\App\\Support\\BusinessTime::tz())", "'Asia/Jakarta'")
        .replaceAll("@js(\\App\\Support\\BusinessTime::label())", "'WIB'")
        .replaceAll("@js(__('common.user'))", "'User'")
        .replaceAll("@js(__('negotiation.internal_note'))", "'Internal Note'")
        .replaceAll("@js(__('js.chat.unknown_sender'))", "'Unknown sender'")
        .replaceAll('<x-ui.icon name="check-check" />', '<svg data-icon="check-check"></svg>')
        .replaceAll('<x-ui.icon name="paperclip" class="tw:mr-1 tw:shrink-0" />', '')
        .replaceAll('<x-ui.icon name="paperclip" class="tw:me-1" />', '');
}

function extractBetween(source, startMarker, endMarker, label) {
    const start = source.indexOf(startMarker);
    const end = source.indexOf(endMarker, start);
    assert.ok(start >= 0 && end > start, `Could not slice ${label}`);
    return source.slice(start, end);
}

function buildFormatterContext(source, locale, regional, registryMonths) {
    const snippet = replaceBladeTimeTokens(
        extractBetween(source, source.includes('const chatBusinessTz =') ? 'const chatBusinessTz =' : 'const resolveChatTimezone', source.includes('const normalizeMessage =') ? 'const normalizeMessage =' : 'function ensureDateGroup(', 'formatChatFallback'),
    );
    const window = installI18n({
        AdasiPreferences: {
            regional,
            ...(registryMonths ? { regionalRegistry: { months: registryMonths } } : {}),
        },
    }, locale);

    const raw = vm.runInNewContext(
        `${snippet}\n({ resolveChatTimezone, formatChatFallback });`,
        { window, Intl, Date, Number, String, Array, Math, RegExp, Boolean },
    );
    return {
        resolveChatTimezone: () => raw.resolveChatTimezone(),
        formatChatFallback: (date) => ({ ...raw.formatChatFallback(date) }),
    };
}

for (const [name, source] of [
    ['chat-drawer.blade.php', drawerSource],
    ['conversations/show.blade.php', showSource],
]) {
    test(`${name} formatChatFallback matches PHP RegionalDisplayFormatter parity across locales, formats, clocks, and zones`, () => {
        const instant = new Date('2026-12-25T16:30:00Z'); // 23:30 WIB, 00:30 UTC+08:00 next day
        const midnight = new Date('2026-12-25T17:05:00Z'); // 00:05 WIB
        const sept = new Date('2026-09-05T09:15:00Z'); // 16:15 WIB

        // English human 24h, default system -> WIB
        let api = buildFormatterContext(source, 'en', { timezone: 'system', date_format: 'human', time_format: '24h' });
        assert.equal(api.resolveChatTimezone(), 'Asia/Jakarta');
        assert.deepEqual(api.formatChatFallback(instant), {
            dateKey: '2026-12-25',
            dateLabel: 'Friday, 25 Dec 2026',
            time: 'Fri, 25 Dec 2026, 23:30 WIB',
        });
        assert.equal(api.formatChatFallback(midnight).time, 'Sat, 26 Dec 2026, 00:05 WIB');
        assert.equal(api.formatChatFallback(sept).time, 'Sat, 05 Sep 2026, 16:15 WIB');

        // Indonesian human 24h uses colon clock separator (never dot) and localized month/weekday
        api = buildFormatterContext(source, 'id', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '24h' });
        assert.deepEqual(api.formatChatFallback(instant), {
            dateKey: '2026-12-25',
            dateLabel: 'Jumat, 25 Des 2026',
            time: 'Jum, 25 Des 2026, 23:30 WIB',
        });
        assert.equal(api.formatChatFallback(new Date('2026-08-03T09:15:00Z')).time, 'Sen, 03 Agu 2026, 16:15 WIB');

        // dmy and iso formats
        api = buildFormatterContext(source, 'id', { timezone: 'Asia/Jakarta', date_format: 'dmy', time_format: '24h' });
        assert.equal(api.formatChatFallback(instant).dateLabel, 'Jumat, 25/12/2026');
        assert.equal(api.formatChatFallback(instant).time, 'Jum, 25/12/2026, 23:30 WIB');

        api = buildFormatterContext(source, 'en', { timezone: 'Asia/Jakarta', date_format: 'iso', time_format: '24h' });
        assert.equal(api.formatChatFallback(instant).dateLabel, 'Friday, 2026-12-25');
        assert.equal(api.formatChatFallback(instant).time, 'Fri, 2026-12-25, 23:30 WIB');

        // 12h clock matches PHP g:i A (no leading zero, uppercase AM/PM, colon separator)
        api = buildFormatterContext(source, 'en', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '12h' });
        assert.equal(api.formatChatFallback(instant).time, 'Fri, 25 Dec 2026, 11:30 PM WIB');
        assert.equal(api.formatChatFallback(midnight).time, 'Sat, 26 Dec 2026, 12:05 AM WIB');
        assert.equal(api.formatChatFallback(sept).time, 'Sat, 05 Sep 2026, 4:15 PM WIB');

        api = buildFormatterContext(source, 'id', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '12h' });
        assert.equal(api.formatChatFallback(instant).time, 'Jum, 25 Des 2026, 11:30 PM WIB');

        // Non-Jakarta timezones format UTC±HH:MM with zero-padded hours/minutes
        for (const [tz, expectedTime, expectedKey] of [
            ['Asia/Shanghai', 'Sat, 26 Dec 2026, 12:30 AM UTC+08:00', '2026-12-26'],
            ['UTC', 'Fri, 25 Dec 2026, 4:30 PM UTC+00:00', '2026-12-25'],
            ['America/New_York', 'Fri, 25 Dec 2026, 11:30 AM UTC-05:00', '2026-12-25'],
            ['Asia/Kolkata', 'Fri, 25 Dec 2026, 10:00 PM UTC+05:30', '2026-12-25'],
        ]) {
            api = buildFormatterContext(source, 'en', { timezone: tz, date_format: 'human', time_format: '12h' });
            const out = api.formatChatFallback(instant);
            assert.equal(out.time, expectedTime, `Mismatch for ${tz}`);
            assert.equal(out.dateKey, expectedKey, `DateKey mismatch for ${tz}`);
        }

        // Invalid timezone safely falls back to WIB
        api = buildFormatterContext(source, 'en', { timezone: 'Invalid/Nowhere', date_format: 'human', time_format: '24h' });
        assert.equal(api.resolveChatTimezone(), 'Asia/Jakarta');
        assert.equal(api.formatChatFallback(instant).time, 'Fri, 25 Dec 2026, 23:30 WIB');
    });
}

test('conversations/show.blade.php readReceiptHtml guards ids, escapes tooltips, and falls back cleanly', () => {
    const snippet = replaceBladeTimeTokens(
        extractBetween(showSource, 'const chatBusinessTz =', 'function ensureDateGroup(', 'show-format') + '\n'
        + extractBetween(showSource, 'function readReceiptHtml(msg) {', 'function attachmentHtml(', 'show-receipt'),
    );
    const window = installI18n({
        AdasiPreferences: { regional: { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '24h' } },
    }, 'en');
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
    }[ch]));
    const render = vm.runInNewContext(`${snippet}\nreadReceiptHtml;`, { window, escapeHtml, Intl, Date, Number, String, Array, Math, RegExp, Boolean });

    assert.equal(render({ is_me: false, id: 1 }), '');
    assert.equal(render({ is_me: true, id: 'not-a-number', is_read: true }), '');
    assert.equal(render({ is_me: true, id: Number.MAX_SAFE_INTEGER + 10, is_read: true }), '');
    assert.match(render({ is_me: true, id: 12, is_read: false }), /title="Sent, unread"/);
    assert.match(render({ is_me: true, id: 12, is_read: true }), /title="Read"/);
    assert.doesNotMatch(render({ is_me: true, id: 12, is_read: true }), /title="Read "/);

    const xss = render({ is_me: true, id: 12, is_read: true, read_at_display: 'Fri, 25 Dec 2026 <img src=x onerror=alert(1)>' });
    assert.match(xss, /&lt;img src=x onerror=alert\(1\)&gt;/);
    assert.doesNotMatch(xss, /<img/);

    const fallback = render({ is_me: true, id: 12, read_at: '2026-12-25T16:30:00Z' });
    assert.match(fallback, /title="Read Fri, 25 Dec 2026, 23:30 WIB"/);
});

test('chat-drawer normalizeMessage skips formatChatFallback when server fields are complete', () => {
    const snippet = replaceBladeTimeTokens(
        extractBetween(drawerSource, 'const normalizeMessage = (message) => {', 'const ensureDateGroup =', 'normalizeMessage'),
    );
    let fallbackCalls = 0;
    const window = installI18n({}, 'en');
    const normalizeMessage = vm.runInNewContext(`${snippet}\nnormalizeMessage;`, {
        window,
        formatChatFallback: () => {
            fallbackCalls += 1;
            return { dateKey: '2026-01-01', dateLabel: 'Fallback', time: 'Fallback' };
        },
        Date,
        Number,
        Boolean,
        RegExp,
    });

    const out = normalizeMessage({
        id: 42,
        sender_name: 'Buyer',
        body: 'Hello',
        is_me: true,
        created_at: '2026-12-25T07:30:00Z',
        business_date: '2026-12-25',
        business_date_label: 'Today, Friday, 25 Dec 2026',
        time: 'Fri, 25 Dec 2026, 14:30 WIB',
    });
    assert.equal(fallbackCalls, 0);
    assert.equal(out.businessDate, '2026-12-25');
    assert.equal(out.businessDateLabel, 'Today, Friday, 25 Dec 2026');
    assert.equal(out.time, 'Fri, 25 Dec 2026, 14:30 WIB');

    const partial = normalizeMessage({ id: 43, sender_name: 'Buyer', body: 'Partial', business_date: 'bad', business_date_label: '', time: '' });
    assert.equal(fallbackCalls, 1);
    assert.equal(partial.businessDate, '2026-01-01');
    assert.equal(partial.businessDateLabel, 'Fallback');
    assert.equal(partial.time, 'Fallback');
});

test('chat-drawer ensureDateGroup and renderMessage merge older/same-day messages safely and escape date labels', () => {
    function createMockNode(tag = 'div') {
        const node = {
            tagName: tag.toUpperCase(),
            className: '',
            dataset: {},
            attrs: {},
            children: [],
            textContent: '',
            get lastElementChild() { return this.children.at(-1) ?? null; },
            get previousElementSibling() {
                if (!this.parentNode) return null;
                const idx = this.parentNode.children.indexOf(this);
                return idx > 0 ? this.parentNode.children[idx - 1] : null;
            },
            setAttribute(k, v) {
                this.attrs[k] = String(v);
                if (k.startsWith('data-')) {
                    const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                    this.dataset[camel] = String(v);
                }
            },
            getAttribute(k) { return this.attrs[k] ?? null; },
            append(...nodes) {
                for (const child of nodes) {
                    child.parentNode = this;
                    this.children.push(child);
                }
            },
            insertBefore(child, ref) {
                child.parentNode = this;
                if (!ref) {
                    this.children.push(child);
                } else {
                    const idx = this.children.indexOf(ref);
                    this.children.splice(idx >= 0 ? idx : this.children.length, 0, child);
                }
            },
            insertAdjacentHTML(pos, html) {
                const match = html.match(/data-message-id="(\d+)"/);
                const msg = createMockNode('div');
                msg.className = 'chat-message-row';
                msg.setAttribute('data-message-id', match ? match[1] : '0');
                msg.html = html;
                if (pos === 'beforebegin' && this.parentNode) {
                    this.parentNode.insertBefore(msg, this);
                } else if (pos === 'beforeend') {
                    this.append(msg);
                }
            },
            querySelectorAll(sel) {
                const matches = (el) => {
                    if (sel === '.chat-date-group[data-chat-date]') {
                        return el.className.split(' ').includes('chat-date-group') && el.dataset.chatDate !== undefined;
                    }
                    if (sel === '.chat-date-group__messages') {
                        return el.className.split(' ').includes('chat-date-group__messages');
                    }
                    const idMatch = sel.match(/^\[data-message-id="(\d+)"\]$/);
                    if (idMatch) return el.dataset.messageId === idMatch[1];
                    return false;
                };
                const out = [];
                for (const child of this.children) {
                    if (matches(child)) out.push(child);
                    out.push(...child.querySelectorAll(sel));
                }
                return out;
            },
            querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; },
        };
        return node;
    }

    const messagesEl = createMockNode('div');
    const document = { createElement: (tag) => createMockNode(tag) };
    const snippet = replaceBladeTimeTokens(
        extractBetween(drawerSource, 'const ensureDateGroup =', 'const updateMuteUI =', 'ensureDateGroup') + '\n'
        + extractBetween(drawerSource, 'const renderMessage =', 'const scrollMessagesToBottom =', 'renderMessage'),
    );
    const window = installI18n({}, 'en');
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
    }[ch]));
    const { renderMessage } = vm.runInNewContext(
        `${snippet}\n({ ensureDateGroup, renderMessage });`,
        {
            window,
            document,
            messagesEl,
            escapeHtml,
            avatarHtml: () => '',
            readReceiptHtml: () => '',
            renderMessageAttachments: () => '',
            normalizeMessage: (m) => ({
                id: Number(m.id),
                senderName: m.sender_name,
                senderAvatarUrl: null,
                type: 'text',
                body: m.body,
                isMe: Boolean(m.is_me),
                createdAtIso: m.created_at,
                businessDate: m.business_date,
                businessDateLabel: m.business_date_label,
                time: m.time,
            }),
            Number,
            Array,
        },
    );

    // Seed newest message on 2026-12-25, then load older messages (same-day + earlier-day) + duplicate
    renderMessage({ id: 20, sender_name: 'Buyer', body: 'Latest', is_me: true, created_at: '2026-12-25T07:30:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 14:30 WIB' });
    renderMessage({ id: 15, sender_name: 'Supplier', body: 'Earlier today', is_me: false, created_at: '2026-12-25T02:00:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 09:00 WIB' });
    renderMessage({ id: 10, sender_name: 'Buyer', body: 'Yesterday', is_me: true, created_at: '2026-12-24T03:00:00Z', business_date: '2026-12-24', business_date_label: '<img src=x onerror=alert(1)>', time: 'Thu, 24 Dec 2026, 10:00 WIB' });
    renderMessage({ id: 20, sender_name: 'Buyer', body: 'Duplicate', is_me: true, created_at: '2026-12-25T07:30:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 14:30 WIB' });

    const groups = messagesEl.querySelectorAll('.chat-date-group[data-chat-date]');
    assert.deepEqual(groups.map((g) => g.dataset.chatDate), ['2026-12-24', '2026-12-25']);
    assert.equal(groups[0].getAttribute('role'), 'group');
    assert.equal(groups[0].children[0].children[0].textContent, '<img src=x onerror=alert(1)>');
    assert.deepEqual(groups[0].querySelector('.chat-date-group__messages').children.map((m) => m.dataset.messageId), ['10']);
    assert.deepEqual(groups[1].querySelector('.chat-date-group__messages').children.map((m) => m.dataset.messageId), ['15', '20']);
});

test('workspace timeline renderer falls back to business_date when business_date_label is empty', () => {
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
        business_date_label: '',
        created_at: '2026-12-25T07:30:00+00:00',
        time: 'Fri, 25 Dec 2026, 14:30 WIB',
        visibility: 'external',
        sender_name: 'Buyer',
        body: 'Empty label fallback test',
    }]);

    const times = timeline.querySelectorAll('time');
    assert.equal(times[0].textContent, '2026-12-25');
    assert.equal(times[0].getAttribute('datetime'), '2026-12-25');
});

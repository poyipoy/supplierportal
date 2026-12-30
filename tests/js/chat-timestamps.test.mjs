import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { installI18n } from './i18n-fixture.mjs';
import { installDom } from './helpers/mini-dom.mjs';
import { createMessageList, normalizeMessage } from '../../resources/js/chat-drawer/messages.js';
import { formatChatFallback, resolveChatTimezone } from '../../resources/js/chat-drawer/timestamps.js';
import { createTimelineRenderer } from '../../resources/js/negotiation/workspace.js';

const showSource = readFileSync(new URL('../../resources/views/conversations/show.blade.php', import.meta.url), 'utf8');

function replaceBladeTimeTokens(code) {
    return code
        .replaceAll("@js(\\App\\Support\\BusinessTime::tz())", "'Asia/Jakarta'")
        .replaceAll("@js(\\App\\Support\\BusinessTime::label())", "'WIB'")
        .replaceAll('<x-ui.icon name="check-check" />', '<svg data-icon="check-check"></svg>');
}

function extractBetween(source, startMarker, endMarker, label) {
    const start = source.indexOf(startMarker);
    const end = source.indexOf(endMarker, start);
    assert.ok(start >= 0 && end > start, `Could not slice ${label}`);
    return source.slice(start, end);
}

function useWindow(t, window) {
    const previous = Object.getOwnPropertyDescriptor(globalThis, 'window');
    globalThis.window = window;
    t.after(() => {
        if (previous) Object.defineProperty(globalThis, 'window', previous);
        else delete globalThis.window;
    });
}

const drawerConfig = { timezone: 'Asia/Jakarta', timezoneLabel: 'WIB', copy: { user: 'User', internal_note: 'Internal Note' } };

function drawerFormatter(t, locale, regional) {
    useWindow(t, installI18n({ AdasiPreferences: { regional } }, locale));
    return {
        resolveChatTimezone: () => resolveChatTimezone(drawerConfig.timezone),
        formatChatFallback: (date) => formatChatFallback(date, drawerConfig),
    };
}

function showFormatter(t, locale, regional) {
    const snippet = replaceBladeTimeTokens(
        extractBetween(showSource, 'const chatBusinessTz =', 'function ensureDateGroup(', 'formatChatFallback'),
    );
    const window = installI18n({ AdasiPreferences: { regional } }, locale);

    const raw = vm.runInNewContext(
        `${snippet}\n({ resolveChatTimezone, formatChatFallback });`,
        { window, Intl, Date, Number, String, Array, Math, RegExp, Boolean },
    );
    return {
        resolveChatTimezone: () => raw.resolveChatTimezone(),
        formatChatFallback: (date) => ({ ...raw.formatChatFallback(date) }),
    };
}

for (const [name, formatter] of [
    ['chat-drawer/timestamps.js', drawerFormatter],
    ['conversations/show.blade.php', showFormatter],
]) {
    test(`${name} formatChatFallback matches PHP RegionalDisplayFormatter parity across locales, formats, clocks, and zones`, (t) => {
        const instant = new Date('2026-12-25T16:30:00Z'); // 23:30 WIB, 00:30 UTC+08:00 next day
        const midnight = new Date('2026-12-25T17:05:00Z'); // 00:05 WIB
        const sept = new Date('2026-09-05T09:15:00Z'); // 16:15 WIB

        // English human 24h, default system -> WIB
        let api = formatter(t, 'en', { timezone: 'system', date_format: 'human', time_format: '24h' });
        assert.equal(api.resolveChatTimezone(), 'Asia/Jakarta');
        assert.deepEqual(api.formatChatFallback(instant), {
            dateKey: '2026-12-25',
            dateLabel: 'Friday, 25 Dec 2026',
            time: 'Fri, 25 Dec 2026, 23:30 WIB',
        });
        assert.equal(api.formatChatFallback(midnight).time, 'Sat, 26 Dec 2026, 00:05 WIB');
        assert.equal(api.formatChatFallback(sept).time, 'Sat, 05 Sep 2026, 16:15 WIB');

        // Indonesian human 24h uses colon clock separator (never dot) and localized month/weekday
        api = formatter(t, 'id', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '24h' });
        assert.deepEqual(api.formatChatFallback(instant), {
            dateKey: '2026-12-25',
            dateLabel: 'Jumat, 25 Des 2026',
            time: 'Jum, 25 Des 2026, 23:30 WIB',
        });
        assert.equal(api.formatChatFallback(new Date('2026-08-03T09:15:00Z')).time, 'Sen, 03 Agu 2026, 16:15 WIB');

        // dmy and iso formats
        api = formatter(t, 'id', { timezone: 'Asia/Jakarta', date_format: 'dmy', time_format: '24h' });
        assert.equal(api.formatChatFallback(instant).dateLabel, 'Jumat, 25/12/2026');
        assert.equal(api.formatChatFallback(instant).time, 'Jum, 25/12/2026, 23:30 WIB');

        api = formatter(t, 'en', { timezone: 'Asia/Jakarta', date_format: 'iso', time_format: '24h' });
        assert.equal(api.formatChatFallback(instant).dateLabel, 'Friday, 2026-12-25');
        assert.equal(api.formatChatFallback(instant).time, 'Fri, 2026-12-25, 23:30 WIB');

        // 12h clock matches PHP g:i A (no leading zero, uppercase AM/PM, colon separator)
        api = formatter(t, 'en', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '12h' });
        assert.equal(api.formatChatFallback(instant).time, 'Fri, 25 Dec 2026, 11:30 PM WIB');
        assert.equal(api.formatChatFallback(midnight).time, 'Sat, 26 Dec 2026, 12:05 AM WIB');
        assert.equal(api.formatChatFallback(sept).time, 'Sat, 05 Sep 2026, 4:15 PM WIB');

        api = formatter(t, 'id', { timezone: 'Asia/Jakarta', date_format: 'human', time_format: '12h' });
        assert.equal(api.formatChatFallback(instant).time, 'Jum, 25 Des 2026, 11:30 PM WIB');

        // Non-Jakarta timezones format UTC±HH:MM with zero-padded hours/minutes
        for (const [tz, expectedTime, expectedKey] of [
            ['Asia/Shanghai', 'Sat, 26 Dec 2026, 12:30 AM UTC+08:00', '2026-12-26'],
            ['UTC', 'Fri, 25 Dec 2026, 4:30 PM UTC+00:00', '2026-12-25'],
            ['America/New_York', 'Fri, 25 Dec 2026, 11:30 AM UTC-05:00', '2026-12-25'],
            ['Asia/Kolkata', 'Fri, 25 Dec 2026, 10:00 PM UTC+05:30', '2026-12-25'],
        ]) {
            api = formatter(t, 'en', { timezone: tz, date_format: 'human', time_format: '12h' });
            const out = api.formatChatFallback(instant);
            assert.equal(out.time, expectedTime, `Mismatch for ${tz}`);
            assert.equal(out.dateKey, expectedKey, `DateKey mismatch for ${tz}`);
        }

        // Invalid timezone safely falls back to WIB
        api = formatter(t, 'en', { timezone: 'Invalid/Nowhere', date_format: 'human', time_format: '24h' });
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

test('chat-drawer normalizeMessage skips formatChatFallback when server fields are complete', (t) => {
    useWindow(t, installI18n({}, 'en'));
    let fallbackCalls = 0;
    const config = { ...drawerConfig, get timezone() { fallbackCalls += 1; return drawerConfig.timezone; } };

    const out = normalizeMessage({
        id: 42,
        sender_name: 'Buyer',
        body: 'Hello',
        is_me: true,
        created_at: '2026-12-25T07:30:00Z',
        business_date: '2026-12-25',
        business_date_label: 'Today, Friday, 25 Dec 2026',
        time: 'Fri, 25 Dec 2026, 14:30 WIB',
    }, config);
    assert.equal(fallbackCalls, 0);
    assert.equal(out.businessDate, '2026-12-25');
    assert.equal(out.businessDateLabel, 'Today, Friday, 25 Dec 2026');
    assert.equal(out.time, 'Fri, 25 Dec 2026, 14:30 WIB');

    const partial = normalizeMessage({ id: 43, sender_name: 'Buyer', body: 'Partial', created_at: '2026-12-25T16:30:00Z', business_date: 'bad', business_date_label: '', time: '' }, config);
    assert.equal(fallbackCalls, 1);
    assert.equal(partial.businessDate, '2026-12-25');
    assert.equal(partial.businessDateLabel, 'Friday, 25 Dec 2026');
    assert.equal(partial.time, 'Fri, 25 Dec 2026, 23:30 WIB');
});

test('chat-drawer message list merges older/same-day messages safely and escapes date labels', (t) => {
    t.after(installDom('<div id="chatDrawerMessages"></div>', installI18n({}, 'en')));
    const { append } = createMessageList({ config: { ...drawerConfig, icons: {}, urls: {} }, chat: { id: '1' }, panel: {} });

    // Seed newest message on 2026-12-25, then load older messages (same-day + earlier-day) + duplicate
    append({ id: 20, sender_name: 'Buyer', body: 'Latest', is_me: true, created_at: '2026-12-25T07:30:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 14:30 WIB' });
    append({ id: 15, sender_name: 'Supplier', body: 'Earlier today', is_me: false, created_at: '2026-12-25T02:00:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 09:00 WIB' });
    append({ id: 10, sender_name: 'Buyer', body: 'Yesterday', is_me: true, created_at: '2026-12-24T03:00:00Z', business_date: '2026-12-24', business_date_label: '<img src=x onerror=alert(1)>', time: 'Thu, 24 Dec 2026, 10:00 WIB' });
    append({ id: 20, sender_name: 'Buyer', body: 'Duplicate', is_me: true, created_at: '2026-12-25T07:30:00Z', business_date: '2026-12-25', business_date_label: 'Today, Friday, 25 Dec 2026', time: 'Fri, 25 Dec 2026, 14:30 WIB' });

    const groups = document.getElementById('chatDrawerMessages').querySelectorAll('.chat-date-group[data-chat-date]');
    assert.deepEqual(groups.map((g) => g.dataset.chatDate), ['2026-12-24', '2026-12-25']);
    assert.equal(groups[0].getAttribute('role'), 'group');
    assert.equal(groups[0].querySelector('.chat-date-divider time').textContent, '<img src=x onerror=alert(1)>');
    assert.equal(groups[0].querySelector('img'), null);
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

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCssWithImports } from './helpers/read-css.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

const css = read('resources/css/arrival-schedule.css');
const flushCss = read('resources/css/flush/arrival-schedule.css');
const js = read('resources/js/arrival-calendar.js');
const appJs = read('resources/js/app.js');
const calendarBlade = read('resources/views/arrival-schedule/_calendar.blade.php');
const entryBlade = read('resources/views/arrival-schedule/_entry.blade.php');
const inspectorBlade = read('resources/views/arrival-schedule/_inspector_items.blade.php');
const appCss = readCssWithImports(path.join(root, 'resources/css/app.css'));

const channel = (value) => [1, 3, 5].map((i) => parseInt(value.slice(i, i + 2), 16) / 255);
const linear = (c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
const luminance = (value) => channel(value).map(linear).reduce((sum, c, i) => sum + c * [0.2126, 0.7152, 0.0722][i], 0);
const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);

const selectorBlock = (selector) => {
    const start = appCss.indexOf(`${selector} {`);
    assert.ok(start !== -1, `Missing CSS block for ${selector}`);
    const end = appCss.indexOf('}', start);
    return appCss.slice(start, end + 1);
};

const rawDecl = (block, name) => {
    const escaped = name.replace(/[-]/g, '\\-');
    return block.match(new RegExp(`${escaped}:\\s*([^;]+);`))?.[1]?.trim() ?? null;
};

const themeResolver = (mode, accent) => {
    const layers = [selectorBlock(':root')];
    if (mode === 'dark') layers.push(selectorBlock(':root[data-theme="dark"]'));
    if (accent !== 'brand') layers.push(selectorBlock(`:root[data-accent="${accent}"]`));
    if (mode === 'dark' && accent !== 'brand') layers.push(selectorBlock(`:root[data-theme="dark"][data-accent="${accent}"]`));

    const lookup = (name, depth = 0) => {
        assert.ok(depth < 8, `Cyclic lookup for ${name}`);
        let raw = null;
        for (const layer of layers) {
            const candidate = rawDecl(layer, name);
            if (candidate !== null) raw = candidate;
        }
        assert.ok(raw !== null, `Missing token ${name} for ${mode}/${accent}`);
        if (/^#[0-9a-fA-F]{6}$/.test(raw)) return raw;
        const varMatch = raw.match(/^var\((--[a-z0-9-]+)\)$/i);
        if (varMatch) return lookup(varMatch[1], depth + 1);
        assert.fail(`Unsupported CSS value "${raw}" for ${name}`);
    };
    return lookup;
};

test('arrival-schedule CSS uses tokens only, zero colored left stripes, and proper scroll/a11y guards', () => {
    assert.doesNotMatch(css, /#[0-9a-fA-F]{3,8}\b/, 'arrival-schedule.css must not use raw hex colors');
    assert.doesNotMatch(flushCss, /#[0-9a-fA-F]{3,8}\b/, 'flush/arrival-schedule.css must not use raw hex colors');
    assert.doesNotMatch(css, /border-(?:left|inline-start)\s*:\s*[2-9]px/, 'no decorative colored left stripes');
    assert.match(css, /overscroll-behavior:\s*contain/, 'scroll containers and drawers must contain overscroll');
    assert.match(css, /scrollbar-gutter:\s*stable/, 'scrollable inspector body reserves scrollbar gutter');
    assert.match(css, /@media\s*\(prefers-reduced-motion:\s*reduce\)/, 'reduced-motion guard required');
    assert.match(css, /@media\s*\(forced-colors:\s*active\)/, 'forced-colors guard required');
    assert.match(css, /@container\s+ui-arrival-cal\s+\(width\s*<\s*48rem\)/, 'mobile container query required');
    assert.match(css, /@container\s+ui-arrival-cal\s+\(width\s*<\s*68rem\)\s+and\s+\(width\s*>=\s*48rem\)/, 'medium container query required');
});

test('all arrival calendar chip, badge, holiday, and active filter color pairings pass WCAG 2.2 AA across all 10 themes', () => {
    const pairings = [
        ['arrived chip', '--md-on-success-container', '--md-success-container', 4.5],
        ['shipment estimate chip', '--md-on-primary-container', '--md-primary-container', 4.5],
        ['po estimate chip', '--md-on-surface', '--md-surface-container-low', 4.5],
        ['superseded po chip', '--md-on-surface-variant', '--md-surface-container-low', 4.5],
        ['holiday pill & callout', '--md-on-warning-container', '--md-warning-container', 4.5],
        ['today pill', '--ui-button-primary-fg', '--ui-button-primary-bg', 4.5],
        ['selected day count pill', '--md-on-primary-container', '--md-surface', 4.5],
        ['day count badge', '--md-on-surface-variant', '--md-surface-container', 4.5],
        ['inspector link on surface', '--ui-primary-text', '--md-surface', 4.5],
        ['inspector link on dialog drawer', '--ui-primary-text', '--ui-dialog-bg', 4.5],
        ['undated warn button text', '--md-on-warning-container', '--md-surface', 4.5],
        ['undated warn button border', '--md-on-warning-container', '--md-surface', 3.0],
        ['active filter border', '--ui-primary-text', '--md-surface-container-low', 3.0],
    ];

    for (const mode of ['light', 'dark']) {
        for (const accent of ['brand', 'slate', 'indigo', 'teal', 'violet']) {
            const t = themeResolver(mode, accent);
            for (const [label, fg, bg, min] of pairings) {
                const ratio = contrast(t(fg), t(bg));
                assert.ok(ratio >= min, `[${mode}/${accent}] ${label} (${fg} on ${bg}) is ${ratio.toFixed(2)}:1 < ${min}:1`);
            }
        }
    }
});

test('arrival-calendar JS avoids innerHTML, allowlists icons/kinds, and cleans up synchronously on ServerTabs swap', () => {
    assert.doesNotMatch(js, /\.innerHTML\b/, 'arrival-calendar.js must build DOM nodes without innerHTML');
    assert.match(js, /export function bootArrivalCalendars\b/);
    assert.match(js, /export function destroyArrivalCalendars\b/);
    assert.match(js, /ResizeObserver/);
    assert.match(js, /cloneNode\(true\)/);
    assert.match(js, /VALID_ICON_KEYS/);
    assert.match(js, /normalizeEntryKind/);
    assert.match(js, /isIsoDate/);
    assert.match(appJs, /arrivalCalendarResolved\.destroyArrivalCalendars\(arrivalCalendars\)/);
});

test('calendar Blade templates obey ADASI icon, dialog, CSP, and anti-slop rules', () => {
    for (const [name, src] of [
        ['_calendar.blade.php', calendarBlade],
        ['_entry.blade.php', entryBlade],
        ['_inspector_items.blade.php', inspectorBlade],
    ]) {
        assert.doesNotMatch(src, /\bbi\s+bi-/, `${name} must use <x-ui.icon>, not bi bi-*`);
        assert.doesNotMatch(src, /<x-lucide-/, `${name} must use <x-ui.icon>, not <x-lucide-*>`);
        assert.doesNotMatch(src, /—/, `${name} must not contain em dashes`);
        assert.doesNotMatch(src, /\sstyle\s*=/, `${name} must not emit inline style attributes`);
    }

    assert.match(calendarBlade, /data-arrival-calendar-workspace/);
    assert.match(calendarBlade, /data-weeks="/);
    assert.match(calendarBlade, /data-arrival-icon-bank/);
    assert.match(calendarBlade, /<x-ui\.splitter\b/);
    assert.match(calendarBlade, /id="arrivalUndatedDialog"/);
    assert.match(calendarBlade, /id="arrivalDayDrawer"/);
    assert.match(calendarBlade, /aria-haspopup="dialog"/);
    assert.match(calendarBlade, /closedby="any"/);
    assert.match(calendarBlade, /JSON_INVALID_UTF8_SUBSTITUTE/);
    assert.doesNotMatch(calendarBlade, /<dialog[^>]*role="dialog"/, 'native <dialog> must not carry redundant role="dialog"');
    assert.doesNotMatch(calendarBlade, /<dialog[^>]*aria-modal=/, 'native <dialog> opened with showModal() must not carry redundant aria-modal');
});

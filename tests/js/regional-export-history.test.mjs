import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const layout = await readFile(new URL('../../resources/views/layouts/app.blade.php', import.meta.url), 'utf8');
const exportView = await readFile(new URL('../../resources/views/exports/index.blade.php', import.meta.url), 'utf8');
const exportController = await readFile(new URL('../../app/Http/Controllers/ExportDownloadController.php', import.meta.url), 'utf8');
// Resolve only the bounded literal copy map used by this view; no Laravel boot or DB access.
const copyPattern = /const copy = @js\(\[([\s\S]*?)\]\);/;
const copyEntries = [...exportView.match(copyPattern)[1].matchAll(/'([a-z_]+)'\s*=>\s*__\('([a-z0-9_.]+)'\)/g)];
const copyKeys = [...new Set(copyEntries.map(entry => entry[2]))];
const translationScript = `require 'vendor/autoload.php'; $result=[]; foreach(json_decode($argv[1],true) as $key){ [$domain,$item]=explode('.', $key, 2); $lines=require 'lang/en/'.$domain.'.php'; $result[$key]=Illuminate\\Support\\Arr::get($lines,$item,$key); } echo json_encode($result,JSON_THROW_ON_ERROR);`;
const englishCopy = JSON.parse(execFileSync('php', ['-r', translationScript, JSON.stringify(copyKeys)], {cwd: fileURLToPath(new URL('../../', import.meta.url)), encoding: 'utf8'}));
const resolvedCopy = Object.fromEntries(copyEntries.map(entry => [entry[1], englishCopy[entry[2]]]));
function resolveViewCopy(script) {
    return script.replace(copyPattern, `const copy = ${JSON.stringify(resolvedCopy)};`);
}
const cases = JSON.parse(await readFile(new URL('../Fixtures/regional-timestamp-cases.json', import.meta.url), 'utf8'));
const registry = {
    number_profiles: {},
    date_formats: ['system', 'human', 'dmy', 'iso'],
    months: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
};

function boot(overrides = {}) {
    const marker = 'const preferences = @js($preferenceFrontendPayload);';
    const index = layout.indexOf(marker);
    const start = layout.lastIndexOf('<script>', index) + 8;
    const end = layout.indexOf('</script>', index);
    const payload = {
        theme: 'system', density: 'comfortable', accent: 'brand', accountId: '42',
        sidebarState: 'expanded', sidebarRevision: 'sidebar-v2:1', pageSize: 25,
        regional: {timezone: 'system', date_format: 'system', time_format: 'system', number_format: 'system', ...overrides},
        regionalRegistry: registry,
    };
    const windowRef = {
        matchMedia: () => ({matches: false, addEventListener(){}}),
        dispatchEvent(){},
        localStorage: {getItem: () => null, setItem(){}},
    };
    vm.runInNewContext(layout.slice(start, end).replace(marker, `const preferences = ${JSON.stringify(payload)};`), {
        window: windowRef, document: {documentElement: {dataset: {}}}, CustomEvent: class {},
        Intl, Date, Number, String, Object, Array, Math,
    });
    return windowRef.AdasiPreferences;
}

test('timestamp helper is part of the existing AdasiPreferences API', () => {
    assert.match(layout, /displayTimestamp/);
    assert.doesNotMatch(layout, /window\.AdasiTimestamp|window\.RegionalTimestamp/);
});

for (const sample of cases) {
    test(`timestamp golden: ${sample.name}`, () => {
        const preferences = boot(sample.preferences);
        const legacy = (value) => `browser legacy:${value}`;
        if (sample.systemCompatibility) {
            assert.equal(preferences.displayTimestamp(sample.value, legacy), `browser legacy:${sample.value}`);
        } else {
            assert.equal(preferences.displayTimestamp(sample.value, legacy), sample.expected);
        }
    });
}

test('fully System and number-only preferences preserve renderer-specific legacy output', () => {
    const legacy = (value) => `browser legacy:${value}`;
    for (const values of [
        {timezone: 'system', date_format: 'system', time_format: 'system', number_format: 'system'},
        {timezone: 'system', date_format: 'system', time_format: 'system', number_format: 'indonesian'},
    ]) {
        assert.equal(boot(values).displayTimestamp('2026-09-28T23:35:00Z', legacy), 'browser legacy:2026-09-28T23:35:00Z');
    }
});

test('null, missing, malformed and calendar-date inputs use the neutral fallback', () => {
    const display = boot({timezone: 'Asia/Jakarta', date_format: 'human', time_format: '24h'}).displayTimestamp;
    for (const value of [null, undefined, '', 'not-a-date', '2026-09-30', '2026-02-30T23:35:00Z']) {
        assert.equal(display(value, () => assert.fail('invalid input must not call legacy parsing')), '-');
    }
});

test('export history delegates timestamp formatting to RegionalDisplayFormatter without innerHTML templating', () => {
    assert.doesNotMatch(exportView, /\.innerHTML\s*=/, 'AG Grid export history must not render rows via innerHTML');
    assert.match(exportView, /adasi:ag-grid:refresh/);
    assert.match(exportView, /adasi:ag-grid:loaded/);
    assert.match(exportController, /\$regionalFormatter->timestamp\(\$exportJob->created_at,\s*'datetime'\)/);
    assert.match(exportController, /\$regionalFormatter->timestamp\(\$exportJob->completed_at,\s*'datetime'\)/);
    assert.match(exportController, /\$regionalFormatter->timestamp\(\$exportJob->expires_at,\s*'datetime'\)/);
});

test('export history polling refreshes AG Grid every 5s while pending and stops when settled or hidden', () => {
    const timers = [];
    const cleared = [];
    const dispatched = [];
    const docListeners = new Map();
    const gridListeners = new Map();

    const stateEl = {
        className: '',
        textContent: '',
        children: [],
        replaceChildren(...nodes) {
            this.children = nodes;
            this.textContent = nodes.map((n) => (typeof n === 'string' ? n : (n?.text ?? ''))).join('');
        },
    };
    const gridEl = {
        addEventListener: (name, handler) => gridListeners.set(name, handler),
        dispatchEvent: (event) => dispatched.push(event),
    };

    const document = {
        visibilityState: 'visible',
        addEventListener: (name, handler) => docListeners.set(name, handler),
        getElementById: (id) => (id === 'exportHistoryGrid' ? gridEl : (id === 'exportPollingState' ? stateEl : null)),
        querySelector: () => null,
        createTextNode: (text) => ({ text }),
    };

    let nextTimerId = 1;
    const window = {
        setTimeout: (callback, delay) => {
            const id = nextTimerId++;
            timers.push({ id, callback, delay });
            return id;
        },
        clearTimeout: (id) => cleared.push(id),
    };

    const scriptStart = exportView.lastIndexOf('<script>');
    const scriptEnd = exportView.indexOf('</script>', scriptStart);
    const script = resolveViewCopy(exportView.slice(scriptStart + '<script>'.length, scriptEnd))
        .replace('@json($hasPending)', 'true');

    vm.runInNewContext(script, {
        window,
        document,
        CustomEvent: class {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
            }
        },
        Array,
        Object,
    });

    docListeners.get('DOMContentLoaded')();
    assert.equal(timers.length, 1);
    assert.equal(timers[0].delay, 5000);

    timers[0].callback();
    assert.equal(dispatched.length, 1);
    assert.equal(dispatched[0].type, 'adasi:ag-grid:refresh');
    assert.equal(dispatched[0].detail.resetPage, false);

    // Loaded payload still pending keeps polling active.
    gridListeners.get('adasi:ag-grid:loaded')({
        detail: { payload: { data: [], meta: { has_pending: true } } },
    });
    assert.equal(timers.length, 2);
    assert.equal(stateEl.textContent, resolvedCopy.refreshing);

    // Hiding the tab clears the pending timer.
    document.visibilityState = 'hidden';
    docListeners.get('visibilitychange')();
    assert.ok(cleared.includes(timers[1].id));

    // Returning to visible reschedules polling; settling stops it.
    document.visibilityState = 'visible';
    docListeners.get('visibilitychange')();
    assert.equal(timers.length, 3);

    gridListeners.get('adasi:ag-grid:loaded')({
        detail: { payload: { data: [], meta: { has_pending: false } } },
    });
    assert.equal(stateEl.textContent, resolvedCopy.none_active);
    assert.equal(timers.length, 3);
});

test('System mode keeps the browser Intl renderer instead of the server display profile', () => {
    const previousTimeZone = process.env.TZ;
    process.env.TZ = 'America/Los_Angeles';

    try {
        const value = '2026-09-28T23:35:00Z';
        const formatLegacy = (raw) => new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(raw));
        const output = boot().displayTimestamp(value, formatLegacy);

        assert.equal(Intl.DateTimeFormat().resolvedOptions().timeZone, 'America/Los_Angeles');
        assert.equal(output, '28 Sept 2026, 16:35');
        assert.notEqual(output, '28 Sep 2026 23:35');
    } finally {
        if (previousTimeZone === undefined) delete process.env.TZ;
        else process.env.TZ = previousTimeZone;
    }
});

test('timestamp preference logic accepts no arbitrary formatter or timezone input', () => {
    const source = layout.slice(layout.lastIndexOf('const displayTimestamp'), layout.indexOf('window.AdasiPreferences = Object.freeze'));
    assert.doesNotMatch(source, /new Function|eval\(|Intl\.[^(]+\([^)]*regional/);
    assert.match(source, /Asia\/Jakarta/);
    assert.match(source, /regionalRegistry\.date_formats/);
});

test('system-mode timestamps follow the account language when rendered through Intl', () => {
    const value = '2026-10-28T23:35:00Z';
    const formatIndonesian = (raw) => new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(raw));
    const output = boot().displayTimestamp(value, formatIndonesian);

    assert.equal(output, formatIndonesian(value));
    assert.match(output, /Okt/);
});

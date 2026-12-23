import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { test } from 'node:test';

const blade = readFileSync(new URL('../../resources/views/components/ui/record-workspace.blade.php', import.meta.url), 'utf8');
const workspaceJs = readFileSync(new URL('../../resources/js/record-workspace.js', import.meta.url), 'utf8');
const splitterJs = readFileSync(new URL('../../resources/js/splitter.js', import.meta.url), 'utf8');

const scriptSource = blade.match(/<script>([\s\S]*?)<\/script>/)?.[1];

function runPrepaint({ width = 1280, height = 800, top = 96, surface = 'flush', stored = null, data = {} } = {}) {
    const style = new Map();
    const root = {
        id: 'po-ws',
        dataset: { recordKey: 'purchasing.po', defaultRatio: '40', minRatio: '20', maxRatio: '70', ...data },
        style: { setProperty: (name, value) => style.set(name, value) },
        getBoundingClientRect: () => ({ top }),
    };
    const window = {
        innerWidth: width,
        innerHeight: height,
        scrollY: 0,
        localStorage: { getItem: (key) => (key === 'adasi.pane.record.purchasing.po.ratio' ? stored : null) },
    };
    const document = {
        currentScript: { parentElement: root },
        documentElement: { dataset: { surface } },
    };
    vm.runInNewContext(scriptSource, { window, document, Math, Number, String });
    return { root, style };
}

test('the pre-paint script mirrors the module thresholds and the splitter storage key', () => {
    assert.ok(scriptSource, 'inline script must exist in the component');
    assert.match(workspaceJs, /MIN_FILL_WIDTH = 768/);
    assert.match(workspaceJs, /MIN_FILL_HEIGHT = 480/);
    assert.match(workspaceJs, /height >= 320/);
    assert.match(splitterJs, /PANE_STORAGE_PREFIX = 'adasi\.pane\.'/);
    assert.match(workspaceJs, /storageKey: `record\.\$\{recordKey\}`/);
    assert.match(scriptSource, /innerWidth < 768 \|\| window\.innerHeight < 480/);
    assert.match(scriptSource, /height < 320/);
    assert.match(scriptSource, /'adasi\.pane\.record\.'/);
});

test('applies fill height and the saved top ratio before the module loads', () => {
    const { root, style } = runPrepaint({ stored: '55' });
    assert.equal(root.dataset.recordFill, 'true');
    assert.equal(style.get('--ui-record-ws-height'), '704px');
    assert.equal(style.get('--ui-record-top-ratio'), '55');
});

test('falls back to the default ratio and clamps stored values into min/max', () => {
    assert.equal(runPrepaint().style.get('--ui-record-top-ratio'), '40');
    assert.equal(runPrepaint({ stored: '95' }).style.get('--ui-record-top-ratio'), '70');
    assert.equal(runPrepaint({ stored: '3' }).style.get('--ui-record-top-ratio'), '20');
    assert.equal(runPrepaint({ stored: 'abc' }).style.get('--ui-record-top-ratio'), '40');
});

test('supports 0..100 bounds without falsy 0 coercion and ignores stored 0/100 extremes', () => {
    const bounds = { minRatio: '0', maxRatio: '100' };
    assert.equal(runPrepaint({ data: bounds, stored: '1' }).style.get('--ui-record-top-ratio'), '1');
    assert.equal(runPrepaint({ data: bounds, stored: '99' }).style.get('--ui-record-top-ratio'), '99');
    assert.equal(runPrepaint({ data: bounds, stored: '0' }).style.get('--ui-record-top-ratio'), '40');
    assert.equal(runPrepaint({ data: bounds, stored: '100' }).style.get('--ui-record-top-ratio'), '40');
});

test('keeps the stacked flow on small windows and on the card surface', () => {
    assert.equal(runPrepaint({ width: 700 }).root.dataset.recordFill, undefined);
    assert.equal(runPrepaint({ height: 400 }).root.dataset.recordFill, undefined);
    assert.equal(runPrepaint({ height: 500, top: 300 }).root.dataset.recordFill, undefined);
    assert.equal(runPrepaint({ surface: 'card' }).root.dataset.recordFill, undefined);
});

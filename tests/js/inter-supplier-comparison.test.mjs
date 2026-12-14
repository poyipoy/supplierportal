import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

// PR-14: the Inter Supplier tab runs from a lazy Vite module on AdasiMatrixGrid instead of
// inline Blade script. Money and awards stay server-authoritative; the module only hints.
const read = (path) => readFile(new URL(`../../${path}`, import.meta.url), 'utf8');
const module = await read('resources/js/inter-supplier-comparison.js');
const content = await read('resources/views/purchasing/comparison/_inter_supplier_content.blade.php');
const scripts = await read('resources/views/purchasing/comparison/_scripts.blade.php');
const orderQty = await read('resources/views/procurement/_order_qty_control.blade.php');
const { orderQtyProblem } = await import('../../resources/js/inter-supplier-comparison.js');

test('order qty hints mirror the server rule: whole number from 1 to the offered quantity', () => {
    assert.equal(orderQtyProblem('', 5), 'required');
    assert.equal(orderQtyProblem('   ', 5), 'required');
    assert.equal(orderQtyProblem(null, 5), 'required');
    assert.equal(orderQtyProblem('0', 5), 'range');
    assert.equal(orderQtyProblem('-1', 5), 'range');
    assert.equal(orderQtyProblem('2.5', 5), 'range');
    assert.equal(orderQtyProblem('abc', 5), 'range');
    assert.equal(orderQtyProblem('6', 5), 'range');
    assert.equal(orderQtyProblem('1', 5), null);
    assert.equal(orderQtyProblem('5', 5), null);
    assert.equal(orderQtyProblem('7', ''), null, 'without a max only the lower bound applies');
});

test('the comparison matrix opts into AdasiMatrixGrid with a measured sticky material column', () => {
    assert.match(content, /<table class="[^"]*comparison-matrix-table" data-adasi-matrix>/);
    assert.match(content, /<th scope="col" rowspan="2" class="[^"]*comparison-material-col" data-matrix-sticky="start" data-matrix-col="material">/);
    assert.match(content, /<td class="[^"]*comparison-material-col ui-col-data-name" data-matrix-col="material">/);
    // Award radios join the cell navigation; arrows move focus, Space still selects one offer per item.
    assert.match(content, /class="ui-check tw:mt-0 award-radio"\s+data-matrix-cell\s/);
    assert.match(content, /name="awards\[\{\{ \$row\['item'\]->id \}\}\]"/);
});

test('server copy and trusted icons reach the module through the JSON island only', () => {
    assert.match(content, /"i18n": @json\(\$interSupplierI18n\)/);
    assert.match(content, /"icons": \{ "package": @json\(\$interSupplierIcon\('package'\)\) \}/);
    // Fully qualified: view:cache compiles a bare class name fine, but rendering then fails.
    assert.ok(content.includes('\\App\\View\\Components\\Ui\\Icon::html('), 'icon helper uses the fully qualified Icon class');
    assert.ok(content.includes('new \\Illuminate\\View\\ComponentAttributeBag('), 'icon attributes use the fully qualified bag');
    assert.doesNotMatch(module, /@json\(|\{\{/, 'no Blade left in the module');
    assert.match(module, /comparisonCopy\.preview/);
    assert.match(module, /comparisonIcons\.package/);
});

test('the inline partial keeps the shared helpers and delegates the tab to the module', () => {
    assert.match(scripts, /window\.initInterSupplierComparison = function\(\) \{\s*window\.AdasiInterSupplierComparison\?\.boot\(document\);\s*\};/);
    assert.match(scripts, /window\.AdasiInterSupplierComparison\?\.dispose\(\);/);
    assert.doesNotMatch(scripts, /<inter-supplier-chart>|const updateAwardPreviews|renderComparisonPrSuggestions/);
    for (const shared of ['window.syncComparisonState', 'window.formatAnalyticMoney', 'window.createComparisonRequestGuard', 'window.initVsBestComparison', 'window.initHistoricalComparison']) {
        assert.ok(scripts.includes(shared), `${shared} stays inline`);
    }
});

test('the module scopes document listeners and observers to one instance', () => {
    assert.match(module, /document\.addEventListener\('click', [\s\S]*?\}, \{ signal \}\);/);
    assert.doesNotMatch(module, /window\._comparisonHeadObserver|window\._comparisonChartResizeObserver|window\._interSupplierChartRender/);
    assert.match(module, /configEl\.dataset\.interSupplierReady === 'true'/, 'boot is idempotent per rendered config');
});

test('order qty errors are linked to their input for assistive technology', () => {
    assert.match(orderQty, /aria-describedby="\{\{ \$hintId \}\}@error\(\$errorKey\) \{\{ \$errorId \}\}@enderror"/);
    assert.match(orderQty, /@error\(\$errorKey\) aria-invalid="true" @enderror/);
    assert.match(orderQty, /<div id="\{\{ \$errorId \}\}" class="ui-field-error">/);
    assert.match(orderQty, /data-required-message="\{\{ __\('procurement\.ordered_quantity\.order_qty_required'/);
    assert.match(orderQty, /data-range-message="\{\{ __\('procurement\.ordered_quantity\.order_qty_range'/);
});

test('the Flush workbench gets a square chart legend and an Infor chart dialog provider', () => {
    assert.match(content, /@if\(\$isFlushInter\) data-legend-variant="compact" @endif/);
    assert.match(module, /legendContainer\.dataset\.legendVariant === 'compact'/);
    // A hidden series is struck through (text stays readable), not dimmed below contrast.
    assert.match(module, /toggle\.classList\.toggle\('tw:line-through', !nextVisible\)/);
    assert.match(module, /window\.AdasiChartDialogProviders\.interSupplierChartDialog = \{/);
    assert.match(module, /ownTooltip: true/);
    assert.match(module, /delete window\.AdasiChartDialogProviders\.interSupplierChartDialog/, 'a tab swap drops the provider');
    assert.match(content, /<x-ui\.chart-dialog id="interSupplierChartDialog" \/>/);
    assert.match(content, /data-ui-modal-open="#interSupplierChartDialog"/);
});

test('the card branch keeps its supplier legend cards, coverage banner and collapsible chart', () => {
    const start = content.indexOf('@else\n\n<x-ui.toolbar');
    assert.ok(start > 0, 'card branch present');
    const card = content.slice(start);
    assert.match(card, /x-data="\{ chartOpen: true \}"/);
    assert.match(card, /id="comparisonChartCollapsibleBody" x-show="chartOpen"/);
    assert.match(card, /Item-Level Selection Coverage Banner/);
});

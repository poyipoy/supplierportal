import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const readRepo = (relPath) => readFileSync(resolve(root, relPath), 'utf8');

function readCompiledAppCss() {
    const manifest = JSON.parse(readRepo('public/build/manifest.json'));
    const entry = manifest['resources/css/app.css'];
    assert.ok(entry?.file, 'public/build/manifest.json must contain resources/css/app.css');
    return readRepo(`public/build/${entry.file}`);
}

test('scorecard index uses container-query 2-column hooks and visible list heading without viewport tw:xl:grid-cols-2', () => {
    const indexBlade = readRepo('resources/views/scorecard/index.blade.php');

    assert.equal(indexBlade.includes('tw:xl:grid-cols-2'), false, 'scorecard/index.blade.php must not lock 2-column grids to tw:xl:grid-cols-2');
    assert.equal(indexBlade.includes('—'), false, 'scorecard/index.blade.php must not contain em dashes');
    assert.match(indexBlade, /class="[^"]*\bui-scorecard-analytics\b[^"]*"/);
    assert.match(indexBlade, /class="ui-scorecard-pair"/);
    assert.match(indexBlade, /class="ui-scorecard-grid-wrap"/);
    assert.match(indexBlade, /class="ui-scorecard-grid-header"/);
    assert.match(indexBlade, /id="scorecardListHeading"[^>]*class="ui-scorecard-grid-heading"/);
    assert.match(indexBlade, /class="ui-scorecard-grid-count ui-tabular-nums"/);
    assert.match(indexBlade, /class="ui-scorecard-grid"/);
    assert.match(indexBlade, /heading-tag="h3"/);
});

test('supplier-scorecard component preserves compact horizontal KPI rows, empty <progress>, and accessible Detail link', () => {
    const componentBlade = readRepo('resources/views/components/ui/supplier-scorecard.blade.php');

    assert.match(componentBlade, /\$rootTag\s*=\s*\$compact\s*\?\s*'article'\s*:\s*'section'/);
    assert.match(componentBlade, /ui-scorecard__notice/);
    assert.match(componentBlade, /ui-scorecard__kpi--row/);
    assert.match(componentBlade, /ui-scorecard__kpi--unavailable/);
    assert.match(componentBlade, /ui-scorecard__kpi-main/);
    assert.match(componentBlade, /ui-scorecard__kpi-meta/);
    assert.match(componentBlade, /<span class="tw:sr-only">: \{\{\s*\$scorecard->companyName\s*\}\}<\/span>/);
    assert.match(componentBlade, /<x-slot:trailing><x-ui\.icon name="chevrons-right" size="sm" \/><\/x-slot:trailing>/);
    assert.equal(componentBlade.includes('—'), false, 'supplier-scorecard.blade.php must not contain em dashes');

    const progressMatches = [...componentBlade.matchAll(/<progress\b(?:[^>"']|"[^"]*"|'[^']*')*>([\s\S]*?)<\/progress>/g)];
    assert.equal(progressMatches.length, 2, 'supplier-scorecard.blade.php should render native <progress> in both compact and full modes');
    for (const match of progressMatches) {
        assert.equal(match[1].trim(), '', 'native <progress> must stay empty without inner fallback text');
    }
});

test('scorecard.css enforces container-query 2-column layout, equal-height compact cards, circular grade ring, flush gutters, and pure tokens', () => {
    const css = readRepo('resources/css/scorecard.css');
    const stripped = css.replace(/\/\*[\s\S]*?\*\//g, '');

    assert.match(stripped, /container:\s*scorecard-analytics\s*\/\s*inline-size/);
    assert.match(stripped, /container:\s*scorecard-grid\s*\/\s*inline-size/);
    assert.match(stripped, /container:\s*scorecard-card\s*\/\s*inline-size/);
    assert.match(stripped, /@supports\s*\(\s*container-type:\s*inline-size\s*\)/);
    assert.match(stripped, /@container\s+scorecard-analytics\s*\(\s*min-width:\s*52\.5rem\s*\)/);
    assert.match(stripped, /@container\s+scorecard-grid\s*\(\s*min-width:\s*52\.5rem\s*\)/);
    assert.match(stripped, /@container\s+scorecard-card\s*\(\s*max-width:\s*22rem\s*\)/);
    assert.match(stripped, /\.ui-scorecard--compact\s*\{[\s\S]*?display:\s*flex;[\s\S]*?flex-direction:\s*column;[\s\S]*?height:\s*100%;/);
    assert.match(stripped, /\.ui-scorecard--compact\s+\.ui-scorecard__footer\s*\{[\s\S]*?margin-block-start:\s*auto;/);
    assert.match(stripped, /\.ui-scorecard__grade-ring\s*\{[\s\S]*?aspect-ratio:\s*1\s*\/\s*1;/);
    assert.match(stripped, /\.ui-scorecard__kpi-bar::-webkit-progress-bar\s*\{\s*background:\s*transparent;\s*\}/);
    assert.match(stripped, /:root\[data-surface="flush"\]\s+\.ui-scorecard-analytics/);
    assert.match(stripped, /:root\[data-surface="flush"\]\s+\.ui-scorecard-grid-wrap/);
    assert.match(stripped, /@media\s*\(\s*pointer:\s*coarse\s*\)\s*\{[\s\S]*?\.ui-scorecard__footer\s+\.ui-button\s*\{\s*min-block-size:\s*2\.75rem;/);
    assert.match(stripped, /@media\s*\(\s*forced-colors:\s*active\s*\)/);
    assert.match(stripped, /@media\s*\(\s*prefers-reduced-motion:\s*reduce\s*\)/);
    assert.match(stripped, /@media\s+print\s*\{[\s\S]*?break-inside:\s*avoid;/);

    assert.equal(/#[0-9a-f]{3,8}\b/i.test(stripped), false, 'scorecard.css must use design tokens only (zero raw hex)');
    assert.equal(/font-size\s*:\s*\d+(?:\.\d+)?px\b/i.test(stripped), false, 'scorecard.css must use rem token font sizes');
    assert.equal(/!important/.test(stripped), false, 'scorecard.css must not use !important');
    assert.equal(
        /::-webkit-progress-(?:bar|value)[^{]*::-moz-progress-bar|::-moz-progress-bar[^{]*::-webkit-progress-(?:bar|value)/.test(stripped),
        false,
        'vendor progress pseudo-elements must never be grouped in the same selector list'
    );
});

test('compiled app.css bundles scorecard container-query 2-column layout and polish rules', () => {
    const compiled = readCompiledAppCss();

    assert.match(compiled, /scorecard-grid/);
    assert.match(compiled, /scorecard-analytics/);
    assert.match(compiled, /scorecard-card/);
    assert.match(compiled, /ui-scorecard__kpi--row/);
    assert.match(compiled, /ui-scorecard-grid-header/);
    assert.match(compiled, /ui-scorecard__kpi--unavailable/);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

function readRepo(relativePath) {
    return readFileSync(resolve(process.cwd(), relativePath), 'utf8');
}

test('table sorting styles enforce accessible button targets, contrast tokens, and remove legacy DataTables sorting CSS', () => {
    const css = readRepo('resources/css/app.css');
    const layout = readRepo('resources/views/layouts/app.blade.php');

    assert.equal(css.includes('dt-column-order'), false, 'Legacy DataTables .dt-column-order styles must be removed from app.css');
    assert.equal(layout.includes('init.dt'), false, 'Legacy DataTables init.dt hook must be removed from layouts/app.blade.php');
    assert.equal(layout.includes('window.AdasiDataTable'), false, 'Legacy window.AdasiDataTable config must be removed from layouts/app.blade.php');
    assert.match(css, /\.ui-table-sort-btn\s*\{[\s\S]*?min-block-size:\s*max\(var\(--ui-density-table-head-min,\s*2\.125rem\),\s*24px\);[\s\S]*?text-decoration:\s*none;/);
    assert.match(css, /\.ui-table-sort-btn:focus-visible\s*\{[\s\S]*?outline:/);
    assert.match(css, /\.ui-table-sort-icon--neutral\s*\{[\s\S]*?color:\s*var\(--md-outline-strong\);/);
    assert.match(css, /@media\s*\(forced-colors:\s*active\)[\s\S]*?\.ui-table-sort-btn:focus-visible/);
});

test('Finance DRP Supplier table uses AG Grid multi-sort contract, polite ARIA live status, and no aria-sort="none"', () => {
    const blade = readRepo('resources/views/finance/drp/supplier.blade.php');

    assert.equal(blade.includes('aria-sort="none"') || blade.includes(": 'none'"), false);
    assert.match(blade, /id="drpCandidatesSortStatus"[^>]*role="status"[^>]*aria-live="polite"/);
    assert.match(blade, /id="drpSupplierCandidateGrid"/);
    assert.match(blade, /table-key="finance\.drp\.supplier_candidates"/);
    assert.match(blade, /:initial-sort="\$candidateGridInitialSort"/);
    assert.match(blade, /id="drpSupplierBatchGrid"/);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { buildCsvContent, buildExportMetaLine, escapeCsvCell } from '../../resources/js/charts/export-frame.js';

test('escapeCsvCell neutralizes spreadsheet formula injection and escapes quotes', () => {
    assert.equal(escapeCsvCell('=CMD("calc")'), `"'=CMD(""calc"")"`);
    assert.equal(escapeCsvCell('+1+2'), `"'` + `+1+2"`);
    assert.equal(escapeCsvCell('-SUM(A1)'), `"'-SUM(A1)"`);
    assert.equal(escapeCsvCell('@evil'), `"'@evil"`);
    assert.equal(escapeCsvCell('PT Baja, "Utama"'), `"PT Baja, ""Utama"""`);
    assert.equal(escapeCsvCell('<img src=x onerror=alert(1)>'), `"<img src=x onerror=alert(1)>"`);
});

test('buildCsvContent emits UTF-8 BOM and CRLF rows', () => {
    const csv = buildCsvContent(['Supplier', 'Score'], [['PT Alpha', 88.5], ['=Bad', 50]]);
    assert.ok(csv.startsWith('\uFEFF'));
    const lines = csv.slice(1).split('\r\n');
    assert.deepEqual(lines, [
        '"Supplier","Score"',
        '"PT Alpha","88.5"',
        `"'=Bad","50"`,
    ]);
});

test('buildExportMetaLine omits internal formulaVersion slugs while keeping subtitle, window, and scope', () => {
    assert.equal(
        buildExportMetaLine({
            subtitle: '2026-01-01 to 2026-06-30',
            formulaVersion: 'scorecard-v2.0',
            windowLabel: '6M',
            scopeText: '12 suppliers',
        }),
        '2026-01-01 to 2026-06-30 · 6M · 12 suppliers',
    );
    assert.equal(
        buildExportMetaLine({ formulaVersion: 'finance-ops-v1.0' }),
        '',
    );
});

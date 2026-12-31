import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

/** Decoration that DESIGN.md §3.6 and §5 keep out of the portal: it looks designed but tells the operator nothing. */

const walk = (dir, extension) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const file = `${dir}/${entry.name}`;
    if (entry.isDirectory()) return walk(file, extension);
    return entry.name.endsWith(extension) ? [file] : [];
});
const read = (file) => fs.readFileSync(file, 'utf8').replace(/\r\n/g, '\n');

const VIEWS = walk('resources/views', '.blade.php').filter((file) => !file.includes('/pdf/') && !file.includes('/finance/vouchers/print'));
const SCRIPTS = [...walk('resources/js', '.js'), ...walk('public/assets/js', '.js')];
const STYLES = walk('resources/css', '.css');

const offenders = (files, pattern, allowed = () => false) => files.flatMap((file) => read(file).split('\n')
    .map((line, index) => ({ line, at: `${file}:${index + 1}` }))
    .filter(({ line }) => pattern.test(line) && !allowed(line, file))
    .map(({ at }) => at));

test('uppercase text is reserved for table column headers and the environment tag', () => {
    const isColumnHeader = (line) => /<th\b/.test(line);
    const isEnvironmentTag = (_line, file) => file.endsWith('components/ui/environment-tag.blade.php');
    assert.deepEqual(offenders([...VIEWS, ...SCRIPTS], /\btw:(?:[\w-]+:)*uppercase\b/, (line, file) => isColumnHeader(line) || isEnvironmentTag(line, file)), []);

    // Selectors that set it in CSS must be column headers too.
    const headerSelector = /\bth\b|\.ag-header-cell-text|\.ui-invoice-verify__checks-head/;
    const wrong = STYLES.flatMap((file) => [...read(file).matchAll(/([^{}]+)\{[^{}]*text-transform:\s*uppercase[^{}]*\}/g)]
        .filter(([, selector]) => !headerSelector.test(selector))
        .map(([, selector]) => `${file}: ${selector.trim()}`));
    assert.deepEqual(wrong, []);
});

test('surfaces are solid: no frosted glass anywhere in the web UI', () => {
    assert.deepEqual(offenders([...VIEWS, ...STYLES], /backdrop-filter|tw:(?:[\w-]+:)*backdrop-blur/, (line) => /backdrop-filter:\s*none/.test(line)), []);
});

test('status chips keep the small radius, so a chip never reads as a decorative capsule', () => {
    const blocks = STYLES.flatMap((file) => [...read(file).matchAll(/([^{}]*\.ui-status-chip(?![\w-])[^{}]*)\{([^{}]*)\}/g)]
        .filter(([, , body]) => /border-radius/.test(body))
        .map(([, selector, body]) => ({ file, selector: selector.trim(), radius: body.match(/border-radius:\s*([^;]+);/)[1] })));
    assert.ok(blocks.length > 0, 'the chip radius is declared');
    for (const { file, selector, radius } of blocks) {
        assert.doesNotMatch(radius, /9999?px|50%|pill|full/, `${file}: ${selector}`);
    }
});

test('sentences in the dictionaries use commas, colons or full stops instead of an em dash', () => {
    const files = [...walk('lang/en', '.php'), ...walk('lang/id', '.php')];
    // A lone dash is the empty-value placeholder, not punctuation.
    const isPlaceholder = (line) => /=>\s*'—(?: \([^']*\))?',?$/.test(line.trim());
    // These values are also written into export files, which must stay the same as earlier downloads.
    const isExportValue = (line, file) => (file.endsWith('/procurement.php') && /'(?:CFR|CIF|FOB)' =>/.test(line))
        || (file.endsWith('/supplier_audit.php') && /'vendor_header' =>/.test(line));
    assert.deepEqual(offenders(files, /—/, (line, file) => isPlaceholder(line) || isExportValue(line, file)), []);
});

test('form fields use the 3:1 field border, never the light card border', () => {
    const field = /<(?:input|select|textarea)\b(?:[^>"']|"[^"]*"|'[^']*')*>/g;
    const weak = VIEWS.flatMap((file) => [...read(file).matchAll(field)]
        .map(([markup]) => markup)
        .filter((markup) => !/type="(?:hidden|checkbox|radio)"/.test(markup) && /tw:border-outline(?:-variant)?(?=[\s"'])/.test(markup))
        .map((markup) => `${file}: ${markup.match(/\b(?:id|name)="([^"]*)"/)?.[1] ?? 'unnamed field'}`));
    assert.deepEqual(weak, []);
    assert.doesNotMatch(read('resources/js/alpine/supplier-registration-wizard.js'), /InputClass\(\)[^\n]*tw:border-outline-variant/);
});

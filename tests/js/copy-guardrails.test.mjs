import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const REPO_ROOT = process.cwd();

function walkFiles(dir, predicate) {
    const abs = path.join(REPO_ROOT, dir);
    if (!fs.existsSync(abs)) return [];
    const results = [];
    for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
        const rel = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            results.push(...walkFiles(rel, predicate));
        } else if (predicate(rel, entry.name)) {
            results.push(rel);
        }
    }
    return results;
}

const JS_FILES = [
    ...walkFiles('resources/js', (_rel, name) => /\.(js|mjs)$/.test(name) && !name.endsWith('.min.js')),
    ...walkFiles('public/assets/js', (_rel, name) => /\.(js|mjs)$/.test(name) && !name.endsWith('.min.js')),
];

const BANNED_JS_JARGON = /\b(buffered|authoritative|request key|left triangle|rate limit|payment modal|Zero dual-axis|P10-P90|P25-P75|Pareto frontier|direct database access|cryptographically signed)\b/i;

const NON_PROSE_SEMICOLON_LITERAL = /(text\/|application\/|image\/|charset=|base64|SameSite=|path=\/|max-age=|:[^;]+;\s*[a-z-]+\s*:|&[a-z#0-9]+;)/i;

test('frontend JS files contain no prose semicolon joins or prose semicolon string literals', () => {
    const offenders = [];

    for (const rel of JS_FILES) {
        const lines = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').split(/\r?\n/);
        lines.forEach((line, index) => {
            const trimmed = line.trim();
            if (trimmed.startsWith('//') || trimmed.startsWith('*') || trimmed.startsWith('/*')) {
                return;
            }

            if (/\.join\(\s*['"];\s+['"]\s*\)/.test(line)) {
                offenders.push(`${rel}:${index + 1} [join('; ')]: ${trimmed}`);
            }

            const literals = line.match(/(['"`])(?:\\.|(?!\1)[^\\\r\n])*\1/g) || [];
            for (const literal of literals) {
                if (!/;\s+/.test(literal)) continue;
                if (NON_PROSE_SEMICOLON_LITERAL.test(literal)) continue;
                offenders.push(`${rel}:${index + 1} [prose semicolon]: ${literal}`);
            }
        });
    }

    assert.deepEqual(offenders, []);
});

test('frontend JS string literals stay free of banned technical jargon', () => {
    const offenders = [];

    for (const rel of JS_FILES) {
        const lines = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').split(/\r?\n/);
        lines.forEach((line, index) => {
            const trimmed = line.trim();
            if (trimmed.startsWith('//') || trimmed.startsWith('*') || trimmed.startsWith('/*')) {
                return;
            }

            const literals = line.match(/(['"`])(?:\\.|(?!\1)[^\\\r\n])*\1/g) || [];
            for (const literal of literals) {
                if (BANNED_JS_JARGON.test(literal)) {
                    offenders.push(`${rel}:${index + 1}: ${literal}`);
                }
            }
        });
    }

    assert.deepEqual(offenders, []);
});

test('chart table views remain Infor LN modal dialogs with no legacy disclosure or visible formula-version chips', () => {
    const viewAndCssFiles = [
        ...walkFiles('resources/views', (_rel, name) => name.endsWith('.blade.php')),
        ...walkFiles('resources/css', (_rel, name) => name.endsWith('.css')),
    ];

    const regressions = [];
    for (const rel of viewAndCssFiles) {
        const src = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
        if (src.includes('data-adasi-chart-table-disclosure')) {
            regressions.push(`${rel}: contains legacy data-adasi-chart-table-disclosure`);
        }
        if (src.includes('ui-chart-formula-version')) {
            regressions.push(`${rel}: contains visible ui-chart-formula-version chip`);
        }
    }

    assert.deepEqual(regressions, []);

    const chartComponent = fs.readFileSync(
        path.join(REPO_ROOT, 'resources/views/components/ui/chart.blade.php'),
        'utf8',
    );
    assert.match(chartComponent, /ui-chart-table-dialog/);
    assert.match(chartComponent, /closedby="any"/);
    assert.match(chartComponent, /data-chart-action="open-table"/);
});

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

const BLADE_FILES = walkFiles('resources/views', (_rel, name) => name.endsWith('.blade.php'));

// Internal form-dirty fingerprint hash (not displayed to users).
const JOIN_SEMICOLON_ALLOWLIST = new Set([
    'resources/js/unsaved-changes.js',
]);

// Infor LN 6-button scrollbar contract labels (ag-grid-infor-parity.test.mjs).
const PARENS_S_ALLOWLIST_LITERALS = new Set([
    'Previous Record(s)',
    'Next Record(s)',
]);

const BANNED_JS_JARGON = /(Zero dual-axis|P10-P90|P25-P75|\bIQR\b|Pareto frontier|\bquintile\b|\bt-1\b|direct database access|server calculates authoritative|\brequest key\b|\bbuffered\b|Raw integer batch IDs|hashed identifiers|Finance V2|Master Data Supplier V2|di-VOID|gap locks|cryptographically signed|kriptografis|\bMiB\b|\bKiB\b|\bQR token\b|left triangle|right rail|\[A\] boxes|worker ekspor|export worker|payment modal|IDR Snapshot|The server rejected|\bupsert\b|rate limit)/i;
const BANNED_UPPER_MFA = /\bMFA\b/;

const EN_CONTRACTIONS = /\b(can|won|don|doesn|isn|aren|couldn|shouldn|wouldn|didn|haven|hasn|hadn|wasn|weren|mustn|needn|shan|mightn|ain|you|we|they|it|that|there|let|i|what|who|where|when|why|how|he|she|here)['’](t|re|s|m|ll|ve|d)\b/i;

const BANNED_LATINISMS = /(?<![A-Za-z])(?:e\.g\.|i\.e\.|etc\.|mis\.|dsb\.|dll\.|dst\.|dan\/atau|and\/or)(?![A-Za-z])/i;

const UNICODE_SEMICOLON = /[\uFF1B\uFE54\u037E]/;

const ID_GLOSSARY_DRIFT = /\b(Pesanan Pembelian|Permintaan Pembelian|Belum diisi)\b/i;

/**
 * Tokenize JS source into string & template literal text segments while skipping comments and regex literals.
 * Handles multi-line backtick templates and separates `${...}` expressions so static chunks are inspected accurately.
 */
function extractJsStringSegments(source) {
    const segments = [];
    const len = source.length;
    let i = 0;
    let line = 1;
    let prevToken = '';

    const templateBraceDepths = [];

    const canStartRegex = () => (
        prevToken === ''
        || /^[(\[{,;=!&|?:~+\-*%^<>]$/.test(prevToken)
        || /^(?:return|case|throw|in|of|typeof|void|delete|new|else|do|yield|await)$/.test(prevToken)
    );

    const readQuoted = (quote) => {
        const startLine = line;
        let value = '';
        i += 1;
        while (i < len) {
            const ch = source[i];
            if (ch === '\\') {
                if (i + 1 < len) {
                    const next = source[i + 1];
                    if (next === '\n') line += 1;
                    value += ch + next;
                    i += 2;
                    continue;
                }
            }
            if (ch === quote) {
                i += 1;
                break;
            }
            if (ch === '\n') {
                line += 1;
                break;
            }
            value += ch;
            i += 1;
        }
        segments.push({ value, line: startLine, quote });
        prevToken = 'STR';
    };

    const readTemplateChunk = () => {
        const startLine = line;
        let value = '';
        while (i < len) {
            const ch = source[i];
            if (ch === '\\') {
                if (i + 1 < len) {
                    const next = source[i + 1];
                    if (next === '\n') line += 1;
                    value += ch + next;
                    i += 2;
                    continue;
                }
            }
            if (ch === '`') {
                i += 1;
                if (value.length > 0) {
                    segments.push({ value, line: startLine, quote: '`' });
                }
                prevToken = 'STR';
                return;
            }
            if (ch === '$' && source[i + 1] === '{') {
                i += 2;
                if (value.length > 0) {
                    segments.push({ value, line: startLine, quote: '`' });
                }
                templateBraceDepths.push(1);
                prevToken = '{';
                return;
            }
            if (ch === '\n') line += 1;
            value += ch;
            i += 1;
        }
        if (value.length > 0) {
            segments.push({ value, line: startLine, quote: '`' });
        }
        prevToken = 'STR';
    };

    const skipRegexLiteral = () => {
        i += 1; // skip opening '/'
        let inClass = false;
        while (i < len) {
            const ch = source[i];
            if (ch === '\\') {
                i += 2;
                continue;
            }
            if (ch === '\n') {
                line += 1;
                i += 1;
                break;
            }
            if (ch === '[') {
                inClass = true;
            } else if (ch === ']') {
                inClass = false;
            } else if (ch === '/' && !inClass) {
                i += 1;
                while (i < len && /[a-z]/i.test(source[i])) i += 1;
                break;
            }
            i += 1;
        }
        prevToken = 'REGEX';
    };

    while (i < len) {
        const ch = source[i];
        const next = source[i + 1];

        if (ch === '\n') {
            line += 1;
            i += 1;
            continue;
        }

        if (/\s/.test(ch)) {
            i += 1;
            continue;
        }

        // Line comment
        if (ch === '/' && next === '/') {
            while (i < len && source[i] !== '\n') i += 1;
            continue;
        }

        // Block comment
        if (ch === '/' && next === '*') {
            i += 2;
            while (i < len && !(source[i] === '*' && source[i + 1] === '/')) {
                if (source[i] === '\n') line += 1;
                i += 1;
            }
            i += 2;
            continue;
        }

        // Regex literal
        if (ch === '/' && canStartRegex()) {
            skipRegexLiteral();
            continue;
        }

        if (ch === '\'' || ch === '"') {
            readQuoted(ch);
            continue;
        }

        if (ch === '`') {
            i += 1;
            readTemplateChunk();
            continue;
        }

        if (templateBraceDepths.length > 0) {
            if (ch === '{') {
                templateBraceDepths[templateBraceDepths.length - 1] += 1;
                prevToken = '{';
                i += 1;
                continue;
            }
            if (ch === '}') {
                templateBraceDepths[templateBraceDepths.length - 1] -= 1;
                if (templateBraceDepths[templateBraceDepths.length - 1] === 0) {
                    templateBraceDepths.pop();
                    i += 1;
                    readTemplateChunk();
                    continue;
                }
                prevToken = '}';
                i += 1;
                continue;
            }
        }

        if (/[A-Za-z_$]/.test(ch)) {
            let ident = '';
            while (i < len && /[A-Za-z0-9_$]/.test(source[i])) {
                ident += source[i];
                i += 1;
            }
            prevToken = ident;
            continue;
        }

        if (/[0-9]/.test(ch)) {
            while (i < len && /[0-9._xXa-fA-F]/.test(source[i])) i += 1;
            prevToken = 'NUM';
            continue;
        }

        prevToken = ch;
        i += 1;
    }

    return segments;
}

function isNonProseSemicolonLiteral(value) {
    const trimmed = value.trim();
    if (trimmed === ';' || trimmed === '\\;') return true;
    // MIME types, charset, data URIs, cookie headers
    if (/(?:^(?:text|application|image|audio|video)\/|charset=|;base64|SameSite=|path=\/|max-age=)/i.test(trimmed)) {
        return true;
    }
    // HTML entities only (after stripping all valid entities, no semicolons remain)
    const withoutEntities = trimmed.replace(/&(?:[a-z][a-z0-9]+|#[0-9]+|#x[0-9a-f]+);/gi, '');
    if (!withoutEntities.includes(';')) {
        return true;
    }
    // Inline HTML attribute style="..."
    if (/\bstyle\s*=\s*["'][^"']*;[^"']*["']/i.test(trimmed)) {
        const withoutStyleAttr = trimmed.replace(/\bstyle\s*=\s*["'][^"']*["']/gi, '');
        if (!withoutStyleAttr.replace(/&(?:[a-z][a-z0-9]+|#[0-9]+|#x[0-9a-f]+);/gi, '').includes(';')) {
            return true;
        }
    }
    // Pure CSS property declaration(s): e.g. "width: 10px; height: 20px;" or "--x: 1px;"
    const cssParts = trimmed.split(';').map((p) => p.trim()).filter(Boolean);
    if (cssParts.length > 0 && cssParts.every((part) => /^(?:--[a-z0-9-]+|[a-z]+(?:-[a-z]+)*)\s*:\s*[^:]+$/.test(part))) {
        const cssPropRe = /^(?:--|(?:background|border|color|display|flex|font|gap|grid|height|inset|justify|align|left|right|top|bottom|line-height|margin|max-|min-|opacity|overflow|padding|pointer-events|position|text-|transform|transition|visibility|white-space|width|z-index|box-sizing|box-shadow|cursor|outline|user-select|vertical-align|word-|letter-|tab-|fill|stroke|clip|contain|content|scroll-|overscroll-))/;
        if (cssParts.every((part) => cssPropRe.test(part))) {
            return true;
        }
    }
    // Regex/CSP/CSV/internal code tokens without spaces (e.g. "a;b;c" delimiter maps or SVG path)
    if (/^[a-z0-9_,.;:=/*+-]+$/i.test(trimmed) && !/[a-z]{3,};[a-z]{3,}/i.test(trimmed)) {
        return true;
    }
    return false;
}

function extractBladeScriptBlocks(bladeSource) {
    const blocks = [];
    const scriptRe = /<script(?![^>]*\btype\s*=\s*["']application\/json["'])[^>]*>([\s\S]*?)<\/script>/gi;
    for (const match of bladeSource.matchAll(scriptRe)) {
        const before = bladeSource.slice(0, match.index);
        const startLine = before.split(/\r?\n/).length;
        // Neutralize Blade PHP output expressions so JS tokenization only inspects JS literals.
        const cleaned = match[1]
            .replace(/\{\{--[\s\S]*?--\}\}/g, '')
            .replace(/@(?:js|json)\([\s\S]*?\)\)?/g, 'null')
            .replace(/\{\{[\s\S]*?\}\}/g, 'null')
            .replace(/\{!![\s\S]*?!!\}/g, 'null');
        blocks.push({ source: cleaned, startLine });
    }
    return blocks;
}

function scanJsSourceForViolations(rel, source, lineOffset = 0) {
    const violations = [];

    // 1. Check .join(';') / .join('; ') / .join(`; `)
    if (!JOIN_SEMICOLON_ALLOWLIST.has(rel)) {
        const lines = source.split(/\r?\n/);
        lines.forEach((lineText, idx) => {
            const trimmed = lineText.trim();
            if (trimmed.startsWith('//') || trimmed.startsWith('*') || trimmed.startsWith('/*')) return;
            if (/\.join\(\s*['"`];\s*['"`]\s*\)/.test(lineText)) {
                violations.push(`${rel}:${lineOffset + idx + 1} [join semicolon]: ${trimmed}`);
            }
        });
    }

    // 2. Tokenized string & multi-line template literal checks
    for (const seg of extractJsStringSegments(source)) {
        const val = seg.value;
        const absLine = lineOffset + seg.line;

        if (UNICODE_SEMICOLON.test(val)) {
            violations.push(`${rel}:${absLine} [unicode semicolon]: ${JSON.stringify(val)}`);
        } else if (val.includes(';') && !isNonProseSemicolonLiteral(val)) {
            violations.push(`${rel}:${absLine} [prose semicolon]: ${JSON.stringify(val)}`);
        }

        if (BANNED_JS_JARGON.test(val) || BANNED_UPPER_MFA.test(val)) {
            violations.push(`${rel}:${absLine} [banned jargon]: ${JSON.stringify(val)}`);
        }

        if (EN_CONTRACTIONS.test(val) && /\s/.test(val)) {
            violations.push(`${rel}:${absLine} [contraction]: ${JSON.stringify(val)}`);
        }

        if (BANNED_LATINISMS.test(val)) {
            violations.push(`${rel}:${absLine} [latinism]: ${JSON.stringify(val)}`);
        }

        if (/\((?:e?s|ies)\)/i.test(val) && !PARENS_S_ALLOWLIST_LITERALS.has(val.trim())) {
            violations.push(`${rel}:${absLine} [parenthetical plural]: ${JSON.stringify(val)}`);
        }

        if (ID_GLOSSARY_DRIFT.test(val)) {
            violations.push(`${rel}:${absLine} [id glossary drift]: ${JSON.stringify(val)}`);
        }
    }

    return violations;
}

test('frontend JS and Blade inline scripts contain zero prose semicolons, contractions, Latinisms, jargon, or glossary drift', () => {
    const offenders = [];

    for (const rel of JS_FILES) {
        const src = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
        offenders.push(...scanJsSourceForViolations(rel, src, 0));
    }

    for (const rel of BLADE_FILES) {
        const src = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
        for (const block of extractBladeScriptBlocks(src)) {
            offenders.push(...scanJsSourceForViolations(rel, block.source, block.startLine - 1));
        }
    }

    assert.deepEqual(offenders, []);
});

test('copy guardrail scanner catches all synthetic blind-spot regressions (negative self-test)', () => {
    const cases = [
        ['multi-line template semicolon', 'const msg = `Line one;\nLine two`;', /prose semicolon/],
        ['semicolon without space', 'const msg = "Step one;step two";', /prose semicolon/],
        ['colon prose around semicolon (must not be skipped as CSS)', 'const msg = "Status: open; next: close";', /prose semicolon/],
        ['unicode fullwidth semicolon', 'const msg = "First；second";', /unicode semicolon/],
        ['backtick join semicolon', 'const msg = items.join(`; `);', /join semicolon/],
        ['curly contraction', 'const msg = "You can’t submit yet.";', /contraction/],
        ['Latinism e.g.', 'const msg = "Enter values, e.g. 701-800";', /latinism/],
        ['parenthetical (es)', 'const msg = "3 box(es) ready";', /parenthetical plural/],
        ['banned jargon IDR Snapshot', 'const label = "IDR Snapshot";', /banned jargon/],
        ['banned jargon The server rejected', 'const msg = "The server rejected the action.";', /banned jargon/],
        ['ID glossary drift', 'const txt = "— (Belum diisi)";', /id glossary drift/],
    ];

    for (const [name, sample, expectedPattern] of cases) {
        const found = scanJsSourceForViolations('synthetic.js', sample, 0);
        assert.ok(
            found.some((entry) => expectedPattern.test(entry)),
            `Expected synthetic case "${name}" to fail with ${expectedPattern}, got: ${JSON.stringify(found)}`,
        );
    }

    // Legitimate technical strings remain allowed
    assert.deepEqual(
        scanJsSourceForViolations('synthetic.js', 'const css = "color: red; padding: 4px;"; const mime = "text/csv;charset=utf-8"; const nav = "Previous Record(s)";', 0),
        [],
    );
});

test('chart table views remain Infor LN modal dialogs with no legacy disclosure or visible formula-version chips', () => {
    const viewAndCssFiles = [
        ...BLADE_FILES,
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

// Contract for the Infor LN flush session surface CSS (resources/css/flush/*).
// A. every rule sits inside `@media screen` and every selector starts with
//    html[data-surface="flush"] or :root[data-surface="flush"];
// B. the flag-off (card) surface is never matched;
// C. no !important, and `.tw\:` utilities are referenced only inside :where();
// D. tokens only: no raw hex colors.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import { readCssWithImports } from './helpers/read-css.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = join(root, 'resources', 'css', 'flush');
const files = readdirSync(dir).filter((f) => f.endsWith('.css'));
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

function splitTopLevel(selector) {
    const parts = [];
    let depth = 0;
    let current = '';
    for (const ch of selector) {
        if (ch === '(') depth++;
        if (ch === ')') depth--;
        if (ch === ',' && depth === 0) { parts.push(current.trim()); current = ''; continue; }
        current += ch;
    }
    if (current.trim()) parts.push(current.trim());
    return parts;
}

// Returns [{ file, prelude, atStack, body }] for every qualified (style) rule.
function collectRules(file, css) {
    const rules = [];
    const stack = [];
    let buffer = '';
    for (let i = 0; i < css.length; i++) {
        const ch = css[i];
        if (ch === '{') {
            const prelude = buffer.trim();
            buffer = '';
            if (prelude.startsWith('@')) { stack.push({ at: prelude }); continue; }
            let depth = 1;
            let j = i + 1;
            for (; j < css.length && depth > 0; j++) {
                if (css[j] === '{') depth++;
                if (css[j] === '}') depth--;
            }
            rules.push({ file, prelude, atStack: stack.map((s) => s.at), body: css.slice(i + 1, j - 1) });
            i = j - 1;
        } else if (ch === '}') {
            stack.pop();
            buffer = '';
        } else if (ch === ';' && buffer.trim().startsWith('@')) {
            buffer = ''; // @import / statement at-rule
        } else {
            buffer += ch;
        }
    }
    return rules;
}

const sources = files.map((file) => ({ file, css: stripComments(readFileSync(join(dir, file), 'utf8')) }));
const rules = sources.flatMap(({ file, css }) => collectRules(file, css));
const app = readCssWithImports(join(root, 'resources', 'css', 'app.css'));
const appRules = collectRules('app.css', stripComments(app));

test('flush CSS is imported once from app.css, before the Tailwind utilities', () => {
    const imports = app.match(/@import\s+["']\.\/flush\/flush-surface\.css["'];/g) ?? [];
    assert.equal(imports.length, 1);
    const utilities = app.indexOf('@import "tailwindcss/utilities.css"');
    assert.ok(utilities === -1 || app.indexOf(imports[0]) < utilities, "flush import must precede the tailwind utilities import");
    assert.ok(rules.length > 20, 'expected the flush style rules to be parsed');
});

test('A/B: every rule is screen-only and scoped to the flush surface attribute', () => {
    const scope = /^(html|:root)\[data-surface="flush"\]/;
    for (const rule of rules) {
        assert.equal(rule.atStack[0], '@media screen', `${rule.file}: "${rule.prelude}" must sit inside @media screen`);
        for (const selector of splitTopLevel(rule.prelude)) {
            assert.match(selector, scope, `${rule.file}: selector "${selector}" must start with the flush attribute`);
            assert.doesNotMatch(selector, /data-surface="card"/, `${rule.file}: "${selector}" must not target the card surface`);
        }
    }
});

test('C: no !important and tw utilities only inside :where()', () => {
    for (const { file, css } of sources) {
        assert.doesNotMatch(css, /!important/, `${file} must not use !important`);
    }
    for (const rule of rules) {
        const outside = rule.prelude.replace(/:where\((?:[^()]|\([^()]*\))*\)/g, '');
        assert.doesNotMatch(outside, /\.tw\:/, `${rule.file}: "${rule.prelude}" may reference .tw\: classes only inside :where()`);
    }
});

test('D: declarations use tokens, never raw hex colors', () => {
    for (const rule of rules) {
        assert.doesNotMatch(rule.body, /#[0-9a-fA-F]{3,8}\b/, `${rule.file}: "${rule.prelude}" contains a raw hex color`);
    }
});

test('E: temporary gutter safety net has been retired from canvas.css (P6.1)', () => {
    const rawCanvas = readFileSync(join(dir, 'canvas.css'), 'utf8');
    assert.doesNotMatch(rawCanvas, /Temporary safety net/i, 'canvas.css must no longer carry the temporary safety net comment');
    assert.doesNotMatch(
        rawCanvas,
        /:where\(:not\(\.ui-flush-edge\b/,
        'canvas.css must not contain the broad loose-content :not(.ui-flush-edge) gutter safety net',
    );
});

test('F: active internal Blade views contain no unguarded handwritten card chrome or centered page gutters (P6.1)', () => {
    const viewsRoot = join(root, 'resources', 'views');
    const excluded = [
        /^layouts\//,
        /^errors\//,
        /^pdf\//,
        /^print\//,
        /^mail\//,
        /^emails\//,
        /^components\//,
        /^auth\//,
        /^receipts\//,
        /^vendor\//,
        /^public\//,
        /two-factor/,
        /^maintenance\//,
        /^notifications\/index\.blade\.php$/,
        /_mobile_item_editor/,
        /_material_shape_script/,
        // Uncommitted user comparison/reference-snapshot work intentionally preserved untouched.
        /^purchasing\/comparison\//,
        /^supplier-registrations\/(create|status|success|access|result|revision)/,
        /^partials\/(loader-logo|auth-splash|chat-drawer|navbar|sidebar|notification-panel|workspace-tab-bar|session-expired|alerts)/,
    ];

    const collectBladeFiles = (currentDir) => {
        const collected = [];
        for (const entry of readdirSync(currentDir, { withFileTypes: true })) {
            const fullPath = join(currentDir, entry.name);
            if (entry.isDirectory()) {
                collected.push(...collectBladeFiles(fullPath));
            } else if (entry.name.endsWith('.blade.php')) {
                const rel = fullPath.slice(viewsRoot.length + 1).replace(/\\/g, '/');
                if (!excluded.some((pattern) => pattern.test(rel))) {
                    collected.push({ rel, fullPath });
                }
            }
        }
        return collected;
    };

    const internalViews = collectBladeFiles(viewsRoot);
    assert.ok(internalViews.length > 100, `expected >100 active internal views, found ${internalViews.length}`);

    const cardChromeViolations = [];
    const gutterViolations = [];

    for (const { rel, fullPath } of internalViews) {
        const lines = readFileSync(fullPath, 'utf8').split(/\r?\n/);
        lines.forEach((line, index) => {
            const context = lines.slice(Math.max(0, index - 3), index + 1).join(' ');
            const isFlushBranched = /Surface::flush\(|isFlush|\$flushSurface|\$isFlush/.test(context);
            if (isFlushBranched) {
                return;
            }
            if (
                /tw:rounded-ui-md/.test(line)
                && /tw:border-outline\b/.test(line)
                && /tw:bg-surface\b/.test(line)
                && /tw:shadow-ui-surface/.test(line)
            ) {
                cardChromeViolations.push(`${rel}:${index + 1}`);
            }
            if (/tw:mx-auto/.test(line) && /tw:max-w-/.test(line)) {
                gutterViolations.push(`${rel}:${index + 1}`);
            }
        });
    }

    assert.deepEqual(cardChromeViolations, [], 'unguarded top-level handwritten card chrome found');
    assert.deepEqual(gutterViolations, [], 'unguarded centered max-w page gutter found');
});

test('receipt QR keeps its white paper token across surfaces and themes', () => {
    const paperDeclarations = appRules.filter((rule) => /--ui-qr-paper\s*:/.test(rule.body));
    assert.equal(paperDeclarations.length, 1, 'the paper token must be independent of the theme');
    assert.equal(paperDeclarations[0].prelude, ':root');
    assert.match(paperDeclarations[0].body, /--ui-qr-paper:\s*#FFFFFF;/i);

    const frameRules = [...appRules, ...rules].filter((rule) => rule.prelude.includes('.ui-receipt-qr__frame'));
    const frameBackgrounds = frameRules.filter((rule) => /\bbackground(?:-color)?\s*:/.test(rule.body));
    assert.equal(frameBackgrounds.length, 1);
    assert.deepEqual(frameBackgrounds[0].atStack, []);
    assert.match(frameBackgrounds[0].body, /background-color:\s*var\(--ui-qr-paper\);/);
});

test('receipt print uses a light canvas even when the shell theme is dark', () => {
    const printCanvas = appRules.find((rule) =>
        rule.prelude === 'body:has(.local-invoice-receipt)' && rule.atStack.includes('@media print'),
    );
    assert.match(printCanvas?.body ?? '', /--ui-workspace-bg:\s*Canvas;/);
    assert.match(printCanvas?.body ?? '', /color-scheme:\s*light;/);
});

test('G: WCAG 2.4.11 sticky action-bar height gate and forced-colors active metric indicator', () => {
    const stickyActionRules = rules.filter(
        (r) => r.file === 'components.css' && r.prelude.includes('.ui-action-bar--flush.ui-action-bar--sticky'),
    );
    assert.ok(stickyActionRules.length >= 1, 'expected sticky rule for .ui-action-bar--flush.ui-action-bar--sticky');
    for (const rule of stickyActionRules) {
        assert.ok(
            rule.atStack.some((at) => /@media\s*\(min-height:\s*40rem\)/.test(at)),
            'flush sticky action bar must be gated behind @media (min-height: 40rem)',
        );
    }

    const forcedColorsMetricRules = rules.filter(
        (r) =>
            r.file === 'components.css'
            && r.prelude.includes('.ui-metric-card--flush.is-active')
            && r.atStack.some((at) => /forced-colors:\s*active/.test(at)),
    );
    assert.ok(
        forcedColorsMetricRules.length >= 1,
        'active flush metric card must provide a @media (forced-colors: active) border fallback',
    );

    const recordToolbarHoverRules = rules.filter(
        (r) => r.file === 'record.css' && r.prelude.includes('.ui-record-toolbar__process .ui-button:hover'),
    );
    assert.ok(recordToolbarHoverRules.length >= 1, 'expected hover rule for flush record toolbar buttons');
    for (const rule of recordToolbarHoverRules) {
        assert.match(
            rule.prelude,
            /\[aria-disabled="true"\]/,
            'flush record toolbar button hover must exclude [aria-disabled="true"] link-buttons',
        );
        for (const semantic of ['.ui-button--primary', '.ui-button--danger', '.ui-button--danger-outline', '.ui-button--success', '.ui-button--warning']) {
            assert.ok(
                rule.prelude.includes(semantic),
                `flush record toolbar hover rule must preserve semantic variant ${semantic}`,
            );
        }
    }

    const recordToolbarFlattenRules = rules.filter(
        (r) => r.file === 'record.css'
            && r.prelude.includes('.ui-record-toolbar__process .ui-button')
            && /background-color:\s*transparent/.test(r.body),
    );
    assert.ok(recordToolbarFlattenRules.length >= 1, 'expected neutral flatten rule in record.css');
    for (const rule of recordToolbarFlattenRules) {
        for (const semantic of ['.ui-button--primary', '.ui-button--danger', '.ui-button--danger-outline', '.ui-button--success', '.ui-button--warning']) {
            assert.ok(
                rule.prelude.includes(semantic),
                `flush record toolbar flatten rule must exclude semantic variant ${semantic}`,
            );
        }
    }

    const recordToolbarCoarseRules = rules.filter(
        (r) => r.file === 'record.css'
            && r.prelude.includes('.ui-record-toolbar__process .ui-button')
            && /min-block-size:\s*44px/.test(r.body)
            && r.atStack.some((at) => /pointer:\s*coarse/.test(at)),
    );
    assert.ok(recordToolbarCoarseRules.length >= 1, 'expected coarse-pointer 44px rule for flush record toolbar buttons');
    for (const rule of recordToolbarCoarseRules) {
        assert.doesNotMatch(
            rule.prelude,
            /:where\([^)]*\.ui-record-toolbar__process/,
            'coarse-pointer record toolbar rule must use :is() so specificity beats the 34px desktop base rule',
        );
    }
});

test('H: flush AG Grids sit edge-to-edge against the sidebar without padded ancestor wrappers', () => {
    const hasNonZeroInlinePadding = (body) => {
        if (/padding-(?:inline|inline-start|inline-end|left|right)\s*:\s*(?!0(?:[a-z%]+)?\s*(?:;|$))/i.test(body)) {
            return true;
        }
        const shorthand = body.match(/(?:^|;)\s*padding\s*:\s*([^;]+)/i);
        if (!shorthand) return false;
        const parts = shorthand[1].trim().split(/\s+/);
        // 1 value -> all; 2 or 3 values -> parts[1] is inline; 4 values -> parts[1] right, parts[3] left.
        const isZero = (v) => /^0(?:[a-z%]+)?$/i.test(v);
        if (parts.length === 1) return !isZero(parts[0]);
        if (parts.length === 2 || parts.length === 3) return !isZero(parts[1]);
        if (parts.length >= 4) return !isZero(parts[1]) || !isZero(parts[3]);
        return false;
    };

    // 1. Arrival schedule: outer filter/tab/content containers must not carry horizontal padding.
    const arrivalRules = rules.filter((r) => r.file === 'arrival-schedule.css');
    for (const rule of arrivalRules) {
        if (
            /\.ui-arrival__(?:filters|tabs|content)\b/.test(rule.prelude)
            && !rule.prelude.includes('.ui-arrival__completed')
            && !rule.prelude.includes(':not(.ui-ag-grid--flush')
        ) {
            assert.equal(
                hasNonZeroInlinePadding(rule.body),
                false,
                `arrival-schedule.css: "${rule.prelude}" must not add horizontal padding around flush AG Grids, tabs, or filter bars`,
            );
        }
    }

    // 2. Comparison workbenches: grid-pane hosting .ui-ag-grid--flush must zero inline padding.
    const comparisonZeroRule = rules.find(
        (r) =>
            r.file === 'comparison.css'
            && r.prelude.includes('.ui-comparison-workbench .ui-workbench360__grid-pane:has(.ui-ag-grid--flush)')
            && /padding-inline\s*:\s*0\b/.test(r.body),
    );
    assert.ok(comparisonZeroRule, 'comparison.css must zero padding-inline on .ui-workbench360__grid-pane:has(.ui-ag-grid--flush)');

    // 3. Record workspace panes hosting .ui-ag-grid--flush (even without :fill) must zero inline padding.
    const recordZeroRule = rules.find(
        (r) =>
            r.file === 'record.css'
            && r.prelude.includes('.ui-record-ws__pane:has(> .ui-ag-grid--flush')
            && /padding-inline\s*:\s*0\b/.test(r.body),
    );
    assert.ok(recordZeroRule, 'record.css must zero padding-inline on .ui-record-ws__pane hosting .ui-ag-grid--flush');

    // 4. Static Blade guard: no active view may directly wrap <x-ui.ag-grid> in a padded utility container
    //    or <x-ui.card> without padding="none" (dialogs excluded).
    const viewsRoot = join(root, 'resources', 'views');
    const collectBladeFiles = (currentDir) => {
        const collected = [];
        for (const entry of readdirSync(currentDir, { withFileTypes: true })) {
            const fullPath = join(currentDir, entry.name);
            if (entry.isDirectory()) {
                collected.push(...collectBladeFiles(fullPath));
            } else if (entry.name.endsWith('.blade.php')) {
                const rel = fullPath.slice(viewsRoot.length + 1).replace(/\\/g, '/');
                if (!rel.startsWith('components/')) {
                    collected.push({ rel, fullPath });
                }
            }
        }
        return collected;
    };

    const horizontalPadClass = /\btw:(?:px|p|ps|pe|pl|pr)-(?:[1-9]|0\.5|1\.5|2\.5|3\.5|\[)/;
    const violations = [];

    for (const { rel, fullPath } of collectBladeFiles(viewsRoot)) {
        const raw = readFileSync(fullPath, 'utf8');
        if (!raw.includes('<x-ui.ag-grid')) continue;
        const clean = raw.replace(/\{\{--[\s\S]*?--\}\}/g, '');
        const tagRe = /<(\/?)(div|section|main|article|aside|form|dialog|x-ui\.[a-z0-9-]+)\b((?:"[^"]*"|'[^']*'|[^'">])*?)(\/?)>/gi;
        const stack = [];
        let m;
        while ((m = tagRe.exec(clean)) !== null) {
            const isClose = m[1] === '/';
            const tag = m[2].toLowerCase();
            const attrs = m[3] || '';
            const isSelf = m[4] === '/';
            if (isClose) {
                for (let i = stack.length - 1; i >= 0; i--) {
                    if (stack[i].tag === tag) { stack.splice(i); break; }
                }
                continue;
            }
            if (tag === 'x-ui.ag-grid') {
                const inDialog = stack.some((s) => s.tag === 'dialog' || /modal|dialog/i.test(s.cls));
                if (!inDialog) {
                    const line = clean.slice(0, m.index).split('\n').length;
                    const directParent = stack[stack.length - 1];
                    if (directParent) {
                        if (directParent.tag === 'x-ui.card' && directParent.padding !== 'none') {
                            violations.push(`${rel}:${line} wrapped in <x-ui.card padding="${directParent.padding || 'md'}">`);
                        } else if (horizontalPadClass.test(directParent.cls)) {
                            violations.push(`${rel}:${line} directly wrapped in padded container "${directParent.cls}"`);
                        }
                    }
                }
            }
            if (!isSelf) {
                const cls = (attrs.match(/\bclass="([^"]*)"/) || [])[1] || '';
                const padding = (attrs.match(/\bpadding="([^"]*)"/) || [])[1] || '';
                stack.push({ tag, cls, padding });
            }
        }
    }

    assert.deepEqual(violations, [], 'active Blade views must not wrap <x-ui.ag-grid> directly inside padded containers');
});

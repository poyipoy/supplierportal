import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCssWithImports } from './helpers/read-css.mjs';

// Grey text and control boundaries (DESIGN.md §9): text never goes lighter than on-surface-variant
// (WCAG 1.4.3, 4.5:1) and field borders use --ui-input-border (WCAG 1.4.11, 3:1), in light and dark.

const root = fileURLToPath(new URL('../..', import.meta.url));
const css = readCssWithImports(path.join(root, 'resources/css/app.css'));
const darkStart = css.indexOf(':root[data-theme="dark"] {');
const lightBlock = css.slice(css.indexOf(':root {'), darkStart);
const darkBlock = css.slice(darkStart, css.indexOf('}', darkStart));
const hex = (block, name) => block.match(new RegExp(name.replace(/[-]/g, '\\-') + ':\\s*(#[0-9a-fA-F]{6});'))?.[1];
const tokens = (block) => (name) => hex(block, name) || hex(lightBlock, name);

const channel = (value) => [1, 3, 5].map((i) => parseInt(value.slice(i, i + 2), 16) / 255);
const linear = (c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
const luminance = (value) => channel(value).map(linear).reduce((sum, c, i) => sum + c * [0.2126, 0.7152, 0.0722][i], 0);
const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);

const SURFACES = ['--md-surface', '--md-background', '--md-surface-container-low', '--md-surface-container', '--md-surface-container-high', '--md-surface-container-highest', '--ui-workspace-bg'];
const BUTTON_SURFACES = ['--md-surface', '--ui-workspace-bg', '--md-surface-container', '--ui-dialog-footer-bg'];
const ACCENTS = ['brand', 'slate', 'indigo', 'teal', 'violet'];

const selectorBlock = (selector) => {
    const start = css.indexOf(`${selector} {`);
    assert.ok(start !== -1, `Missing CSS block for ${selector}`);
    const end = css.indexOf('}', start);
    assert.ok(end !== -1, `Unclosed CSS block for ${selector}`);
    return css.slice(start, end + 1);
};

const rawDecl = (block, name) => {
    const escaped = name.replace(/[-]/g, '\\-');
    return block.match(new RegExp(`${escaped}:\\s*([^;]+);`))?.[1]?.trim() ?? null;
};

const themeResolver = (mode, accent) => {
    const layers = [selectorBlock(':root')];
    if (mode === 'dark') layers.push(selectorBlock(':root[data-theme="dark"]'));
    if (accent !== 'brand') layers.push(selectorBlock(`:root[data-accent="${accent}"]`));
    if (mode === 'dark' && accent !== 'brand') layers.push(selectorBlock(`:root[data-theme="dark"][data-accent="${accent}"]`));

    const lookup = (name, depth = 0) => {
        assert.ok(depth < 8, `Cyclic CSS variable lookup for ${name}`);
        let raw = null;
        for (const layer of layers) {
            const candidate = rawDecl(layer, name);
            if (candidate !== null) raw = candidate;
        }
        assert.ok(raw !== null, `Missing token ${name} for ${mode}/${accent}`);
        if (/^#[0-9a-fA-F]{6}$/.test(raw)) return raw;
        const varMatch = raw.match(/^var\((--[a-z0-9-]+)\)$/i);
        if (varMatch) return lookup(varMatch[1], depth + 1);
        assert.fail(`Unsupported CSS value "${raw}" for ${name} in ${mode}/${accent}`);
    };
    return lookup;
};

test('secondary text stays at 4.5:1 on every surface it sits on, light and dark', () => {
    for (const [mode, block] of [['light', lightBlock], ['dark', darkBlock]]) {
        const token = tokens(block);
        const text = token('--md-on-surface-variant');
        for (const surface of SURFACES) {
            const ratio = contrast(text, token(surface));
            assert.ok(ratio >= 4.5, `${mode} on-surface-variant ${text} on ${surface} ${token(surface)} is ${ratio.toFixed(2)}:1`);
        }
    }
});

test('all action button and icon-button variants pass WCAG 2.2 AA across all 10 themes and 4 surfaces', () => {
    for (const mode of ['light', 'dark']) {
        for (const accent of ACCENTS) {
            const t = themeResolver(mode, accent);
            const label = `${mode}/${accent}`;

            // Primary solid fill (both legacy --md-primary and decoupled --ui-button-primary-bg)
            const primaryRatio = contrast(t('--md-on-primary'), t('--md-primary'));
            assert.ok(primaryRatio >= 4.5, `${label} primary text contrast is ${primaryRatio.toFixed(2)}:1`);

            for (const [role, bgTok, hoverTok, fgTok] of [
                ['primary', '--ui-button-primary-bg', '--ui-button-primary-hover', '--ui-button-primary-fg'],
                ['danger', '--ui-button-danger-bg', '--ui-button-danger-hover', '--ui-button-danger-fg'],
                ['success', '--ui-button-success-bg', '--ui-button-success-hover', '--ui-button-success-fg'],
                ['warning', '--ui-button-warning-bg', '--ui-button-warning-hover', '--ui-button-warning-fg'],
            ]) {
                const textRatio = contrast(t(fgTok), t(bgTok));
                const hoverRatio = contrast(t(fgTok), t(hoverTok));
                assert.ok(textRatio >= 4.5, `${label} decoupled solid button ${role} contrast is ${textRatio.toFixed(2)}:1`);
                assert.ok(hoverRatio >= 4.5, `${label} decoupled solid button ${role} hover contrast is ${hoverRatio.toFixed(2)}:1`);

                for (const solidSurface of ['--md-surface', '--ui-dialog-footer-bg']) {
                    const bgVsSurface = contrast(t(bgTok), t(solidSurface));
                    assert.ok(bgVsSurface >= 3.0, `${label} decoupled solid button ${role} vs ${solidSurface} is ${bgVsSurface.toFixed(2)}:1`);
                }
            }

            // Secondary button & icon-button: --md-on-secondary-container across rest/hover/active + --md-outline-strong border >= 3:1
            for (const secondaryBg of ['--md-secondary-container', '--md-surface-container-high', '--md-surface-container-highest']) {
                const secondaryTextRatio = contrast(t('--md-on-secondary-container'), t(secondaryBg));
                assert.ok(secondaryTextRatio >= 4.5, `${label} secondary text on ${secondaryBg} is ${secondaryTextRatio.toFixed(2)}:1`);
            }
            for (const secondaryBorderHost of ['--md-surface', '--md-secondary-container', '--ui-dialog-bg', '--ui-dialog-footer-bg']) {
                const secondaryBorderRatio = contrast(t('--md-outline-strong'), t(secondaryBorderHost));
                assert.ok(secondaryBorderRatio >= 3.0, `${label} secondary border on ${secondaryBorderHost} is ${secondaryBorderRatio.toFixed(2)}:1`);
            }

            // Dialog / overlay ghost & close hover/active states stay distinct from --ui-dialog-bg and readable
            const dialogBg = t('--ui-dialog-bg');
            const dialogGhostHover = t('--ui-dialog-ghost-hover-bg');
            const dialogGhostActive = t('--ui-dialog-ghost-active-bg');
            assert.ok(contrast(dialogGhostHover, dialogBg) > 1.05, `${label} --ui-dialog-ghost-hover-bg must be visually distinct from --ui-dialog-bg`);
            assert.ok(contrast(dialogGhostActive, dialogBg) > 1.15, `${label} --ui-dialog-ghost-active-bg must be visually distinct from --ui-dialog-bg`);
            if (mode === 'dark') {
                assert.ok(luminance(dialogGhostHover) > luminance(dialogBg), `${label} dark ghost hover must step brighter than --ui-dialog-bg`);
                assert.ok(luminance(dialogGhostActive) > luminance(dialogGhostHover), `${label} dark ghost active must step brighter than ghost hover`);
            } else {
                assert.ok(luminance(dialogGhostHover) < luminance(dialogBg), `${label} light ghost hover must step darker than --ui-dialog-bg`);
                assert.ok(luminance(dialogGhostActive) < luminance(dialogGhostHover), `${label} light ghost active must step darker than ghost hover`);
            }
            for (const ghostBg of [dialogGhostHover, dialogGhostActive]) {
                assert.ok(contrast(t('--md-on-surface'), ghostBg) >= 4.5, `${label} dialog ghost primary text on ${ghostBg} < 4.5`);
                assert.ok(contrast(t('--md-on-surface-variant'), ghostBg) >= 4.5, `${label} dialog ghost muted text on ${ghostBg} < 4.5`);
            }

            // Outline / .ui-data-action: --md-on-surface text + --ui-input-border (--md-outline-strong) on --md-surface
            const outlineTextRatio = contrast(t('--md-on-surface'), t('--md-surface'));
            const outlineHoverRatio = contrast(t('--md-on-surface'), t('--md-surface-container'));
            assert.ok(outlineTextRatio >= 4.5, `${label} outline text is ${outlineTextRatio.toFixed(2)}:1`);
            assert.ok(outlineHoverRatio >= 4.5, `${label} outline hover text is ${outlineHoverRatio.toFixed(2)}:1`);

            // Outline-Primary / .ui-data-action--primary: --ui-primary-text on --md-surface + container hover
            const outlinePrimaryTextRatio = contrast(t('--ui-primary-text'), t('--md-surface'));
            const outlinePrimaryHoverRatio = contrast(t('--md-on-primary-container'), t('--md-primary-container'));
            assert.ok(outlinePrimaryTextRatio >= 4.5, `${label} outline-primary text on surface is ${outlinePrimaryTextRatio.toFixed(2)}:1`);
            assert.ok(outlinePrimaryHoverRatio >= 4.5, `${label} outline-primary hover text is ${outlinePrimaryHoverRatio.toFixed(2)}:1`);

            // Danger-Outline / .ui-data-action--danger: --md-error on --md-surface + container hover
            const dangerTextRatio = contrast(t('--md-error'), t('--md-surface'));
            const dangerHoverRatio = contrast(t('--md-on-error-container'), t('--md-error-container'));
            assert.ok(dangerTextRatio >= 4.5, `${label} danger-outline text on surface is ${dangerTextRatio.toFixed(2)}:1`);
            assert.ok(dangerHoverRatio >= 4.5, `${label} danger-outline hover text is ${dangerHoverRatio.toFixed(2)}:1`);

            // Warning-Outline & Success-Outline (.ui-data-action--* & icon-button): container-foreground on surface + container
            const warnTextRatio = contrast(t('--md-on-warning-container'), t('--md-surface'));
            const warnHoverRatio = contrast(t('--md-on-warning-container'), t('--md-warning-container'));
            assert.ok(warnTextRatio >= 4.5, `${label} warning-outline text on surface is ${warnTextRatio.toFixed(2)}:1`);
            assert.ok(warnHoverRatio >= 4.5, `${label} warning-outline hover text is ${warnHoverRatio.toFixed(2)}:1`);

            const okTextRatio = contrast(t('--md-on-success-container'), t('--md-surface'));
            const okHoverRatio = contrast(t('--md-on-success-container'), t('--md-success-container'));
            assert.ok(okTextRatio >= 4.5, `${label} success-outline text on surface is ${okTextRatio.toFixed(2)}:1`);
            assert.ok(okHoverRatio >= 4.5, `${label} success-outline hover text is ${okHoverRatio.toFixed(2)}:1`);

            // Borders (>= 3.0:1) and Ghost text (>= 4.5:1) across all 3 surfaces
            for (const surfaceKey of BUTTON_SURFACES) {
                const bg = t(surfaceKey);

                const outlineBorderRatio = contrast(t('--ui-input-border'), bg);
                assert.ok(outlineBorderRatio >= 3.0, `${label} outline border on ${surfaceKey} is ${outlineBorderRatio.toFixed(2)}:1`);

                const primaryBorderRatio = contrast(t('--ui-primary-text'), bg);
                assert.ok(primaryBorderRatio >= 3.0, `${label} outline-primary border on ${surfaceKey} is ${primaryBorderRatio.toFixed(2)}:1`);

                const dangerBorderRatio = contrast(t('--md-error'), bg);
                assert.ok(dangerBorderRatio >= 3.0, `${label} danger-outline border on ${surfaceKey} is ${dangerBorderRatio.toFixed(2)}:1`);

                const warnBorderRatio = contrast(t('--md-on-warning-container'), bg);
                assert.ok(warnBorderRatio >= 3.0, `${label} warning-outline border on ${surfaceKey} is ${warnBorderRatio.toFixed(2)}:1`);

                const okBorderRatio = contrast(t('--md-on-success-container'), bg);
                assert.ok(okBorderRatio >= 3.0, `${label} success-outline border on ${surfaceKey} is ${okBorderRatio.toFixed(2)}:1`);

                const ghostTextRatio = contrast(t('--md-on-surface-variant'), bg);
                assert.ok(ghostTextRatio >= 4.5, `${label} ghost text on ${surfaceKey} is ${ghostTextRatio.toFixed(2)}:1`);
            }
        }
    }

    assert.match(css, /\.ui-data-action\s*\{[^}]*background-color:\s*var\(--md-surface\);/s);
    assert.match(css, /\.ui-data-action\s*\{[^}]*border:\s*1px solid var\(--md-outline-strong\);/s);
    assert.match(css, /\.ui-data-action--primary\s*\{[^}]*background-color:\s*var\(--md-surface\);[^}]*border-color:\s*var\(--ui-primary-text\);[^}]*color:\s*var\(--ui-primary-text\);/s);
    // Semantic tokens resolve dark text colors natively; no !important dark text utility overrides should return.
    assert.doesNotMatch(css, /:root\[data-theme="dark"\]\s+\.tw\\:text-(?:primary|success|error|warning)\b/);
    assert.doesNotMatch(css, /:root\[data-theme="dark"\]\s+:is\(\.ui-button,\s*\.ui-icon-button\)\.tw\\:hover\\:text-error-container-foreground:hover/);
});

test('row-action CSS ordering and 5-accent x 2-mode contrast guarantees hold', () => {
    const utilitiesImportIndex = css.indexOf('@import "tailwindcss/utilities.css"');
    const rowActionIndex = css.search(/\.ui-data-action\s*\{/);

    assert.ok(utilitiesImportIndex > 0, 'Expected @import "tailwindcss/utilities.css" in app.css');
    assert.ok(rowActionIndex > 0, 'Expected .ui-data-action rule in app.css');
    assert.ok(
        rowActionIndex < utilitiesImportIndex,
        '.ui-data-action must be declared before @import "tailwindcss/utilities.css" so utilities override base styles cleanly'
    );

    assert.match(css, /\.ui-data-action\s*\{[^}]*border:\s*1px solid\b/s);
    assert.doesNotMatch(css, /:root\[data-theme="dark"\]\s*\.ui-data-action--primary\s*\{/s);

    for (const mode of ['light', 'dark']) {
        for (const accent of ACCENTS) {
            const t = themeResolver(mode, accent);
            const primaryTextRatio = contrast(t('--ui-primary-text'), t('--md-surface'));
            const outlineSurfaceRatio = contrast(t('--md-outline-strong'), t('--md-surface'));
            const outlineContainerRatio = contrast(t('--md-outline-strong'), t('--md-surface-container'));

            assert.ok(
                primaryTextRatio >= 4.5,
                `[${mode}/${accent}] --ui-primary-text on --md-surface contrast ${primaryTextRatio.toFixed(2)} < 4.5`
            );
            assert.ok(
                outlineSurfaceRatio >= 3.0,
                `[${mode}/${accent}] --md-outline-strong on --md-surface contrast ${outlineSurfaceRatio.toFixed(2)} < 3.0`
            );
            assert.ok(
                outlineContainerRatio >= 3.0,
                `[${mode}/${accent}] --md-outline-strong on --md-surface-container contrast ${outlineContainerRatio.toFixed(2)} < 3.0`
            );
        }
    }
});

test('Infor LN data-name column tokens pass WCAG AA across 5 accents x 2 modes and preserve CSS invariants', () => {
    const utilitiesImportIndex = css.indexOf('@import "tailwindcss/utilities.css"');
    const colNameIndex = css.search(/:is\(td,\s*th\)\.ui-col-data-name\b/);
    assert.ok(utilitiesImportIndex > 0, 'Expected @import "tailwindcss/utilities.css" in app.css');
    assert.ok(colNameIndex > 0 && colNameIndex < utilitiesImportIndex, '.ui-col-data-name rules must be declared before @import "tailwindcss/utilities.css"');

    for (const tokenName of ['--ui-table-row-stripe-bg', '--ui-table-col-name-bg', '--ui-table-row-hover-bg']) {
        assert.ok(hex(lightBlock, tokenName), `Expected 6-digit hex for ${tokenName} in :root`);
        assert.ok(hex(darkBlock, tokenName), `Expected 6-digit hex for ${tokenName} in :root[data-theme="dark"]`);
    }

    assert.match(css, /:where\(\.ui-data-table table,\s*\.ui-table\):where\(:not\(\.ui-quotation-readonly\):not\(\.ui-table--striped\):not\(:has\(\.ui-col-data-name\)\)\)\s*>\s*tbody\s*>\s*tr:where\(:not\(:has\(>\s*td\[colspan\]:only-child\)\)\):nth-of-type\(even\)\s*>\s*:is\(td,\s*th\)/);
    assert.match(css, /:where\(\.ui-data-table table,\s*\.ui-table\)\s*>\s*tbody\s*>\s*tr:where\(:not\(:has\(>\s*td\[colspan\]:only-child\)\)\)\s*>\s*:is\(td,\s*th\)\.ui-col-data-name/);
    assert.match(css, /\.ui-table-sticky \.ui-sticky-col\s*\{[^}]*background-color:\s*var\(--ui-table-cell-bg,\s*var\(--md-surface\)\);/s);
    assert.match(css, /\.ui-table-sticky-col\s*\{[^}]*background-color:\s*var\(--ui-table-cell-bg,\s*var\(--md-surface\)\);/s);
    assert.match(css, /\.ui-sticky-col-right\s*\{[^}]*background-color:\s*var\(--ui-table-cell-bg,\s*var\(--md-surface\)\);/s);
    assert.match(css, /:is\(\.pr-items-table,\s*\.quotation-items-table,\s*\[data-annual-rates-matrix\],\s*\.ui-export-designer-modal,\s*\.ui-table--borderless,\s*\.local-import-modal\)\s*\{[^}]*--ui-table-row-stripe-bg:\s*var\(--md-surface\);[^}]*--ui-table-col-name-bg:\s*var\(--md-surface\);/s);
    assert.match(css, /@media print\s*\{[^}]*--ui-table-row-stripe-bg:\s*var\(--md-surface\);[^}]*--ui-table-col-name-bg:\s*var\(--md-surface\);/s);

    const fgTokens = ['--md-on-surface', '--md-on-surface-variant', '--ui-primary-text', '--md-error', '--md-on-warning-container', '--md-on-success-container'];
    for (const mode of ['light', 'dark']) {
        for (const accent of ACCENTS) {
            const t = themeResolver(mode, accent);
            for (const bgToken of ['--ui-table-row-stripe-bg', '--ui-table-col-name-bg', '--ui-table-row-hover-bg']) {
                const bg = t(bgToken);
                for (const fgToken of fgTokens) {
                    const ratio = contrast(t(fgToken), bg);
                    assert.ok(ratio >= 4.5, `[${mode}/${accent}] ${fgToken} on ${bgToken} contrast ${ratio.toFixed(2)} < 4.5`);
                }
                const borderRatio = contrast(t('--md-outline-strong'), bg);
                assert.ok(borderRatio >= 3.0, `[${mode}/${accent}] --md-outline-strong on ${bgToken} contrast ${borderRatio.toFixed(2)} < 3.0`);
            }

            // Soft-blue row hover must also preserve >= 4.5:1 for all semantic inline text tokens.
            const hoverBg = t('--ui-table-row-hover-bg');
            for (const semanticFg of ['--md-success', '--md-warning', '--md-info']) {
                const ratio = contrast(t(semanticFg), hoverBg);
                assert.ok(ratio >= 4.5, `[${mode}/${accent}] ${semanticFg} on --ui-table-row-hover-bg contrast ${ratio.toFixed(2)} < 4.5`);
            }
            const [hr, hg, hb] = channel(hoverBg);
            assert.ok(hb > hg && hg > hr, `[${mode}/${accent}] --ui-table-row-hover-bg (${hoverBg}) should remain a soft blue tint (B > G > R)`);
        }
    }
});

test('control boundaries reach 3:1 and every field border uses the input token', () => {
    for (const [mode, block] of [['light', lightBlock], ['dark', darkBlock]]) {
        const token = tokens(block);
        const border = token('--md-outline-strong');
        for (const surface of ['--md-surface', '--ui-workspace-bg', '--md-surface-container-low']) {
            const ratio = contrast(border, token(surface));
            assert.ok(ratio >= 3, `${mode} outline-strong ${border} on ${surface} is ${ratio.toFixed(2)}:1`);
        }
        assert.match(block, /--ui-input-border:\s*var\(--md-outline-strong\);/, mode + ' input border token');
    }
    const rule = css.match(/\.ui-input,\s*\.ui-select,\s*\.ui-textarea,\s*\.ui-check,\s*\.ui-input-group-text\s*\{\s*border-color:\s*var\(--ui-input-border\);/);
    assert.ok(rule, 'Form fields use --ui-input-border for >= 3:1 boundary contrast');
    assert.ok(rule.index < css.indexOf('@import "tailwindcss/utilities.css"'), 'declared before utilities so tw:border-* classes still win');
});

test('templates never color text with outline tokens or fade it with opacity', () => {
    const files = (directory) => readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name);
        return entry.isDirectory() ? files(filename) : /\.(php|js|mjs)$/.test(entry.name) ? [filename] : [];
    });
    const offenders = [];
    for (const directory of ['resources/views', 'resources/js', 'public/assets/js', 'app']) {
        for (const filename of files(path.join(root, directory))) {
            const relative = path.relative(root, filename).split(path.sep).join('/');
            if (relative === 'resources/views/welcome.blade.php' || relative.startsWith('resources/views/pdf/')) continue;
            const source = readFileSync(filename, 'utf8');
            for (const match of source.matchAll(/\btext-outline(?:-[a-z]+)?(?:\/\d+)?\b|\btext-on-surface(?:-variant)?\/\d+/g)) {
                const tagStart = source.lastIndexOf('<', match.index);
                const tagEnd = source.indexOf('>', match.index);
                const tag = source.slice(tagStart, tagEnd + 1);
                if (tag.startsWith('<x-ui.icon')) continue;
                if (/class="vr\b/.test(tag)) continue;
                if (/input-group-text/.test(tag)) {
                    const content = source.slice(tagEnd + 1, source.indexOf('</span>', tagEnd));
                    if (/^\s*<x-ui\.icon\b[^>]*\/>\s*$/.test(content)) continue;
                }
                const line = source.slice(0, match.index).split('\n').length;
                offenders.push(`${relative}:${line} ${match[0]}`);
            }
        }
    }
    assert.deepEqual(offenders, []);
});

test('all 5 accents and semantic tokens pass WCAG 2.2 AA on highest surfaces, dialogs, hover states, auth.css, and adasi-alert.css', () => {
    for (const mode of ['light', 'dark']) {
        for (const accent of ACCENTS) {
            const t = themeResolver(mode, accent);
            const label = `${mode}/${accent}`;

            for (const surfaceKey of ['--md-surface', '--ui-menu-bg', '--ui-dialog-bg', '--md-surface-container-highest']) {
                const bg = t(surfaceKey);
                assert.ok(contrast(t('--md-primary'), bg) >= 4.5, `${label} --md-primary on ${surfaceKey} < 4.5`);
                assert.ok(contrast(t('--md-info'), bg) >= 4.5, `${label} --md-info on ${surfaceKey} < 4.5`);
                assert.ok(contrast(t('--md-success'), bg) >= 4.5, `${label} --md-success on ${surfaceKey} < 4.5`);
                assert.ok(contrast(t('--md-warning'), bg) >= 4.5, `${label} --md-warning on ${surfaceKey} < 4.5`);
                assert.ok(contrast(t('--md-outline-strong'), bg) >= 3.0, `${label} --md-outline-strong on ${surfaceKey} < 3.0`);
            }

            assert.ok(contrast(t('--md-on-primary'), t('--ui-primary-hover')) >= 4.5, `${label} --md-on-primary on --ui-primary-hover < 4.5`);
            assert.ok(contrast(t('--md-on-info'), t('--md-info')) >= 4.5, `${label} --md-on-info on --md-info < 4.5`);
            assert.ok(contrast(t('--md-on-success'), t('--md-success')) >= 4.5, `${label} --md-on-success on --md-success < 4.5`);
            assert.ok(contrast(t('--md-on-warning'), t('--md-warning')) >= 4.5, `${label} --md-on-warning on --md-warning < 4.5`);
        }
    }

    const authCss = readCssWithImports(path.join(root, 'resources/css/auth.css'));
    assert.match(authCss, /@custom-variant dark \(&:where\(\[data-theme="dark"\], \[data-theme="dark"\] \*\)\);/);
    assert.match(authCss, /--auth-media-on-dark:\s*#FFFFFF;/);
    assert.doesNotMatch(authCss, /stroke='%23fff'|fill='%23fff'/);

    const alertCss = readFileSync(path.join(root, 'public/assets/css/adasi-alert.css'), 'utf8');
    assert.match(alertCss, /--adasi-alert-surface:\s*var\(--ui-dialog-bg/);
    assert.match(alertCss, /--adasi-alert-footer-surface:\s*var\(--ui-dialog-footer-bg/);
    assert.match(alertCss, /--adasi-alert-success:\s*var\(--ui-button-success-bg/);
    assert.match(alertCss, /--ui-button-disabled-opacity/);
    assert.match(alertCss, /\.adasi-alert-close\s*\{[^}]*height:\s*2rem;[^}]*width:\s*2rem;/s);
    assert.match(alertCss, /\.adasi-alert-close:hover:not\(:disabled\)\s*\{[^}]*var\(--ui-dialog-ghost-hover-bg/s);
    assert.match(alertCss, /@media\s*\(forced-colors:\s*active\)/);

    // Unified JS dialog close button geometry (32px desktop, 44px coarse/mobile, --md-shape-sm, --ui-dialog-ghost-hover-bg)
    assert.match(css, /--ui-button-disabled-opacity:\s*0\.5;/);
    const personalizeCss = readFileSync(path.join(root, 'resources/css/ag-grid-personalize.css'), 'utf8');
    const negotiationCss = readFileSync(path.join(root, 'resources/css/negotiation-workspace.css'), 'utf8');
    const inforDialogsCss = readFileSync(path.join(root, 'resources/css/infor-record-dialogs.css'), 'utf8');
    const menuAccessCss = readFileSync(path.join(root, 'resources/css/menu-access.css'), 'utf8');
    for (const [source, selector] of [
        [css, '\\.ui-lookup-modal__close'],
        [css, '\\.ui-ag-inline-guard-dialog__close'],
        [personalizeCss, '\\.ui-ag-personalize-dialog__close'],
        [negotiationCss, '\\.neg-dialog__close'],
    ]) {
        assert.match(source, new RegExp(`${selector}\\s*\\{[^}]*width:\\s*2rem;[^}]*height:\\s*2rem;[^}]*border-radius:\\s*var\\(--md-shape-sm\\)`, 's'), `${selector} must match canonical 32px --md-shape-sm close geometry`);
        assert.match(source, new RegExp(`${selector}:hover[^{]*\\{[^}]*var\\(--ui-dialog-ghost-hover-bg`, 's'), `${selector}:hover must use --ui-dialog-ghost-hover-bg`);
        assert.match(source, new RegExp(`@media\\s*\\(pointer:\\s*coarse\\),\\s*\\(max-width:\\s*991\\.98px\\)\\s*\\{[\\s\\S]*?${selector}[\\s\\S]*?2\\.75rem`, 's'), `${selector} must scale to 44px on coarse pointers and mobile viewports`);
    }
    assert.match(inforDialogsCss, /\.ui-infor-dialog__commands\s*\{[^}]*var\(--ui-dialog-divider/s, 'ui-infor-dialog commands divider must use --ui-dialog-divider');
    assert.match(inforDialogsCss, /\.ui-infor-dialog__statusbar\s*\{[^}]*var\(--ui-dialog-divider/s, 'ui-infor-dialog statusbar divider must use --ui-dialog-divider');
    assert.match(inforDialogsCss, /@media\s*\(pointer:\s*coarse\),\s*\(max-width:\s*991\.98px\)\s*\{\s*\.ui-infor-dialog__commands\s+\.ui-ag-command\s*\{[^}]*min-height:\s*2\.75rem;/s, 'ui-infor-dialog commands must reach 44px on coarse pointers and mobile viewports');
    assert.match(menuAccessCss, /\.ui-menu-audit-dialog__footer\s*\{[^}]*var\(--ui-dialog-footer-bg/s, 'menu audit dialog footer must use --ui-dialog-footer-bg');
    assert.match(menuAccessCss, /\.ui-menu-audit-dialog__close-btn\s*\{[^}]*background-color:\s*transparent;/s, 'menu audit dialog footer close button must use ghost variant');

    const iconButtonBlade = readFileSync(path.join(root, 'resources/views/components/ui/icon-button.blade.php'), 'utf8');
    assert.match(iconButtonBlade, /'danger'\s*=>[^\n]*tw:bg-button-danger[^\n]*tw:text-button-danger-foreground/);
    assert.match(iconButtonBlade, /'secondary'\s*=>[^\n]*tw:border-outline-strong/);

    const buttonBlade = readFileSync(path.join(root, 'resources/views/components/ui/button.blade.php'), 'utf8');
    assert.match(buttonBlade, /'secondary'\s*=>[^\n]*tw:border-outline-strong/);
    assert.match(buttonBlade, /'success'\s*=>[^\n]*tw:bg-button-success[^\n]*tw:text-button-success-foreground/);
    assert.match(buttonBlade, /'warning'\s*=>[^\n]*tw:bg-button-warning[^\n]*tw:text-button-warning-foreground/);

    // Cool Graphite surface neutrality guard: dark neutral surfaces must never drift back into saturated navy (OKLCH C <= 0.015).
    const oklabChroma = (value) => {
        const [r, g, b] = channel(value).map(linear);
        const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
        const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
        const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
        const a = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
        const ob = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;
        return Math.hypot(a, ob);
    };
    const dt = themeResolver('dark', 'brand');
    for (const surfaceKey of [...SURFACES, '--ui-dialog-footer-bg', '--ui-dialog-ghost-hover-bg', '--ui-dialog-ghost-active-bg']) {
        const chroma = oklabChroma(dt(surfaceKey));
        assert.ok(chroma <= 0.015, `dark ${surfaceKey} (${dt(surfaceKey)}) chroma ${chroma.toFixed(4)} exceeds Cool Graphite ceiling 0.015`);
    }
    assert.ok(luminance(dt('--ui-input-disabled-bg')) < luminance(dt('--md-surface')), 'dark disabled/readonly inputs must recess below active --md-surface');
    assert.ok(contrast(dt('--ui-dialog-divider'), dt('--ui-dialog-bg')) >= 1.3, 'dark dialog divider must stay visible on --ui-dialog-bg');
    assert.ok(contrast(dt('--ui-tooltip-fg'), dt('--ui-tooltip-bg')) >= 4.5, 'dark tooltip text must pass AA on --ui-tooltip-bg');
});

test('unified table header token, best-price tokens, and zero hardcoded accent rgba hold across all 10 themes', () => {
    const theadMatches = css.match(/background-color:\s*var\(--ui-table-header-bg\)/g) ?? [];
    assert.ok(theadMatches.length >= 6, `Expected at least 6 unified thead contexts using --ui-table-header-bg, found ${theadMatches.length}`);
    assert.doesNotMatch(css, /rgba\(\s*31\s*,\s*95\s*,\s*166\b/, 'Hardcoded brand-blue rgba(31, 95, 166, ...) must use var(--md-primary-rgb)');
    assert.match(css, /\.ui-best-price-cell\s*\{[^}]*background-color:\s*var\(--ui-best-price-bg\)\s*!important;/s);
    assert.match(css, /\.ui-best-price-row\s*>\s*td\s*\{[^}]*background-color:\s*var\(--ui-best-price-row-bg\)\s*!important;/s);

    const fgTokens = ['--md-on-surface', '--md-on-surface-variant', '--ui-primary-text', '--md-error', '--md-on-warning-container', '--md-on-success-container'];
    for (const mode of ['light', 'dark']) {
        for (const accent of ACCENTS) {
            const t = themeResolver(mode, accent);
            const theadBg = t('--ui-table-header-bg');
            for (const fgToken of fgTokens) {
                const ratio = contrast(t(fgToken), theadBg);
                assert.ok(ratio >= 4.5, `[${mode}/${accent}] ${fgToken} on --ui-table-header-bg (${theadBg}) is ${ratio.toFixed(2)}:1 < 4.5`);
            }
            const borderRatio = contrast(t('--md-outline-strong'), theadBg);
            assert.ok(borderRatio >= 3.0, `[${mode}/${accent}] --md-outline-strong on --ui-table-header-bg (${theadBg}) is ${borderRatio.toFixed(2)}:1 < 3.0`);

            const bestPriceRatio = contrast(t('--ui-best-price-fg'), t('--ui-best-price-bg'));
            const bestPriceHoverRatio = contrast(t('--ui-best-price-fg'), t('--ui-best-price-hover-bg'));
            assert.ok(bestPriceRatio >= 4.5, `[${mode}/${accent}] best-price cell contrast is ${bestPriceRatio.toFixed(2)}:1 < 4.5`);
            assert.ok(bestPriceHoverRatio >= 4.5, `[${mode}/${accent}] best-price hover contrast is ${bestPriceHoverRatio.toFixed(2)}:1 < 4.5`);
        }
    }

    const authCss = readCssWithImports(path.join(root, 'resources/css/auth.css'));
    const authDarkStart = authCss.indexOf(':root[data-theme="dark"] {');
    const authLight = authCss.slice(authCss.indexOf(':root {'), authDarkStart);
    const authDark = authCss.slice(authDarkStart, authCss.indexOf('}', authDarkStart));
    assert.equal(hex(authLight, '--md-background'), hex(lightBlock, '--md-background'), 'auth.css light --md-background matches app.css');
    assert.equal(hex(authLight, '--ui-workspace-bg'), hex(lightBlock, '--ui-workspace-bg'), 'auth.css light --ui-workspace-bg matches app.css');
    assert.equal(hex(authDark, '--md-background'), hex(darkBlock, '--md-background'), 'auth.css dark --md-background matches app.css');
    assert.equal(hex(authDark, '--ui-workspace-bg'), hex(darkBlock, '--ui-workspace-bg'), 'auth.css dark --ui-workspace-bg matches app.css');

    assert.match(css, /\.ui-filter-bar--embedded\s+\.ui-filter-bar__surface\s*\{[^}]*box-shadow:\s*none;/s);
    assert.doesNotMatch(css, /:root\[data-theme="dark"\]\s+\.ui-filter-bar__surface\s*\{/);
    assert.match(css, /thead\s+\.ui-table-sticky-col\s*\{[^}]*z-index:\s*4;\s*background-color:\s*var\(--ui-table-header-bg\);/s);

    // PR and quotation matrix styles live in app.css (AdasiMatrixGrid block), not inline partials.
    assert.match(css, /#itemsTable\.pr-items-table\s+thead\s+th\s*\{[^}]*background-color:\s*var\(--ui-table-header-bg\)\s*!important;/s);
    assert.doesNotMatch(css, /#itemsTable\.pr-items-table\s+thead\s+th\s*\{[^}]*background-color:\s*var\(--md-surface-container-low\)/s);
    assert.match(css, /\.quotation-items-table\s+\.quotation-field-header\s+th\s*\{[^}]*background:\s*var\(--ui-table-header-bg\)\s*!important;/s);
    assert.doesNotMatch(css, /\.quotation-items-table\s+\.quotation-field-header\s+th\s*\{[^}]*background:\s*var\(--md-surface-container-low\)/s);
    const quotationCreate = readFileSync(path.join(root, 'resources/views/supplier/quotations/create.blade.php'), 'utf8');
    assert.doesNotMatch(quotationCreate, /<style/, 'quotation entry styles must stay in app.css');
});

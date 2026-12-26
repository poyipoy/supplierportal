/**
 * CSP-safe JSON configuration loader for `@alpinejs/csp` components.
 * Reads JSON from `data-alpine-config`, `data-alpine-config-id`, or a direct
 * `<script type="application/json" data-alpine-config>` child element without
 * using `eval()` or `new Function()`.
 */

function findDirectConfigScript(el) {
    if (!el || typeof el.children === 'undefined') {
        return null;
    }

    for (const child of el.children) {
        if (
            child?.tagName === 'SCRIPT'
            && String(child.getAttribute?.('type') || '').toLowerCase() === 'application/json'
            && child.hasAttribute?.('data-alpine-config')
        ) {
            return child;
        }
    }

    return null;
}

function parseRawJson(raw, fallback, sourceLabel) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        return fallback;
    }

    try {
        const parsed = JSON.parse(raw);
        return parsed === null || parsed === undefined ? fallback : parsed;
    } catch (error) {
        if (typeof window !== 'undefined') {
            window.AdasiDebug?.warn?.(`Failed to parse Alpine config (${sourceLabel}):`, error);
        }
        return fallback;
    }
}

export function readAlpineConfig(el, fallback = {}) {
    if (!el) {
        return fallback;
    }

    const inlineAttr = el.dataset?.alpineConfig ?? el.getAttribute?.('data-alpine-config');
    if (typeof inlineAttr === 'string' && inlineAttr.trim() !== '') {
        return parseRawJson(inlineAttr, fallback, 'data-alpine-config');
    }

    const configId = el.dataset?.alpineConfigId ?? el.getAttribute?.('data-alpine-config-id');
    if (typeof configId === 'string' && configId.trim() !== '') {
        const doc = el.ownerDocument || (typeof document !== 'undefined' ? document : null);
        const scriptEl = doc?.getElementById?.(configId.trim());
        return parseRawJson(scriptEl?.textContent ?? '', fallback, `#${configId.trim()}`);
    }

    const directScript = findDirectConfigScript(el);
    if (directScript) {
        return parseRawJson(directScript.textContent ?? '', fallback, 'script[data-alpine-config]');
    }

    return fallback;
}

const SAFE_PATH_RE = /^(!)?([A-Za-z_$][A-Za-z0-9_$]*(?:\.[A-Za-z_$][A-Za-z0-9_$]*)*)$/;
const FORBIDDEN_KEYS = new Set(['__proto__', 'constructor', 'prototype']);

/**
 * Safely evaluate a simple boolean property path (e.g. `formData.is_pkp` or `!isSupportingOptional`)
 * against the closest ancestor Alpine data stack without `eval()` or `new Function()`.
 */
export function evaluateAlpineBooleanPath(el, expression, fallback = false) {
    if (typeof expression !== 'string') {
        return Boolean(fallback);
    }
    const match = SAFE_PATH_RE.exec(expression.trim());
    if (!match) {
        return Boolean(fallback);
    }

    const negated = Boolean(match[1]);
    const parts = match[2].split('.');
    if (parts.some((part) => FORBIDDEN_KEYS.has(part))) {
        return Boolean(fallback);
    }

    const rootKey = parts[0];
    let node = el?.parentElement ?? el;
    let stack = [];
    while (node) {
        if (Array.isArray(node._x_dataStack) && node._x_dataStack.length > 0) {
            stack = node._x_dataStack;
            break;
        }
        node = node.parentElement;
    }

    let found = false;
    let value = undefined;
    for (const scope of stack) {
        if (scope && typeof scope === 'object' && rootKey in scope) {
            found = true;
            value = scope;
            for (const part of parts) {
                if (value === null || value === undefined || typeof value !== 'object') {
                    value = undefined;
                    break;
                }
                value = value[part];
            }
            break;
        }
    }

    if (!found) {
        return Boolean(fallback);
    }

    const result = Boolean(value);
    return negated ? !result : result;
}

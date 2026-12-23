import test from 'node:test';
import assert from 'node:assert/strict';
import { evaluatePasswordRules, bootSecurityPasswordForm } from '../../resources/js/security-password-form.js';

test('evaluatePasswordRules mirrors 12-char mixed-case, digit, symbol, and match rules', () => {
    assert.deepEqual(evaluatePasswordRules('', ''), {
        length: false,
        case: false,
        number: false,
        symbol: false,
        match: false,
    });

    assert.deepEqual(evaluatePasswordRules('Short1!', 'Short1!'), {
        length: false,
        case: true,
        number: true,
        symbol: true,
        match: true,
    });

    assert.deepEqual(evaluatePasswordRules('alllowercase123!', 'alllowercase123!'), {
        length: true,
        case: false,
        number: true,
        symbol: true,
        match: true,
    });

    assert.deepEqual(evaluatePasswordRules('StrongPassword123', 'StrongPassword123'), {
        length: true,
        case: true,
        number: true,
        symbol: false,
        match: true,
    });

    assert.deepEqual(evaluatePasswordRules('StrongPass!2026', 'Different!2026'), {
        length: true,
        case: true,
        number: true,
        symbol: true,
        match: false,
    });

    assert.deepEqual(evaluatePasswordRules('StrongPass!2026', 'StrongPass!2026'), {
        length: true,
        case: true,
        number: true,
        symbol: true,
        match: true,
    });
});

test('bootSecurityPasswordForm wires reveal toggle and live checklist updates', () => {
    const createNode = ({ id = null, type = 'password', value = '', dataset = {} } = {}) => {
        const listeners = new Map();
        const attrs = new Map();
        const node = {
            id,
            type,
            value,
            hidden: false,
            dataset: { ...dataset },
            children: new Map(),
            setAttribute(name, val) {
                attrs.set(name, String(val));
            },
            getAttribute(name) {
                return attrs.get(name) ?? null;
            },
            addEventListener(event, handler) {
                if (!listeners.has(event)) listeners.set(event, []);
                listeners.get(event).push(handler);
            },
            dispatch(event) {
                (listeners.get(event) || []).forEach((fn) => fn({ target: node }));
            },
            querySelector(selector) {
                return node.children.get(selector) ?? null;
            },
        };
        return node;
    };

    const passwordInput = createNode({ id: 'update_password_password', type: 'password' });
    const confirmInput = createNode({ id: 'update_password_password_confirmation', type: 'password' });

    const showIcon = createNode();
    const hideIcon = createNode();
    hideIcon.hidden = true;

    const toggleButton = createNode({
        dataset: {
            passwordToggle: 'update_password_password',
            labelShow: 'Show password',
            labelHide: 'Hide password',
        },
    });
    toggleButton.children.set('[data-password-icon-show]', showIcon);
    toggleButton.children.set('[data-password-icon-hide]', hideIcon);

    const ruleNodes = ['length', 'case', 'number', 'symbol', 'match'].map((key) => {
        const check = createNode();
        check.hidden = true;
        const idle = createNode();
        const item = createNode({ dataset: { passwordRule: key } });
        item.children.set('[data-rule-check]', check);
        item.children.set('[data-rule-idle]', idle);
        return item;
    });

    const checklist = {
        querySelectorAll(selector) {
            return selector === '[data-password-rule]' ? ruleNodes : [];
        },
    };

    const form = {
        querySelectorAll(selector) {
            if (selector === '[data-password-toggle]') return [toggleButton];
            return [];
        },
        querySelector(selector) {
            if (selector === '#update_password_password') return passwordInput;
            if (selector === '#update_password_password_confirmation') return confirmInput;
            if (selector === '[data-password-checklist]') return checklist;
            return null;
        },
    };

    const root = {
        querySelectorAll(selector) {
            return selector === '[data-security-password-form]' ? [form] : [];
        },
    };

    bootSecurityPasswordForm(root);
    // Re-booting the same form is a no-op
    bootSecurityPasswordForm(root);

    // Toggle reveal & hide
    toggleButton.dispatch('click');
    assert.equal(passwordInput.type, 'text');
    assert.equal(toggleButton.getAttribute('aria-pressed'), 'true');
    assert.equal(toggleButton.getAttribute('aria-label'), 'Hide password');
    assert.equal(showIcon.hidden, true);
    assert.equal(hideIcon.hidden, false);

    toggleButton.dispatch('click');
    assert.equal(passwordInput.type, 'password');
    assert.equal(toggleButton.getAttribute('aria-pressed'), 'false');
    assert.equal(toggleButton.getAttribute('aria-label'), 'Show password');
    assert.equal(showIcon.hidden, false);
    assert.equal(hideIcon.hidden, true);

    // Typing updates live checklist
    passwordInput.value = 'ValidPass#2026';
    passwordInput.dispatch('input');
    const byRule = Object.fromEntries(ruleNodes.map((n) => [n.dataset.passwordRule, n]));
    assert.equal(byRule.length.dataset.passed, 'true');
    assert.equal(byRule.case.dataset.passed, 'true');
    assert.equal(byRule.number.dataset.passed, 'true');
    assert.equal(byRule.symbol.dataset.passed, 'true');
    assert.equal(byRule.match.dataset.passed, 'false');
    assert.equal(byRule.length.dataset.touched, 'true');

    confirmInput.value = 'ValidPass#2026';
    confirmInput.dispatch('input');
    assert.equal(byRule.match.dataset.passed, 'true');
    assert.equal(byRule.match.querySelector('[data-rule-check]').hidden, false);
    assert.equal(byRule.match.querySelector('[data-rule-idle]').hidden, true);
});

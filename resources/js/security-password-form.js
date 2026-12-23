const bootedForms = new WeakSet();

/**
 * Evaluates password complexity rules mirroring Laravel's Password::defaults()
 * (min 12, mixed case, numbers, symbols) plus confirmation match.
 */
export function evaluatePasswordRules(password, confirmation = '') {
    const value = String(password ?? '');
    const confirm = String(confirmation ?? '');

    return {
        length: value.length >= 12,
        case: /[a-z]/.test(value) && /[A-Z]/.test(value),
        number: /\d/.test(value),
        symbol: /[^A-Za-z0-9\s]/.test(value),
        match: value.length > 0 && value === confirm,
    };
}

export function bootSecurityPasswordForm(root = typeof document !== 'undefined' ? document : null) {
    if (!root?.querySelectorAll) return;

    root.querySelectorAll('[data-security-password-form]').forEach((form) => {
        if (bootedForms.has(form)) return;
        bootedForms.add(form);

        form.querySelectorAll('[data-password-toggle]').forEach((button) => {
            const targetId = button.dataset?.passwordToggle;
            const input = targetId ? form.querySelector(`#${targetId}`) : null;
            if (!input) return;

            const showIcon = button.querySelector('[data-password-icon-show]');
            const hideIcon = button.querySelector('[data-password-icon-hide]');
            const labelShow = button.dataset?.labelShow || 'Show password';
            const labelHide = button.dataset?.labelHide || 'Hide password';

            button.addEventListener('click', () => {
                const reveal = input.type === 'password';
                input.type = reveal ? 'text' : 'password';
                button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
                button.setAttribute('aria-label', reveal ? labelHide : labelShow);
                if (showIcon) showIcon.hidden = reveal;
                if (hideIcon) hideIcon.hidden = !reveal;
            });
        });

        const passwordInput = form.querySelector('#update_password_password');
        const confirmInput = form.querySelector('#update_password_password_confirmation');
        const checklist = form.querySelector('[data-password-checklist]');
        if (!passwordInput || !checklist) return;

        const updateChecklist = () => {
            const rawPassword = passwordInput.value || '';
            const rawConfirm = confirmInput?.value || '';
            const touched = rawPassword.length > 0 || rawConfirm.length > 0;
            const results = evaluatePasswordRules(rawPassword, rawConfirm);

            checklist.querySelectorAll('[data-password-rule]').forEach((item) => {
                const key = item.dataset?.passwordRule;
                const passed = Boolean(results[key]);
                item.dataset.passed = passed ? 'true' : 'false';
                item.dataset.touched = touched ? 'true' : 'false';
                const checkIcon = item.querySelector('[data-rule-check]');
                const idleDot = item.querySelector('[data-rule-idle]');
                if (checkIcon) checkIcon.hidden = !passed;
                if (idleDot) idleDot.hidden = passed;
            });
        };

        passwordInput.addEventListener('input', updateChecklist);
        confirmInput?.addEventListener('input', updateChecklist);
        updateChecklist();
    });
}

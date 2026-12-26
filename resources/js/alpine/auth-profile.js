import { readAlpineConfig } from './config-reader.js';

export function adasiLoginForm(initialConfig = null) {
    return {
        visible: false,
        emailError: false,
        passwordError: false,
        emailServerError: false,
        passwordServerError: false,
        emailEmptyMsg: '',
        passwordEmptyMsg: '',
        serverEmailMsg: '',
        serverPasswordMsg: '',
        showPasswordLabel: '',
        hidePasswordLabel: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.emailServerError = Boolean(cfg.emailServerError);
            this.passwordServerError = Boolean(cfg.passwordServerError);
            this.emailEmptyMsg = String(cfg.emailEmptyMsg ?? '');
            this.passwordEmptyMsg = String(cfg.passwordEmptyMsg ?? '');
            this.serverEmailMsg = String(cfg.serverEmailMsg ?? this.emailEmptyMsg);
            this.serverPasswordMsg = String(cfg.serverPasswordMsg ?? this.passwordEmptyMsg);
            this.showPasswordLabel = String(cfg.showPasswordLabel ?? '');
            this.hidePasswordLabel = String(cfg.hidePasswordLabel ?? '');
        },

        get inputType() {
            return this.visible ? 'text' : 'password';
        },

        get toggleLabel() {
            return this.visible ? this.hidePasswordLabel : this.showPasswordLabel;
        },

        get pressedState() {
            return this.visible ? 'true' : 'false';
        },

        get isHidden() {
            return !this.visible;
        },

        get hasEmailError() {
            return this.emailError || this.emailServerError;
        },

        get hasPasswordError() {
            return this.passwordError || this.passwordServerError;
        },

        get emailInputClass() {
            return this.hasEmailError ? 'tw:border-error' : 'tw:border-outline-strong';
        },

        get passwordInputClass() {
            return this.hasPasswordError ? 'tw:border-error' : 'tw:border-outline-strong';
        },

        get emailInvalidAttr() {
            return this.hasEmailError ? 'true' : 'false';
        },

        get passwordInvalidAttr() {
            return this.hasPasswordError ? 'true' : 'false';
        },

        get emailDescribedBy() {
            return this.hasEmailError ? 'email-error' : null;
        },

        get passwordDescribedBy() {
            return this.hasPasswordError ? 'password-error' : null;
        },

        get emailRoleAttr() {
            return this.hasEmailError ? 'alert' : null;
        },

        get passwordRoleAttr() {
            return this.hasPasswordError ? 'alert' : null;
        },

        get emailErrorMessage() {
            return this.emailError ? this.emailEmptyMsg : this.serverEmailMsg;
        },

        get passwordErrorMessage() {
            return this.passwordError ? this.passwordEmptyMsg : this.serverPasswordMsg;
        },

        togglePassword() {
            this.visible = !this.visible;
        },

        onEmailInput(event) {
            if (String(event?.target?.value ?? '').trim().length > 0) {
                this.emailError = false;
            }
        },

        onPasswordInput(event) {
            if (String(event?.target?.value ?? '').length > 0) {
                this.passwordError = false;
            }
        },

        handleSubmit(event) {
            const emailVal = this.$refs?.email ? this.$refs.email.value.trim() : '';
            const passwordVal = this.$refs?.password ? this.$refs.password.value : '';
            this.emailError = !emailVal;
            this.passwordError = !passwordVal;

            if (this.emailError || this.passwordError) {
                event?.preventDefault?.();
                if (this.emailError && this.$refs?.email) {
                    this.$refs.email.focus();
                } else if (this.passwordError && this.$refs?.password) {
                    this.$refs.password.focus();
                }
                return false;
            }

            return true;
        },
    };
}

export function adasiRegistrationEdit(initialConfig = null) {
    return {
        companyTitle: 'PT',
        isOtherTitle: false,
        isPkp: false,
        hasReusableSppkp: false,
        requiredLabel: '',
        optionalLabel: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.companyTitle = String(cfg.companyTitle ?? 'PT');
            this.isOtherTitle = Boolean(cfg.isOtherTitle);
            this.isPkp = Boolean(cfg.isPkp);
            this.hasReusableSppkp = Boolean(cfg.hasReusableSppkp);
            this.requiredLabel = String(cfg.requiredLabel ?? '');
            this.optionalLabel = String(cfg.optionalLabel ?? '');
        },

        get companyNameColClass() {
            return this.isOtherTitle ? 'tw:md:col-span-2' : '';
        },

        get sppkpRequirementLabel() {
            return this.isPkp ? this.requiredLabel : this.optionalLabel;
        },

        get sppkpRequired() {
            return this.isPkp && !this.hasReusableSppkp;
        },

        onTitleChange() {
            this.isOtherTitle = this.companyTitle === 'Other';
        },

        onCustomTitleInput(event) {
            this.companyTitle = String(event?.target?.value ?? '');
        },
    };
}

export function adasiRegistrationBank(initialConfig = null) {
    return {
        bankSelect: '',
        otherBankName: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.bankSelect = String(cfg.bankSelect ?? '');
            this.otherBankName = String(cfg.otherBankName ?? '');
        },

        get finalBankName() {
            return this.bankSelect === 'OTHER' ? this.otherBankName : this.bankSelect;
        },

        get isOtherBank() {
            return this.bankSelect === 'OTHER';
        },

        onBankChange(event) {
            let val = '';
            if (event?.detail !== undefined && event.detail !== null) {
                val = typeof event.detail === 'object' ? (event.detail.value ?? '') : String(event.detail);
            } else if (event?.target?.value !== undefined) {
                val = event.target.value;
            }
            this.bankSelect = String(val ?? '');
            if (this.bankSelect === 'OTHER') {
                this.$nextTick?.(() => {
                    this.$refs?.otherBankInput?.focus?.();
                });
            }
        },
    };
}

export function adasiPoAcknowledgement(initialConfig = null) {
    return {
        mode: 'confirm',
        requiredPlaceholder: '',
        optionalPlaceholder: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.mode = String(cfg.mode ?? 'confirm');
            this.requiredPlaceholder = String(cfg.requiredPlaceholder ?? '');
            this.optionalPlaceholder = String(cfg.optionalPlaceholder ?? '');
            this.syncDatePicker();
            this.$watch?.('mode', () => this.syncDatePicker());
        },

        get isPropose() {
            return this.mode === 'propose_change';
        },

        get notesRequiredAttr() {
            return this.isPropose ? 'true' : 'false';
        },

        get notesPlaceholder() {
            return this.isPropose ? this.requiredPlaceholder : this.optionalPlaceholder;
        },

        syncDatePicker() {
            const container = this.$refs?.dateContainer || this.$el;
            if (!container || typeof container.querySelectorAll !== 'function') {
                return;
            }
            const isPropose = this.isPropose;
            container.querySelectorAll('input, [data-calendar-trigger]').forEach((el) => {
                el.disabled = !isPropose;
            });
            const dp = container.querySelector('[data-adasi-date-picker]');
            if (dp) {
                dp.dataset.calendarDisabled = isPropose ? 'false' : 'true';
            }
        },
    };
}

export function adasiProfileNameForm(initialConfig = null) {
    return {
        initial: '',
        current: '',
        hasErrors: false,
        focused: false,

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.initial = String(cfg.initial ?? '');
            this.current = String(cfg.current ?? this.initial);
            this.hasErrors = Boolean(cfg.hasErrors);
            this.$watch?.('current', () => this.emitPreview());
        },

        get isDirty() {
            return this.current.trim() !== this.initial.trim();
        },

        get isClean() {
            return !this.isDirty;
        },

        get canSave() {
            return (this.isDirty || this.hasErrors) && this.current.trim().length > 0;
        },

        get saveDisabled() {
            return !this.canSave;
        },

        get showCounter() {
            return this.focused || this.current.length >= 180;
        },

        get counterText() {
            return `${this.current.length} / 255`;
        },

        get counterClass() {
            return this.current.length >= 240
                ? 'tw:font-semibold tw:text-warning'
                : 'tw:text-on-surface-variant';
        },

        emitPreview() {
            const win = this.$el?.ownerDocument?.defaultView || (typeof window !== 'undefined' ? window : null);
            if (!win?.dispatchEvent) return;
            win.dispatchEvent(new win.CustomEvent('adasi:profile-name-preview', {
                detail: { name: this.current.trim() || this.initial },
            }));
        },

        onFocus() {
            this.focused = true;
        },

        onBlur() {
            this.focused = false;
        },

        discard() {
            this.current = this.initial;
            if (typeof window !== 'undefined') {
                window.AdasiUnsaved?.markClean?.();
            }
            this.emitPreview();
        },

        handleKeydown(event) {
            if ((event.ctrlKey || event.metaKey) && String(event.key || '').toLowerCase() === 's') {
                event.preventDefault();
                if (this.canSave) {
                    this.$refs?.profileNameForm?.requestSubmit?.();
                }
                return;
            }
            if (event.key === 'Escape' && this.isDirty) {
                event.preventDefault();
                this.discard();
            }
        },

        handleWindowKeydown(event) {
            if ((event.ctrlKey || event.metaKey) && String(event.key || '').toLowerCase() === 's' && this.canSave) {
                event.preventDefault();
                this.$refs?.profileNameForm?.requestSubmit?.();
            }
        },
    };
}

export function adasiDisableTwoFactor() {
    return {
        confirmDisable() {
            const doc = this.$el?.ownerDocument || (typeof document !== 'undefined' ? document : null);
            if (doc?.getElementById('disable-two-factor-form')?.reportValidity?.()) {
                this.$dispatch?.('open-ui-dialog', 'confirm-disable-two-factor');
            }
        },
    };
}

export function adasiSavedViews(initialConfig = null) {
    return {
        tableViews: [],
        printDefaults: [],
        pending: null,
        busy: false,
        copy: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.tableViews = Array.isArray(cfg.tableViews) ? cfg.tableViews : [];
            this.printDefaults = Array.isArray(cfg.printDefaults) ? cfg.printDefaults : [];
            this.copy = cfg.copy && typeof cfg.copy === 'object' ? cfg.copy : {};
        },

        get hasTableViews() {
            return this.tableViews.length > 0;
        },

        get hasNoTableViews() {
            return this.tableViews.length === 0;
        },

        get tableViewsCount() {
            return this.tableViews.length;
        },

        get hasPrintDefaults() {
            return this.printDefaults.length > 0;
        },

        isTeamView(view) {
            return view?.scope === 'team';
        },

        get hasNoPrintDefaults() {
            return this.printDefaults.length === 0;
        },

        get printDefaultsCount() {
            return this.printDefaults.length;
        },

        get confirmMessage() {
            if (!this.pending) return '';
            const tpl = this.pending.kind === 'view' ? this.copy.viewHelp : this.copy.printHelp;
            return String(tpl || '').replace(':name', String(this.pending.label || ''));
        },

        askDeleteViewFromEl(el) {
            const id = Number(el?.dataset?.viewId);
            const item = this.tableViews.find((row) => Number(row.id) === id);
            if (!item) return;
            this.askDelete('view', item.id, item.name, item.delete_url);
        },

        askDeletePrintFromEl(el) {
            const key = el?.dataset?.printKey;
            const item = this.printDefaults.find((row) => String(row.key) === String(key));
            if (!item) return;
            this.askDelete('print', item.key, item.label, item.delete_url);
        },

        askDelete(kind, id, label, url) {
            this.pending = { kind, id, label, url };
            this.$dispatch?.('open-ui-dialog', 'confirm-saved-view-delete');
        },

        cancelDelete() {
            this.pending = null;
            this.$dispatch?.('close-ui-dialog', 'confirm-saved-view-delete');
        },

        async confirmDelete() {
            if (!this.pending || this.busy) return;
            this.busy = true;
            const item = this.pending;
            const doc = this.$el?.ownerDocument || (typeof document !== 'undefined' ? document : null);
            const win = doc?.defaultView || (typeof window !== 'undefined' ? window : null);
            const csrf = doc?.querySelector?.('meta[name="csrf-token"]')?.content || '';
            try {
                const origin = win?.location?.origin || '';
                if (!origin) {
                    throw new Error('Missing origin');
                }
                const targetUrl = new URL(String(item.url || ''), origin);
                if (targetUrl.origin !== origin || (targetUrl.protocol !== 'http:' && targetUrl.protocol !== 'https:')) {
                    throw new Error('Cross-origin delete URL rejected');
                }
                const res = await fetch(targetUrl.toString(), {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                    },
                });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                if (item.kind === 'view') {
                    this.tableViews = this.tableViews.filter((row) => row.id !== item.id);
                    win?.AdasiToast?.success?.(this.copy.viewDeleted);
                } else {
                    this.printDefaults = this.printDefaults.filter((row) => row.key !== item.id);
                    win?.AdasiToast?.success?.(this.copy.printReset);
                }
                this.pending = null;
                this.$dispatch?.('close-ui-dialog', 'confirm-saved-view-delete');
            } catch {
                win?.AdasiToast?.error?.(this.copy.failed);
            } finally {
                this.busy = false;
            }
        },
    };
}

export function registerAuthProfileComponents(Alpine) {
    Alpine.data('adasiLoginForm', adasiLoginForm);
    Alpine.data('adasiRegistrationEdit', adasiRegistrationEdit);
    Alpine.data('adasiRegistrationBank', adasiRegistrationBank);
    Alpine.data('adasiPoAcknowledgement', adasiPoAcknowledgement);
    Alpine.data('adasiProfileNameForm', adasiProfileNameForm);
    Alpine.data('adasiDisableTwoFactor', adasiDisableTwoFactor);
    Alpine.data('adasiSavedViews', adasiSavedViews);
}

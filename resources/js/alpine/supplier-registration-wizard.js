import { readAlpineConfig } from './config-reader.js';

export function supplierRegistrationWizard(initialConfig = null) {
    return {
        step: 1,
        maxStep: 5,
        errorSteps: [],
        questionnaireKeys: [],
        isSubmitting: false,
        legalDeclaration: false,
        hasDraft: false,
        isInitialized: false,
        clientStepError: '',
        currentLocale: 'id',
        localeSwitchUrl: '',
        localeFallbackBaseUrl: '',
        wizardMessages: {},
        passwordLabels: { show: '', hide: '' },
        lastWarningToast: '',
        lastWarningToastTime: 0,
        stepTitles: {},
        stepHeadings: {},
        stepSubheadings: {},
        summaryLabels: {},
        formData: {
            email: '',
            password: '',
            password_confirmation: '',
            company_title: 'PT',
            custom_company_title: '',
            company_name: '',
            address: '',
            phone: '',
            category: '',
            is_pkp: false,
            nib: '',
            npwp: '',
            pic_name: '',
            pic_email: '',
            pic_phone: '',
            bank_select: '',
            other_bank_name: '',
            account_number: '',
            account_holder_name: '',
            questionnaire: {},
        },
        errors: {},
        docs: {
            nib: null,
            npwp: null,
            sknr: null,
            sppkp: null,
            skd: null,
            company_profile: null,
        },
        showPass: false,
        showConfirmPass: false,
        draftCleared: false,

        get finalBankName() {
            return this.formData.bank_select === 'OTHER'
                ? this.formData.other_bank_name
                : this.formData.bank_select;
        },

        get currentStepTitle() {
            return this.stepTitles[this.step] || '';
        },

        get currentStepHeading() {
            return this.stepHeadings[this.step] || '';
        },

        get currentStepSubheading() {
            return this.stepSubheadings[this.step] || '';
        },

        get showDraftBanner() {
            return this.hasDraft && this.step === 1;
        },

        get showOtherCompanyTitle() {
            return this.formData.company_title === 'Other';
        },

        get companyNameColClass() {
            return this.showOtherCompanyTitle ? 'tw:md:col-span-3' : 'tw:md:col-span-2';
        },

        get isOtherBank() {
            return this.formData.bank_select === 'OTHER';
        },

        get isStep1() { return this.step === 1; },
        get isStep2() { return this.step === 2; },
        get isStep3() { return this.step === 3; },
        get isStep4() { return this.step === 4; },
        get isStep5() { return this.step === 5; },
        get hasPrevStep() { return this.step > 1; },
        get hasNextStep() { return this.step < this.maxStep; },
        get isLastStep() { return this.step === this.maxStep; },
        get submitDisabled() { return !this.legalDeclaration || this.isSubmitting; },
        get isNotSubmitting() { return !this.isSubmitting; },

        get passwordInputType() {
            return this.showPass ? 'text' : 'password';
        },

        get confirmPasswordInputType() {
            return this.showConfirmPass ? 'text' : 'password';
        },

        get passwordTogglePressed() {
            return this.showPass ? 'true' : 'false';
        },

        get confirmPasswordTogglePressed() {
            return this.showConfirmPass ? 'true' : 'false';
        },

        get passwordToggleLabel() {
            return this.showPass ? this.passwordLabels.hide : this.passwordLabels.show;
        },

        get confirmPasswordToggleLabel() {
            return this.showConfirmPass ? this.passwordLabels.hide : this.passwordLabels.show;
        },

        get hidePassIcon() {
            return !this.showPass;
        },

        get hideConfirmPassIcon() {
            return !this.showConfirmPass;
        },

        get passwordValidLength() {
            return this.formData.password.length >= 8;
        },

        get passwordHasLetter() {
            return /[A-Za-z]/.test(this.formData.password);
        },

        get passwordHasNumber() {
            return /[0-9]/.test(this.formData.password);
        },

        // Mirrors Password::mixedCase() / ->symbols() in SupplierRegistrationRequest.
        get passwordHasMixedCase() {
            return /\p{Lu}/u.test(this.formData.password) && /\p{Ll}/u.test(this.formData.password);
        },

        get passwordHasSymbol() {
            return /[\p{Z}\p{S}\p{P}]/u.test(this.formData.password);
        },

        get emailInputClass() { return this.errors.email ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get passwordInputClass() { return this.errors.password ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get confirmPasswordInputClass() { return this.errors.password_confirmation ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get companyNameInputClass() { return this.errors.company_name ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get addressInputClass() { return this.errors.address ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get phoneInputClass() { return this.errors.phone ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get nibInputClass() { return this.errors.nib ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get npwpInputClass() { return this.errors.npwp ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get picNameInputClass() { return this.errors.pic_name ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get picEmailInputClass() { return this.errors.pic_email ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get picPhoneInputClass() { return this.errors.pic_phone ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get accountNumberInputClass() { return this.errors.account_number ? 'tw:border-error' : 'tw:border-outline-variant'; },
        get accountHolderInputClass() { return this.errors.account_holder_name ? 'tw:border-error' : 'tw:border-outline-variant'; },

        get nibDigitCount() {
            return String(this.formData.nib ?? '').replace(/\D/g, '').length;
        },

        get npwpDigitCount() {
            return String(this.formData.npwp ?? '').replace(/\D/g, '').length;
        },

        get nibCounterClass() {
            return this.nibDigitCount === 13 ? 'tw:text-success' : 'tw:text-on-surface-variant';
        },

        get npwpCounterClass() {
            return [15, 16].includes(this.npwpDigitCount) ? 'tw:text-success' : 'tw:text-on-surface-variant';
        },

        get nibCounterText() {
            return window.AdasiI18n?.t?.('js.validation.digit_progress', { count: this.nibDigitCount, max: 13 })
                ?? `${this.nibDigitCount}/13`;
        },

        get npwpCounterText() {
            return window.AdasiI18n?.t?.('js.validation.digit_progress', { count: this.npwpDigitCount, max: 16 })
                ?? `${this.npwpDigitCount}/16`;
        },

        get requiredDocumentsHelpText() {
            const template = String(this.wizardMessages['registration.required_documents_help'] ?? '');
            return template.replace(':count', this.formData.is_pkp ? '4' : '3');
        },

        get summaryCompanyName() {
            const title = this.formData.company_title === 'Other'
                ? this.formData.custom_company_title
                : this.formData.company_title;
            return `${title} ${this.formData.company_name}`.trim();
        },

        get summarySectorText() {
            const cat = this.formData.category || this.summaryLabels.categoryGeneral || '';
            const pkp = this.formData.is_pkp ? this.summaryLabels.pkp : this.summaryLabels.nonPkp;
            return `${cat} · ${pkp}`;
        },

        get answeredQuestionCount() {
            return this.questionnaireKeys.filter((key) => ['yes', 'no'].includes(this.formData.questionnaire?.[key])).length;
        },

        get questionnaireProgressLabel() {
            return String(this.summaryLabels.questionnaireProgress ?? '')
                .replace(':count', String(this.answeredQuestionCount))
                .replace(':total', String(this.questionnaireKeys.length));
        },

        get idLocaleBtnClass() { return this.localeBtnClass('id'); },
        get enLocaleBtnClass() { return this.localeBtnClass('en'); },
        get idLocalePressed() { return this.currentLocale === 'id' ? 'true' : 'false'; },
        get enLocalePressed() { return this.currentLocale === 'en' ? 'true' : 'false'; },
        get idLocaleDisabled() { return this.currentLocale === 'id' ? 'true' : 'false'; },
        get enLocaleDisabled() { return this.currentLocale === 'en' ? 'true' : 'false'; },

        localeBtnClass(locale) {
            return this.currentLocale === locale
                ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline'
                : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface';
        },

        criterionMet(name) {
            return Boolean(this[name]);
        },

        criterionMissing(name) {
            return !this[name];
        },

        criterionClass(name) {
            return this[name] ? 'tw:text-success tw:font-semibold' : 'tw:text-on-surface-variant';
        },

        answerLabel(key) {
            const answer = this.formData.questionnaire?.[key];
            if (answer === 'yes') return this.summaryLabels.yes;
            if (answer === 'no') return this.summaryLabels.no;
            return this.summaryLabels.notAnswered;
        },

        questionnaireError(key) {
            return this.errors[`questionnaire.${key}`] || '';
        },

        questionnaireFieldsetClass(key) {
            return this.errors[`questionnaire.${key}`] ? 'tw:border-error' : 'tw:border-outline-variant';
        },

        isQuestionnaireAnswer(key, value) {
            return this.formData.questionnaire?.[key] === value;
        },

        questionnaireOptionClass(key, value) {
            return this.formData.questionnaire?.[key] === value
                ? 'tw:border-primary tw:bg-primary/5 tw:font-semibold tw:text-on-surface'
                : 'tw:border-outline-variant tw:text-on-surface tw:hover:bg-surface-container';
        },

        setQuestionnaireAnswer(event) {
            const input = event?.target;
            const key = input?.dataset?.questionKey;
            const value = input?.value;
            if (!key || !['yes', 'no'].includes(value)) return;
            this.formData.questionnaire = {
                ...this.formData.questionnaire,
                [key]: value,
            };
            this.validateField(`questionnaire.${key}`);
        },

        docSummary(key) {
            const file = this.docs[key];
            if (file) {
                return `${file.name} (${file.size})`;
            }
            if (key === 'sppkp') {
                return this.formData.is_pkp
                    ? this.wizardMessages['common.upload.required']
                    : this.wizardMessages['common.fields.optional'];
            }
            if (key === 'skd' || key === 'company_profile') {
                return this.wizardMessages['registration.js.not_attached'];
            }
            return this.wizardMessages['registration.js.ready'];
        },

        hasStepError(stepNumber) {
            return this.errorSteps.includes(stepNumber);
        },

        isStepComplete(stepNumber) {
            return !this.hasStepError(stepNumber) && this.step > stepNumber;
        },

        isStepUpcomingOrCurrent(stepNumber) {
            return !this.hasStepError(stepNumber) && this.step <= stepNumber;
        },

        stepAriaCurrent(stepNumber) {
            return this.step === stepNumber ? 'step' : null;
        },

        stepLineClass(stepNumber) {
            return this.step > stepNumber ? 'tw:bg-primary' : 'tw:bg-outline-variant';
        },

        stepLabelClass(stepNumber) {
            if (this.step === stepNumber) return 'tw:text-primary';
            if (this.step > stepNumber) return 'tw:text-on-surface';
            return 'tw:text-on-surface-variant';
        },

        stepMarkerClass(stepNumber) {
            if (this.hasStepError(stepNumber)) {
                return 'tw:border-error tw:bg-error-container tw:text-on-error-container';
            }
            if (this.step === stepNumber) {
                return 'tw:border-primary tw:bg-primary tw:text-on-primary';
            }
            if (this.step > stepNumber) {
                return 'tw:border-primary tw:bg-primary/10 tw:text-primary';
            }

            return 'tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant';
        },

        togglePass() { this.showPass = !this.showPass; },
        toggleConfirmPass() { this.showConfirmPass = !this.showConfirmPass; },
        dismissClientStepError() { this.clientStepError = ''; },

        onPasswordInput() {
            this.validateField('password');
            if (this.formData.password_confirmation) {
                this.validateField('password_confirmation');
            }
        },

        onNibInput(event) {
            const cleaned = String(event?.target?.value ?? this.formData.nib ?? '').replace(/\D/g, '').slice(0, 13);
            this.formData.nib = cleaned;
            if (event?.target && event.target.value !== cleaned) {
                event.target.value = cleaned;
            }
            this.validateField('nib');
        },

        onNpwpInput(event) {
            const cleaned = String(event?.target?.value ?? this.formData.npwp ?? '').replace(/\D/g, '').slice(0, 16);
            this.formData.npwp = cleaned;
            if (event?.target && event.target.value !== cleaned) {
                event.target.value = cleaned;
            }
            this.validateField('npwp');
        },

        switchToId(event) { this.switchLanguage('id', event?.currentTarget || this.$el); },
        switchToEn(event) { this.switchLanguage('en', event?.currentTarget || this.$el); },
        handleServerErrors(event) { this.onServerErrors(event?.detail?.errors || {}); },
        handleRevealField(event) { this.revealStepFor(event?.detail?.element || null); },
        handleFormSettled() { this.isSubmitting = false; },

        setStepError(stepNumber, hasError) {
            const others = this.errorSteps.filter((value) => value !== stepNumber);
            this.errorSteps = hasError ? [...others, stepNumber].sort((a, b) => a - b) : others;
        },

        stepOfElement(element) {
            const container = element?.closest?.('[data-wizard-step]');
            return container ? Number(container.dataset.wizardStep) : null;
        },

        revealStepFor(element) {
            const target = this.stepOfElement(element);
            if (target && target !== this.step) {
                if (target === this.maxStep) {
                    this.updateDocsSummary();
                }
                this.step = target;
            }
        },

        onServerErrors(serverErrors = {}) {
            const form = this.$root?.querySelector?.('#supplierRegistrationForm') || document.getElementById('supplierRegistrationForm');
            const steps = new Set();
            this.errors = {};

            Object.entries(serverErrors || {}).forEach(([key, messages]) => {
                this.errors[key] = String([].concat(messages)[0] ?? '');
                const field = window.AdasiAsyncForm?.findFieldForErrorKey(form, key);
                const fieldStep = this.stepOfElement(field);
                if (fieldStep) steps.add(fieldStep);
            });

            this.errorSteps = [...steps].sort((a, b) => a - b);
            this.clientStepError = '';
        },

        clearStoredDraft() {
            clearTimeout(this._draftTimer);
            this.draftCleared = true;
            try { sessionStorage.removeItem('adasi_supplier_reg_draft_v2'); } catch {}
            try { localStorage.removeItem('adasi_supplier_reg_draft'); } catch {}
        },

        formatBytes(bytes) {
            if (!bytes || bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return `${parseFloat((bytes / Math.pow(k, i)).toFixed(1))} ${sizes[i]}`;
        },

        showWarningToast(msg) {
            const now = Date.now();
            if (this.lastWarningToast === msg && (now - this.lastWarningToastTime) < 2000) {
                return;
            }
            this.lastWarningToast = msg;
            this.lastWarningToastTime = now;
            if (window.AdasiToast) {
                window.AdasiToast.warning(msg);
            }
        },

        focusField(fieldId) {
            this.$nextTick?.(() => {
                const el = document.getElementById(fieldId) || document.querySelector(`[name="${fieldId}"]`);
                if (el) {
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (typeof el.focus === 'function') {
                        el.focus({ preventScroll: true });
                    }
                }
            });
        },

        async switchLanguage(targetLocale, triggerEl = null) {
            if (targetLocale === this.currentLocale) return;
            if (window.AdasiLocaleSwitcher?.switchLocale) {
                const prevLocale = this.currentLocale;
                const switchSeq = (this._localeSwitchSeq || 0) + 1;
                this._localeSwitchSeq = switchSeq;
                this.currentLocale = targetLocale;
                const ok = await window.AdasiLocaleSwitcher.switchLocale(targetLocale, {
                    actionUrl: this.localeSwitchUrl,
                    triggerElement: triggerEl,
                });
                if (!ok && this._localeSwitchSeq === switchSeq) {
                    this.currentLocale = document.documentElement.lang || prevLocale;
                }
                return;
            }
            try {
                this.persistDraft();
                sessionStorage.setItem('adasi_supplier_reg_autorestore', '1');
                sessionStorage.setItem('adasi_supplier_reg_step', String(this.step));
            } catch {}
            window.location.href = `${this.localeFallbackBaseUrl}/${targetLocale}?return_to=${encodeURIComponent(window.location.pathname + window.location.search)}`;
        },

        onBankChange(event) {
            let val = '';
            if (event?.detail !== undefined && event.detail !== null) {
                val = typeof event.detail === 'object' ? (event.detail.value ?? '') : String(event.detail);
            } else if (event?.target?.value !== undefined) {
                val = event.target.value;
            } else {
                val = document.getElementById('bank_select')?.value || '';
            }
            this.formData.bank_select = val;
            if (this.formData.bank_select === 'OTHER') {
                this.$nextTick?.(() => {
                    this.$refs?.otherBankInput?.focus?.();
                });
            }
            this.validateField('bank_name');
            this.persistDraft();
        },

        hydrateConfig(cfg) {
            this.step = Number(cfg.initialStep) || 1;
            this.maxStep = Number(cfg.totalSteps) || 5;
            this.errorSteps = Array.isArray(cfg.errorSteps) ? cfg.errorSteps.map(Number) : [];
            this.questionnaireKeys = Array.isArray(cfg.questionnaireKeys) ? cfg.questionnaireKeys : [];
            this.currentLocale = String(cfg.locale ?? 'id');
            this.localeSwitchUrl = String(cfg.localeSwitchUrl ?? '');
            this.localeFallbackBaseUrl = String(cfg.localeFallbackBaseUrl ?? '');
            this.wizardMessages = cfg.wizardMessages && typeof cfg.wizardMessages === 'object' ? cfg.wizardMessages : {};
            this.passwordLabels = cfg.passwordLabels && typeof cfg.passwordLabels === 'object' ? cfg.passwordLabels : { show: '', hide: '' };
            this.stepTitles = cfg.stepTitles && typeof cfg.stepTitles === 'object' ? cfg.stepTitles : {};
            this.stepHeadings = cfg.stepHeadings && typeof cfg.stepHeadings === 'object' ? cfg.stepHeadings : {};
            this.stepSubheadings = cfg.stepSubheadings && typeof cfg.stepSubheadings === 'object' ? cfg.stepSubheadings : {};
            this.summaryLabels = cfg.summaryLabels && typeof cfg.summaryLabels === 'object' ? cfg.summaryLabels : {};
            if (cfg.formData && typeof cfg.formData === 'object') {
                this.formData = {
                    ...this.formData,
                    ...cfg.formData,
                    questionnaire: cfg.formData.questionnaire && typeof cfg.formData.questionnaire === 'object'
                        ? { ...cfg.formData.questionnaire }
                        : {},
                };
            }
        },

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.hydrateConfig(cfg);

            try { localStorage.removeItem('adasi_supplier_reg_draft'); } catch {}

            let autoRestored = false;
            try {
                if (sessionStorage.getItem('adasi_supplier_reg_autorestore') === '1') {
                    sessionStorage.removeItem('adasi_supplier_reg_autorestore');
                    const savedStep = parseInt(sessionStorage.getItem('adasi_supplier_reg_step') || '1', 10);
                    sessionStorage.removeItem('adasi_supplier_reg_step');
                    this.restoreDraft(false);
                    if (savedStep && savedStep >= 1 && savedStep <= this.maxStep) {
                        this.step = savedStep;
                    }
                    autoRestored = true;
                }
            } catch {}

            if (!autoRestored) {
                this.checkStoredDraft();
            }

            const docMap = {
                nib_file: 'nib',
                npwp_file: 'npwp',
                sknr_file: 'sknr',
                sppkp_file: 'sppkp',
                skd_file: 'skd',
                company_profile_file: 'company_profile',
            };

            this.$nextTick?.(() => {
                Object.keys(docMap).forEach((id) => {
                    const input = document.getElementById(id);
                    if (input) {
                        input.addEventListener('change', (e) => {
                            const file = e.target.files?.[0];
                            const key = docMap[id];
                            this.docs[key] = file ? { name: file.name, size: this.formatBytes(file.size) } : null;
                            if (this.errors[id]) delete this.errors[id];
                        });
                    }
                });
                this.isInitialized = true;
            });

            this.$watch?.('formData', () => {
                if (!this.isInitialized || this.isSubmitting || this.draftCleared) return;
                this.scheduleDraftPersist();
            }, { deep: true });

            window.addEventListener('beforeunload', () => {
                if (this.isInitialized && !this.isSubmitting && !this.draftCleared) {
                    this.persistDraft();
                }
            });

            window.addEventListener('adasi:locale-changed', (event) => {
                const nextLocale = event.detail?.locale;
                if (nextLocale === 'id' || nextLocale === 'en') {
                    this.currentLocale = nextLocale;
                }
                const scriptNode = event.detail?.document?.getElementById?.('adasi-registration-wizard-i18n');
                if (scriptNode?.textContent) {
                    try {
                        const nextI18n = JSON.parse(scriptNode.textContent);
                        if (nextI18n.stepTitles) this.stepTitles = nextI18n.stepTitles;
                        if (nextI18n.stepHeadings) this.stepHeadings = nextI18n.stepHeadings;
                        if (nextI18n.stepSubheadings) this.stepSubheadings = nextI18n.stepSubheadings;
                        if (nextI18n.passwordLabels) this.passwordLabels = nextI18n.passwordLabels;
                        if (nextI18n.messages) this.updateWizardMessages(nextI18n.messages);
                        if (nextI18n.summaryLabels) this.summaryLabels = nextI18n.summaryLabels;
                    } catch {}
                }
            });
        },

        updateWizardMessages(messages) {
            const translateExisting = (message) => {
                for (const [key, template] of Object.entries(this.wizardMessages)) {
                    const translated = messages[key];
                    if (typeof translated !== 'string') continue;
                    if (message === template) return translated;

                    const token = template.match(/:(count|documents)\b/)?.[0];
                    if (!token) continue;
                    const [prefix, suffix] = template.split(token);
                    if (message.startsWith(prefix) && message.endsWith(suffix)) {
                        const value = message.slice(prefix.length, message.length - suffix.length);
                        return translated.replace(token, value);
                    }
                }
                return message;
            };

            this.errors = Object.fromEntries(Object.entries(this.errors).map(([field, message]) => [field, translateExisting(message)]));
            this.clientStepError = translateExisting(this.clientStepError);
            this.wizardMessages = messages;
        },

        scheduleDraftPersist() {
            clearTimeout(this._draftTimer);
            this._draftTimer = setTimeout(() => {
                this.persistDraft();
            }, 350);
        },

        checkStoredDraft() {
            try {
                try { localStorage.removeItem('adasi_supplier_reg_draft'); } catch {}

                if (Boolean((this.formData.email && this.formData.email.trim()) || (this.formData.company_name && this.formData.company_name.trim()))) {
                    this.hasDraft = false;
                    return;
                }

                const stored = sessionStorage.getItem('adasi_supplier_reg_draft_v2');
                if (stored) {
                    const parsed = JSON.parse(stored);
                    if (parsed && typeof parsed === 'object') {
                        const savedAt = Number(parsed.saved_at || 0);
                        if (!savedAt || (Date.now() - savedAt) > 30 * 60 * 1000) {
                            sessionStorage.removeItem('adasi_supplier_reg_draft_v2');
                            this.hasDraft = false;
                            return;
                        }
                        const hasMeaningfulData = Object.entries(parsed).some(([key, val]) => {
                            if (['saved_step', 'saved_at'].includes(key)) return false;
                            if (key === 'questionnaire') return Object.keys(this.sanitizeAnswers(val)).length > 0;
                            if (key === 'company_title' && (val === 'PT' || !val)) return false;
                            if (key === 'is_pkp' && !val) return false;
                            return typeof val === 'string' ? val.trim().length > 0 : Boolean(val);
                        });
                        this.hasDraft = hasMeaningfulData;
                        return;
                    }
                }
            } catch {
                this.hasDraft = false;
            }
            this.hasDraft = false;
        },

        restoreDraft(showToast = true) {
            try {
                const stored = sessionStorage.getItem('adasi_supplier_reg_draft_v2');
                if (stored) {
                    const parsed = JSON.parse(stored);
                    const blockedKeys = [
                        'password', 'password_confirmation', 'access_key',
                        'nib', 'npwp', 'account_number', 'account_holder_name',
                        'saved_step', 'saved_at', 'questionnaire',
                    ];
                    Object.keys(parsed).forEach((key) => {
                        if (key in this.formData && !blockedKeys.includes(key)) {
                            if (parsed[key] !== undefined && parsed[key] !== null) {
                                this.formData[key] = parsed[key];
                            }
                        }
                    });
                    this.formData.questionnaire = this.sanitizeAnswers(parsed.questionnaire);
                    this.errors = {};
                    this.clientStepError = '';

                    if (this.formData.bank_select) {
                        this.$nextTick?.(() => {
                            window.dispatchEvent(new CustomEvent('set-select-value', {
                                detail: { name: 'bank_select', value: this.formData.bank_select },
                            }));
                        });
                    }

                    this.hasDraft = false;
                    if (showToast && window.AdasiToast) {
                        window.AdasiToast.success(this.wizardMessages['registration.js.draft_restored']);
                    }
                }
            } catch (e) {
                window.AdasiDebug?.warn('Failed to restore draft:', e);
            }
        },

        discardDraft() {
            try {
                sessionStorage.removeItem('adasi_supplier_reg_draft_v2');
                try { localStorage.removeItem('adasi_supplier_reg_draft'); } catch {}
                this.hasDraft = false;
                if (window.AdasiToast) {
                    window.AdasiToast.info(this.wizardMessages['registration.js.draft_deleted']);
                }
            } catch {
                this.hasDraft = false;
            }
        },

        persistDraft() {
            if (!this.isInitialized || this.isSubmitting || this.draftCleared) {
                return;
            }

            try {
                const excludedDraftFields = [
                    'password', 'password_confirmation', 'nib', 'npwp',
                    'account_number', 'account_holder_name',
                ];
                const hasData = Object.entries(this.formData).some(([key, val]) => {
                    if (excludedDraftFields.includes(key)) return false;
                    if (key === 'questionnaire') return this.answeredQuestionCount > 0;
                    if (key === 'company_title' && (val === 'PT' || !val)) return false;
                    if (key === 'is_pkp' && !val) return false;
                    return typeof val === 'string' ? val.trim().length > 0 : Boolean(val);
                });

                if (!hasData) return;

                const safePayload = {
                    email: this.formData.email,
                    company_title: this.formData.company_title,
                    custom_company_title: this.formData.custom_company_title,
                    company_name: this.formData.company_name,
                    address: this.formData.address,
                    phone: this.formData.phone,
                    category: this.formData.category,
                    is_pkp: this.formData.is_pkp,
                    pic_name: this.formData.pic_name,
                    pic_email: this.formData.pic_email,
                    pic_phone: this.formData.pic_phone,
                    bank_select: this.formData.bank_select,
                    other_bank_name: this.formData.other_bank_name,
                    questionnaire: this.sanitizeAnswers(this.formData.questionnaire),
                    saved_step: this.step,
                    saved_at: Date.now(),
                };
                sessionStorage.setItem('adasi_supplier_reg_draft_v2', JSON.stringify(safePayload));
            } catch {
                // Storage quota or private mode restrictions.
            }
        },

        sanitizeAnswers(raw) {
            const answers = {};
            if (!raw || typeof raw !== 'object') return answers;
            this.questionnaireKeys.forEach((key) => {
                if (['yes', 'no'].includes(raw[key])) answers[key] = raw[key];
            });
            return answers;
        },

        validateField(field) {
            delete this.errors[field];

            if (field.startsWith('questionnaire.')) {
                const key = field.slice('questionnaire.'.length);
                if (!['yes', 'no'].includes(this.formData.questionnaire?.[key])) {
                    this.errors[field] = this.wizardMessages['registration.questionnaire.answer_required'];
                }
                return;
            }

            if (field === 'email') {
                const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!this.formData.email || !this.formData.email.trim()) {
                    this.errors.email = this.wizardMessages['registration.js.email_required'];
                } else if (!re.test(this.formData.email.trim())) {
                    this.errors.email = this.wizardMessages['registration.js.email_invalid'];
                }
            }

            if (field === 'password') {
                if (!this.formData.password) {
                    this.errors.password = this.wizardMessages['registration.js.password_required'];
                } else if (this.formData.password.length < 8) {
                    this.errors.password = this.wizardMessages['registration.js.password_min'];
                } else if (!this.passwordHasMixedCase || !this.passwordHasNumber || !this.passwordHasSymbol) {
                    this.errors.password = this.wizardMessages['registration.js.password_content'];
                }
            }

            if (field === 'password_confirmation') {
                if (!this.formData.password_confirmation) {
                    this.errors.password_confirmation = this.wizardMessages['registration.js.password_confirm_required'];
                } else if (this.formData.password !== this.formData.password_confirmation) {
                    this.errors.password_confirmation = this.wizardMessages['registration.js.password_confirm_invalid'];
                }
            }

            if (field === 'company_name' && (!this.formData.company_name || !this.formData.company_name.trim())) {
                this.errors.company_name = this.wizardMessages['registration.js.company_required'];
            }

            if (field === 'address' && (!this.formData.address || !this.formData.address.trim())) {
                this.errors.address = this.wizardMessages['registration.js.address_required'];
            }

            if (field === 'phone' && (!this.formData.phone || !this.formData.phone.trim())) {
                this.errors.phone = this.wizardMessages['registration.js.phone_required'];
            }

            if (field === 'nib') {
                const digits = String(this.formData.nib ?? '').replace(/\D/g, '');
                if (!digits) {
                    this.errors.nib = this.wizardMessages['registration.js.nib_required'];
                } else if (digits.length !== 13) {
                    this.errors.nib = this.wizardMessages['registration.js.nib_digits'].replace(':count', digits.length);
                }
            }

            if (field === 'npwp') {
                const digits = String(this.formData.npwp ?? '').replace(/\D/g, '');
                if (!digits) {
                    this.errors.npwp = this.wizardMessages['registration.js.npwp_required'];
                } else if (![15, 16].includes(digits.length)) {
                    this.errors.npwp = this.wizardMessages['registration.js.npwp_digits'].replace(':count', digits.length);
                }
            }

            if (field === 'pic_name' && (!this.formData.pic_name || !this.formData.pic_name.trim())) {
                this.errors.pic_name = this.wizardMessages['registration.js.pic_required'];
            }

            if (field === 'pic_email') {
                const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!this.formData.pic_email || !this.formData.pic_email.trim()) {
                    this.errors.pic_email = this.wizardMessages['registration.js.pic_email_required'];
                } else if (!re.test(this.formData.pic_email.trim())) {
                    this.errors.pic_email = this.wizardMessages['registration.js.pic_email_invalid'];
                }
            }

            if (field === 'pic_phone' && (!this.formData.pic_phone || !this.formData.pic_phone.trim())) {
                this.errors.pic_phone = this.wizardMessages['registration.js.pic_phone_required'];
            }

            if (field === 'bank_name') {
                if (!this.formData.bank_select) {
                    const domVal = document.getElementById('bank_select')?.value;
                    if (domVal) this.formData.bank_select = domVal;
                }
                if (!this.finalBankName || !this.finalBankName.trim()) {
                    this.errors.bank_name = this.wizardMessages['registration.js.bank_required'];
                }
            }

            if (field === 'account_number' && (!this.formData.account_number || !this.formData.account_number.trim())) {
                this.errors.account_number = this.wizardMessages['registration.js.account_required'];
            }

            if (field === 'account_holder_name' && (!this.formData.account_holder_name || !this.formData.account_holder_name.trim())) {
                this.errors.account_holder_name = this.wizardMessages['registration.js.holder_required'];
            }
        },

        validateStep(stepNumber) {
            const valid = this.runStepValidation(stepNumber);
            this.setStepError(stepNumber, !valid);
            return valid;
        },

        runStepValidation(stepNumber) {
            this.clientStepError = '';

            if (stepNumber === 1) {
                const step1Fields = [
                    { key: 'email', id: 'email' },
                    { key: 'password', id: 'password' },
                    { key: 'password_confirmation', id: 'password_confirmation' },
                    { key: 'company_name', id: 'company_name' },
                    { key: 'address', id: 'address' },
                    { key: 'phone', id: 'phone' },
                ];
                step1Fields.forEach((f) => this.validateField(f.key));
                const firstInvalid1 = step1Fields.find((f) => this.errors[f.key]);
                if (firstInvalid1) {
                    this.clientStepError = this.wizardMessages['registration.js.complete_step'];
                    this.focusField(firstInvalid1.id);
                    return false;
                }
                return true;
            }

            if (stepNumber === 2) {
                const questionFields = this.questionnaireKeys.map((key) => `questionnaire.${key}`);
                questionFields.forEach((field) => this.validateField(field));
                const firstUnanswered = questionFields.find((field) => this.errors[field]);
                if (firstUnanswered) {
                    this.clientStepError = this.wizardMessages['registration.questionnaire.required'];
                    this.focusField(`${firstUnanswered.replace('questionnaire.', 'questionnaire[')}]`);
                    return false;
                }
                return true;
            }

            if (stepNumber === 3) {
                if (!this.formData.bank_select) {
                    const domVal = document.getElementById('bank_select')?.value;
                    if (domVal) this.formData.bank_select = domVal;
                }
                const step2Fields = [
                    { key: 'nib', id: 'nib' },
                    { key: 'npwp', id: 'npwp' },
                    { key: 'pic_name', id: 'pic_name' },
                    { key: 'pic_email', id: 'pic_email' },
                    { key: 'pic_phone', id: 'pic_phone' },
                    { key: 'bank_name', id: (this.formData.bank_select === 'OTHER' ? 'other_bank_name' : 'bank_select') },
                    { key: 'account_number', id: 'account_number' },
                    { key: 'account_holder_name', id: 'account_holder_name' },
                ];
                step2Fields.forEach((f) => this.validateField(f.key));
                const firstInvalid2 = step2Fields.find((f) => this.errors[f.key]);
                if (firstInvalid2) {
                    this.clientStepError = this.wizardMessages['registration.js.complete_identity'];
                    this.focusField(firstInvalid2.id);
                    return false;
                }
                return true;
            }

            if (stepNumber === 4) {
                const nibInput = document.getElementById('nib_file');
                const npwpInput = document.getElementById('npwp_file');
                const sknrInput = document.getElementById('sknr_file');
                const missingDocs = [];
                let firstMissingId = null;

                if (!nibInput?.files?.length) {
                    missingDocs.push('NIB');
                    if (!firstMissingId) firstMissingId = 'nib_file';
                }
                if (!npwpInput?.files?.length) {
                    missingDocs.push('NPWP');
                    if (!firstMissingId) firstMissingId = 'npwp_file';
                }
                if (!sknrInput?.files?.length) {
                    missingDocs.push('SKNR');
                    if (!firstMissingId) firstMissingId = 'sknr_file';
                }
                const sppkpInput = document.getElementById('sppkp_file');
                if (this.formData.is_pkp && !sppkpInput?.files?.length) {
                    missingDocs.push('SPPKP');
                    if (!firstMissingId) firstMissingId = 'sppkp_file';
                }

                if (missingDocs.length > 0) {
                    this.clientStepError = this.wizardMessages['registration.js.documents_missing'].replace(':documents', missingDocs.join(', '));
                    if (firstMissingId) this.focusField(firstMissingId);
                    return false;
                }
                return true;
            }

            return true;
        },

        updateDocsSummary() {
            const docMap = {
                nib_file: 'nib',
                npwp_file: 'npwp',
                sknr_file: 'sknr',
                sppkp_file: 'sppkp',
                skd_file: 'skd',
                company_profile_file: 'company_profile',
            };
            Object.keys(docMap).forEach((id) => {
                const input = document.getElementById(id);
                const file = input?.files?.[0];
                const key = docMap[id];
                if (file) {
                    this.docs[key] = {
                        name: file.name,
                        size: this.formatBytes(file.size),
                    };
                }
            });
        },

        goToStep(targetStep) {
            if (targetStep < this.step) {
                this.step = targetStep;
                this.scrollToTop();
                return;
            }
            for (let s = this.step; s < targetStep; s++) {
                if (!this.validateStep(s)) {
                    this.showWarningToast(this.clientStepError || this.wizardMessages['registration.js.before_move']);
                    return;
                }
            }
            if (targetStep === this.maxStep) {
                this.updateDocsSummary();
            }
            this.step = targetStep;
            this.scrollToTop();
        },

        nextStep() {
            if (this.validateStep(this.step)) {
                if (this.step < this.maxStep) {
                    if (this.step === this.maxStep - 1) {
                        this.updateDocsSummary();
                    }
                    this.step++;
                    this.scrollToTop();
                }
            } else {
                this.showWarningToast(this.clientStepError || this.wizardMessages['registration.js.required_continue']);
            }
        },

        prevStep() {
            if (this.step > 1) {
                this.step--;
                this.scrollToTop();
            }
        },

        scrollToTop() {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        },

        handleSubmit(event) {
            const stepFallbacks = {
                1: this.wizardMessages['registration.js.step1_first'],
                2: this.wizardMessages['registration.js.questionnaire_first'],
                3: this.wizardMessages['registration.js.step2_first'],
                4: this.wizardMessages['registration.js.step3_first'],
            };

            for (let s = 1; s < this.maxStep; s++) {
                if (!this.validateStep(s)) {
                    event?.preventDefault?.();
                    this.step = s;
                    this.scrollToTop();
                    if (window.AdasiToast) {
                        window.AdasiToast.error(this.clientStepError || stepFallbacks[s]);
                    }
                    return;
                }
            }

            if (!this.legalDeclaration) {
                event?.preventDefault?.();
                this.clientStepError = this.wizardMessages['registration.js.declaration_required'];
                this.showWarningToast(this.clientStepError);
                return;
            }

            this.isSubmitting = true;
            if (!window.AdasiAsyncForm) {
                this.clearStoredDraft();
            }
        },
    };
}

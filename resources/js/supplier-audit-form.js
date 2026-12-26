/**
 * Supplier Audit — form pengisian satu halaman (U1–U9).
 *
 * - Autosave: perubahan diantrekan per kriteria, dikirim (debounce) ke endpoint PATCH sebagai draft.
 *   Hanya satu request berjalan; perubahan baru selama request digabung ke kiriman berikutnya.
 * - Submit tetap lewat form (data-async-submit) dengan seluruh jawaban, setelah antrean kosong.
 * - Navigasi bagian dengan scroll-spy, pintasan keyboard per baris, lompat ke yang belum diisi.
 * - Dua skema mengikuti template audit: `scale` (satu `rating` '0'–'4' atau 'NA' per kriteria)
 *   dan `yes_no` (Ya/Tidak, Ya diberi Score 1–5).
 */
import { readAlpineConfig } from './alpine/config-reader.js';

const DEBOUNCE_MS = 800;
const RETRY_DELAYS = [2000, 5000, 15000];
const RATING_NA = 'NA';
const SCALE_KEY = /^[0-4]$/;

const isBlank = (value) => value === null || value === undefined || value === '';
const sameEntry = (a, b) => Object.keys(a).length === Object.keys(b).length
    && Object.keys(a).every((key) => a[key] === b[key]);

export function supplierAuditForm(initialConfig = null) {
    const config = initialConfig || {};
    return {
        scheme: config.scheme === 'scale' ? 'scale' : 'yes_no',
        answers: config.answers || {},
        sections: Array.isArray(config.sections) ? config.sections : [],
        labels: config.labels || {},
        autosaveUrl: config.autosaveUrl || '',
        pending: {},
        inflight: false,
        timer: null,
        retryIndex: 0,
        saveState: 'idle', // idle | saving | saved | failed | expired
        savedLabel: config.savedLabel || '',
        serverErrors: {},
        showIncomplete: false,
        activeSection: config.sections?.[0]?.code ?? null,
        submitting: false,
        confirming: false,
        initialized: false,
        cleanups: [],

        init() {
            if (this.initialized) return;
            if (!initialConfig) {
                const cfg = readAlpineConfig(this.$el, {});
                this.scheme = cfg.scheme === 'scale' ? 'scale' : 'yes_no';
                this.answers = cfg.answers && typeof cfg.answers === 'object' ? cfg.answers : {};
                this.sections = Array.isArray(cfg.sections) ? cfg.sections : [];
                this.labels = cfg.labels && typeof cfg.labels === 'object' ? cfg.labels : {};
                this.autosaveUrl = String(cfg.autosaveUrl || '');
                this.savedLabel = String(cfg.savedLabel || '');
                this.activeSection = this.sections[0]?.code ?? null;
            }
            this.initialized = true;
            this.observeSections();
            const unwatch = this.$watch('activeSection', (code) => this.revealNavItem(code));
            if (typeof unwatch === 'function') this.cleanups.push(unwatch);
            const unregister = window.AdasiUnsaved?.registerDirtySource?.(() => !this.submitting && this.hasUnpersistedAnswers());
            if (unregister) this.cleanups.push(unregister);
            const beforeUnload = (event) => {
                if (!this.submitting && this.hasUnpersistedAnswers()) {
                    event.preventDefault();
                    try {
                        event.returnValue = '';
                    } catch (e) {
                        // Synthetic Event instances may expose returnValue as getter-only.
                    }
                }
            };
            window.addEventListener('beforeunload', beforeUnload);
            this.cleanups.push(() => window.removeEventListener('beforeunload', beforeUnload));
            const form = this.$refs?.form;
            const recover = () => {
                this.submitting = false;
                window.AdasiUnsaved?.setSubmitting(false);
            };
            if (form) {
                form.addEventListener('adasi:form-settled', recover);
                form.addEventListener('invalid', recover, true);
                this.cleanups.push(() => {
                    form.removeEventListener('adasi:form-settled', recover);
                    form.removeEventListener('invalid', recover, true);
                });
            }
        },

        destroy() {
            this.cleanups.splice(0).forEach((cleanup) => cleanup());
            clearTimeout(this.timer);
            this.initialized = false;
        },

        // ─── Status & hitungan ───
        get usesScale() { return this.scheme === 'scale'; },
        isComplete(id) {
            const row = this.answers[id];
            if (!row) return false;
            if (this.usesScale) return !isBlank(row.rating);
            return row.answer === 'NO' || (row.answer === 'YES' && !isBlank(row.score));
        },
        get ids() { return Object.keys(this.answers); },
        get total() { return this.ids.length; },
        get filled() { return this.ids.filter((id) => this.isComplete(id)).length; },
        get percent() { return this.total ? Math.round((this.filled / this.total) * 100) : 0; },
        get yesCount() { return this.ids.filter((id) => this.answers[id].answer === 'YES').length; },
        get noCount() { return this.ids.filter((id) => this.answers[id].answer === 'NO').length; },
        get naCount() { return this.ids.filter((id) => this.answers[id].rating === RATING_NA).length; },
        get scoredCount() { return this.ids.filter((id) => SCALE_KEY.test(String(this.answers[id].rating ?? ''))).length; },
        get progressLabel() { return this.labels.progress.replace(':filled', this.filled).replace(':total', this.total); },
        sectionFilled(section) { return section.ids.filter((id) => this.isComplete(id)).length; },
        sectionState(section) {
            if (section.ids.some((id) => this.rowFlagged(id))) return 'error';
            const filled = this.sectionFilled(section);
            if (filled === section.ids.length) return 'done';
            return filled > 0 ? 'partial' : 'empty';
        },
        sectionStateLabel(section) { return this.labels.sectionStates[this.sectionState(section)]; },
        get activeSectionIndex() { return Math.max(0, this.sections.findIndex((s) => s.code === this.activeSection)); },
        get sectionPickerLabel() {
            const section = this.sections[this.activeSectionIndex];
            return this.labels.sectionPicker.replace(':current', this.activeSectionIndex + 1).replace(':total', this.sections.length)
                + (section ? ` · ${section.title}` : '');
        },
        rowError(id) { return this.serverErrors[id] || ''; },
        rowFlagged(id) { return this.rowError(id) !== '' || (this.showIncomplete && !this.isComplete(id)); },

        // ─── CSP-safe getters & helpers ───
        get progressFraction() { return `${this.filled}/${this.total}`; },
        get maxTotal() { return Math.max(1, this.total); },
        get isAllComplete() { return this.filled === this.total; },
        get jumpButtonLabel() {
            return this.isAllComplete
                ? String(this.labels.allComplete || '')
                : String(this.labels.jumpUnanswered || '');
        },
        get saveStatusClass() {
            return (this.saveState === 'failed' || this.saveState === 'expired')
                ? 'tw:font-semibold tw:text-error'
                : 'tw:text-on-surface-variant';
        },
        get isSaveFailed() { return this.saveState === 'failed'; },
        get isSaveExpired() { return this.saveState === 'expired'; },
        get submitDisabled() { return this.submitting || this.saveState === 'expired'; },
        reloadPage() { globalThis.window?.location?.reload?.(); },
        openSectionsDialog() { this.$dispatch?.('open-ui-dialog', 'supplier-audit-sections'); },
        navLinkClass(code) {
            return this.activeSection === code
                ? 'tw:bg-primary-container tw:font-semibold tw:text-on-primary-container'
                : 'tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface';
        },
        navAriaCurrent(code) { return this.activeSection === code ? 'location' : null; },
        mobileSectionClass(code) {
            return this.activeSection === code
                ? 'tw:border-primary tw:bg-primary-container tw:font-semibold'
                : 'tw:border-outline-variant tw:hover:bg-surface-container';
        },
        sectionStateByIndex(idx) {
            const sec = this.sections[idx];
            return sec ? this.sectionState(sec) : 'empty';
        },
        sectionIsDone(idx) { return this.sectionStateByIndex(idx) === 'done'; },
        sectionIsError(idx) { return this.sectionStateByIndex(idx) === 'error'; },
        sectionIsPartial(idx) { return this.sectionStateByIndex(idx) === 'partial'; },
        sectionDotClass(idx) {
            const st = this.sectionStateByIndex(idx);
            return {
                'tw:border-success tw:bg-success tw:text-success-foreground': st === 'done',
                'tw:border-error tw:bg-error-container tw:text-error': st === 'error',
                'tw:border-primary tw:text-primary': st === 'partial',
                'tw:border-outline-strong': st === 'empty',
            };
        },
        sectionCountClass(idx) { return this.sectionIsDone(idx) ? 'tw:text-success' : ''; },
        sectionFraction(idx, totalCount) {
            const sec = this.sections[idx];
            return `${sec ? this.sectionFilled(sec) : 0}/${totalCount}`;
        },
        sectionStateLabelByIndex(idx) {
            const sec = this.sections[idx];
            return sec ? this.sectionStateLabel(sec) : '';
        },
        sectionMobileMeta(idx, totalCount) {
            const sec = this.sections[idx];
            if (!sec) return `0/${totalCount}`;
            return `${this.sectionFilled(sec)}/${totalCount} · ${this.sectionStateLabel(sec)}`;
        },
        rowBgClass(id) { return this.rowFlagged(id) ? 'tw:bg-error-container' : ''; },
        rowInvalidAttr(id) { return this.rowFlagged(id) ? 'true' : 'false'; },
        rowDescribedBy(id) { return this.rowFlagged(id) ? `crit-${id}-error` : null; },
        ratingChecked(id, val) { return this.answers[id]?.rating === val; },
        answerYesChecked(id) { return this.answers[id]?.answer === 'YES'; },
        answerNoChecked(id) { return this.answers[id]?.answer === 'NO'; },
        isYesAnswer(id) { return this.answers[id]?.answer === 'YES'; },
        ynInvalidAttr(id) { return (this.rowFlagged(id) && !this.answers[id]?.answer) ? 'true' : 'false'; },
        ynDescribedBy(id) { return (this.rowFlagged(id) && !this.answers[id]?.answer) ? `crit-${id}-error` : null; },
        ynInvalidClass(id) { return (this.rowFlagged(id) && !this.answers[id]?.answer) ? 'ui-audit-yn--invalid' : ''; },
        scoreInvalidAttr(id) { return (this.rowFlagged(id) && this.answers[id]?.answer === 'YES') ? 'true' : 'false'; },
        scoreDescribedBy(id) { return (this.rowFlagged(id) && this.answers[id]?.answer === 'YES') ? `crit-${id}-error` : null; },
        scoreChecked(id, score) { return Number(this.answers[id]?.score) === Number(score); },
        scoreDisabled(id) { return this.answers[id]?.answer !== 'YES'; },
        ratingErrorText(id, fallback) { return this.rowError(id) || fallback; },
        ynErrorText(id, scoreReq, ansReq) {
            return this.rowError(id) || (this.answers[id]?.answer === 'YES' ? scoreReq : ansReq);
        },

        // ─── Perubahan jawaban ───
        setAnswer(id, value) {
            if (this.answers[id].answer === value) return;
            this.answers[id].answer = value;
            if (value !== 'YES') this.answers[id].score = null;
            this.touch(id);
        },
        setScore(id, value) {
            if (this.answers[id].answer !== 'YES') return;
            this.answers[id].score = value;
            this.touch(id);
        },
        setRating(id, value) {
            if (!this.usesScale) return;
            const rating = isBlank(value) ? null : String(value);
            if (this.answers[id].rating === rating) return;
            this.answers[id].rating = rating;
            this.touch(id);
        },
        touch(id) {
            delete this.serverErrors[id];
            const row = this.answers[id];
            this.pending[id] = this.usesScale ? { rating: row.rating } : { answer: row.answer, score: row.score };
            if (this.saveState === 'expired') return;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.flush(), DEBOUNCE_MS);
        },
        hasUnsaved() { return this.inflight || Object.keys(this.pending).length > 0; },
        // Rejected answers leave the retry queue but are still visible, unsaved edits.
        hasUnpersistedAnswers() { return this.hasUnsaved() || Object.keys(this.serverErrors).length > 0; },

        // ─── Autosave ───
        get saveStatusText() {
            switch (this.saveState) {
                case 'saving': return this.labels.saving;
                case 'saved': return this.labels.saved.replace(':time', this.savedLabel);
                case 'failed': return this.labels.failed;
                case 'expired': return this.labels.expired;
                default: return this.savedLabel ? this.labels.saved.replace(':time', this.savedLabel) : this.labels.idle;
            }
        },
        async flush() {
            clearTimeout(this.timer);
            if (this.inflight || this.saveState === 'expired') return;
            const batch = { ...this.pending };
            if (Object.keys(batch).length === 0) return;

            this.inflight = true;
            this.saveState = 'saving';
            let retry = false;
            try {
                const response = await fetch(this.autosaveUrl, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ action: 'draft', answers: batch }),
                });

                if (response.ok) {
                    const data = await response.json();
                    // Hapus hanya entri yang tidak berubah lagi sejak dikirim.
                    Object.entries(batch).forEach(([id, sent]) => {
                        const now = this.pending[id];
                        if (now && sameEntry(now, sent)) delete this.pending[id];
                    });
                    this.savedLabel = data.saved_label || this.savedLabel;
                    this.saveState = 'saved';
                    this.retryIndex = 0;
                } else if (response.status === 422) {
                    const data = await response.json().catch(() => ({}));
                    const mapped = { ...this.serverErrors };
                    let matched = 0;
                    Object.entries(data.errors || {}).forEach(([key, messages]) => {
                        const match = /^answers\.(\d+)\./.exec(key);
                        if (match) {
                            mapped[match[1]] = [].concat(messages)[0];
                            delete this.pending[match[1]];
                            matched += 1;
                        }
                    });
                    this.serverErrors = mapped;
                    // Hanya kirim ulang baris lain bila ada baris bermasalah yang dikeluarkan; error tingkat form tidak diulang terus.
                    this.saveState = 'failed';
                    retry = matched > 0 && Object.keys(this.pending).length > 0;
                } else if (response.status === 419 || response.status === 401) {
                    this.saveState = 'expired';
                } else if (response.status === 403) {
                    // Audit terkunci/dibatalkan atau akses dicabut: jangan loop retry tanpa akhir.
                    this.saveState = 'failed';
                } else {
                    this.saveState = 'failed';
                    retry = true;
                }
            } catch (error) {
                this.saveState = 'failed';
                retry = true;
            } finally {
                this.inflight = false;
            }

            if (retry) {
                const delay = RETRY_DELAYS[Math.min(this.retryIndex, RETRY_DELAYS.length - 1)];
                this.retryIndex += 1;
                this.timer = setTimeout(() => this.flush(), delay);
            } else if (this.saveState === 'saved' && Object.keys(this.pending).length > 0) {
                this.flush();
            }
        },
        retryNow() {
            this.retryIndex = 0;
            this.flush();
        },
        async waitForSaves() {
            for (let attempt = 0; attempt < 20 && this.hasUnsaved() && this.saveState !== 'expired'; attempt += 1) {
                if (!this.inflight) await this.flush();
                if (this.hasUnsaved()) await new Promise((resolve) => setTimeout(resolve, 250));
            }
        },

        // ─── Navigasi ───
        observeSections() {
            if (!('IntersectionObserver' in window)) return;
            const observer = new IntersectionObserver((entries) => {
                const visible = entries.filter((entry) => entry.isIntersecting)
                    .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
                if (visible[0]) this.activeSection = visible[0].target.dataset.sectionCode;
            }, { rootMargin: '-96px 0px -60% 0px' });
            this.$root.querySelectorAll('[data-section-code]').forEach((el) => observer.observe(el));
            this.cleanups.push(() => observer.disconnect());
        },
        // Keeps the active entry visible inside the nav list without moving the page itself.
        revealNavItem(code) {
            const list = this.$root.querySelector('[data-section-nav-list]');
            const item = list?.querySelector(`[data-nav-code="${CSS.escape(String(code))}"]`);
            if (!list || !item || list.clientHeight === 0) return;
            const top = item.offsetTop - list.offsetTop;
            const bottom = top + item.offsetHeight;
            const margin = item.offsetHeight;
            if (top - margin < list.scrollTop) {
                list.scrollTo({ top: Math.max(0, top - margin), behavior: this.motionBehavior() });
            } else if (bottom + margin > list.scrollTop + list.clientHeight) {
                list.scrollTo({ top: bottom + margin - list.clientHeight, behavior: this.motionBehavior() });
            }
        },
        goToSection(code) {
            this.$dispatch('close-ui-dialog', 'supplier-audit-sections');
            const target = document.getElementById(`bagian-${code.replace(/\./g, '-')}`);
            if (!target) return;
            this.activeSection = code;
            target.scrollIntoView({ block: 'start', behavior: this.motionBehavior() });
            target.querySelector('h2')?.focus({ preventScroll: true });
        },
        focusRow(id) {
            const row = this.$root.querySelector(`[data-criterion-row="${id}"]`);
            if (!row) return;
            row.scrollIntoView({ block: 'center', behavior: this.motionBehavior() });
            row.focus({ preventScroll: true });
        },
        nextIncomplete(afterId = null) {
            const order = this.sections.flatMap((section) => section.ids);
            const start = afterId ? order.indexOf(String(afterId)) + 1 : 0;
            return [...order.slice(start), ...order.slice(0, start)].find((id) => !this.isComplete(id)) ?? null;
        },
        jumpToUnanswered() {
            const current = document.activeElement?.closest?.('[data-criterion-row]')?.dataset.criterionRow ?? null;
            const next = this.nextIncomplete(current);
            if (next) this.focusRow(next);
        },
        motionBehavior() {
            return window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
        },

        // ─── Pintasan keyboard (U9) ───
        onRowKeydown(event, id) {
            if (event.isComposing || event.ctrlKey || event.altKey || event.metaKey) return;
            const target = event.target;
            if (target instanceof HTMLTextAreaElement || (target instanceof HTMLInputElement && !['radio', 'checkbox'].includes(target.type))) return;
            const key = event.key.toLowerCase();

            if (this.usesScale) {
                if (SCALE_KEY.test(key)) { this.setRating(id, key); event.preventDefault(); return; }
                if (key === 'n') { this.setRating(id, RATING_NA); event.preventDefault(); return; }
            } else {
                if (key === 'y') { this.setAnswer(id, 'YES'); event.preventDefault(); return; }
                if (key === 't' || key === 'n') { this.setAnswer(id, 'NO'); event.preventDefault(); return; }
                if (/^[1-5]$/.test(key)) {
                    if (this.answers[id].answer === 'YES') {
                        this.setScore(id, Number(key));
                        event.preventDefault();
                    }
                    return;
                }
            }
            // Panah bawaan radio group tetap jalan; ArrowDown hanya dari container baris.
            if (key === 'enter' || (key === 'arrowdown' && target.hasAttribute('data-criterion-row'))) {
                const next = this.nextIncomplete(id);
                if (next && next !== String(id)) {
                    event.preventDefault();
                    this.focusRow(next);
                }
            }
        },

        // ─── Submit ───
        async submit() {
            if (this.submitting || this.confirming) return;
            const incomplete = this.ids.filter((id) => !this.isComplete(id));
            if (incomplete.length > 0) {
                this.showIncomplete = true;
                const template = incomplete.length === 1 ? this.labels.incompleteOne : this.labels.incompleteMany;
                window.AdasiToast?.warning(template.replace(':count', incomplete.length));
                this.focusRow(this.nextIncomplete());
                return;
            }

            this.confirming = true;
            try {
                await this.waitForSaves();
                if (this.saveState === 'expired') return;

                const proceed = () => {
                    this.submitting = true;
                    this.$refs.form.requestSubmit();
                };
                if (!window.AdasiAlert?.confirm) { proceed(); return; }
                const result = await window.AdasiAlert.confirm({
                    title: this.labels.confirmTitle,
                    text: this.labels.confirmText
                        .replace(':yes', this.yesCount).replace(':no', this.noCount)
                        .replace(':scored', this.scoredCount).replace(':na', this.naCount),
                    confirmText: this.labels.confirmYes,
                    cancelText: this.labels.cancel,
                    confirmTone: 'primary',
                });
                if (result?.isConfirmed) proceed();
            } finally {
                this.confirming = false;
            }
        },
        onFormErrors(event) {
            this.submitting = false;
            const mapped = {};
            Object.entries(event.detail?.errors || {}).forEach(([key, messages]) => {
                const match = /^answers\.(\d+)\./.exec(key);
                if (match) mapped[match[1]] = [].concat(messages)[0];
            });
            this.serverErrors = mapped;
            if (Object.keys(mapped).length) this.focusRow(Object.keys(mapped)[0]);
        },
    };
}

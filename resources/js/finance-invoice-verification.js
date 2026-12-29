/**
 * Finance Invoice Verification workspace controller.
 * Keeps Section A checklist ergonomics, sequential Section A -> B live gating,
 * live PPN/PPh & Net Payable estimation, and same-origin inline document inspection
 * synchronized without altering server verification contracts.
 */

export function toCents(raw) {
    if (typeof raw === 'number') {
        return Number.isFinite(raw) ? Math.round(raw * 100) : 0;
    }
    const text = String(raw ?? '').trim();
    if (!text) return 0;
    const normalized = text.replace(/\s+/g, '');
    const parsed = Number.parseFloat(normalized);
    if (!Number.isFinite(parsed)) return 0;
    return Math.round(parsed * 100);
}

export function centsToInputValue(cents) {
    const safe = Number.isFinite(cents) ? Math.round(cents) : 0;
    return (safe / 100).toFixed(2);
}

export function formatIdrCurrency(cents, { signed = false } = {}) {
    const safe = Number.isFinite(cents) ? Math.round(cents) : 0;
    const abs = Math.abs(safe);
    const hasFraction = abs % 100 !== 0;
    const formatted = new Intl.NumberFormat('id-ID', {
        minimumFractionDigits: hasFraction ? 2 : 0,
        maximumFractionDigits: 2,
    }).format(abs / 100);

    if (safe < 0) return `-Rp ${formatted}`;
    if (signed && safe > 0) return `+Rp ${formatted}`;
    return `Rp ${formatted}`;
}

export function computePph23Cents(baseRaw, rateRaw) {
    const baseCents = Math.max(0, toCents(baseRaw));
    const parsedRate = Number.parseFloat(String(rateRaw ?? '0').trim());
    const safeRate = Number.isFinite(parsedRate) && parsedRate > 0 ? parsedRate : 0;
    if (baseCents <= 0 || safeRate <= 0) return 0;
    return Math.round((baseCents * safeRate) / 100);
}

export function computeVerificationTotalsCents({
    dppCents = 0,
    invoicePpnCents = 0,
    ppnStatus = 'SESUAI',
    verifiedPpnRaw = '',
    pph23Applicable = false,
    pph23BaseRaw = '',
    pph23RateRaw = '',
    pph23AmountRaw = '',
    pph42Applicable = false,
    pph42AmountRaw = '',
    pph21Applicable = false,
    pph21AmountRaw = '',
} = {}) {
    const safeDppCents = Math.max(0, Math.round(Number(dppCents) || 0));
    const safeInvoicePpnCents = Math.max(0, Math.round(Number(invoicePpnCents) || 0));
    const ppnCents = ppnStatus === 'TIDAK_SESUAI'
        ? Math.max(0, toCents(verifiedPpnRaw))
        : safeInvoicePpnCents;

    const autoPph23Cents = pph23Applicable ? computePph23Cents(pph23BaseRaw, pph23RateRaw) : 0;
    const pph23Cents = pph23Applicable ? Math.max(0, toCents(pph23AmountRaw)) : 0;
    const pph42Cents = pph42Applicable ? Math.max(0, toCents(pph42AmountRaw)) : 0;
    const pph21Cents = pph21Applicable ? Math.max(0, toCents(pph21AmountRaw)) : 0;

    const totalPphCents = pph23Cents + pph42Cents + pph21Cents;
    const netPayableCents = safeDppCents + ppnCents - totalPphCents;

    return {
        dppCents: safeDppCents,
        ppnCents,
        autoPph23Cents,
        pph23Cents,
        pph42Cents,
        pph21Cents,
        totalPphCents,
        netPayableCents,
        isNetPositive: netPayableCents > 0,
    };
}

export function resolveContextualNoteState({
    selectedValue = '',
    hasValue = false,
    hasError = false,
    isRequiredVariance = false,
    manuallyExpanded = false,
} = {}) {
    const isNotOk = selectedValue === 'NOT_OK';
    const required = isNotOk || Boolean(isRequiredVariance);
    const expanded = required || Boolean(hasValue) || Boolean(hasError) || Boolean(manuallyExpanded);

    return {
        expanded,
        required,
        tone: required ? 'required' : 'optional',
    };
}

export function evaluateSectionAChecks(rows = []) {
    let checkedCount = 0;
    let hasNotOk = false;
    const missingRequiredNotes = [];

    for (const row of rows) {
        const val = String(row?.value ?? '');
        if (val === 'OK' || val === 'NOT_OK' || val === 'NOT_APPLICABLE') {
            checkedCount += 1;
        }
        if (val === 'NOT_OK') {
            hasNotOk = true;
        }
        const needsNote = val === 'NOT_OK' || Boolean(row?.varianceRequired);
        if (needsNote && !String(row?.note ?? '').trim()) {
            missingRequiredNotes.push(row?.key || '');
        }
    }

    const total = rows.length;
    const allChecked = total > 0 && checkedCount === total;

    return {
        total,
        checkedCount,
        allChecked,
        hasNotOk,
        missingRequiredNotes,
        allEligiblePass: allChecked && !hasNotOk && missingRequiredNotes.length === 0,
    };
}

export function resolveSafeInlineDocumentUrl(rawUrl, origin = '') {
    const value = String(rawUrl ?? '').trim();
    if (!value) return null;
    try {
        const base = origin || (typeof window !== 'undefined' ? window.location.origin : 'https://localhost');
        const parsed = new URL(value, base);
        if (parsed.origin !== new URL(base).origin) return null;
        if (!parsed.searchParams.has('inline') && !parsed.searchParams.has('download')) {
            parsed.searchParams.set('inline', '1');
        }
        return parsed.href;
    } catch {
        return null;
    }
}

function getDocsManifest(container) {
    const script = container.querySelector('[data-fv-docs-manifest]');
    if (!script) return { categories: [], activeCategory: null };
    try {
        const parsed = JSON.parse(script.textContent || '{}');
        return {
            categories: Array.isArray(parsed.categories) ? parsed.categories : [],
            activeCategory: parsed.activeCategory || null,
        };
    } catch {
        return { categories: [], activeCategory: null };
    }
}

function prefersReducedMotion(win) {
    try {
        return Boolean(win?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
    } catch {
        return false;
    }
}

function announceLive(liveEl, message) {
    if (!liveEl || !message) return;
    liveEl.textContent = '';
    window.requestAnimationFrame?.(() => {
        liveEl.textContent = message;
    });
}

export function resolvePdfViewerApi(win) {
    if (!win) return null;
    if (win.AdasiPdfViewer && typeof win.AdasiPdfViewer.openDocumentPreview === 'function') {
        return win.AdasiPdfViewer;
    }
    try {
        if (win.parent && win.parent !== win && win.parent.AdasiPdfViewer && typeof win.parent.AdasiPdfViewer.openDocumentPreview === 'function') {
            return win.parent.AdasiPdfViewer;
        }
    } catch {
        // Cross-origin parent cannot be accessed.
    }
    return null;
}

export function triggerFullFramePreview(btn, win) {
    const url = btn?.dataset?.docUrl;
    const viewer = resolvePdfViewerApi(win);
    if (!url || typeof viewer?.openDocumentPreview !== 'function') {
        return Promise.resolve(false);
    }
    if (btn.dataset.previewActive === 'true') {
        return Promise.resolve(false);
    }

    btn.dataset.previewActive = 'true';
    win?.AdasiButton?.startLoading?.(btn);

    return Promise.resolve(viewer.openDocumentPreview({
        url,
        title: btn.dataset.docTitle || 'Document Preview',
        filename: btn.dataset.docName || 'document.pdf',
    })).finally(() => {
        delete btn.dataset.previewActive;
        win?.AdasiButton?.stopLoading?.(btn);
    });
}

function setButtonDisabledState(btn, disabled) {
    if (!btn) return;
    if (disabled) {
        btn.setAttribute('disabled', 'disabled');
        btn.disabled = true;
        btn.classList.add('disabled', 'tw:cursor-not-allowed', 'tw:opacity-50');
    } else {
        btn.removeAttribute('disabled');
        btn.disabled = false;
        btn.classList.remove('disabled', 'tw:cursor-not-allowed', 'tw:opacity-50');
    }
}

function initWorkspaceContainer(container) {
    if (!(container instanceof Element)) return;
    if (container.dataset.fvBound === 'true') return;
    container.dataset.fvBound = 'true';

    const doc = container.ownerDocument;
    const win = doc.defaultView || window;
    const liveEl = container.querySelector('[data-fv-live]');
    const isLocked = container.dataset.isLocked === 'true';

    let sectionAPassed = container.dataset.sectionAPassed === 'true';
    let sectionBPassed = container.dataset.sectionBPassed === 'true';

    const labels = {
        progressTemplate: container.dataset.labelProgress || ':count of :total checked',
        addNote: container.dataset.labelAddNote || '+ Note',
        hideNote: container.dataset.labelHideNote || 'Hide Note',
        stepDone: container.dataset.labelStepDone || 'Completed',
        stepCurrent: container.dataset.labelStepCurrent || 'In Progress',
        stepPending: container.dataset.labelStepPending || 'Pending',
        ppnSynced: container.dataset.labelPpnSynced || '',
        ppnManual: container.dataset.labelPpnManual || '',
        readinessBlockedA: container.dataset.labelReadinessBlockedA || '',
        readinessBlockedB: container.dataset.labelReadinessBlockedB || '',
        readinessReady: container.dataset.labelReadinessReady || '',
        sectionAPassedText: container.dataset.labelSectionAPassed || 'Section A: Passed',
        sectionAPendingText: container.dataset.labelSectionAPending || 'Section A: Pending',
        sectionBPassedText: container.dataset.labelSectionBPassed || 'Section B: Passed',
        sectionBPendingText: container.dataset.labelSectionBPending || 'Section B: Pending',
        splitFocus: container.dataset.labelSplitFocus || 'Expand Workspace',
        splitStandard: container.dataset.labelSplitStandard || 'Standard Split',
        emptyCategoryTemplate: container.dataset.labelEmptyCategory || 'No document uploaded for :category.',
        fileCountTemplate: container.dataset.labelFileCount || 'File :current of :total',
        pphFormulaTemplate: container.dataset.labelPphFormula || ':rate% x Rp :base = Rp :amount',
        savingText: container.dataset.labelSaving || 'Saving...',
    };

    // 1. Mobile context/preview collapse toggle + Desktop split-ratio focus button
    const asideEl = container.querySelector('[data-fv-aside]');
    const mobileToggleBtn = container.querySelector('[data-fv-mobile-toggle]');
    if (asideEl && mobileToggleBtn) {
        mobileToggleBtn.addEventListener('click', () => {
            const collapsed = asideEl.dataset.mobileCollapsed === 'true';
            asideEl.dataset.mobileCollapsed = collapsed ? 'false' : 'true';
            mobileToggleBtn.setAttribute('aria-expanded', collapsed ? 'true' : 'false');
        });
    }

    const splitToggleBtn = container.querySelector('[data-fv-split-toggle]');
    const recordWs = container.closest('[data-record-workspace]');
    if (splitToggleBtn && recordWs) {
        const defaultRatio = Number.parseInt(recordWs.dataset.defaultRatio || '70', 10) || 70;
        const expandedRatio = 92;
        const updateSplitToggleUi = (ratio) => {
            const isExpanded = ratio >= 85;
            splitToggleBtn.setAttribute('aria-pressed', isExpanded ? 'true' : 'false');
            const labelSpan = splitToggleBtn.querySelector('[data-fv-split-label]');
            if (labelSpan) labelSpan.textContent = isExpanded ? labels.splitStandard : labels.splitFocus;
        };

        const currentRatio = Number.parseInt(
            recordWs.style.getPropertyValue('--ui-record-top-ratio') || String(defaultRatio),
            10,
        );
        updateSplitToggleUi(currentRatio);

        splitToggleBtn.addEventListener('click', () => {
            const now = Number.parseInt(
                recordWs.style.getPropertyValue('--ui-record-top-ratio') || String(defaultRatio),
                10,
            );
            const target = now >= 85 ? defaultRatio : expandedRatio;
            recordWs.style.setProperty('--ui-record-top-ratio', String(target));
            const splitter = recordWs.querySelector('[role="separator"]');
            if (splitter) {
                splitter.setAttribute('aria-valuenow', String(target));
                splitter.setAttribute('aria-valuetext', `${target}%`);
            }
            updateSplitToggleUi(target);
        });
    }

    // 2. Stepper, Prerequisite Banner & Decision Bar synchronizer
    const syncWorkflowState = () => {
        container.dataset.sectionAPassed = sectionAPassed ? 'true' : 'false';
        container.dataset.sectionBPassed = sectionBPassed ? 'true' : 'false';

        const canApprove = !isLocked && sectionAPassed && sectionBPassed;

        // Toolbar approve button (legacy test id contract) + contextual Decision Bar button
        setButtonDisabledState(doc.getElementById('btn-approve-ready-to-pay'), !canApprove);
        setButtonDisabledState(doc.getElementById('btn-verify-approve-ready-to-pay'), !canApprove);

        // Stepper steps
        const stepStates = {
            cashier: 'done',
            section_a: isLocked ? 'done' : (sectionAPassed ? 'done' : 'current'),
            section_b: isLocked ? 'done' : (sectionBPassed ? 'done' : (sectionAPassed ? 'current' : 'pending')),
            ready: isLocked ? 'locked' : (canApprove ? 'current' : 'pending'),
        };

        container.querySelectorAll('[data-fv-step]').forEach((stepEl) => {
            const key = stepEl.dataset.fvStep;
            const state = stepStates[key] || 'pending';
            stepEl.dataset.stepState = state;
            const stateEl = stepEl.querySelector('[data-fv-step-state-text]');
            if (stateEl && state !== 'locked') {
                stateEl.textContent = state === 'done'
                    ? labels.stepDone
                    : (state === 'current' ? labels.stepCurrent : labels.stepPending);
            }
        });

        // Section B prerequisite banner (visible only while unlocked and Section A not yet passed)
        const prereqBanner = container.querySelector('[data-fv-prereq-banner]');
        if (prereqBanner) {
            prereqBanner.hidden = isLocked || sectionAPassed;
        }
        const sectionBPanel = container.querySelector('#section-b');
        if (sectionBPanel) {
            sectionBPanel.dataset.sectionAReady = sectionAPassed ? 'true' : 'false';
        }

        // Decision bar readiness chips & text
        const chipA = container.querySelector('[data-fv-chip-a]');
        if (chipA) {
            chipA.classList.remove('ui-status-chip--success', 'ui-status-chip--warning', 'tw:bg-success-container', 'tw:text-success-container-foreground', 'tw:bg-warning-container', 'tw:text-warning-container-foreground');
            if (sectionAPassed) {
                chipA.classList.add('ui-status-chip--success', 'tw:bg-success-container', 'tw:text-success-container-foreground');
                const span = chipA.querySelector('span');
                if (span) span.textContent = labels.sectionAPassedText;
            } else {
                chipA.classList.add('ui-status-chip--warning', 'tw:bg-warning-container', 'tw:text-warning-container-foreground');
                const span = chipA.querySelector('span');
                if (span) span.textContent = labels.sectionAPendingText;
            }
        }

        const chipB = container.querySelector('[data-fv-chip-b]');
        if (chipB) {
            chipB.classList.remove('ui-status-chip--success', 'ui-status-chip--warning', 'ui-status-chip--neutral', 'tw:bg-success-container', 'tw:text-success-container-foreground', 'tw:bg-warning-container', 'tw:text-warning-container-foreground', 'tw:bg-surface-container', 'tw:text-on-surface');
            if (sectionBPassed) {
                chipB.classList.add('ui-status-chip--success', 'tw:bg-success-container', 'tw:text-success-container-foreground');
                const span = chipB.querySelector('span');
                if (span) span.textContent = labels.sectionBPassedText;
            } else {
                chipB.classList.add('ui-status-chip--neutral', 'tw:bg-surface-container', 'tw:text-on-surface');
                const span = chipB.querySelector('span');
                if (span) span.textContent = labels.sectionBPendingText;
            }
        }

        const readinessMsg = container.querySelector('[data-fv-readiness-message]');
        if (readinessMsg && !isLocked) {
            if (!sectionAPassed) {
                readinessMsg.textContent = labels.readinessBlockedA;
            } else if (!sectionBPassed) {
                readinessMsg.textContent = labels.readinessBlockedB;
            } else {
                readinessMsg.textContent = labels.readinessReady;
            }
        }
    };

    // 3. Inline Document Previewer (same-origin fetch -> blob URL, AbortController, lifecycle safe)
    const docStage = container.querySelector('[data-fv-doc-stage]');
    const docFrame = container.querySelector('[data-fv-doc-frame]');
    const docImg = container.querySelector('[data-fv-doc-img]');
    const docMetaName = container.querySelector('[data-fv-doc-name]');
    const docMetaCount = container.querySelector('[data-fv-doc-count]');
    const docOpenFullBtn = container.querySelector('[data-fv-doc-open-full]');
    const docSubfilesBar = container.querySelector('[data-fv-doc-subfiles]');
    const docDownloadLink = container.querySelector('[data-fv-doc-download]');
    const docRetryBtn = container.querySelector('[data-fv-doc-retry]');
    const docEmptyText = container.querySelector('[data-fv-doc-empty-text]');
    const manifest = getDocsManifest(container);

    let activeCategoryKey = manifest.activeCategory || manifest.categories[0]?.key || null;
    let activeFileIndex = 0;
    let loadedDocId = null;
    let activeObjectUrl = null;
    let activeAbort = null;

    const revokeActiveBlob = () => {
        if (activeObjectUrl) {
            try { URL.revokeObjectURL(activeObjectUrl); } catch {}
            activeObjectUrl = null;
        }
    };

    const setViewerState = (state) => {
        if (!docStage) return;
        docStage.dataset.viewerState = state;
        docStage.querySelectorAll('[data-fv-viewer-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.fvViewerPanel !== state;
        });
        if (docFrame) docFrame.hidden = state !== 'ready-pdf';
        if (docImg) docImg.hidden = state !== 'ready-image';
        if (state === 'ready-pdf' || state === 'ready-image') {
            docStage.dataset.viewerState = 'ready';
        }
    };

    const findCategory = (key) => manifest.categories.find((cat) => cat.key === key) || manifest.categories[0] || null;

    const renderDocumentSwitcherUi = () => {
        const category = findCategory(activeCategoryKey);
        if (!category) return;

        container.querySelectorAll('[data-fv-doc-tab]').forEach((btn) => {
            btn.setAttribute('aria-pressed', btn.dataset.fvDocTab === category.key ? 'true' : 'false');
        });

        const files = Array.isArray(category.files) ? category.files : [];
        if (activeFileIndex >= files.length) activeFileIndex = 0;

        if (docSubfilesBar) {
            docSubfilesBar.replaceChildren();
            if (files.length > 1) {
                docSubfilesBar.hidden = false;
                files.forEach((file, idx) => {
                    const chip = doc.createElement('button');
                    chip.type = 'button';
                    chip.className = 'ui-invoice-verify__doc-subfile ui-focus-ring';
                    chip.setAttribute('aria-pressed', idx === activeFileIndex ? 'true' : 'false');
                    const fallbackDocPrefix = doc.documentElement?.lang === 'id' ? 'Berkas' : 'File';
                    chip.textContent = file.name || `${fallbackDocPrefix} ${idx + 1}`;
                    chip.title = file.name || '';
                    chip.addEventListener('click', () => {
                        activeFileIndex = idx;
                        loadedDocId = null;
                        renderDocumentSwitcherUi();
                        void loadCurrentDocument();
                    });
                    docSubfilesBar.appendChild(chip);
                });
            } else {
                docSubfilesBar.hidden = true;
            }
        }

        const currentFile = files[activeFileIndex] || null;
        if (docMetaName) {
            docMetaName.textContent = currentFile ? currentFile.name : category.label;
        }
        if (docMetaCount) {
            docMetaCount.textContent = files.length > 0
                ? labels.fileCountTemplate.replace(':current', String(activeFileIndex + 1)).replace(':total', String(files.length))
                : '0';
        }
        if (docOpenFullBtn) {
            docOpenFullBtn.hidden = !currentFile;
            if (currentFile) {
                docOpenFullBtn.dataset.docUrl = currentFile.url;
                docOpenFullBtn.dataset.docTitle = `${category.label} - ${currentFile.name}`;
                docOpenFullBtn.dataset.docName = currentFile.name;
            }
        }
    };

    const loadCurrentDocument = async ({ force = false } = {}) => {
        if (!docStage) return;
        const pane = container.closest('[data-record-pane]');
        if (pane && pane.hidden) return;

        const category = findCategory(activeCategoryKey);
        if (!category) return;

        const files = Array.isArray(category.files) ? category.files : [];
        const file = files[activeFileIndex] || null;

        if (!file) {
            if (activeAbort) activeAbort.abort();
            loadedDocId = null;
            revokeActiveBlob();
            if (docFrame) docFrame.removeAttribute('src');
            if (docImg) docImg.removeAttribute('src');
            if (docEmptyText) {
                docEmptyText.textContent = labels.emptyCategoryTemplate.replace(':category', category.label);
            }
            setViewerState('empty');
            return;
        }

        if (!force && loadedDocId === file.id && (docStage.dataset.viewerState === 'ready')) {
            return;
        }

        if (activeAbort) activeAbort.abort();
        activeAbort = new AbortController();
        const signal = activeAbort.signal;

        const resolvedUrl = win.AdasiPdfViewer?.resolveDocumentPreviewUrl?.(file.url, win)
            || resolveSafeInlineDocumentUrl(file.url, win.location.origin);

        if (!resolvedUrl) {
            setViewerState('error');
            return;
        }

        setViewerState('loading');
        if (docDownloadLink) {
            docDownloadLink.href = file.downloadUrl || file.url;
            docDownloadLink.setAttribute('download', file.name || 'document');
        }

        try {
            const response = await win.fetch(resolvedUrl, {
                credentials: 'same-origin',
                signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (signal.aborted) return;
            if (!response.ok) throw new Error(`HTTP ${response.status}`);

            const blob = await response.blob();
            if (signal.aborted) return;

            const contentType = (response.headers.get('content-type') || blob.type || file.mime || '').toLowerCase();
            const isPdf = contentType.includes('pdf') || /\.pdf(?:$|\?)/i.test(file.name || '');
            const isImage = contentType.startsWith('image/');

            revokeActiveBlob();
            if (!isPdf && !isImage) {
                loadedDocId = file.id;
                setViewerState('unsupported');
                return;
            }

            activeObjectUrl = URL.createObjectURL(blob);
            loadedDocId = file.id;
            if (isPdf && docFrame) {
                docFrame.title = `${category.label}: ${file.name}`;
                docFrame.src = activeObjectUrl;
                setViewerState('ready-pdf');
            } else if (isImage && docImg) {
                docImg.alt = `${category.label}: ${file.name}`;
                docImg.src = activeObjectUrl;
                setViewerState('ready-image');
            } else {
                setViewerState('unsupported');
            }
        } catch (err) {
            if (err?.name === 'AbortError') return;
            loadedDocId = null;
            setViewerState('error');
        }
    };

    const switchDocCategory = (key, { openMobileAside = false } = {}) => {
        if (!key) return;
        activeCategoryKey = key;
        activeFileIndex = 0;
        loadedDocId = null;

        if (openMobileAside && asideEl && asideEl.dataset.mobileCollapsed === 'true') {
            asideEl.dataset.mobileCollapsed = 'false';
            mobileToggleBtn?.setAttribute('aria-expanded', 'true');
        }

        renderDocumentSwitcherUi();
        void loadCurrentDocument({ force: true });
    };

    container.querySelectorAll('[data-fv-doc-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            switchDocCategory(btn.dataset.fvDocTab);
        });
    });

    container.querySelectorAll('[data-fv-doc-jump]').forEach((btn) => {
        btn.addEventListener('click', () => {
            switchDocCategory(btn.dataset.fvDocJump, { openMobileAside: true });
            asideEl?.scrollIntoView?.({
                behavior: prefersReducedMotion(win) ? 'auto' : 'smooth',
                block: 'nearest',
            });
        });
    });

    if (docRetryBtn) {
        docRetryBtn.addEventListener('click', () => {
            void loadCurrentDocument({ force: true });
        });
    }

    if (docOpenFullBtn) {
        docOpenFullBtn.addEventListener('click', () => {
            void triggerFullFramePreview(docOpenFullBtn, win);
        });
    }

    // Load PDF lazily when pane becomes active (initial or after tab switch)
    renderDocumentSwitcherUi();
    void loadCurrentDocument();
    recordWs?.addEventListener('adasi:tab-shown', (event) => {
        const shownPane = event.detail?.pane;
        if (shownPane && container.closest('[data-record-pane]') === shownPane) {
            void loadCurrentDocument();
        }
    });

    win.addEventListener('pagehide', () => {
        if (activeAbort) activeAbort.abort();
        revokeActiveBlob();
    }, { once: true });

    // 4. Section A Checklist Matrix (Contextual Notes, Progress Counter, Mark All Eligible OK)
    const sectionAForm = container.querySelector('#form-verify-section-a');
    const progressEl = container.querySelector('[data-fv-progress-text]');
    const markAllBtn = container.querySelector('[data-fv-mark-all-ok]');

    const getCheckRowState = (rowEl) => {
        const name = rowEl.dataset.checkField;
        const checkedInput = rowEl.querySelector(`input[name="${name}"]:checked`);
        const noteEl = rowEl.querySelector('textarea, input[type="text"]');
        return {
            key: name,
            value: checkedInput ? checkedInput.value : '',
            note: noteEl ? noteEl.value : '',
            varianceRequired: rowEl.dataset.rowVariance === 'true',
        };
    };

    const syncCheckRowUi = (rowEl, { focusNote = false } = {}) => {
        const state = getCheckRowState(rowEl);
        const noteBox = rowEl.querySelector('[data-fv-note-box]');
        const toggleBtn = rowEl.querySelector('[data-fv-note-toggle]');
        const noteInput = rowEl.querySelector('textarea, input[type="text"]');
        const metaEl = rowEl.querySelector('[data-fv-note-meta]');
        const hasError = rowEl.dataset.hasError === 'true';
        const manuallyExpanded = rowEl.dataset.manualNote === 'true';

        const resolved = resolveContextualNoteState({
            selectedValue: state.value,
            hasValue: Boolean(state.note.trim()),
            hasError,
            isRequiredVariance: state.varianceRequired,
            manuallyExpanded,
        });

        if (noteBox) {
            noteBox.hidden = !resolved.expanded;
        }
        if (noteInput) {
            noteInput.required = resolved.required && !isLocked;
            if (resolved.required) {
                noteInput.setAttribute('aria-required', 'true');
            } else {
                noteInput.removeAttribute('aria-required');
            }
        }
        if (metaEl) {
            metaEl.classList.toggle('ui-invoice-verify__note-meta--required', resolved.required);
            const reqLabel = metaEl.dataset.labelRequired || '';
            const varLabel = metaEl.dataset.labelVariance || '';
            const optLabel = metaEl.dataset.labelOptional || '';
            metaEl.textContent = state.varianceRequired
                ? varLabel
                : (state.value === 'NOT_OK' ? reqLabel : optLabel);
        }
        if (toggleBtn) {
            const lockedExpanded = resolved.required || hasError || Boolean(state.note.trim());
            toggleBtn.hidden = lockedExpanded;
            toggleBtn.setAttribute('aria-expanded', resolved.expanded ? 'true' : 'false');
            toggleBtn.textContent = resolved.expanded ? labels.hideNote : labels.addNote;
        }

        if (focusNote && resolved.expanded && noteInput && !isLocked) {
            win.requestAnimationFrame?.(() => noteInput.focus());
        }
    };

    const syncAllSectionARows = () => {
        if (!sectionAForm) return;
        const rowEls = [...sectionAForm.querySelectorAll('[data-fv-check-row]')];
        const summary = evaluateSectionAChecks(rowEls.map(getCheckRowState));
        if (progressEl) {
            progressEl.textContent = labels.progressTemplate
                .replace(':count', String(summary.checkedCount))
                .replace(':total', String(summary.total));
        }
    };

    if (sectionAForm) {
        sectionAForm.querySelectorAll('[data-fv-check-row]').forEach((rowEl) => {
            syncCheckRowUi(rowEl);

            rowEl.addEventListener('change', (event) => {
                if (event.target?.matches?.('input[type="radio"]')) {
                    const isNotOk = event.target.value === 'NOT_OK';
                    syncCheckRowUi(rowEl, { focusNote: isNotOk });
                    syncAllSectionARows();
                }
            });

            const noteInput = rowEl.querySelector('textarea, input[type="text"]');
            if (noteInput) {
                noteInput.addEventListener('input', () => {
                    syncCheckRowUi(rowEl);
                });
            }

            const toggleBtn = rowEl.querySelector('[data-fv-note-toggle]');
            if (toggleBtn) {
                toggleBtn.addEventListener('click', () => {
                    const nextManual = rowEl.dataset.manualNote !== 'true';
                    rowEl.dataset.manualNote = nextManual ? 'true' : 'false';
                    syncCheckRowUi(rowEl, { focusNote: nextManual });
                });
            }
        });
        syncAllSectionARows();
    }

    if (markAllBtn && sectionAForm && !isLocked) {
        markAllBtn.addEventListener('click', () => {
            let changed = false;
            sectionAForm.querySelectorAll('[data-fv-check-row]').forEach((rowEl) => {
                const defaultVal = rowEl.dataset.eligibleValue || 'OK';
                const targetRadio = rowEl.querySelector(`input[type="radio"][value="${defaultVal}"]`);
                if (targetRadio && !targetRadio.disabled && !targetRadio.checked) {
                    targetRadio.checked = true;
                    targetRadio.dispatchEvent(new Event('change', { bubbles: true }));
                    changed = true;
                }
            });
            if (changed) {
                syncAllSectionARows();
                announceLive(liveEl, progressEl?.textContent || '');
            }
        });
    }

    // 5. Section B Tax Calculator (PPN sync, PPh 23/4(2)/21 inputs, live Net Payable ledger)
    const sectionBForm = container.querySelector('#form-verify-section-b');
    const dppCents = Number.parseInt(container.dataset.dppCents || '0', 10) || 0;
    const invoicePpnCents = Number.parseInt(container.dataset.invoicePpnCents || '0', 10) || 0;

    if (sectionBForm) {
        const verifiedPpnInput = sectionBForm.querySelector('#verified-ppn');
        const ppnHintEl = sectionBForm.querySelector('[data-fv-ppn-hint]');
        const pph23Check = sectionBForm.querySelector('#pph23-app');
        const pph23Base = sectionBForm.querySelector('#pph23-base');
        const pph23Rate = sectionBForm.querySelector('#pph23-rate');
        const pph23Amount = sectionBForm.querySelector('#pph23-amount');
        const pph23Hint = sectionBForm.querySelector('#pph23-calc-hint');
        const pph42Check = sectionBForm.querySelector('#pph42-app');
        const pph42Amount = sectionBForm.querySelector('#pph42-amount');
        const pph21Check = sectionBForm.querySelector('#pph21-app');
        const pph21Amount = sectionBForm.querySelector('#pph21-amount');

        const ledgerEl = sectionBForm.querySelector('[data-fv-net-ledger]');
        const ledgerDppEl = sectionBForm.querySelector('[data-fv-ledger-dpp]');
        const ledgerPpnEl = sectionBForm.querySelector('[data-fv-ledger-ppn]');
        const ledgerPphEl = sectionBForm.querySelector('[data-fv-ledger-pph]');
        const ledgerNetEl = sectionBForm.querySelector('[data-fv-ledger-net]');
        const netErrorEl = sectionBForm.querySelector('[data-fv-net-error]');

        const selectedPpnStatus = () => sectionBForm.querySelector('input[name="ppn_status"]:checked')?.value || 'SESUAI';

        const syncPpnLockAndValue = () => {
            const status = selectedPpnStatus();
            const isMatched = status === 'SESUAI';
            if (verifiedPpnInput && !isLocked) {
                if (isMatched) {
                    verifiedPpnInput.value = centsToInputValue(invoicePpnCents);
                    verifiedPpnInput.readOnly = true;
                } else {
                    verifiedPpnInput.readOnly = false;
                }
            }
            if (ppnHintEl) {
                ppnHintEl.textContent = isMatched ? labels.ppnSynced : labels.ppnManual;
            }
        };

        const syncPphRowDisabledState = () => {
            const toggleRow = (checkbox, inputs) => {
                const active = Boolean(checkbox?.checked);
                const row = checkbox?.closest('[data-fv-tax-row]');
                if (row) row.dataset.pphActive = active ? 'true' : 'false';
                if (!isLocked) {
                    inputs.forEach((input) => {
                        if (input) input.disabled = !active;
                    });
                }
            };

            toggleRow(pph23Check, [pph23Base, pph23Rate, pph23Amount]);
            toggleRow(pph42Check, [pph42Amount]);
            toggleRow(pph21Check, [pph21Amount]);
        };

        const recalculateTotals = ({ recomputePph23Amount = false } = {}) => {
            if (recomputePph23Amount && pph23Check?.checked && pph23Amount) {
                const autoCents = computePph23Cents(pph23Base?.value, pph23Rate?.value);
                pph23Amount.value = centsToInputValue(autoCents);
            }

            const totals = computeVerificationTotalsCents({
                dppCents,
                invoicePpnCents,
                ppnStatus: selectedPpnStatus(),
                verifiedPpnRaw: verifiedPpnInput?.value,
                pph23Applicable: Boolean(pph23Check?.checked),
                pph23BaseRaw: pph23Base?.value,
                pph23RateRaw: pph23Rate?.value,
                pph23AmountRaw: pph23Amount?.value,
                pph42Applicable: Boolean(pph42Check?.checked),
                pph42AmountRaw: pph42Amount?.value,
                pph21Applicable: Boolean(pph21Check?.checked),
                pph21AmountRaw: pph21Amount?.value,
            });

            if (pph23Hint) {
                if (pph23Check?.checked && (totals.autoPph23Cents > 0 || toCents(pph23Base?.value) > 0)) {
                    const rateDisplay = String(pph23Rate?.value || '0').trim() || '0';
                    const baseDisplay = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(toCents(pph23Base?.value) / 100);
                    const amountDisplay = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(totals.autoPph23Cents / 100);
                    pph23Hint.textContent = labels.pphFormulaTemplate
                        .replace(':rate', rateDisplay)
                        .replace(':base', baseDisplay)
                        .replace(':amount', amountDisplay);
                } else {
                    pph23Hint.textContent = '';
                }
            }

            if (ledgerDppEl) ledgerDppEl.textContent = formatIdrCurrency(totals.dppCents);
            if (ledgerPpnEl) ledgerPpnEl.textContent = formatIdrCurrency(totals.ppnCents, { signed: true });
            if (ledgerPphEl) ledgerPphEl.textContent = totals.totalPphCents > 0 ? `-Rp ${formatIdrCurrency(totals.totalPphCents).replace('Rp ', '')}` : 'Rp 0';
            if (ledgerNetEl) ledgerNetEl.textContent = formatIdrCurrency(totals.netPayableCents);
            if (ledgerEl) ledgerEl.dataset.netInvalid = totals.isNetPositive ? 'false' : 'true';
            if (netErrorEl) netErrorEl.hidden = totals.isNetPositive;
        };

        sectionBForm.querySelectorAll('input[name="ppn_status"]').forEach((radio) => {
            radio.addEventListener('change', () => {
                syncPpnLockAndValue();
                recalculateTotals();
            });
        });

        verifiedPpnInput?.addEventListener('input', () => recalculateTotals());
        pph23Base?.addEventListener('input', () => recalculateTotals({ recomputePph23Amount: true }));
        pph23Rate?.addEventListener('input', () => recalculateTotals({ recomputePph23Amount: true }));
        pph23Amount?.addEventListener('input', () => recalculateTotals());
        pph42Amount?.addEventListener('input', () => recalculateTotals());
        pph21Amount?.addEventListener('input', () => recalculateTotals());

        [pph23Check, pph42Check, pph21Check].forEach((cb) => {
            cb?.addEventListener('change', () => {
                if (cb === pph23Check) {
                    if (cb.checked) {
                        if (!toCents(pph23Base?.value) && pph23Base) {
                            pph23Base.value = centsToInputValue(dppCents);
                        }
                        if (!Number.parseFloat(String(pph23Rate?.value || '0')) && pph23Rate) {
                            pph23Rate.value = '2';
                        }
                    } else if (pph23Amount) {
                        pph23Amount.value = '0.00';
                    }
                }
                syncPphRowDisabledState();
                recalculateTotals({ recomputePph23Amount: cb === pph23Check && cb.checked });
            });
        });

        syncPpnLockAndValue();
        syncPphRowDisabledState();
        recalculateTotals();
    }

    // 6. Decision Bar approve proxy button + AJAX submission with seamless dynamic unlock
    const contextualApproveBtn = doc.getElementById('btn-verify-approve-ready-to-pay');
    const approveForm = doc.getElementById('form-approve-ready-to-pay');
    if (contextualApproveBtn && approveForm) {
        contextualApproveBtn.addEventListener('click', () => {
            if (contextualApproveBtn.disabled) return;
            if (typeof approveForm.requestSubmit === 'function') {
                approveForm.requestSubmit();
            } else {
                approveForm.submit();
            }
        });
    }

    const showInlineFormError = (form, message) => {
        const alertBox = form.querySelector('[data-fv-form-error]');
        if (!alertBox) return;
        const msgEl = alertBox.querySelector('[data-fv-form-error-text]') || alertBox;
        msgEl.textContent = message || '';
        alertBox.hidden = !message;
    };

    const handleAsyncVerificationSubmit = (form, submitBtn) => {
        if (!form || !submitBtn || isLocked) return;
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            showInlineFormError(form, '');

            if (!form.reportValidity()) {
                window.AdasiUnsaved?.setSubmitting?.(false);
                return;
            }

            const originalHtml = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            const labelSpan = submitBtn.querySelector('[data-fv-submit-label]');
            if (labelSpan) labelSpan.textContent = labels.savingText;

            try {
                const csrfToken = doc.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const formData = new FormData(form);
                const response = await win.fetch(form.action, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: formData,
                });

                const contentType = response.headers.get('content-type') || '';
                if (!contentType.includes('application/json')) {
                    form.submit();
                    return;
                }

                const data = await response.json();
                if (!response.ok || !data?.success) {
                    const firstValidationMsg = data?.errors
                        ? Object.values(data.errors).flat()[0]
                        : null;
                    const errMsg = firstValidationMsg || data?.message || 'Unable to save verification.';

                    showInlineFormError(form, errMsg);
                    win.AdasiToast?.error?.(errMsg);
                    announceLive(liveEl, errMsg);
                    window.AdasiUnsaved?.setSubmitting?.(false);

                    if (data?.errors && form === sectionAForm) {
                        Object.keys(data.errors).forEach((fieldKey) => {
                            const errInput = form.querySelector(`[name="${fieldKey}"]`);
                            const row = errInput?.closest('[data-fv-check-row]');
                            if (row) {
                                row.dataset.hasError = 'true';
                                syncCheckRowUi(row, { focusNote: true });
                            }
                        });
                    }
                    return;
                }

                if (typeof data.is_section_a_passed === 'boolean') {
                    sectionAPassed = data.is_section_a_passed;
                }
                if (typeof data.is_section_b_passed === 'boolean') {
                    sectionBPassed = data.is_section_b_passed;
                }

                syncWorkflowState();
                window.AdasiUnsaved?.setSubmitting?.(false);
                window.AdasiUnsaved?.markClean?.();

                win.AdasiToast?.success?.(data.message);
                announceLive(liveEl, data.message);

                if (data.section === 'A' && data.is_section_a_passed) {
                    const secB = container.querySelector('#section-b');
                    secB?.scrollIntoView?.({
                        behavior: prefersReducedMotion(win) ? 'auto' : 'smooth',
                        block: 'nearest',
                    });
                }
            } catch {
                window.AdasiUnsaved?.setSubmitting?.(false);
                form.submit();
            } finally {
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
            }
        });
    };

    handleAsyncVerificationSubmit(sectionAForm, container.querySelector('#btn-submit-section-a'));
    handleAsyncVerificationSubmit(sectionBForm, container.querySelector('#btn-submit-section-b'));

    syncWorkflowState();
}

export function bootFinanceInvoiceVerification(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    scope.querySelectorAll('[data-finance-invoice-verification]').forEach((container) => {
        initWorkspaceContainer(container);
    });
}

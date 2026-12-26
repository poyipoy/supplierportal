/**
 * ADASI Unified Alert & Notification Wrapper
 *
 * Uses native HTML <dialog>.showModal() with Infor/ERP unified window styling.
 * Toasts and passive notifications route to the ADASI Toast Center.
 */
(function () {
    'use strict';

    const SVG_NS = 'http://www.w3.org/2000/svg';
    const ICON_PATHS = {
        success: [
            ['circle', { cx: '12', cy: '12', r: '10' }],
            ['path', { d: 'm9 12 2 2 4-4' }],
        ],
        error: [
            ['circle', { cx: '12', cy: '12', r: '10' }],
            ['path', { d: 'm15 9-6 6' }],
            ['path', { d: 'm9 9 6 6' }],
        ],
        warning: [
            ['path', { d: 'm21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z' }],
            ['path', { d: 'M12 9v4' }],
            ['path', { d: 'M12 17h.01' }],
        ],
        info: [
            ['circle', { cx: '12', cy: '12', r: '10' }],
            ['path', { d: 'M12 16v-4' }],
            ['path', { d: 'M12 8h.01' }],
        ],
        question: [
            ['circle', { cx: '12', cy: '12', r: '10' }],
            ['path', { d: 'M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3' }],
            ['path', { d: 'M12 17h.01' }],
        ],
        prompt: [
            ['path', { d: 'M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7' }],
            ['path', { d: 'M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z' }],
        ],
        close: [
            ['path', { d: 'M18 6 6 18' }],
            ['path', { d: 'm6 6 12 12' }],
        ],
    };

    const SAFE_INPUT_ATTRS = new Set([
        'autocomplete',
        'inputmode',
        'maxlength',
        'minlength',
        'max',
        'min',
        'step',
        'pattern',
        'rows',
        'cols',
        'spellcheck',
    ]);

    let dialogSeq = 0;
    let activeDialog = null;

    const t = (key, replacements, fallback) => {
        if (window.AdasiI18n && typeof window.AdasiI18n.t === 'function') {
            const translated = window.AdasiI18n.t(key, replacements);
            if (translated && translated !== key) {
                return translated;
            }
        }
        return fallback !== undefined ? fallback : key;
    };

    const asOptions = (input) => {
        if (typeof input === 'string') return { text: input };
        if (input && typeof input === 'object') return input;
        return {};
    };

    const isSafeUrl = (rawValue) => {
        const normalized = String(rawValue ?? '')
            .replace(/[\u0000-\u001f\u007f]+/g, '')
            .trim();
        if (normalized === '' || normalized.startsWith('#')) return true;
        if (normalized.startsWith('//')) return false;
        if (normalized.startsWith('/')) return true;
        if (/^(https?|mailto|tel):/i.test(normalized)) return true;
        const firstDelim = normalized.search(/[/?#]/);
        const colonIdx = normalized.indexOf(':');
        return colonIdx === -1 || (firstDelim !== -1 && colonIdx > firstDelim);
    };

    const sanitizeAlertHtml = (rawHtml) => {
        if (typeof DOMParser === 'undefined') {
            return null;
        }
        const doc = new DOMParser().parseFromString(String(rawHtml), 'text/html');
        doc.querySelectorAll('script, iframe, object, embed, style, link, meta, base, form, svg, math, template').forEach((node) => node.remove());
        doc.querySelectorAll('*').forEach((el) => {
            for (const attr of Array.from(el.attributes)) {
                const name = attr.name.toLowerCase();
                if (name.startsWith('on') || name === 'srcdoc' || name === 'formaction') {
                    el.removeAttribute(attr.name);
                    continue;
                }
                if (name === 'href' || name === 'src' || name === 'xlink:href' || name === 'action') {
                    if (!isSafeUrl(attr.value)) {
                        el.removeAttribute(attr.name);
                    }
                }
            }
        });
        return doc.body.innerHTML;
    };

    const asText = (value, fallback = '') => (value === undefined || value === null ? fallback : String(value));

    const normalizeTone = (value, fallback = 'info') => {
        const tone = String(value || fallback).toLowerCase();
        if (tone === 'danger') return 'error';
        if (['success', 'error', 'warning', 'info', 'question', 'prompt'].includes(tone)) return tone;
        return fallback;
    };

    const normalizeConfirmTone = (options, fallback = 'primary') => {
        const candidate = options.confirmTone || options.confirmVariant || fallback;
        const normalized = String(candidate).toLowerCase();
        if (['primary', 'danger', 'success', 'secondary'].includes(normalized)) return normalized;
        return fallback;
    };

    const defaultWindowTitle = (kind) => {
        switch (kind) {
            case 'confirm':
            case 'question':
                return t('js.actions.confirmation', undefined, 'Confirmation');
            case 'warning':
                return t('js.alert.warning', undefined, 'Warning');
            case 'error':
                return t('js.alert.error', undefined, 'Error');
            case 'success':
                return t('js.toast.success', undefined, 'Success');
            case 'prompt':
                return t('js.actions.input', undefined, 'Input');
            default:
                return t('js.alert.info', undefined, 'Information');
        }
    };

    const buildLucideSvg = (name, size) => {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('width', String(size));
        svg.setAttribute('height', String(size));
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');

        const shapes = ICON_PATHS[name] || ICON_PATHS.info;
        for (const [tag, attrs] of shapes) {
            const node = document.createElementNS(SVG_NS, tag);
            for (const [attr, val] of Object.entries(attrs)) {
                node.setAttribute(attr, val);
            }
            svg.appendChild(node);
        }
        return svg;
    };

    const isDialogOpen = (dialog) => Boolean(dialog && (dialog.open || dialog.hasAttribute('open')));

    const mountRoot = () => document.body || document.documentElement;

    const showValidationMessage = (message) => {
        if (!activeDialog || !activeDialog.validationEl) return;
        const text = asText(message).trim();
        activeDialog.validationEl.textContent = text;
        if (activeDialog.inputEl) {
            if (text !== '') {
                activeDialog.inputEl.setAttribute('aria-invalid', 'true');
            } else {
                activeDialog.inputEl.removeAttribute('aria-invalid');
            }
        }
    };

    const resetValidationMessage = () => {
        showValidationMessage('');
    };

    const isDomDialogReady = () => (
        typeof document !== 'undefined'
        && typeof document.createElement === 'function'
        && Boolean(document.body || document.documentElement)
    );

    const fallbackTitleFor = (mode, tone, explicitTitle) => {
        if (asText(explicitTitle).trim() !== '') return asText(explicitTitle).trim();
        if (mode === 'confirm') return t('js.actions.confirmation', undefined, 'Confirmation');
        if (mode === 'prompt') return t('js.actions.input', undefined, 'Input');
        const map = {
            success: ['js.toast.completed', 'Operation completed'],
            error: ['js.toast.failed', 'Action could not be completed'],
            warning: ['js.toast.attention', 'Attention required'],
            info: ['js.toast.update', 'Update'],
        };
        const [key, fb] = map[tone] || map.info;
        return t(key, undefined, fb);
    };

    const runWindowFallback = (config) => {
        const heading = fallbackTitleFor(config.mode, config.tone, config.title);
        const text = asText(config.text);
        if (config.mode === 'confirm') {
            const confirmed = typeof window.confirm === 'function'
                ? window.confirm(`${heading}\n\n${text}`)
                : false;
            return Promise.resolve({ isConfirmed: Boolean(confirmed), isDismissed: !confirmed, dismiss: confirmed ? undefined : 'cancel' });
        }
        if (config.mode === 'prompt') {
            const initial = asText(config.defaultValue !== undefined ? config.defaultValue : (config.value !== undefined ? config.value : config.initialValue), '');
            const value = typeof window.prompt === 'function'
                ? window.prompt(heading, initial)
                : null;
            return Promise.resolve({
                isConfirmed: value !== null,
                isDismissed: value === null,
                dismiss: value === null ? 'cancel' : undefined,
                value,
            });
        }
        if (typeof window.alert === 'function') {
            window.alert(`${heading}\n\n${text}`);
        }
        return Promise.resolve({ isConfirmed: true, isDismissed: false });
    };

    const openNativeDialog = (config) => {
        if (!isDomDialogReady()) {
            return runWindowFallback(config);
        }

        if (activeDialog) {
            activeDialog.replace();
        }

        const seq = ++dialogSeq;
        const idPrefix = `adasi-alert-${seq}`;
        const tone = normalizeTone(config.tone, config.mode === 'prompt' ? 'prompt' : 'info');
        const headerLabel = asText(config.windowTitle, defaultWindowTitle(config.headerKind || tone));

        const dialog = document.createElement('dialog');
        dialog.className = 'ui-native-dialog ui-infor-dialog adasi-alert-dialog';
        dialog.setAttribute('data-adasi-alert-dialog', '');
        dialog.setAttribute('data-adasi-alert-tone', tone);
        dialog.setAttribute('data-adasi-alert-mode', config.mode || 'alert');

        const allowOutsideClick = Boolean(config.allowOutsideClick);
        const allowEscapeKey = config.allowEscapeKey !== false;
        const closedByValue = allowOutsideClick ? 'any' : (allowEscapeKey ? 'closerequest' : 'none');
        dialog.setAttribute('closedby', closedByValue);

        const frame = document.createElement('div');
        frame.className = 'modal-dialog adasi-alert-dialog__frame';

        const panel = document.createElement('div');
        panel.className = 'modal-content adasi-alert-dialog__panel';

        const headingText = asText(config.title).trim();
        const bodyText = asText(config.text).trim();
        const rawHtml = typeof config.html === 'string' && config.html.trim() !== '' ? config.html : '';

        const header = document.createElement('div');
        header.className = 'modal-header adasi-alert-header';

        const headerTitle = document.createElement(headingText !== '' ? 'span' : 'h2');
        headerTitle.className = 'modal-title adasi-alert-header-title';
        headerTitle.id = `${idPrefix}-header`;
        headerTitle.textContent = headerLabel;

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'adasi-alert-close';
        closeBtn.setAttribute('aria-label', t('js.loader.dismiss', undefined, 'Close'));
        closeBtn.appendChild(buildLucideSvg('close', 16));

        header.appendChild(headerTitle);
        header.appendChild(closeBtn);

        const body = document.createElement('div');
        body.className = 'modal-body adasi-alert-body';

        const iconBox = document.createElement('span');
        iconBox.className = 'adasi-alert-icon-box';
        iconBox.setAttribute('aria-hidden', 'true');
        iconBox.appendChild(buildLucideSvg(tone, 18));

        const content = document.createElement('div');
        content.className = 'adasi-alert-content';

        let labelledById = `${idPrefix}-header`;
        const describedByIds = [];

        if (headingText !== '') {
            const titleEl = document.createElement('h2');
            titleEl.className = 'adasi-alert-title';
            titleEl.id = `${idPrefix}-title`;
            titleEl.textContent = headingText;
            content.appendChild(titleEl);
            labelledById = titleEl.id;
        }

        if (bodyText !== '') {
            const textEl = document.createElement('p');
            textEl.className = 'adasi-alert-text';
            textEl.id = `${idPrefix}-text`;
            textEl.textContent = bodyText;
            content.appendChild(textEl);
            describedByIds.push(textEl.id);
        }

        if (rawHtml !== '') {
            const htmlContainer = document.createElement('div');
            htmlContainer.className = 'adasi-alert-html';
            htmlContainer.id = `${idPrefix}-html`;
            const sanitizedHtml = sanitizeAlertHtml(rawHtml);
            if (sanitizedHtml === null) {
                htmlContainer.textContent = asText(rawHtml);
            } else {
                htmlContainer.innerHTML = sanitizedHtml;
            }
            content.appendChild(htmlContainer);
            describedByIds.push(htmlContainer.id);
        }

        let inputEl = null;
        if (config.mode === 'prompt') {
            const inputGroup = document.createElement('div');
            inputGroup.className = 'adasi-alert-input-group';
            const inputId = `${idPrefix}-input`;
            const labelText = asText(config.inputLabel).trim();

            if (labelText !== '') {
                const labelEl = document.createElement('label');
                labelEl.className = 'adasi-alert-input-label';
                labelEl.setAttribute('for', inputId);
                labelEl.textContent = labelText;
                inputGroup.appendChild(labelEl);
            }

            const isTextarea = String(config.inputType || 'text').toLowerCase() === 'textarea';
            inputEl = document.createElement(isTextarea ? 'textarea' : 'input');
            inputEl.className = 'adasi-alert-input';
            inputEl.id = inputId;
            if (labelText === '') {
                inputEl.setAttribute('aria-label', headingText || headerLabel);
            }
            if (!isTextarea) {
                inputEl.type = asText(config.inputType, 'text');
            }
            if (asText(config.placeholder) !== '') {
                inputEl.placeholder = asText(config.placeholder);
            }
            const initialValue = config.defaultValue !== undefined
                ? config.defaultValue
                : (config.value !== undefined ? config.value : config.initialValue);
            if (initialValue !== undefined && initialValue !== null) {
                inputEl.value = asText(initialValue);
            }
            if (config.maxLength) {
                inputEl.maxLength = Number(config.maxLength);
            }
            if (config.required) {
                inputEl.required = true;
            }
            if (config.inputAttributes && typeof config.inputAttributes === 'object') {
                for (const [attr, val] of Object.entries(config.inputAttributes)) {
                    if (SAFE_INPUT_ATTRS.has(String(attr).toLowerCase()) && val !== undefined && val !== null) {
                        inputEl.setAttribute(String(attr), String(val));
                    }
                }
            }

            inputGroup.appendChild(inputEl);
            content.appendChild(inputGroup);
        }

        const validationEl = document.createElement('div');
        validationEl.className = 'adasi-alert-validation';
        validationEl.id = `${idPrefix}-validation`;
        validationEl.setAttribute('aria-live', 'polite');
        validationEl.setAttribute('aria-atomic', 'true');
        content.appendChild(validationEl);

        if (inputEl) {
            const described = [...describedByIds, validationEl.id].join(' ');
            if (described) inputEl.setAttribute('aria-describedby', described);
        }

        body.appendChild(iconBox);
        body.appendChild(content);

        const actions = document.createElement('div');
        actions.className = 'modal-footer adasi-alert-actions';

        let cancelBtn = null;
        if (config.showCancel) {
            cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'adasi-alert-btn adasi-alert-btn--cancel';
            cancelBtn.textContent = asText(config.cancelText, t('js.actions.cancel', undefined, 'Cancel'));
            actions.appendChild(cancelBtn);
        }

        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = `adasi-alert-btn adasi-alert-btn--${config.confirmTone || 'primary'}`;
        const confirmLabelEl = document.createElement('span');
        confirmLabelEl.textContent = asText(config.confirmText, t('js.actions.ok', undefined, 'OK'));
        confirmBtn.appendChild(confirmLabelEl);
        actions.appendChild(confirmBtn);

        if (inputEl) {
            inputEl.autofocus = true;
        } else if (cancelBtn && config.focusCancel) {
            cancelBtn.autofocus = true;
        } else {
            confirmBtn.autofocus = true;
        }

        dialog.setAttribute('aria-labelledby', labelledById);
        if (describedByIds.length > 0) {
            dialog.setAttribute('aria-describedby', describedByIds.join(' '));
        }

        panel.appendChild(header);
        panel.appendChild(body);
        panel.appendChild(actions);
        frame.appendChild(panel);
        dialog.appendChild(frame);

        let settled = false;
        let isLoading = false;
        let spinnerEl = null;

        const setLoading = (busy) => {
            isLoading = Boolean(busy);
            confirmBtn.disabled = isLoading;
            if (cancelBtn) cancelBtn.disabled = isLoading;
            closeBtn.disabled = isLoading;
            if (inputEl) inputEl.disabled = isLoading;

            if (isLoading) {
                confirmBtn.classList.add('is-loading');
                confirmBtn.setAttribute('aria-busy', 'true');
                if (!spinnerEl) {
                    spinnerEl = document.createElement('span');
                    spinnerEl.className = 'adasi-alert-spinner';
                    spinnerEl.setAttribute('aria-hidden', 'true');
                }
                if (!spinnerEl.parentNode) {
                    confirmBtn.insertBefore(spinnerEl, confirmLabelEl);
                }
            } else {
                confirmBtn.classList.remove('is-loading');
                confirmBtn.removeAttribute('aria-busy');
                if (spinnerEl && spinnerEl.parentNode) {
                    spinnerEl.parentNode.removeChild(spinnerEl);
                }
            }
        };

        return new Promise((resolve) => {
            const cleanup = () => {
                if (activeDialog && activeDialog.dialog === dialog) {
                    activeDialog = null;
                }
                if (dialog.parentNode) {
                    dialog.parentNode.removeChild(dialog);
                }
            };

            const finish = (outcome, { skipDialogClose = false } = {}) => {
                if (settled) return;
                settled = true;
                if (!skipDialogClose && isDialogOpen(dialog)) {
                    if (typeof dialog.close === 'function') {
                        dialog.close();
                    } else {
                        dialog.removeAttribute('open');
                    }
                }
                if ('returnValue' in dialog) {
                    dialog.returnValue = '';
                }
                cleanup();
                resolve(outcome);
            };

            const state = {
                dialog,
                panel,
                inputEl,
                validationEl,
                replace: () => finish({ isConfirmed: false, isDismissed: true }),
            };

            activeDialog = state;

            const dismissWith = (reason) => {
                if (isLoading) return;
                finish({ isConfirmed: false, isDismissed: true, dismiss: reason });
            };

            const handleConfirm = async () => {
                if (isLoading || settled) return;
                resetValidationMessage();

                let value;
                if (inputEl) {
                    value = String(inputEl.value ?? '').trim();
                    if (config.required && !value) {
                        showValidationMessage(asText(config.requiredMessage, t('js.validation.required', undefined, 'Complete this field.')));
                        inputEl.focus?.();
                        return;
                    }
                    if (typeof config.validate === 'function') {
                        const validationError = config.validate(value);
                        if (validationError) {
                            showValidationMessage(validationError);
                            inputEl.focus?.();
                            return;
                        }
                    }
                }

                if (typeof config.preConfirm === 'function') {
                    setLoading(true);
                    try {
                        const preResult = await config.preConfirm(inputEl ? value : undefined);
                        if (settled) return;
                        setLoading(false);
                        finish({
                            isConfirmed: true,
                            isDismissed: false,
                            value: preResult !== undefined ? preResult : value,
                        });
                    } catch (error) {
                        if (settled) return;
                        setLoading(false);
                        const errMessage = (error && typeof error.message === 'string' && error.message.trim() !== '')
                            ? error.message
                            : t('js.actions.failed', undefined, 'Request failed.');
                        showValidationMessage(errMessage);
                        confirmBtn.focus?.();
                    }
                    return;
                }

                const result = { isConfirmed: true, isDismissed: false };
                if (inputEl) {
                    result.value = value;
                }
                finish(result);
            };

            closeBtn.addEventListener('click', () => dismissWith('close'));
            if (cancelBtn) {
                cancelBtn.addEventListener('click', () => dismissWith('cancel'));
            }
            confirmBtn.addEventListener('click', () => {
                void handleConfirm();
            });

            if (inputEl) {
                inputEl.addEventListener('input', () => resetValidationMessage());
                inputEl.addEventListener('keydown', (event) => {
                    const isTextarea = inputEl.tagName === 'TEXTAREA';
                    if (event.key === 'Enter' && (!isTextarea || event.ctrlKey || event.metaKey)) {
                        event.preventDefault();
                        void handleConfirm();
                    }
                });
            }

            dialog.addEventListener('cancel', (event) => {
                if (isLoading || !allowEscapeKey) {
                    event.preventDefault();
                    return;
                }
                event.preventDefault();
                dismissWith('esc');
            });

            dialog.addEventListener('close', () => {
                if ('returnValue' in dialog) {
                    dialog.returnValue = '';
                }
                if (!settled) {
                    finish({ isConfirmed: false, isDismissed: true, dismiss: 'close' }, { skipDialogClose: true });
                }
            });

            dialog.addEventListener('click', (event) => {
                if (!allowOutsideClick || isLoading || event.target !== dialog) return;
                const box = typeof panel.getBoundingClientRect === 'function' ? panel.getBoundingClientRect() : null;
                if (box && box.width > 0 && box.height > 0 && (event.clientX !== 0 || event.clientY !== 0)) {
                    const insidePanel = event.clientX >= box.left
                        && event.clientX <= box.right
                        && event.clientY >= box.top
                        && event.clientY <= box.bottom;
                    if (insidePanel) return;
                }
                dismissWith('backdrop');
            });

            mountRoot().appendChild(dialog);
            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            } else {
                dialog.setAttribute('open', '');
            }

            if (typeof config.didOpen === 'function') {
                config.didOpen(panel, dialog);
            }

            const focusTarget = inputEl || (cancelBtn && config.focusCancel ? cancelBtn : confirmBtn);
            focusTarget?.focus?.();
        });
    };

    const confirm = (rawOptions = {}, danger = false) => {
        const options = asOptions(rawOptions);
        const confirmTone = danger ? 'danger' : normalizeConfirmTone(options, 'primary');
        const isDangerTone = danger || confirmTone === 'danger';

        return openNativeDialog({
            mode: 'confirm',
            headerKind: 'confirm',
            tone: isDangerTone ? 'warning' : normalizeTone(options.type, 'question'),
            windowTitle: options.windowTitle,
            title: asText(options.title, t('js.actions.confirmation', undefined, 'Confirmation')),
            text: asText(options.text),
            html: options.html,
            showCancel: true,
            confirmText: asText(options.confirmText, t('js.actions.continue', undefined, 'Yes, Continue')),
            cancelText: asText(options.cancelText, t('js.actions.cancel', undefined, 'Cancel')),
            confirmTone,
            focusCancel: options.focusCancel !== undefined ? Boolean(options.focusCancel) : isDangerTone,
            allowOutsideClick: false,
            allowEscapeKey: options.allowEscapeKey !== false,
            preConfirm: options.preConfirm,
            didOpen: options.didOpen,
        });
    };

    const prompt = (rawOptions = {}) => {
        const options = asOptions(rawOptions);

        return openNativeDialog({
            mode: 'prompt',
            headerKind: 'prompt',
            tone: 'prompt',
            windowTitle: options.windowTitle,
            title: asText(options.title, t('js.actions.input', undefined, 'Input')),
            text: asText(options.text),
            html: options.html,
            inputLabel: options.inputLabel,
            inputType: options.inputType,
            placeholder: options.placeholder,
            defaultValue: options.defaultValue,
            value: options.value,
            initialValue: options.initialValue,
            maxLength: options.maxLength,
            required: Boolean(options.required),
            requiredMessage: options.requiredMessage,
            inputAttributes: options.inputAttributes,
            validate: options.validate,
            showCancel: true,
            confirmText: asText(options.confirmText, t('js.actions.submit', undefined, 'Submit')),
            cancelText: asText(options.cancelText, t('js.actions.cancel', undefined, 'Cancel')),
            confirmTone: normalizeConfirmTone(options, 'primary'),
            focusCancel: false,
            allowOutsideClick: false,
            allowEscapeKey: options.allowEscapeKey !== false,
            preConfirm: options.preConfirm,
            didOpen: options.didOpen,
        });
    };

    const showAlert = (type, rawOptions = {}) => {
        const options = asOptions(rawOptions);
        const normalizedType = normalizeTone(type, 'info');

        return openNativeDialog({
            mode: 'alert',
            headerKind: normalizedType,
            tone: normalizedType,
            windowTitle: options.windowTitle,
            title: asText(options.title),
            text: asText(options.text),
            html: options.html,
            showCancel: false,
            confirmText: asText(options.confirmText, t('js.actions.ok', undefined, 'OK')),
            confirmTone: normalizeConfirmTone(options, normalizedType === 'error' ? 'danger' : 'primary'),
            focusCancel: false,
            allowOutsideClick: options.allowOutsideClick !== false,
            allowEscapeKey: options.allowEscapeKey !== false,
            didOpen: options.didOpen,
        });
    };

    const toast = (rawOptions = {}) => {
        const options = asOptions(rawOptions);
        const type = asText(options.type, 'info');
        const payload = {
            ...options,
            type,
            title: options.title,
            message: options.message !== undefined ? options.message : (options.text || ''),
            autoClose: options.duration !== undefined ? options.duration : options.autoClose,
        };

        if (window.AdasiToast) {
            if (typeof window.AdasiToast.show === 'function') {
                return window.AdasiToast.show(payload);
            }
        }

        window.__adasiToastQueue = window.__adasiToastQueue || [];
        window.__adasiToastQueue.push(payload);
        return null;
    };

    const AdasiAlert = {
        confirm: (options) => confirm(options, false),
        confirmDanger: (options) => confirm(options, true),
        prompt: prompt,
        alert: (options) => {
            const parsed = asOptions(options);
            return showAlert(parsed.tone || parsed.type || 'info', parsed);
        },
        success: (options) => showAlert('success', options),
        error: (options) => showAlert('error', options),
        warning: (options) => showAlert('warning', options),
        info: (options) => showAlert('info', options),
        toast,
        notification: (options) => toast({
            ...asOptions(options),
            type: asText(asOptions(options).type, 'info'),
            duration: asOptions(options).duration || 5000,
        }),
        showValidationMessage,
        resetValidationMessage,
    };

    window.AdasiAlert = Object.freeze(AdasiAlert);

    document.addEventListener('DOMContentLoaded', () => {
        const flashes = document.querySelectorAll('[data-adasi-flash]');
        flashes.forEach((el) => {
            const type = el.getAttribute('data-type') || 'info';
            const title = el.getAttribute('data-title') || '';
            const message = el.getAttribute('data-message') || '';
            const durationAttr = el.getAttribute('data-duration');
            const duration = durationAttr !== null && durationAttr !== '' ? Number(durationAttr) : undefined;
            if (message || title) {
                toast({ type, title, message, duration });
            }
            el.remove();
        });
    });
})();

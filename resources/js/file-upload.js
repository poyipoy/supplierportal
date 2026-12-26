import { t } from './i18n.js';
import { readAlpineConfig, evaluateAlpineBooleanPath } from './alpine/config-reader.js';
/**
 * ADASI Portal Supplier - File Upload Dropzone & Preview Component for Alpine.js
 * Supports both Single File and Multi-File / Bulk Upload with DataTransfer sync.
 */

let dropGuard = null;

const carriesFiles = event => Array.from(event?.dataTransfer?.types || []).includes('Files');

/**
 * A file dropped outside every dropzone would make the browser open it and leave the page,
 * taking typed values and selected files with it. Only drags that carry files are touched,
 * so element drag-and-drop (dashboard editor, column designer) keeps working.
 */
export function installDocumentDropGuard(message = '', doc = (typeof document !== 'undefined' ? document : null)) {
    if (!doc) return null;
    if (dropGuard && dropGuard.doc === doc) {
        if (message) dropGuard.message = message;
        return dropGuard;
    }
    dropGuard = { doc, message };
    const isNativeFileInput = event => Boolean(event.target?.matches?.('input[type="file"]'));
    doc.addEventListener('dragover', (event) => {
        if (event.defaultPrevented || !carriesFiles(event) || isNativeFileInput(event)) return;
        event.preventDefault();
    });
    doc.addEventListener('drop', (event) => {
        if (event.defaultPrevented || !carriesFiles(event) || isNativeFileInput(event)) return;
        event.preventDefault();
        const view = doc.defaultView;
        if (dropGuard.message) view?.AdasiToast?.warning?.(dropGuard.message);
    });
    return dropGuard;
}

export function adasiFileUploadComponent(paramA = undefined, paramB = false, paramC = {}) {
    const hasFactoryConfig = paramA !== undefined && paramA !== '';
    let isMultiple = false;
    let maxFiles = 5;
    let maxSizeMb = 5;
    let initialExisting = [];
    const options = (typeof paramA === 'object' && paramA !== null && !Array.isArray(paramA))
        ? paramA : ((typeof paramC === 'object' && paramC !== null) ? paramC : {});
    let allowedExtensions = Array.isArray(options.allowedExtensions)
        ? options.allowedExtensions.map(extension => String(extension).replace(/^\./, '').toLowerCase()) : [];
    // Page-scoped copy passed from Blade (keeps the global JS dictionary under its size budget).
    let messages = (typeof options.messages === 'object' && options.messages !== null) ? options.messages : {};
    // Types with their own limit, e.g. { csv: 25 }; every other type uses maxSizeMb.
    let sizeLimits = new Map(Object.entries(options.maxSizeMbByExtension ?? {}).map(([extension, size]) => [extension.toLowerCase(), Number(size)]));
    const limitFor = file => sizeLimits.get(String(file.name).split('.').pop().toLowerCase()) || maxSizeMb;
    // Row variant: a removed stored file stays listed as excluded so the removal can be undone.
    let undoableRemoval = Boolean(options.undoableRemoval);
    let baseDescriptionIds = String(options.baseDescriptionIds ?? '');
    let descriptionIdsWithError = String(options.descriptionIdsWithError ?? '');
    let showCount = Boolean(options.showCount);
    const previewUrls = new Map();
    // Component root, captured in init(): magics resolved from a removed list item no longer reach it.
    let rootElement = null;
    const fill = (template, values) => String(template || '')
        .replace(/:(\w+)/g, (match, key) => (key in values ? String(values[key]) : match));

    if (typeof paramA === 'object' && paramA !== null && !Array.isArray(paramA)) {
        // Modern object signature: { multiple: bool, maxFiles: int, maxSizeMb: int, existingFiles: array }
        isMultiple = Boolean(paramA.multiple);
        maxFiles = Number(paramA.maxFiles) || 5;
        maxSizeMb = Number(paramA.maxSizeMb) || 5;
        if (Array.isArray(paramA.existingFiles)) {
            initialExisting = paramA.existingFiles.map((f, i) => ({
                id: f.id ?? null,
                name: f.name || f.filename || t('js.upload.file', { number: i + 1 }),
                size: f.size || '',
                url: f.url || null,
            }));
        }
    } else {
        // Legacy signature: (initialName = '', isExisting = false, options = {})
        const initialName = String(paramA || '');
        const isExisting = Boolean(paramB);
        const options = (typeof paramC === 'object' && paramC !== null) ? paramC : {};
        isMultiple = Boolean(options.multiple);
        maxFiles = Number(options.maxFiles) || 5;
        maxSizeMb = Number(options.maxSizeMb) || 5;

        if (Array.isArray(options.existingFiles)) {
            initialExisting = options.existingFiles.map((f, i) => ({
                id: f.id ?? null,
                name: f.name || f.filename || t('js.upload.file', { number: i + 1 }),
                size: f.size || '',
                url: f.url || null,
            }));
        } else if (initialName) {
            initialExisting = [{
                id: options.id ?? null,
                name: initialName,
                size: options.size || '',
                url: options.url || null,
            }];
        }
    }

    initialExisting = initialExisting.map(file => ({ ...file, excluded: false }));

    const revokePreview = (file) => {
        const url = previewUrls.get(file);
        if (url && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
            URL.revokeObjectURL(url);
        }
        previewUrls.delete(file);
    };
    const revokeAllPreviews = () => Array.from(previewUrls.keys()).forEach(revokePreview);

    return {
        isMultiple,
        maxFiles,
        maxSizeMb,
        showCount,
        baseDescriptionIds,
        descriptionIdsWithError,
        existingFiles: initialExisting,
        stagedFiles: [],
        isDragging: false,
        dragDepth: 0,
        clientError: '',
        serverError: String(options.serverError || ''),
        requiredWhenPath: String(options.requiredWhenPath ?? ''),
        requiredDefault: Boolean(options.requiredDefault),
        _syncing: false,

        applyConfig(cfg = {}) {
            if (!cfg || typeof cfg !== 'object') return;
            this.isMultiple = Boolean(cfg.multiple);
            this.maxFiles = Number(cfg.maxFiles) || 5;
            this.maxSizeMb = Number(cfg.maxSizeMb) || 5;
            this.showCount = Boolean(cfg.showCount);
            this.baseDescriptionIds = String(cfg.baseDescriptionIds ?? '');
            this.descriptionIdsWithError = String(cfg.descriptionIdsWithError ?? '');
            this.serverError = String(cfg.serverError || '');
            this.requiredWhenPath = String(cfg.requiredWhenPath ?? '');
            this.requiredDefault = Boolean(cfg.requiredDefault);
            allowedExtensions = Array.isArray(cfg.allowedExtensions)
                ? cfg.allowedExtensions.map(extension => String(extension).replace(/^\./, '').toLowerCase())
                : [];
            messages = (typeof cfg.messages === 'object' && cfg.messages !== null) ? cfg.messages : {};
            sizeLimits = new Map(Object.entries(cfg.maxSizeMbByExtension ?? {}).map(([extension, size]) => [extension.toLowerCase(), Number(size)]));
            undoableRemoval = Boolean(cfg.undoableRemoval);
            if (Array.isArray(cfg.existingFiles)) {
                this.existingFiles = cfg.existingFiles.map((f, i) => ({
                    id: f.id ?? null,
                    name: f.name || f.filename || t('js.upload.file', { number: i + 1 }),
                    size: f.size || '',
                    url: f.url || null,
                    excluded: false,
                }));
            }
        },

        get hasError() {
            return Boolean(this.clientError || this.serverError);
        },

        get errorText() {
            return this.clientError || this.serverError;
        },

        get ariaInvalidAttr() {
            return this.hasError ? 'true' : 'false';
        },

        get ariaDescribedByAttr() {
            return this.hasError ? this.descriptionIdsWithError : this.baseDescriptionIds;
        },

        get triggerBtnShow() {
            return this.isMultiple ? this.canAddMore : true;
        },

        get noExistingFiles() {
            return this.existingFiles.length === 0;
        },

        get noIncludedExisting() {
            return this.includedExistingCount === 0;
        },

        get isRequiredWhenActive() {
            if (!this.requiredWhenPath) {
                return this.requiredDefault;
            }
            return evaluateAlpineBooleanPath(rootElement || this.$el, this.requiredWhenPath, this.requiredDefault);
        },

        get isRequiredWhenInactive() {
            return !this.isRequiredWhenActive;
        },

        get requiredWhenInputRequired() {
            return this.isRequiredWhenActive && this.noExistingFiles;
        },

        get requiredWhenAriaRequired() {
            return this.isRequiredWhenActive ? 'true' : 'false';
        },

        get badgeStatusText() {
            return this.isExisting ? String(messages.saved || '') : String(messages.ready || '');
        },

        get inforBoxClass() {
            return { 'is-invalid': this.hasError, 'is-dragging': this.isDragging };
        },

        get rowBoxClass() {
            return { 'is-dragging': this.isDragging, 'is-invalid': this.hasError };
        },

        get cardBoxClass() {
            return { 'tw:border-error tw:bg-error-container/10': this.hasError };
        },

        get dropzoneClass() {
            return {
                'tw:border-primary tw:bg-primary-container/20': this.isDragging,
                'tw:border-error tw:bg-error-container/20': this.hasError,
            };
        },

        get draggingPrimaryClass() {
            return { 'tw:border-primary tw:bg-primary/10': this.isDragging };
        },

        get rowStatusCompleteClass() {
            return { 'is-complete': this.totalFilesCount > 0 };
        },

        get hasTotalFiles() {
            return this.totalFilesCount > 0;
        },

        keptKey(file) {
            return `kept-${file.id || file.name}`;
        },

        isKept(file) {
            return Boolean(file.id && !file.excluded);
        },

        isFileIncluded(file) {
            return !file?.excluded;
        },

        existingRowKey(file, idx) {
            return `row-saved-${file.id || file.name}-${idx}`;
        },

        stagedRowKey(file, idx) {
            return `row-new-${file.name}-${file.size}-${idx}`;
        },

        inforExistKey(idx) {
            return `infor-exist-${idx}`;
        },

        inforStagedKey(idx) {
            return `infor-staged-${idx}`;
        },

        existKey(idx) {
            return `exist-${idx}`;
        },

        stagedKey(idx) {
            return `staged-${idx}`;
        },

        existingRowClass(file) {
            return { 'is-excluded': Boolean(file.excluded) };
        },

        existingMetaText(file) {
            return file.excluded ? String(messages.excludedNote || '') : String(messages.saved || '');
        },

        canViewExisting(file) {
            return Boolean(file.url && !file.excluded);
        },

        fileSizeFormatted(file) {
            return this.formatBytes(file?.size);
        },

        viewNamedLabel(file) {
            return fill(messages.viewNamed, { name: file?.name || '' });
        },

        excludeNamedLabel(file) {
            return fill(messages.excludeNamed, { name: file?.name || '' });
        },

        restoreNamedLabel(file) {
            return fill(messages.restoreNamed, { name: file?.name || '' });
        },

        removeNamedLabel(file) {
            return fill(messages.removeNamed, { name: file?.name || '' });
        },

        removeSavedNamedLabel(file) {
            return fill(messages.removeSavedNamed, { name: file?.name || '' });
        },

        cancelFileNamedLabel(file) {
            return fill(messages.cancelFileNamed, { name: file?.name || '' });
        },

        openPicker() {
            this.$refs?.fileInput?.click?.();
        },

        startDrag() {
            this.isDragging = true;
        },

        stopDrag() {
            this.isDragging = false;
        },

        onListDragOver(event) {
            if (this.canAddMore || !this.isMultiple) {
                event?.preventDefault?.();
                this.isDragging = true;
            }
        },

        onListDrop(event) {
            if (this.canAddMore || !this.isMultiple) {
                event?.preventDefault?.();
                this.handleDrop(event);
            }
        },

        onRemoveExistingAndFocus(idx, event) {
            const container = event?.currentTarget?.parentElement;
            this.removeExistingFile(idx);
            this.$nextTick?.(() => container?.querySelector?.('[data-file-restore]')?.focus?.());
        },

        onRestoreExistingAndFocus(idx, event) {
            const container = event?.currentTarget?.parentElement;
            const file = this.existingFiles[idx];
            this.restoreExistingFile(idx);
            this.$nextTick?.(() => {
                if (file && !file.excluded) {
                    container?.querySelector?.('[data-file-exclude]')?.focus?.();
                }
            });
        },

        onRemoveStagedAndFocus(idx) {
            this.removeStagedFile(idx);
            this.$nextTick?.(() => this.focusTrigger());
        },

        formatBytes(bytes) {
            if (!bytes || bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
        },

        get includedExistingCount() {
            return this.existingFiles.filter(file => !file.excluded).length;
        },

        get totalFilesCount() {
            return this.includedExistingCount + this.stagedFiles.length;
        },

        // Anything to list, including stored files excluded from this submission.
        get hasListedFiles() {
            return this.existingFiles.length + this.stagedFiles.length > 0;
        },

        get acceptsDrop() {
            return this.isMultiple ? this.canAddMore : true;
        },

        get rowStatus() {
            const count = this.totalFilesCount;
            if (count === 0) return String(messages.statusEmpty || '');
            return this.isMultiple
                ? fill(messages.statusCountOf, { count, max: this.maxFiles })
                : fill(messages.statusCount, { count });
        },

        // Row trigger: "Choose" when empty, "Add" for multi-file slots, "Replace" for single-file slots.
        get triggerText() {
            if (!this.hasFiles) return String(messages.chooseText || '');
            return String((this.isMultiple ? messages.addText : messages.replaceText) || '');
        },

        get triggerLabel() {
            if (!this.hasFiles) return String(messages.chooseLabel || '');
            return String((this.isMultiple ? messages.addLabel : messages.replaceLabel) || '');
        },

        message(key, values = {}) {
            return fill(messages[key], values);
        },

        get hasFiles() {
            return this.totalFilesCount > 0;
        },

        get hasNoFiles() {
            return !this.hasFiles;
        },

        get canAddMore() {
            return this.isMultiple ? (this.totalFilesCount < this.maxFiles) : (this.totalFilesCount === 0);
        },

        get cannotAddMore() {
            return !this.canAddMore;
        },

        // Legacy getters for backward compatibility
        get fileName() {
            if (this.stagedFiles.length > 0) return this.stagedFiles[0].name;
            if (this.existingFiles.length > 0) return this.existingFiles[0].name;
            return '';
        },

        get fileSize() {
            if (this.stagedFiles.length > 0) return this.formatBytes(this.stagedFiles[0].size);
            if (this.existingFiles.length > 0) return this.existingFiles[0].size || '';
            return '';
        },

        get hasFile() {
            return this.hasFiles;
        },

        get isExisting() {
            return this.stagedFiles.length === 0 && this.includedExistingCount > 0;
        },

        syncInputFiles() {
            const input = this.$refs.fileInput;
            if (!input) return;
            try {
                const dt = new DataTransfer();
                for (const file of this.stagedFiles) {
                    dt.items.add(file);
                }
                this._syncing = true;
                input.files = dt.files;
            } catch (err) {
                if (typeof window !== 'undefined') {
                    window.AdasiDebug?.warn('DataTransfer sync notice:', err);
                }
            } finally {
                this._syncing = false;
            }
            this.notifyFilesChanged();
        },

        notifyFilesChanged() {
            this.$dispatch?.('adasi:files-changed', {
                id: this.$refs.fileInput?.id,
                count: this.totalFilesCount,
            });
        },

        handleFiles(files) {
            if (!files || files.length === 0) return;
            this.clientError = '';
            this.serverError = '';
            const incoming = Array.from(files);

            const allowed = file => allowedExtensions.length === 0
                || (String(file.name).includes('.')
                    && allowedExtensions.includes(String(file.name).split('.').pop().toLowerCase()));
            const typeError = file => t('js.upload.extension', {
                name: file.name, formats: allowedExtensions.join(', ').toUpperCase(),
            });

            if (!this.isMultiple) {
                const file = incoming[0];
                if (!allowed(file)) {
                    this.syncInputFiles();
                    this.clientError = typeError(file);
                    return;
                }
                if (file.size > limitFor(file) * 1024 * 1024) {
                    this.clearAll();
                    this.clientError = t('js.upload.size', { limit: limitFor(file), size: this.formatBytes(file.size) });
                    return;
                }
                if (undoableRemoval) {
                    this.existingFiles.forEach((existing) => { existing.excluded = true; });
                } else {
                    this.existingFiles = [];
                }
                this.stagedFiles.forEach(revokePreview);
                this.stagedFiles = [file];
                this.syncInputFiles();
                return;
            }

            for (const file of incoming) {
                if (!allowed(file)) {
                    this.clientError = typeError(file);
                    continue;
                }
                if (this.totalFilesCount >= this.maxFiles) {
                    this.clientError = t('js.upload.limit', { count: this.maxFiles });
                    break;
                }
                if (file.size > limitFor(file) * 1024 * 1024) {
                    this.clientError = t('js.upload.skipped', { name: file.name, limit: limitFor(file), size: this.formatBytes(file.size) });
                    continue;
                }
                const duplicate = this.stagedFiles.some(f => f.name === file.name && f.size === file.size);
                if (duplicate) {
                    continue;
                }
                this.stagedFiles.push(file);
            }
            this.syncInputFiles();
        },

        handleDrop(event) {
            this.isDragging = false;
            this.dragDepth = 0;
            const files = event.dataTransfer ? event.dataTransfer.files : null;
            if (!this.canAddMore && this.isMultiple) {
                if (files && files.length > 0) {
                    this.clientError = t('js.upload.limit', { count: this.maxFiles });
                }
                return;
            }
            if (!files || files.length === 0) return;
            // A single-file slot never silently keeps one of several dropped files.
            if (!this.isMultiple && files.length > 1 && messages.singleOnly) {
                this.clientError = fill(messages.singleOnly, { count: files.length });
                return;
            }
            this.handleFiles(files);
        },

        // Enter/leave fire for every child element; a depth counter keeps the highlight steady.
        dragEnter(event) {
            if (!carriesFiles(event)) return;
            this.dragDepth += 1;
            this.isDragging = true;
        },

        dragOver(event) {
            if (!carriesFiles(event) || !event.dataTransfer) return;
            event.dataTransfer.dropEffect = this.acceptsDrop ? 'copy' : 'none';
        },

        dragLeave(event) {
            if (!carriesFiles(event)) return;
            this.dragDepth = Math.max(0, this.dragDepth - 1);
            if (this.dragDepth === 0) this.isDragging = false;
        },

        // Opens a not-yet-submitted file inside the in-app preview viewer; nothing leaves the browser.
        previewStaged(index) {
            const file = this.stagedFiles[index];
            if (!file || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') return null;
            let url = previewUrls.get(file);
            if (!url) {
                url = URL.createObjectURL(file);
                previewUrls.set(file, url);
            }
            if (typeof window !== 'undefined' && typeof window.AdasiPdfViewer?.openBlobPreview === 'function') {
                void window.AdasiPdfViewer.openBlobPreview({
                    blob: file,
                    title: file.name || 'Preview',
                    filename: file.name || 'document',
                    mimeType: file.type || '',
                });
            }
            return url;
        },

        // Called after a list item is removed: its own element is detached, so resolve from the component root.
        focusTrigger() {
            rootElement?.querySelector?.('[data-file-upload-trigger]')?.focus();
        },

        removeStagedFile(index) {
            this.clientError = '';
            this.serverError = '';
            if (index >= 0 && index < this.stagedFiles.length) {
                revokePreview(this.stagedFiles[index]);
                this.stagedFiles.splice(index, 1);
                this.syncInputFiles();
            }
        },

        removeExistingFile(index) {
            this.clientError = '';
            this.serverError = '';
            if (index >= 0 && index < this.existingFiles.length) {
                if (undoableRemoval) {
                    this.existingFiles[index].excluded = true;
                } else {
                    this.existingFiles.splice(index, 1);
                }
                this.notifyFilesChanged();
            }
        },

        // Undo for an excluded stored file. A single-file slot gives up its newly chosen file.
        restoreExistingFile(index) {
            const file = this.existingFiles[index];
            if (!file || !file.excluded) return;
            this.clientError = '';
            this.serverError = '';
            if (!this.isMultiple) {
                this.stagedFiles.forEach(revokePreview);
                this.stagedFiles = [];
                this.existingFiles.forEach((existing) => { existing.excluded = true; });
                file.excluded = false;
                this.syncInputFiles();
                return;
            }
            if (this.totalFilesCount >= this.maxFiles) {
                this.clientError = t('js.upload.limit', { count: this.maxFiles });
                return;
            }
            file.excluded = false;
            this.notifyFilesChanged();
        },

        clearAll() {
            revokeAllPreviews();
            this.stagedFiles = [];
            this.existingFiles = [];
            this.clientError = '';
            this.serverError = '';
            const input = this.$refs.fileInput;
            if (input) {
                input.value = '';
            }
            this.notifyFilesChanged();
        },

        // Legacy clearFile alias
        clearFile() {
            this.clearAll();
        },

        // Show server (422) errors from an async, file-preserving submit on this dropzone.
        bindAsyncFormErrors(input) {
            const form = input?.form;
            if (!form) return;

            const base = String(input.name || '').replace(/\[\]$/, '');
            form.addEventListener('adasi:form-submitting', () => {
                this.clientError = '';
                this.serverError = '';
            });
            form.addEventListener('adasi:form-clear-errors', () => {
                this.clientError = '';
                this.serverError = '';
            });
            form.addEventListener('adasi:form-errors', (event) => {
                const errors = event.detail?.errors || {};
                const match = Object.entries(errors).find(([key]) => key === base || key.startsWith(`${base}.`));
                if (match) {
                    this.clientError = String([].concat(match[1])[0] ?? '');
                }
            });
        },

        init() {
            rootElement = this.$el || null;
            if (!hasFactoryConfig && this.$el) {
                this.applyConfig(readAlpineConfig(this.$el, {}));
            }
            installDocumentDropGuard(messages.dropOutside || '');
            if (typeof window !== 'undefined') {
                window.addEventListener('pagehide', revokeAllPreviews);
            }
            this.bindAsyncFormErrors(this.$refs.fileInput);
            if (this.$refs.fileInput) {
                // A wizard asks a required slot to explain itself (e.g. "Next" with files missing).
                this.$refs.fileInput.addEventListener('adasi:file-upload-missing', (event) => {
                    this.clientError = String(event.detail?.message || t('js.validation.required'));
                });
                this.$refs.fileInput.addEventListener('invalid', () => {
                    if (!this.clientError && !this.serverError) {
                        this.clientError = this.$refs.fileInput.validationMessage || t('js.validation.required');
                    }
                });
                this.$refs.fileInput.addEventListener('change', (e) => {
                    if (this._syncing) return;
                    if (!e.target.files || e.target.files.length === 0) {
                        if (!this.isMultiple && this.existingFiles.length === 0) {
                            this.stagedFiles = [];
                        }
                    } else {
                        this.handleFiles(e.target.files);
                    }
                });
            }
        }
    };
}

if (typeof window !== 'undefined') {
    window.adasiFileUploadComponent = adasiFileUploadComponent;
}

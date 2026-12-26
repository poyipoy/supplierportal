import { isSameOriginHttpUrl } from './origin-validator.js';
import {
    FALLBACK_OUTPUT_SIZE,
    KEYBOARD_PAN_FAST_PX,
    KEYBOARD_PAN_STEP_PX,
    MAX_FILE_BYTES,
    OUTPUT_SIZE,
    ZOOM_STEP,
    applyPan,
    applyRotation,
    applyZoom,
    buildCroppedFilename,
    clampOffset,
    computeDrawTransform,
    computePanBounds,
    createInitialCropState,
    isDefaultCropState,
    normalizeAvatarMime,
    validateImageDimensions,
    validateSelectedAvatarFile,
} from './profile-avatar-crop-core.js';
import {
    getSameOriginParentShell,
    isWorkspaceEmbedContext,
    resolveEmbedSafeNavigation,
} from './workspace-navigation.js';
import { readAlpineConfig } from './alpine/config-reader.js';

const DEFAULT_STAGE_SIZE = 280;
const MINI_PREVIEW_CSS_SIZE = 36;
const WHEEL_ZOOM_SENSITIVITY = 0.0015;
const JPEG_QUALITY = 0.92;

function loadImageFromUrl(objectUrl) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        img.decoding = 'async';
        const onLoad = async () => {
            if (typeof img.decode === 'function') {
                try {
                    await img.decode();
                } catch {
                    // Some browsers reject decode() even after onload succeeds for valid rasters.
                }
            }
            resolve(img);
        };
        img.addEventListener('load', onLoad, { once: true });
        img.addEventListener('error', () => reject(new Error('Image failed to decode')), { once: true });
        img.src = objectUrl;
    });
}

function canvasToBlob(canvas, mime, quality) {
    return new Promise((resolve) => {
        if (typeof canvas?.toBlob !== 'function') {
            resolve(null);
            return;
        }
        canvas.toBlob((blob) => resolve(blob), mime, quality);
    });
}

async function readJsonSafe(response) {
    try {
        return await response.json();
    } catch {
        return {};
    }
}

function navigateAfterAvatarSave(target) {
    if (!isWorkspaceEmbedContext(window)) {
        window.location.assign(target);
        return;
    }

    const plan = resolveEmbedSafeNavigation(target, window);
    if (!plan) return;

    if (plan.mode === 'breakout') {
        const parentShell = getSameOriginParentShell(window);
        if (typeof parentShell?.breakoutToTop === 'function') {
            parentShell.breakoutToTop(plan.url);
            return;
        }
        try {
            window.top.location.assign(plan.url);
            return;
        } catch {
            // Fall through to current frame navigation when top access is restricted.
        }
    }

    window.location.assign(plan.url);
}

function distanceBetween(a, b) {
    return Math.hypot(a.x - b.x, a.y - b.y);
}

function drawCroppedImage(canvas, image, { stageSize, outputSize, state, fillWhite = false }) {
    if (!canvas || !image) return;
    const ctx = canvas.getContext?.('2d');
    if (!ctx) return;

    ctx.clearRect(0, 0, outputSize, outputSize);
    if (fillWhite) {
        ctx.fillStyle = 'rgb(255, 255, 255)';
        ctx.fillRect(0, 0, outputSize, outputSize);
    }

    const transform = computeDrawTransform({
        naturalWidth: image.naturalWidth,
        naturalHeight: image.naturalHeight,
        stageSize,
        outputSize,
        zoom: state.zoom,
        offsetX: state.offsetX,
        offsetY: state.offsetY,
        rotation: state.rotation,
    });

    ctx.save();
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.translate(transform.translateX, transform.translateY);
    ctx.rotate(transform.radians);
    ctx.drawImage(image, transform.drawX, transform.drawY, transform.drawWidth, transform.drawHeight);
    ctx.restore();
}

export function profileAvatarForm(initialConfig = null) {
    const config = initialConfig || {};
    let messages = config.messages || {};

    // Keep binary handles, DOM elements, and pointer maps out of Alpine's reactive proxy.
    const internal = {
        sourceFile: null,
        sourceMime: 'image/jpeg',
        sourceImage: null,
        sourceObjectUrl: null,
        activePointers: new Map(),
        pinchStartDistance: 0,
        pinchStartZoom: 1,
        stageSize: DEFAULT_STAGE_SIZE,
        dialogEl: null,
        modalInstance: null,
        lightboxEl: null,
        lightboxModalInstance: null,
        lightboxTriggerEl: null,
        lightboxClosingReason: null,
        resizeObserver: null,
        lastTriggerEl: null,
        loadToken: 0,
        onModalHide: null,
        onModalHidden: null,
        onLightboxHidden: null,
        onIdentityTriggerClick: null,
        onBeforeUnload: null,
    };

    const revokeSourceUrl = () => {
        if (internal.sourceObjectUrl) {
            URL.revokeObjectURL(internal.sourceObjectUrl);
            internal.sourceObjectUrl = null;
        }
    };

    const disconnectResizeObserver = () => {
        if (internal.resizeObserver) {
            internal.resizeObserver.disconnect();
            internal.resizeObserver = null;
        }
    };

    const getImageMetrics = () => ({
        naturalWidth: internal.sourceImage?.naturalWidth || 0,
        naturalHeight: internal.sourceImage?.naturalHeight || 0,
    });

    const getStageFocalPoint = (clientX, clientY, stageEl) => {
        if (!stageEl) return { x: 0, y: 0 };
        const rect = stageEl.getBoundingClientRect();
        return {
            x: clientX - (rect.left + rect.width / 2),
            y: clientY - (rect.top + rect.height / 2),
        };
    };

    const resetFileInputs = (avatarInput, avatarPicker) => {
        if (avatarInput) {
            avatarInput.value = '';
        }
        if (avatarPicker) {
            avatarPicker.value = '';
        }
    };

    return {
        hasExistingAvatar: Boolean(config.hasExistingAvatar),
        existingUrl: config.existingUrl || null,
        clientError: '',
        isCropOpen: false,
        isLightboxOpen: false,
        isLoadingExisting: false,
        lightboxError: '',
        isApplyingCrop: false,
        isDragging: false,
        cropError: '',
        cropState: createInitialCropState(),
        panBounds: { maxX: 0, maxY: 0 },
        liveStatusMessage: '',

        get activeAvatarUrl() {
            return this.existingUrl || null;
        },

        get cropStageDragClass() {
            return { 'is-dragging': this.isDragging };
        },

        get hasActiveAvatar() {
            return Boolean(this.activeAvatarUrl);
        },

        get hasNoActiveAvatar() {
            return !this.activeAvatarUrl;
        },

        get hasClientError() {
            return this.clientError !== '';
        },

        get hasLightboxError() {
            return this.lightboxError !== '';
        },

        get hasCropError() {
            return this.cropError !== '';
        },

        get avatarButtonLabel() {
            return this.hasExistingAvatar ? (messages.changeLabel || '') : (messages.chooseLabel || '');
        },

        get applyButtonLabel() {
            return this.isApplyingCrop ? (messages.applyingLabel || '') : (messages.applyLabel || '');
        },

        get loadingBusyAttr() {
            return this.isLoadingExisting ? 'true' : 'false';
        },

        get applyingBusyAttr() {
            return this.isApplyingCrop ? 'true' : 'false';
        },

        get zoomValueText() {
            return `${this.zoomPercent}%`;
        },

        get zoomOutDisabled() {
            return this.isApplyingCrop || this.cropState.zoom <= 1;
        },

        get zoomInDisabled() {
            return this.isApplyingCrop || this.cropState.zoom >= 3;
        },

        get panLeftDisabled() {
            return this.isApplyingCrop || !this.canPanLeft;
        },

        get panUpDisabled() {
            return this.isApplyingCrop || !this.canPanUp;
        },

        get panDownDisabled() {
            return this.isApplyingCrop || !this.canPanDown;
        },

        get panRightDisabled() {
            return this.isApplyingCrop || !this.canPanRight;
        },

        get resetDisabled() {
            return this.isApplyingCrop || this.isDefaultCrop;
        },

        get canPanLeft() {
            return this.cropState.offsetX > -this.panBounds.maxX + 0.5;
        },

        get canPanRight() {
            return this.cropState.offsetX < this.panBounds.maxX - 0.5;
        },

        get canPanUp() {
            return this.cropState.offsetY > -this.panBounds.maxY + 0.5;
        },

        get canPanDown() {
            return this.cropState.offsetY < this.panBounds.maxY - 0.5;
        },

        get zoomPercent() {
            return Math.round((Number(this.cropState?.zoom) || 1) * 100);
        },

        get isDefaultCrop() {
            return isDefaultCropState(this.cropState);
        },

        openLightboxFromEvent(event) {
            this.openLightbox(event?.currentTarget || null);
        },

        openPickerFromEvent(event) {
            this.openPicker(event?.currentTarget || null);
        },

        onZoomInput(event) {
            this.setZoom(event?.target?.value);
        },

        zoomOut() { this.zoomBy(-0.15); },
        zoomIn() { this.zoomBy(0.15); },
        panLeft() { this.panBy(-12, 0); },
        panUp() { this.panBy(0, -12); },
        panDown() { this.panBy(0, 12); },
        panRight() { this.panBy(12, 0); },
        rotateLeft() { this.rotateBy(-90); },
        rotateRight() { this.rotateBy(90); },

        init() {
            if (!initialConfig) {
                const cfg = readAlpineConfig(this.$el, {});
                messages = cfg.messages || {};
                this.hasExistingAvatar = Boolean(cfg.hasExistingAvatar);
                this.existingUrl = cfg.existingUrl || null;
            }
            internal.dialogEl = this.$refs.cropDialog || null;
            if (internal.dialogEl) {
                internal.onModalHide = (event) => {
                    if (this.isApplyingCrop) {
                        event.preventDefault();
                    }
                };
                internal.onModalHidden = () => this._handleModalHidden();
                internal.dialogEl.addEventListener('adasi:modal-hide', internal.onModalHide);
                internal.dialogEl.addEventListener('adasi:modal-hidden', internal.onModalHidden);
            }
            internal.lightboxEl = this.$refs.lightboxDialog || null;
            if (internal.lightboxEl) {
                internal.onLightboxHidden = (event) => this._handleLightboxHidden(event?.detail?.reason);
                internal.lightboxEl.addEventListener('adasi:modal-hidden', internal.onLightboxHidden);
            }
            internal.onIdentityTriggerClick = (event) => {
                const trigger = event.target?.closest?.('[data-profile-identity-avatar-trigger]');
                if (!trigger || !this.activeAvatarUrl) return;
                this.openLightbox(trigger);
            };
            document.addEventListener('click', internal.onIdentityTriggerClick);
            internal.onBeforeUnload = () => revokeSourceUrl();
            window.addEventListener('beforeunload', internal.onBeforeUnload);
        },

        destroy() {
            disconnectResizeObserver();
            internal.activePointers.clear();
            if (internal.dialogEl) {
                if (internal.onModalHide) {
                    internal.dialogEl.removeEventListener('adasi:modal-hide', internal.onModalHide);
                }
                if (internal.onModalHidden) {
                    internal.dialogEl.removeEventListener('adasi:modal-hidden', internal.onModalHidden);
                }
            }
            if (internal.lightboxEl && internal.onLightboxHidden) {
                internal.lightboxEl.removeEventListener('adasi:modal-hidden', internal.onLightboxHidden);
            }
            if (internal.onIdentityTriggerClick) {
                document.removeEventListener('click', internal.onIdentityTriggerClick);
            }
            if (internal.onBeforeUnload) {
                window.removeEventListener('beforeunload', internal.onBeforeUnload);
            }
            revokeSourceUrl();
        },

        openLightbox(triggerEl = null) {
            if (!this.activeAvatarUrl) return;
            const dialogEl = internal.lightboxEl || this.$refs.lightboxDialog;
            if (!dialogEl) return;
            internal.lightboxEl = dialogEl;
            internal.lightboxTriggerEl = triggerEl || document.activeElement;
            internal.lightboxClosingReason = null;
            this.lightboxError = '';
            this.isLightboxOpen = true;

            if (window.AdasiModal?.getOrCreateInstance) {
                internal.lightboxModalInstance = window.AdasiModal.getOrCreateInstance(dialogEl);
                internal.lightboxModalInstance.show(internal.lightboxTriggerEl);
            } else if (typeof dialogEl.showModal === 'function' && !dialogEl.open) {
                dialogEl.showModal();
            }
        },

        closeLightbox(reason = 'dismiss') {
            internal.lightboxClosingReason = reason;
            if (internal.lightboxModalInstance?.hide) {
                internal.lightboxModalInstance.hide(reason);
            } else {
                internal.lightboxEl?.close?.(reason);
                this._handleLightboxHidden(reason);
            }
        },

        _handleLightboxHidden(reason) {
            window.AdasiTooltip?.hide?.();
            const wasEdit = reason === 'edit' || internal.lightboxClosingReason === 'edit';
            if (!wasEdit) {
                internal.loadToken += 1;
            }
            internal.lightboxClosingReason = null;
            this.isLightboxOpen = false;
            this.isLoadingExisting = false;
            this.lightboxError = '';
        },

        async editFromLightbox() {
            if (this.isLoadingExisting || !this.existingUrl) {
                return;
            }
            const returnTrigger = internal.lightboxTriggerEl;

            this.isLoadingExisting = true;
            this.lightboxError = '';
            this._announce(messages.loadingStatus || '');
            const token = ++internal.loadToken;
            let candidateUrl = null;

            try {
                const response = await fetch(this.existingUrl, { credentials: 'same-origin' });
                if (!response.ok) {
                    throw new Error('Failed to fetch existing avatar');
                }
                const blob = await response.blob();
                const mime = normalizeAvatarMime(blob.type) || normalizeAvatarMime(response.headers?.get?.('content-type'));
                if (!mime || blob.size <= 0 || blob.size > MAX_FILE_BYTES) {
                    throw new Error('Invalid existing avatar response');
                }

                const fetchedFile = new File([blob], buildCroppedFilename('profile-photo', mime), {
                    type: mime,
                    lastModified: Date.now(),
                });
                candidateUrl = URL.createObjectURL(fetchedFile);
                const loadedImage = await loadImageFromUrl(candidateUrl);
                const dimensionCheck = validateImageDimensions(loadedImage.naturalWidth, loadedImage.naturalHeight);
                if (!dimensionCheck.ok) {
                    throw new Error('Invalid existing avatar dimensions');
                }

                if (token !== internal.loadToken || !this.isLightboxOpen) {
                    URL.revokeObjectURL(candidateUrl);
                    return;
                }

                revokeSourceUrl();
                internal.sourceFile = fetchedFile;
                internal.sourceMime = mime;
                internal.sourceImage = loadedImage;
                internal.sourceObjectUrl = candidateUrl;
                candidateUrl = null;
                this.cropState = createInitialCropState();
                this.clientError = '';
                this.cropError = '';

                this.closeLightbox('edit');
                this._openCropDialog(returnTrigger);
            } catch {
                if (candidateUrl) {
                    URL.revokeObjectURL(candidateUrl);
                }
                if (token === internal.loadToken && this.isLightboxOpen) {
                    this.lightboxError = messages.decodeFailed || '';
                }
            } finally {
                if (token === internal.loadToken) {
                    this.isLoadingExisting = false;
                }
            }
        },

        openPicker(triggerEl = null) {
            if (this.isApplyingCrop) return;
            internal.lastTriggerEl = triggerEl || document.activeElement;
            const picker = this.$refs.avatarPicker;
            if (!picker) return;
            picker.value = '';
            picker.click();
        },

        async onFileChange(event) {
            const sourceInput = event?.target;
            const file = sourceInput?.files?.[0];
            if (!file) {
                return;
            }

            const validation = validateSelectedAvatarFile(file);
            if (!validation.ok) {
                this.clientError = validation.code === 'too_large'
                    ? (messages.tooLarge || '')
                    : (messages.invalidType || '');
                if (sourceInput) {
                    sourceInput.value = '';
                }
                return;
            }

            const token = ++internal.loadToken;
            const candidateUrl = URL.createObjectURL(file);
            let loadedImage;
            try {
                loadedImage = await loadImageFromUrl(candidateUrl);
            } catch {
                URL.revokeObjectURL(candidateUrl);
                if (token !== internal.loadToken) return;
                this.clientError = messages.decodeFailed || messages.invalidType || '';
                if (sourceInput) {
                    sourceInput.value = '';
                }
                return;
            }

            if (token !== internal.loadToken) {
                URL.revokeObjectURL(candidateUrl);
                return;
            }

            const dimensionCheck = validateImageDimensions(loadedImage.naturalWidth, loadedImage.naturalHeight);
            if (!dimensionCheck.ok) {
                URL.revokeObjectURL(candidateUrl);
                this.clientError = dimensionCheck.code === 'dimensions_exceeded'
                    ? (messages.dimensionsExceeded || '')
                    : (messages.decodeFailed || '');
                if (sourceInput) {
                    sourceInput.value = '';
                }
                return;
            }

            revokeSourceUrl();
            internal.sourceFile = file;
            internal.sourceMime = validation.mime;
            internal.sourceImage = loadedImage;
            internal.sourceObjectUrl = candidateUrl;
            this.cropState = createInitialCropState();
            this.clientError = '';
            this.cropError = '';

            this._openCropDialog(internal.lastTriggerEl || sourceInput);
        },

        _openCropDialog(triggerEl = null) {
            const dialogEl = internal.dialogEl || this.$refs.cropDialog;
            if (!dialogEl) return;
            internal.dialogEl = dialogEl;
            this.isCropOpen = true;

            if (window.AdasiModal?.getOrCreateInstance) {
                internal.modalInstance = window.AdasiModal.getOrCreateInstance(dialogEl);
                internal.modalInstance.show(triggerEl);
            } else if (typeof dialogEl.showModal === 'function' && !dialogEl.open) {
                dialogEl.showModal();
            }

            this.$nextTick(() => {
                window.requestAnimationFrame(() => {
                    this._measureStageSize();
                    this._observeStageResize();
                    this.renderStage();
                    this.$refs.cropStage?.focus?.({ preventScroll: true });
                });
            });
        },

        _measureStageSize() {
            const stageEl = this.$refs.cropStage;
            const measured = stageEl?.getBoundingClientRect?.().width || 0;
            const nextSize = measured > 0 ? measured : DEFAULT_STAGE_SIZE;
            if (Math.abs(nextSize - internal.stageSize) > 0.5 && internal.sourceImage) {
                const scaleFactor = nextSize / internal.stageSize;
                internal.stageSize = nextSize;
                const bounds = computePanBounds(
                    internal.sourceImage.naturalWidth,
                    internal.sourceImage.naturalHeight,
                    nextSize,
                    this.cropState.zoom,
                    this.cropState.rotation,
                );
                const clamped = clampOffset(
                    this.cropState.offsetX * scaleFactor,
                    this.cropState.offsetY * scaleFactor,
                    bounds,
                );
                this.cropState = {
                    ...this.cropState,
                    offsetX: clamped.offsetX,
                    offsetY: clamped.offsetY,
                };
            } else {
                internal.stageSize = nextSize;
            }
            return internal.stageSize;
        },

        _observeStageResize() {
            disconnectResizeObserver();
            const stageEl = this.$refs.cropStage;
            if (!stageEl || typeof ResizeObserver !== 'function') return;
            internal.resizeObserver = new ResizeObserver(() => {
                if (!this.isCropOpen || !internal.sourceImage) return;
                this._measureStageSize();
                this.renderStage();
            });
            internal.resizeObserver.observe(stageEl);
        },

        _syncPanBounds() {
            if (!internal.sourceImage) {
                this.panBounds = { maxX: 0, maxY: 0 };
                return;
            }
            this.panBounds = computePanBounds(
                internal.sourceImage.naturalWidth,
                internal.sourceImage.naturalHeight,
                internal.stageSize || DEFAULT_STAGE_SIZE,
                this.cropState.zoom,
                this.cropState.rotation,
            );
        },

        _announce(message) {
            if (!message) return;
            this.liveStatusMessage = '';
            window.requestAnimationFrame(() => {
                this.liveStatusMessage = message;
            });
        },

        renderStage() {
            const image = internal.sourceImage;
            if (!image) return;
            this._syncPanBounds();
            const dpr = Math.min(2, Math.max(1, Number(window.devicePixelRatio) || 1));
            const stageSize = internal.stageSize || DEFAULT_STAGE_SIZE;

            const cropCanvas = this.$refs.cropCanvas;
            if (cropCanvas) {
                const targetPx = Math.max(1, Math.round(stageSize * dpr));
                if (cropCanvas.width !== targetPx || cropCanvas.height !== targetPx) {
                    cropCanvas.width = targetPx;
                    cropCanvas.height = targetPx;
                }
                drawCroppedImage(cropCanvas, image, {
                    stageSize,
                    outputSize: targetPx,
                    state: this.cropState,
                    fillWhite: false,
                });
            }

            const miniCanvas = this.$refs.miniPreviewCanvas;
            if (miniCanvas) {
                const miniPx = Math.max(1, Math.round(MINI_PREVIEW_CSS_SIZE * dpr));
                if (miniCanvas.width !== miniPx || miniCanvas.height !== miniPx) {
                    miniCanvas.width = miniPx;
                    miniCanvas.height = miniPx;
                }
                drawCroppedImage(miniCanvas, image, {
                    stageSize,
                    outputSize: miniPx,
                    state: this.cropState,
                    fillWhite: false,
                });
            }
        },

        onStagePointerDown(event) {
            if (!this.isCropOpen || this.isApplyingCrop || !internal.sourceImage) return;
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            const stageEl = this.$refs.cropStage;
            if (!stageEl) return;

            stageEl.setPointerCapture?.(event.pointerId);
            internal.activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

            if (internal.activePointers.size === 1) {
                this.isDragging = true;
            } else if (internal.activePointers.size === 2) {
                const [first, second] = [...internal.activePointers.values()];
                internal.pinchStartDistance = Math.max(1, distanceBetween(first, second));
                internal.pinchStartZoom = this.cropState.zoom;
                this.isDragging = true;
            }
        },

        onStagePointerMove(event) {
            if (this.isApplyingCrop || !internal.activePointers.has(event.pointerId) || !internal.sourceImage) return;
            const prev = internal.activePointers.get(event.pointerId);
            const curr = { x: event.clientX, y: event.clientY };
            internal.activePointers.set(event.pointerId, curr);

            const stageEl = this.$refs.cropStage;
            if (internal.activePointers.size === 1) {
                const dx = curr.x - prev.x;
                const dy = curr.y - prev.y;
                if (dx === 0 && dy === 0) return;
                this.cropState = applyPan(this.cropState, dx, dy, getImageMetrics(), internal.stageSize);
                this.renderStage();
                return;
            }

            if (internal.activePointers.size >= 2) {
                const [first, second] = [...internal.activePointers.values()];
                const dist = distanceBetween(first, second);
                if (internal.pinchStartDistance <= 0) return;
                const nextZoom = internal.pinchStartZoom * (dist / internal.pinchStartDistance);
                const midX = (first.x + second.x) / 2;
                const midY = (first.y + second.y) / 2;
                const focal = getStageFocalPoint(midX, midY, stageEl);
                this.cropState = applyZoom(this.cropState, nextZoom, getImageMetrics(), internal.stageSize, focal);
                this.renderStage();
            }
        },

        onStagePointerUp(event) {
            if (!internal.activePointers.has(event.pointerId)) return;
            internal.activePointers.delete(event.pointerId);
            this.$refs.cropStage?.releasePointerCapture?.(event.pointerId);
            if (internal.activePointers.size < 2) {
                internal.pinchStartDistance = 0;
            }
            if (internal.activePointers.size === 0) {
                this.isDragging = false;
            }
        },

        onStageWheel(event) {
            if (!this.isCropOpen || this.isApplyingCrop || !internal.sourceImage) return;
            event.preventDefault();
            const deltaZoom = -event.deltaY * WHEEL_ZOOM_SENSITIVITY;
            const focal = getStageFocalPoint(event.clientX, event.clientY, this.$refs.cropStage);
            this.cropState = applyZoom(
                this.cropState,
                this.cropState.zoom + deltaZoom,
                getImageMetrics(),
                internal.stageSize,
                focal,
            );
            this.renderStage();
        },

        onStageKeydown(event) {
            if (!this.isCropOpen || this.isApplyingCrop || !internal.sourceImage) return;
            const step = event.shiftKey ? KEYBOARD_PAN_FAST_PX : KEYBOARD_PAN_STEP_PX;

            switch (event.key) {
                case 'ArrowLeft':
                    event.preventDefault();
                    this.panBy(-step, 0);
                    break;
                case 'ArrowRight':
                    event.preventDefault();
                    this.panBy(step, 0);
                    break;
                case 'ArrowUp':
                    event.preventDefault();
                    this.panBy(0, -step);
                    break;
                case 'ArrowDown':
                    event.preventDefault();
                    this.panBy(0, step);
                    break;
                case '+':
                case '=':
                    event.preventDefault();
                    this.zoomBy(ZOOM_STEP * 2);
                    break;
                case '-':
                case '_':
                    event.preventDefault();
                    this.zoomBy(-ZOOM_STEP * 2);
                    break;
                case 'r':
                case 'R':
                    event.preventDefault();
                    this.rotateBy(event.shiftKey ? -90 : 90);
                    break;
                case '0':
                    event.preventDefault();
                    this.resetCrop();
                    break;
                default:
                    break;
            }
        },

        panBy(dx, dy) {
            if (this.isApplyingCrop || !internal.sourceImage) return;
            this.cropState = applyPan(this.cropState, dx, dy, getImageMetrics(), internal.stageSize);
            this.renderStage();
        },

        setZoom(value) {
            if (this.isApplyingCrop || !internal.sourceImage) return;
            this.cropState = applyZoom(this.cropState, Number(value), getImageMetrics(), internal.stageSize);
            this.renderStage();
        },

        zoomBy(delta) {
            if (this.isApplyingCrop || !internal.sourceImage) return;
            this.cropState = applyZoom(
                this.cropState,
                this.cropState.zoom + Number(delta),
                getImageMetrics(),
                internal.stageSize,
            );
            this.renderStage();
            this._announce((messages.zoomStatus || '').replace(':value', String(this.zoomPercent)));
        },

        rotateBy(deltaDegrees) {
            if (this.isApplyingCrop || !internal.sourceImage) return;
            this.cropState = applyRotation(this.cropState, deltaDegrees, getImageMetrics(), internal.stageSize);
            this.renderStage();
            this._announce((messages.rotateStatus || '').replace(':degrees', String(this.cropState.rotation)));
        },

        resetCrop() {
            if (this.isApplyingCrop || !internal.sourceImage) return;
            this.cropState = createInitialCropState();
            this.renderStage();
            this._announce(messages.resetStatus || '');
        },

        async applyCrop() {
            if (this.isApplyingCrop || !internal.sourceImage || !internal.sourceFile) {
                return;
            }
            const avatarForm = this.$refs.avatarForm;
            const actionUrl = avatarForm?.getAttribute?.('action');
            if (!actionUrl) {
                this.cropError = messages.saveFailed || messages.exportFailed || '';
                return;
            }

            this.isApplyingCrop = true;
            this.cropError = '';
            this._announce(messages.savingStatus || '');

            let navigating = false;
            try {
                const mime = internal.sourceMime;
                const fillWhite = mime === 'image/jpeg';
                const quality = mime === 'image/jpeg' ? JPEG_QUALITY : undefined;

                const renderBlob = async (outputSize) => {
                    const exportCanvas = document.createElement('canvas');
                    exportCanvas.width = outputSize;
                    exportCanvas.height = outputSize;
                    drawCroppedImage(exportCanvas, internal.sourceImage, {
                        stageSize: internal.stageSize,
                        outputSize,
                        state: this.cropState,
                        fillWhite,
                    });
                    return canvasToBlob(exportCanvas, mime, quality);
                };

                let blob = await renderBlob(OUTPUT_SIZE);
                if (blob && blob.size > MAX_FILE_BYTES && mime === 'image/png') {
                    blob = await renderBlob(FALLBACK_OUTPUT_SIZE);
                }

                if (!blob || blob.size === 0 || blob.size > MAX_FILE_BYTES) {
                    this.cropError = messages.exportFailed || '';
                    return;
                }

                const croppedName = buildCroppedFilename(internal.sourceFile.name, mime);
                const croppedFile = new File([blob], croppedName, {
                    type: mime,
                    lastModified: Date.now(),
                });

                const formData = new FormData(avatarForm);
                formData.set('avatar', croppedFile, croppedName);
                const csrfToken = avatarForm.querySelector('input[name="_token"]')?.value
                    || document.querySelector('meta[name="csrf-token"]')?.content;

                const response = await fetch(actionUrl, {
                    method: (avatarForm.getAttribute('method') || 'POST').toUpperCase(),
                    body: formData,
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                });

                if (response.ok) {
                    const data = await readJsonSafe(response);
                    const target = data.redirect || (response.redirected ? response.url : null);
                    if (target && isSameOriginHttpUrl(target, window.location.origin)) {
                        navigating = true;
                        window.AdasiTooltip?.hide?.();
                        navigateAfterAvatarSave(target);
                        return;
                    }
                    this.cropError = messages.saveFailed || messages.exportFailed || '';
                    return;
                }

                if (response.status === 413) {
                    this.cropError = messages.tooLarge || messages.saveFailed || '';
                    return;
                }

                if (response.status === 422) {
                    const data = await readJsonSafe(response);
                    const firstError = data.errors?.avatar?.[0] || data.message || '';
                    this.cropError = firstError || messages.saveFailed || '';
                    return;
                }

                this.cropError = messages.saveFailed || messages.exportFailed || '';
            } catch {
                this.cropError = messages.saveFailed || messages.exportFailed || '';
            } finally {
                if (!navigating) {
                    this.isApplyingCrop = false;
                }
            }
        },

        cancelCrop() {
            if (this.isApplyingCrop) return;
            if (internal.modalInstance?.hide) {
                internal.modalInstance.hide('cancel');
            } else {
                internal.dialogEl?.close?.('cancel');
                this._handleModalHidden();
            }
        },

        _handleModalHidden() {
            window.AdasiTooltip?.hide?.();
            this.isCropOpen = false;
            this.isDragging = false;
            this.isApplyingCrop = false;
            this.cropError = '';
            disconnectResizeObserver();
            internal.activePointers.clear();
            internal.pinchStartDistance = 0;
            resetFileInputs(this.$refs.avatarInput, this.$refs.avatarPicker);
            revokeSourceUrl();
            internal.sourceImage = null;
            internal.sourceFile = null;
            this.panBounds = { maxX: 0, maxY: 0 };
        },
    };
}

{{-- ADASI Interactive Image Lightbox Modal --}}
<div
    id="adasiImageLightbox"
    class="adasi-image-lightbox"
    role="dialog"
    aria-modal="true"
    aria-labelledby="adasiImageLightboxTitle"
    aria-hidden="true"
    tabindex="-1"
    style="display: none;"
>
    {{-- Dimmed backdrop --}}
    <div class="adasi-image-lightbox__backdrop" data-lightbox-close></div>

    {{-- Lightbox Container --}}
    <div class="adasi-image-lightbox__container">
        {{-- Header Bar --}}
        <div class="adasi-image-lightbox__header">
            <div class="adasi-image-lightbox__title-wrap">
                <span class="adasi-image-lightbox__counter" id="adasiImageLightboxCounter" style="display: none;"></span>
                <span class="adasi-image-lightbox__title" id="adasiImageLightboxTitle">{{ __('common.image.preview') }}</span>
            </div>
            <div class="adasi-image-lightbox__header-actions">
                <a
                    href="#"
                    id="adasiImageLightboxDownload"
                    download
                    class="adasi-image-lightbox__btn"
                    title="{{ __('common.image.download') }}"
                    aria-label="{{ __('common.image.download') }}"
                >
                    <x-ui.icon name="download" size="sm" />
                </a>
                <button
                    type="button"
                    class="adasi-image-lightbox__btn adasi-image-lightbox__btn--close"
                    data-lightbox-close
                    title="{{ __('common.image.close') }}"
                    aria-label="{{ __('common.actions.close') }}"
                >
                    <x-ui.icon name="x" size="sm" />
                </button>
            </div>
        </div>

        {{-- Side Navigation Arrows (Shown when multiple photos exist) --}}
        <button
            type="button"
            class="adasi-image-lightbox__nav-btn adasi-image-lightbox__nav-btn--prev"
            id="adasiLightboxNavPrev"
            title="{{ __('common.image.previous_key') }}"
            aria-label="{{ __('common.image.previous') }}"
            style="display: none;"
        >
            <x-ui.icon name="chevron-left" size="md" />
        </button>

        <button
            type="button"
            class="adasi-image-lightbox__nav-btn adasi-image-lightbox__nav-btn--next"
            id="adasiLightboxNavNext"
            title="{{ __('common.image.next_key') }}"
            aria-label="{{ __('common.image.next') }}"
            style="display: none;"
        >
            <x-ui.icon name="chevron-right" size="md" />
        </button>

        {{-- Main Viewer Area --}}
        <div class="adasi-image-lightbox__stage" id="adasiImageLightboxStage">
            <div class="adasi-image-lightbox__image-wrapper" id="adasiImageLightboxWrapper">
                <img
                    src=""
                    alt="{{ __('common.review.preview_short') }}"
                    id="adasiImageLightboxImg"
                    class="adasi-image-lightbox__img"
                    draggable="false"
                >
            </div>
        </div>

        {{-- Bottom control toolbar --}}
        <div class="adasi-image-lightbox__toolbar" role="toolbar" aria-label="{{ __('common.image.controls') }}">
            <button
                type="button"
                class="adasi-image-lightbox__toolbar-btn"
                id="adasiLightboxToolbarPrev"
                title="{{ __('common.image.previous_key') }}"
                aria-label="{{ __('common.image.previous') }}"
                style="display: none;"
            >
                <x-ui.icon name="chevron-left" size="sm" />
            </button>

            <button
                type="button"
                class="adasi-image-lightbox__toolbar-btn"
                id="adasiLightboxZoomOut"
                title="{{ __('common.image.zoom_out_key') }}"
                aria-label="{{ __('common.image.zoom_out') }}"
            >
                <x-ui.icon name="minus" size="sm" />
            </button>

            <span class="adasi-image-lightbox__zoom-level" id="adasiLightboxZoomText" aria-live="polite">100%</span>

            <button
                type="button"
                class="adasi-image-lightbox__toolbar-btn"
                id="adasiLightboxZoomIn"
                title="{{ __('common.image.zoom_in_key') }}"
                aria-label="{{ __('common.image.zoom_in') }}"
            >
                <x-ui.icon name="plus" size="sm" />
            </button>

            <div class="adasi-image-lightbox__toolbar-divider"></div>

            <button
                type="button"
                class="adasi-image-lightbox__toolbar-btn"
                id="adasiLightboxZoomReset"
                title="{{ __('common.image.reset_pan') }}"
                aria-label="{{ __('common.image.reset') }}"
            >
                <x-ui.icon name="rotate-ccw" size="sm" />
            </button>

            <button
                type="button"
                class="adasi-image-lightbox__toolbar-btn"
                id="adasiLightboxToolbarNext"
                title="{{ __('common.image.next_key') }}"
                aria-label="{{ __('common.image.next') }}"
                style="display: none;"
            >
                <x-ui.icon name="chevron-right" size="sm" />
            </button>
        </div>
    </div>
</div>

<style>
/* The photo is the only thing on the dark ground. Controls sit in solid bars that follow the theme,
   so their contrast never depends on the picture behind them. */
.adasi-image-lightbox {
    position: fixed;
    inset: 0;
    z-index: 10500;
    display: flex;
    overflow: hidden;
    user-select: none;
    -webkit-user-select: none;
    opacity: 0;
    transition: opacity 0.15s ease-out;
    touch-action: none;
    overscroll-behavior: contain;
}

.adasi-image-lightbox.is-open {
    opacity: 1;
}

.adasi-image-lightbox__backdrop {
    position: absolute;
    inset: 0;
    background-color: rgb(8 12 22 / 0.94);
    overflow: hidden;
    overscroll-behavior: contain;
}

.adasi-image-lightbox__container {
    position: relative;
    inline-size: 100%;
    block-size: 100%;
    display: flex;
    flex-direction: column;
    z-index: 1;
}

.adasi-image-lightbox__header,
.adasi-image-lightbox__toolbar {
    position: relative;
    z-index: 20;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.375rem 0.75rem;
    background: var(--ui-dialog-bg);
    color: var(--md-on-surface);
}

.adasi-image-lightbox__header {
    justify-content: space-between;
    border-block-end: 1px solid var(--md-outline-variant);
}

.adasi-image-lightbox__toolbar {
    justify-content: center;
    border-block-start: 1px solid var(--md-outline-variant);
}

.adasi-image-lightbox__title-wrap {
    display: flex;
    align-items: baseline;
    gap: 0.625rem;
    min-inline-size: 0;
}

.adasi-image-lightbox__counter {
    flex: 0 0 auto;
    font-size: 0.8125rem;
    font-variant-numeric: tabular-nums;
    color: var(--md-on-surface-variant);
    white-space: nowrap;
}

.adasi-image-lightbox__title {
    font-size: 0.9375rem;
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.adasi-image-lightbox__header-actions {
    display: flex;
    align-items: center;
    gap: 0.25rem;
}

.adasi-image-lightbox__btn,
.adasi-image-lightbox__toolbar-btn,
.adasi-image-lightbox__nav-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    inline-size: 2.25rem;
    block-size: 2.25rem;
    border: 1px solid transparent;
    border-radius: var(--md-shape-sm);
    background: transparent;
    color: inherit;
    cursor: pointer;
    text-decoration: none;
}

.adasi-image-lightbox__btn:hover,
.adasi-image-lightbox__toolbar-btn:hover,
.adasi-image-lightbox__nav-btn:hover {
    background: var(--ui-option-selected-bg);
}

.adasi-image-lightbox__nav-btn {
    position: absolute;
    inset-block-start: 50%;
    translate: 0 -50%;
    z-index: 20;
    inline-size: 2.75rem;
    block-size: 2.75rem;
    background: var(--ui-dialog-bg);
    border-color: var(--md-outline);
    color: var(--md-on-surface);
}

.adasi-image-lightbox__nav-btn--prev {
    inset-inline-start: 0.75rem;
}

.adasi-image-lightbox__nav-btn--next {
    inset-inline-end: 0.75rem;
}

.adasi-image-lightbox__stage {
    flex: 1 1 auto;
    min-block-size: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    position: relative;
    cursor: grab;
    touch-action: none;
}

.adasi-image-lightbox__stage.is-dragging {
    cursor: grabbing;
}

.adasi-image-lightbox__image-wrapper {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transform-origin: center center;
    will-change: transform;
}

.adasi-image-lightbox__img {
    max-inline-size: 94vw;
    max-block-size: calc(100dvh - 8rem);
    object-fit: contain;
    pointer-events: none;
    transition: opacity 0.15s ease-out;
}

.adasi-image-lightbox__zoom-level {
    min-inline-size: 3.25rem;
    font-size: 0.8125rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    text-align: center;
}

.adasi-image-lightbox__toolbar-divider {
    inline-size: 1px;
    block-size: 1.125rem;
    background: var(--md-outline-variant);
}

.adasi-image-lightbox__btn:focus-visible,
.adasi-image-lightbox__nav-btn:focus-visible,
.adasi-image-lightbox__toolbar-btn:focus-visible,
.adasi-image-lightbox:focus-visible {
    outline: 2px solid var(--md-focus-ring);
    outline-offset: -2px;
}

@media (forced-colors: active) {
    .adasi-image-lightbox__btn:focus-visible,
    .adasi-image-lightbox__nav-btn:focus-visible,
    .adasi-image-lightbox__toolbar-btn:focus-visible,
    .adasi-image-lightbox:focus-visible {
        outline: 2px solid Highlight;
    }
}

@media (prefers-reduced-motion: reduce) {
    .adasi-image-lightbox,
    .adasi-image-lightbox__img {
        transition: none;
    }
}
</style>

<script>
(() => {
    let currentZoom = 1.0;
    let panX = 0;
    let panY = 0;
    let isDragging = false;
    let dragStartX = 0;
    let dragStartY = 0;
    let initialPanX = 0;
    let initialPanY = 0;

    // Gallery state
    let galleryItems = [];
    let currentGalleryIndex = 0;
    let isOpen = false;
    let closeTimerId = null;

    // Pointer events tracking for multi-touch pinch on mobile
    const activePointers = new Map();
    let initialPinchDistance = 0;
    let initialPinchZoom = 1.0;

    const MIN_ZOOM = 0.3;
    const MAX_ZOOM = 5.0;
    const ZOOM_STEP = 0.25;

    const $lightbox = () => document.getElementById('adasiImageLightbox');
    const $wrapper = () => document.getElementById('adasiImageLightboxWrapper');
    const $stage = () => document.getElementById('adasiImageLightboxStage');
    const $img = () => document.getElementById('adasiImageLightboxImg');
    const $title = () => document.getElementById('adasiImageLightboxTitle');
    const $counter = () => document.getElementById('adasiImageLightboxCounter');
    const $zoomText = () => document.getElementById('adasiLightboxZoomText');
    const $download = () => document.getElementById('adasiImageLightboxDownload');
    const $navPrev = () => document.getElementById('adasiLightboxNavPrev');
    const $navNext = () => document.getElementById('adasiLightboxNavNext');
    const $tbPrev = () => document.getElementById('adasiLightboxToolbarPrev');
    const $tbNext = () => document.getElementById('adasiLightboxToolbarNext');

    function applyTransform(smooth = false) {
        const wrapper = $wrapper();
        if (!wrapper) return;
        wrapper.style.transition = smooth ? 'transform 0.2s cubic-bezier(0.16, 1, 0.3, 1)' : 'none';
        wrapper.style.transform = `translate3d(${panX}px, ${panY}px, 0) scale(${currentZoom})`;
        const zoomText = $zoomText();
        if (zoomText) {
            zoomText.textContent = `${Math.round(currentZoom * 100)}%`;
        }
    }

    function setZoom(newZoom, smooth = true) {
        currentZoom = Math.min(Math.max(newZoom, MIN_ZOOM), MAX_ZOOM);
        if (currentZoom <= 1.0) {
            panX = 0;
            panY = 0;
        }
        applyTransform(smooth);
    }

    function zoomToPoint(newZoom, clientX, clientY) {
        const stage = $stage();
        if (!stage) return;
        const rect = stage.getBoundingClientRect();
        const stageCenterX = rect.left + rect.width / 2;
        const stageCenterY = rect.top + rect.height / 2;

        const mouseX = clientX - stageCenterX;
        const mouseY = clientY - stageCenterY;

        const targetZoom = Math.min(Math.max(newZoom, MIN_ZOOM), MAX_ZOOM);
        const factor = targetZoom / currentZoom;

        panX = mouseX - (mouseX - panX) * factor;
        panY = mouseY - (mouseY - panY) * factor;
        currentZoom = targetZoom;

        if (currentZoom <= 1.0) {
            panX = 0;
            panY = 0;
        }

        applyTransform(false);
    }

    function zoomIn() {
        setZoom(currentZoom + ZOOM_STEP, true);
    }

    function zoomOut() {
        setZoom(currentZoom - ZOOM_STEP, true);
    }

    function resetZoom() {
        currentZoom = 1.0;
        panX = 0;
        panY = 0;
        applyTransform(true);
    }

    function updateGalleryUI() {
        const hasMultiple = galleryItems.length > 1;
        const counterEl = $counter();
        const navPrev = $navPrev();
        const navNext = $navNext();
        const tbPrev = $tbPrev();
        const tbNext = $tbNext();

        if (counterEl) {
            if (hasMultiple) {
                counterEl.textContent = `${currentGalleryIndex + 1} / ${galleryItems.length}`;
                counterEl.style.display = 'inline-block';
            } else {
                counterEl.style.display = 'none';
            }
        }

        [navPrev, navNext, tbPrev, tbNext].forEach(el => {
            if (el) el.style.display = hasMultiple ? 'inline-flex' : 'none';
        });
    }

    function showGalleryItem(index) {
        if (!galleryItems.length || index < 0 || index >= galleryItems.length) return;
        currentGalleryIndex = index;
        const item = galleryItems[index];

        const img = $img();
        const titleEl = $title();
        const downloadEl = $download();

        if (img) {
            img.style.opacity = '0.3';
            img.src = item.src;
            img.onload = () => {
                img.style.opacity = '1';
            };
        }

        if (titleEl) titleEl.textContent = item.title;
        if (downloadEl) {
            downloadEl.href = item.downloadUrl || item.src;
            downloadEl.setAttribute('download', item.title || 'image');
        }

        resetZoom();
        updateGalleryUI();
    }

    function nextImage() {
        if (galleryItems.length <= 1) return;
        const nextIdx = (currentGalleryIndex + 1) % galleryItems.length;
        showGalleryItem(nextIdx);
    }

    function prevImage() {
        if (galleryItems.length <= 1) return;
        const prevIdx = (currentGalleryIndex - 1 + galleryItems.length) % galleryItems.length;
        showGalleryItem(prevIdx);
    }

    function openLightbox(src, title = @js(__('common.image.preview')), downloadUrl = null, gallery = null, startIndex = 0) {
        const modal = $lightbox();
        if (!modal) return;

        if (closeTimerId !== null) {
            clearTimeout(closeTimerId);
            closeTimerId = null;
        }
        isOpen = true;

        const invoker = document.activeElement;
        if (Array.isArray(gallery) && gallery.length > 0) {
            galleryItems = gallery;
            currentGalleryIndex = Math.max(0, Math.min(startIndex, gallery.length - 1));
        } else {
            galleryItems = [{ src, title, downloadUrl: downloadUrl || src }];
            currentGalleryIndex = 0;
        }

        showGalleryItem(currentGalleryIndex);

        modal.style.display = 'flex';
        modal.setAttribute('aria-hidden', 'false');
        window.AdasiOverlayModality?.acquire(modal, { triggerEl: invoker });
        requestAnimationFrame(() => {
            if (!isOpen) return;
            modal.classList.add('is-open');
            const closeBtn = modal.querySelector('.adasi-image-lightbox__btn--close');
            (closeBtn || modal).focus?.({ preventScroll: true });
        });
    }

    function closeLightbox({ restoreFocus = true } = {}) {
        const modal = $lightbox();
        if (!modal || !isOpen) return;
        isOpen = false;
        if (closeTimerId !== null) {
            clearTimeout(closeTimerId);
            closeTimerId = null;
        }
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        window.AdasiOverlayModality?.release(modal, { restoreFocus });
        closeTimerId = setTimeout(() => {
            closeTimerId = null;
            if (isOpen) return;
            modal.style.display = 'none';
            const img = $img();
            if (img) img.src = '';
            galleryItems = [];
        }, 200);
    }

    window.AdasiLightbox = {
        open: openLightbox,
        close: closeLightbox,
        zoomIn,
        zoomOut,
        resetZoom,
        next: nextImage,
        prev: prevImage
    };

    document.addEventListener('DOMContentLoaded', () => {
        const stage = $stage();
        const modal = $lightbox();

        // Control Buttons
        document.getElementById('adasiLightboxZoomIn')?.addEventListener('click', zoomIn);
        document.getElementById('adasiLightboxZoomOut')?.addEventListener('click', zoomOut);
        document.getElementById('adasiLightboxZoomReset')?.addEventListener('click', resetZoom);

        // Navigation triggers
        $navPrev()?.addEventListener('click', prevImage);
        $navNext()?.addEventListener('click', nextImage);
        $tbPrev()?.addEventListener('click', prevImage);
        $tbNext()?.addEventListener('click', nextImage);

        // Close triggers
        modal?.addEventListener('click', (e) => {
            if (e.target.closest('[data-lightbox-close]') || e.target === modal) {
                closeLightbox();
            }
        });

        // Touchpad 2-finger scroll and Mouse Wheel handling
        stage?.addEventListener('wheel', (e) => {
            e.preventDefault();

            if (e.ctrlKey) {
                // Pinch-to-zoom on touchpad OR Ctrl + Mouse Wheel
                const zoomFactor = Math.exp(-e.deltaY * 0.008);
                zoomToPoint(currentZoom * zoomFactor, e.clientX, e.clientY);
            } else {
                // 2-finger pan on touchpad / mousepad or regular scroll
                panX -= e.deltaX;
                panY -= e.deltaY;
                applyTransform(false);
            }
        }, { passive: false });

        // Double click / tap to toggle zoom towards clicked point
        stage?.addEventListener('dblclick', (e) => {
            if (e.target.closest('.adasi-image-lightbox__toolbar') || e.target.closest('.adasi-image-lightbox__header') || e.target.closest('.adasi-image-lightbox__nav-btn')) return;
            if (currentZoom > 1.1) {
                resetZoom();
            } else {
                zoomToPoint(2.2, e.clientX, e.clientY);
            }
        });

        // Pointer Events (Mouse drag and Touch drag/pinch)
        stage?.addEventListener('pointerdown', (e) => {
            if (e.target.closest('.adasi-image-lightbox__toolbar') || e.target.closest('.adasi-image-lightbox__header') || e.target.closest('.adasi-image-lightbox__nav-btn')) return;
            activePointers.set(e.pointerId, e);

            if (activePointers.size === 1) {
                // Single pointer pan (Mouse or 1-finger touch)
                if (e.button !== undefined && e.button !== 0) return;
                isDragging = true;
                dragStartX = e.clientX;
                dragStartY = e.clientY;
                initialPanX = panX;
                initialPanY = panY;
                stage.classList.add('is-dragging');
                stage.setPointerCapture(e.pointerId);
            } else if (activePointers.size === 2) {
                // 2-finger touch pinch zoom
                isDragging = false;
                const points = Array.from(activePointers.values());
                const dx = points[0].clientX - points[1].clientX;
                const dy = points[0].clientY - points[1].clientY;
                initialPinchDistance = Math.hypot(dx, dy);
                initialPinchZoom = currentZoom;
            }
        });

        stage?.addEventListener('pointermove', (e) => {
            if (!activePointers.has(e.pointerId)) return;
            activePointers.set(e.pointerId, e);

            if (activePointers.size === 1 && isDragging) {
                const deltaX = e.clientX - dragStartX;
                const deltaY = e.clientY - dragStartY;
                panX = initialPanX + deltaX;
                panY = initialPanY + deltaY;
                applyTransform(false);
            } else if (activePointers.size === 2) {
                const points = Array.from(activePointers.values());
                const dx = points[0].clientX - points[1].clientX;
                const dy = points[0].clientY - points[1].clientY;
                const distance = Math.hypot(dx, dy);
                if (initialPinchDistance > 0) {
                    const midX = (points[0].clientX + points[1].clientX) / 2;
                    const midY = (points[0].clientY + points[1].clientY) / 2;
                    const targetZoom = initialPinchZoom * (distance / initialPinchDistance);
                    zoomToPoint(targetZoom, midX, midY);
                }
            }
        });

        const handlePointerEnd = (e) => {
            activePointers.delete(e.pointerId);
            if (stage.hasPointerCapture(e.pointerId)) {
                stage.releasePointerCapture(e.pointerId);
            }
            if (activePointers.size === 0) {
                isDragging = false;
                stage.classList.remove('is-dragging');
            }
        };

        stage?.addEventListener('pointerup', handlePointerEnd);
        stage?.addEventListener('pointercancel', handlePointerEnd);

        window.addEventListener('pageshow', (e) => {
            if (e.persisted && isOpen) {
                closeLightbox({ restoreFocus: false });
            }
        });

        // Keyboard Shortcuts + Tab Trap
        window.addEventListener('keydown', (e) => {
            if (!modal || !isOpen) return;
            if (e.key === 'Tab') {
                const focusables = Array.from(modal.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'))
                    .filter((el) => el.offsetParent !== null);
                if (focusables.length) {
                    const first = focusables[0];
                    const last = focusables[focusables.length - 1];
                    if (e.shiftKey && document.activeElement === first) {
                        e.preventDefault();
                        last.focus();
                    } else if (!e.shiftKey && document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                    }
                }
                return;
            }
            if (e.key === 'Escape') {
                closeLightbox();
            } else if (e.key === 'ArrowRight' || e.key === 'd' || e.key === 'D') {
                nextImage();
            } else if (e.key === 'ArrowLeft' || e.key === 'a' || e.key === 'A') {
                prevImage();
            } else if (e.key === '+' || e.key === '=') {
                zoomIn();
            } else if (e.key === '-' || e.key === '_') {
                zoomOut();
            } else if (e.key === '0' || e.key === ' ') {
                resetZoom();
            }
        });

        // Global Event Delegation for any image preview triggers with automatic Gallery grouping
        document.addEventListener('click', (e) => {
            if (e.defaultPrevented) return;
            const trigger = e.target.closest('[data-lightbox-image], a.image-preview-trigger, a[data-lightbox-preview], a[href*="/attachments/"]:has(img), a.qc-evidence-preview');
            if (!trigger) return;

            const href = trigger.getAttribute('href') || trigger.dataset.lightboxImage || trigger.dataset.src;
            const img = trigger.querySelector('img');

            if (href && (img || /\.(jpe?g|png|webp|gif|bmp|svg)(\?.*)?$/i.test(href) || trigger.hasAttribute('data-lightbox-image') || trigger.classList.contains('image-preview-trigger'))) {
                e.preventDefault();
                e.stopPropagation();

                // Find all image triggers within the same parent section or container for gallery mode
                const container = trigger.closest('.row, [class~="tw:grid"], .card, [data-lightbox-group]') || document;
                const triggers = Array.from(container.querySelectorAll('[data-lightbox-image], a.image-preview-trigger, a[data-lightbox-preview], a[href*="/attachments/"]:has(img), a.qc-evidence-preview'));

                const gallery = triggers.map(t => {
                    const tHref = t.getAttribute('href') || t.dataset.lightboxImage || t.dataset.src;
                    const tImg = t.querySelector('img');
                    const tTitle = t.getAttribute('title') || t.dataset.title || tImg?.getAttribute('alt') || @js(__('common.review.evidence_image'));
                    return { src: tHref, title: tTitle, downloadUrl: tHref };
                }).filter(item => item.src);

                const currentIndex = triggers.indexOf(trigger);
                openLightbox(href, trigger.getAttribute('title') || trigger.dataset.title || img?.getAttribute('alt') || @js(__('common.review.evidence_image')), href, gallery, currentIndex >= 0 ? currentIndex : 0);
            }
        });
    });
})();
</script>

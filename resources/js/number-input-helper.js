/**
 * ADASI Portal Supplier — Multi-Digit Number Live Formatter Helper
 * Displays a non-destructive floating reader badge for numeric inputs
 * whenever the user types >= 4 digits (>= 1,000) so large numbers are instantly readable.
 */
(function (window, document) {
    'use strict';
    const t = (key, replacements) => window.AdasiI18n.t(key, replacements);

    let activeBadge = null;
    let activeInput = null;

    function formatCompactEn(num) {
        const abs = Math.abs(num);
        if (abs >= 1e12) {
            const val = (num / 1e12).toFixed(2).replace(/\.?0+$/, '');
            return t('js.number.trillion', { value: val });
        }
        if (abs >= 1e9) {
            const val = (num / 1e9).toFixed(2).replace(/\.?0+$/, '');
            return t('js.number.billion', { value: val });
        }
        if (abs >= 1e6) {
            const val = (num / 1e6).toFixed(2).replace(/\.?0+$/, '');
            return t('js.number.million', { value: val });
        }
        if (abs >= 1e3) {
            const val = (num / 1e3).toFixed(2).replace(/\.?0+$/, '');
            return t('js.number.thousand', { value: val });
        }
        return '';
    }

    function formatNumberWithCommas(valStr) {
        if (!valStr) return '';
        const parts = valStr.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return parts.join('.');
    }

    function detectUnit(input) {
        if (input.dataset?.unit) {
            return ` ${input.dataset.unit}`;
        }
        const name = (input.name || '').toLowerCase();
        const id = (input.id || '').toLowerCase();
        const cls = (input.className || '').toLowerCase();

        if (name.includes('price') || id.includes('price') || cls.includes('price')) {
            const currSelect = document.querySelector('#quotationCurrency, [name="currency"]');
            return currSelect?.value ? ` ${currSelect.value}` : '';
        }
        if (name.includes('rate') || id.includes('rate')) {
            return ' IDR';
        }
        if (name.includes('weight') || id.includes('weight') || cls.includes('weight')) {
            return ' kg';
        }
        if (name.includes('thick') || name.includes('width') || name.includes('length') || 
            name.includes('inner') || name.includes('outer') || cls.includes('dimension')) {
            return ' mm';
        }
        if (name.includes('qty') || name.includes('quantity')) {
            return ' pcs';
        }
        return '';
    }

    const VIEWPORT_PADDING = 8;

    function getOrCreateBadge() {
        if (!activeBadge) {
            activeBadge = document.createElement('div');
            activeBadge.className = 'ui-number-preview-badge';
            activeBadge.setAttribute('aria-hidden', 'true');
            if ('popover' in activeBadge && typeof activeBadge.showPopover === 'function') {
                activeBadge.setAttribute('popover', 'manual');
            }
            document.body.appendChild(activeBadge);
        }
        return activeBadge;
    }

    function positionBadge(input, badge) {
        const rect = input.getBoundingClientRect();
        const badgeWidth = badge.offsetWidth || 160;
        const badgeHeight = badge.offsetHeight || 26;
        const vw = window.innerWidth || document.documentElement?.clientWidth || 1024;
        const vh = window.innerHeight || document.documentElement?.clientHeight || 768;
        const spaceAbove = rect.top - VIEWPORT_PADDING;
        const spaceBelow = vh - rect.bottom - VIEWPORT_PADDING;

        // Place above input if space permits (or has more room than below), otherwise flip below
        // so the focused field is never obscured (WCAG 2.4.11).
        let top = (spaceAbove >= badgeHeight + 6 || spaceAbove >= spaceBelow)
            ? rect.top - badgeHeight - 6
            : rect.bottom + 6;
        top = Math.max(VIEWPORT_PADDING, Math.min(vh - badgeHeight - VIEWPORT_PADDING, top));

        const style = window.getComputedStyle ? window.getComputedStyle(input) : null;
        const isRightAligned = (style && style.textAlign === 'right') ||
            input.classList?.contains('tw:text-end') ||
            input.classList?.contains('tw:text-right') ||
            (input.getAttribute?.('class') || '').includes('text-right');

        let left = isRightAligned
            ? rect.right - badgeWidth
            : rect.left;

        const minLeft = VIEWPORT_PADDING;
        const maxLeft = Math.max(minLeft, vw - badgeWidth - VIEWPORT_PADDING);
        if (left > maxLeft) left = maxLeft;
        if (left < minLeft) left = minLeft;

        badge.style.top = `${Math.round(top)}px`;
        badge.style.left = `${Math.round(left)}px`;
    }

    function updateBadge(input) {
        const raw = String(input.value || '').trim();
        const cleanNum = raw.replace(/[^\d.-]/g, '');
        const num = parseFloat(cleanNum);

        const parsedMinThreshold = input.dataset?.minThreshold !== undefined
            ? parseFloat(input.dataset.minThreshold)
            : NaN;
        const threshold = Number.isFinite(parsedMinThreshold)
            ? parsedMinThreshold
            : ((input.dataset?.formatNumber === 'true' || input.dataset?.annualRateInput !== undefined) ? 1 : 1000);

        if (!raw || isNaN(num) || num <= 0 || (threshold > 0 && Math.abs(num) < threshold)) {
            hideBadge();
            return;
        }

        const badge = getOrCreateBadge();
        const formatted = formatNumberWithCommas(cleanNum);
        const compact = formatCompactEn(num);
        const unit = detectUnit(input);

        const formattedEl = document.createElement('span');
        formattedEl.className = 'ui-number-badge__formatted';
        formattedEl.textContent = `${formatted}${unit}`;

        const nodes = [formattedEl];
        if (compact) {
            const compactEl = document.createElement('span');
            compactEl.className = 'ui-number-badge__compact';
            compactEl.textContent = `(${compact})`;
            nodes.push(compactEl);
        }
        badge.replaceChildren(...nodes);

        if (typeof badge.showPopover === 'function' && badge.getAttribute?.('popover') === 'manual') {
            try {
                if (!badge.matches?.(':popover-open')) {
                    badge.showPopover();
                }
            } catch {}
        }
        badge.classList.add('is-visible');
        activeInput = input;
        positionBadge(input, badge);
    }

    function hideBadge() {
        if (activeBadge) {
            activeBadge.classList.remove('is-visible');
            if (typeof activeBadge.hidePopover === 'function') {
                try {
                    if (activeBadge.matches?.(':popover-open')) {
                        activeBadge.hidePopover();
                    }
                } catch {}
            }
        }
        activeInput = null;
    }

    function isEligibleInput(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        if (el.type === 'number') return true;
        if (el.dataset?.formatNumber === 'true' || el.dataset?.annualRateInput !== undefined) return true;
        const cls = el.className || '';
        return cls.includes('dimension-input') || 
               cls.includes('price-input') || 
               cls.includes('quantity-input') || 
               cls.includes('offered-weight-input') ||
               cls.includes('weight-unit-display') ||
               cls.includes('material-quantity');
    }

    function initNumberHelper() {
        document.addEventListener('input', (e) => {
            if (isEligibleInput(e.target)) {
                updateBadge(e.target);
            }
        }, true);

        document.addEventListener('focusin', (e) => {
            if (isEligibleInput(e.target)) {
                updateBadge(e.target);
            }
        }, true);

        document.addEventListener('focusout', (e) => {
            if (isEligibleInput(e.target)) {
                hideBadge();
            }
        }, true);

        // Prevent mouse wheel / trackpad scroll from mutating focused number inputs
        // while keeping page and modal scrolling unobstructed (passive + blur).
        document.addEventListener('wheel', (e) => {
            const target = e.target;
            if (
                target
                && target.tagName === 'INPUT'
                && target.type === 'number'
                && !target.readOnly
                && !target.disabled
                && document.activeElement === target
                && typeof target.blur === 'function'
            ) {
                target.blur();
            }
        }, { capture: true, passive: true });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && activeBadge?.classList?.contains('is-visible')) {
                hideBadge();
            }
        }, true);

        let repositionRaf = null;
        let scrollEndFallbackTimer = null;
        const syncBadgePosition = () => {
            if (!activeInput || activeInput.isConnected === false) {
                hideBadge();
                return;
            }
            if (activeBadge && activeBadge.classList.contains('is-visible')) {
                positionBadge(activeInput, activeBadge);
            }
        };
        const scheduleBadgePosition = () => {
            if (repositionRaf !== null) return;
            repositionRaf = window.requestAnimationFrame(() => {
                repositionRaf = null;
                syncBadgePosition();
            });
        };

        document.addEventListener('scroll', scheduleBadgePosition, { capture: true, passive: true });
        if ('onscrollend' in window) {
            document.addEventListener('scrollend', syncBadgePosition, { capture: true, passive: true });
        } else {
            document.addEventListener('scroll', () => {
                clearTimeout(scrollEndFallbackTimer);
                scrollEndFallbackTimer = setTimeout(syncBadgePosition, 100);
            }, { capture: true, passive: true });
        }

        window.addEventListener('resize', scheduleBadgePosition, { passive: true });
        window.addEventListener('pagehide', hideBadge, { passive: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initNumberHelper);
    } else {
        initNumberHelper();
    }
})(window, document);

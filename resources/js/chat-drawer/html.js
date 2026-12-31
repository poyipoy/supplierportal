/** Markup shared by the parts of the chat panel. Server and user text must go through escapeHtml. */
const CHIP = 'tw:inline-flex tw:items-center tw:rounded-ui-xs tw:border tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold';
const CHIP_NEUTRAL = 'tw:border-outline-variant tw:bg-surface-container tw:text-on-surface-variant';
const CHIP_TONES = {
    danger: 'tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground',
    warning: 'tw:border-warning/40 tw:bg-warning-container tw:text-warning-container-foreground',
    success: 'tw:border-success/40 tw:bg-success-container tw:text-success-container-foreground',
    primary: 'tw:border-primary/40 tw:bg-primary-container tw:text-primary-container-foreground',
};

const ACTION = 'ui-motion ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:whitespace-nowrap tw:rounded-ui-sm tw:border tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:no-underline';
const ACTION_NEUTRAL = 'tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container';
const ACTION_TONES = {
    danger: 'tw:border-error tw:bg-surface tw:text-error tw:hover:bg-error-container tw:hover:text-error-container-foreground',
    warning: 'tw:border-warning tw:bg-warning-container tw:text-warning-container-foreground tw:hover:brightness-95',
    success: 'tw:border-transparent tw:bg-button-success tw:text-button-success-foreground tw:hover:bg-button-success-hover',
};

/** The server names a tone inside a longer class such as `bg-warning`. */
function toneClasses(source, tones, neutral) {
    const value = String(source ?? '').toLowerCase();
    const tone = Object.keys(tones).find((name) => value.includes(name));
    return tones[tone] ?? neutral;
}

export const chipClass = (source) => `${CHIP} ${toneClasses(source, CHIP_TONES, CHIP_NEUTRAL)}`;
export const actionClass = (variant) => `${ACTION} ${toneClasses(variant, ACTION_TONES, ACTION_NEUTRAL)}`;

export const byId = (id) => document.getElementById(id);

export const escapeHtml = (value) => String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

/** Accepts only this portal's own avatar routes; anything else falls back to initials. */
export function safeAvatarUrl(raw) {
    if (typeof raw !== 'string' || raw.trim() === '') return '';
    try {
        const parsed = new URL(raw, window.location.origin);
        const isAvatar = parsed.origin === window.location.origin
            && ['http:', 'https:'].includes(parsed.protocol)
            && /(?:^|\/)(?:profile\/avatar|users\/[^/]+\/avatar)$/.test(parsed.pathname);
        return isAvatar ? parsed.pathname + parsed.search : '';
    } catch {
        return '';
    }
}

export function avatarHtml(name, rawUrl, sizeClass = 'tw:h-8 tw:w-8 tw:text-ui-xs') {
    const url = safeAvatarUrl(rawUrl);
    const initials = String(name || '').trim().split(/\s+/).filter(Boolean).slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase()).join('') || '?';
    const inner = url
        ? `<img src="${escapeHtml(url)}" alt="" loading="lazy" decoding="async" class="tw:h-full tw:w-full tw:object-cover">`
        : `<span aria-hidden="true">${escapeHtml(initials)}</span>`;
    return `<span aria-hidden="true" class="tw:inline-flex tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container tw:font-semibold tw:text-secondary-container-foreground ${sizeClass}">${inner}</span>`;
}

export const loadFailureHtml = (message, icon) => `
    <div class="ui-alert tw:m-3 tw:flex tw:items-start tw:gap-2.5 tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:p-3 tw:text-ui-sm tw:text-error-container-foreground tw:text-pretty" role="alert">
        ${icon}
        <span class="tw:min-w-0 tw:flex-1">${escapeHtml(message)}</span>
    </div>
`;

export function renderInlineLoading(target, label) {
    const inlineLoader = window.AdasiLoader?.createInlineLoader?.(label);
    if (inlineLoader) {
        target.replaceChildren(inlineLoader);
        return;
    }
    target.innerHTML = '<div class="ui-inline-loading tw:py-8" role="status" aria-live="polite"><div class="ui-inline-loading__pill"><span class="ui-spinner" aria-hidden="true"></span><span class="ui-inline-loading__text"></span></div></div>';
    target.querySelector('.ui-inline-loading__text').textContent = label;
}

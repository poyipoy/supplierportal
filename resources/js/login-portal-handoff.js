import { isSameOriginHttpUrl } from './origin-validator.js';

/**
 * After a correct password the browser would show its own loading sign until the portal has answered, because
 * that wait is part of a page navigation. Here the login page shows the logo and does the waiting with
 * background requests, so only one short navigation to a finished page is left (PostLoginHandoff.php).
 */
const LOGO_STARTED_KEY = 'adasi:auth-splash:started-at';
const PREPARE_LIMIT_MS = 30000;
const FILES_LIMIT_MS = 4000;

const wait = (ms) => new Promise((resolve) => { window.setTimeout(resolve, ms); });
const template = () => document.querySelector('template[data-login-splash-template]');
const isDark = () => document.documentElement.dataset.theme === 'dark';

/** Fetches the logo that will be shown while the password is still being checked. */
export function preloadLoginLogo() {
    const logo = template()?.content.querySelector('[data-login-splash-media]');
    if (!logo) return;
    const still = isDark() || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    new window.Image().src = still ? logo.dataset.fallbackSrc : logo.getAttribute('src');
}

export function showLoginLogo() {
    const source = template();
    if (!source || document.querySelector('[data-login-splash]')) return false;

    const content = source.content.cloneNode(true);
    const overlay = content.querySelector('[data-login-splash]');
    if (isDark()) {
        // The frames are drawn on white, so the dark theme shows the still wordmark, as in auth-splash.js.
        const logo = overlay.querySelector('[data-login-splash-media]');
        const picture = logo.parentElement;
        picture.classList.remove('auth-splash__picture--frames');
        picture.querySelectorAll('source').forEach((candidate) => candidate.remove());
        logo.src = logo.dataset.fallbackSrc;
    }
    for (const element of document.body.children) {
        if (!element.inert && !/^(SCRIPT|STYLE|TEMPLATE)$/.test(element.tagName)) {
            element.inert = true;
            element.dataset.loginSplashInert = '';
        }
    }
    overlay.hidden = false;
    overlay.removeAttribute('aria-hidden');
    document.body.append(content);
    overlay.querySelector('.auth-splash__panel').focus({ preventScroll: true });
    try {
        window.sessionStorage.setItem(LOGO_STARTED_KEY, String(Date.now()));
    } catch { /* Without storage the portal page starts the logo again. */ }

    return true;
}

/** The browser can bring this page back from its history with the logo still on it. */
export function hideLoginLogo() {
    document.querySelector('[data-login-splash]')?.remove();
    document.querySelectorAll('[data-login-splash-inert]').forEach((element) => {
        element.inert = false;
        delete element.dataset.loginSplashInert;
    });
}

/** Puts the portal's files in the browser cache. A file that fails is simply loaded by the portal page. */
const downloadPortalFiles = async () => {
    const files = JSON.parse(template()?.dataset.portalAssets || '[]');
    await Promise.allSettled(files.map(async (file) => (await window.fetch(file, { credentials: 'same-origin' })).blob()));
};

/** Returns the finished page's address, or the address from the sign-in answer when it could not be prepared. */
const preparePortalPage = async (address) => {
    try {
        const response = await window.fetch(address, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'text/html', 'X-Auth-Splash-Client': 'prepare' },
            signal: window.AbortSignal?.timeout?.(PREPARE_LIMIT_MS),
        });
        const answer = await response.json();

        return answer?.ok === true && isSameOriginHttpUrl(answer.redirect_url, window.location.href)
            ? answer.redirect_url
            : address;
    } catch {
        return address;
    }
};

/** Never rejects: the user is signed in, so the caller must not submit the form a second time. */
export async function openPortal(address) {
    const files = downloadPortalFiles().catch(() => {});
    const page = await preparePortalPage(address);
    await Promise.race([files, wait(FILES_LIMIT_MS)]);
    window.location.assign(page);
}

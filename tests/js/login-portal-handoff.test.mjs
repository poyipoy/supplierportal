import test, { afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';

import { bootAuthLoginSplashForms } from '../../resources/js/auth-login-splash.js';
import { hideLoginLogo, openPortal, preloadLoginLogo, showLoginLogo } from '../../resources/js/login-portal-handoff.js';

const HOST = 'https://portal.example';
const answer = (body, ok = true, status = 200) => ({ ok, status, json: async () => body, blob: async () => ({}) });
const settle = () => new Promise((resolve) => { setImmediate(resolve); });

/** The parts of the login page that the handoff touches. */
function loginPage({ fetch, assets = [], theme = '', reducedMotion = false }) {
    const opened = [];
    const preloaded = [];
    const requests = [];
    const stored = {};
    const element = (tagName, extra = {}) => ({ tagName, dataset: {}, inert: false, ...extra });
    const logo = { dataset: { fallbackSrc: '/wordmark.png' }, src: '/frames.webp', getAttribute: () => '/frames.webp' };
    const classes = new Set(['auth-splash__picture--frames']);
    const picture = { classList: { remove: (name) => classes.delete(name) }, querySelectorAll: () => [] };
    logo.parentElement = picture;
    const panel = { focused: 0, focus() { this.focused += 1; } };
    const overlay = element('DIV', {
        hidden: true,
        removeAttribute() {},
        remove() { body.children.splice(body.children.indexOf(overlay), 1); },
        querySelector: (selector) => (selector === '.auth-splash__panel' ? panel : logo),
    });
    const card = element('MAIN');
    const already = element('ASIDE', { inert: true });
    const script = element('SCRIPT');
    const body = { children: [card, already, script], append: () => { body.children.push(overlay); } };
    const template = {
        dataset: { portalAssets: JSON.stringify(assets) },
        content: { querySelector: () => logo, cloneNode: () => ({ querySelector: () => overlay }) },
    };
    const shown = () => (body.children.includes(overlay) ? overlay : null);
    globalThis.document = {
        body,
        documentElement: { dataset: { theme } },
        querySelector: (selector) => (selector === '[data-login-splash]' ? shown() : template),
        querySelectorAll: (selector) => (selector === '[data-login-splash-inert]' ? body.children.filter((node) => 'loginSplashInert' in node.dataset) : []),
    };
    globalThis.window = {
        location: { href: `${HOST}/login`, origin: HOST, assign: (url) => opened.push(url) },
        sessionStorage: { setItem: (key, value) => { stored[key] = value; } },
        Image: class { set src(url) { preloaded.push(url); } },
        matchMedia: () => ({ matches: reducedMotion }),
        AbortSignal,
        setTimeout: (...args) => setTimeout(...args),
        requestAnimationFrame: (callback) => callback(),
        addEventListener() {},
        fetch: async (url, options = {}) => { requests.push({ url, options }); return fetch(url, options); },
    };
    return { opened, preloaded, requests, stored, overlay, card, already, script, logo, classes, panel, shown };
}

afterEach(() => {
    mock.timers.reset();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.CSS;
    delete globalThis.FormData;
    delete globalThis.HTMLFormElement;
});

test('the portal page is prepared by a background request before the browser opens it', async () => {
    const page = loginPage({ fetch: async () => answer({ ok: true, redirect_url: '/v2/app/purchasing' }) });
    await openPortal('/oauth/authorize?state=x');

    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, '/oauth/authorize?state=x');
    assert.equal(page.requests[0].options.headers['X-Auth-Splash-Client'], 'prepare');
    assert.equal(page.requests[0].options.headers.Accept, 'text/html');
    assert.equal(page.requests[0].options.cache, 'no-store');
    assert.deepEqual(page.opened, ['/v2/app/purchasing']);
});

for (const [name, fetch] of [
    ['the request fails', async () => { throw new TypeError('network'); }],
    ['the answer is a page', async () => ({ json: async () => { throw new SyntaxError('html'); } })],
    ['the server could not prepare it', async () => answer({ ok: false })],
    ['the address is on another site', async () => answer({ ok: true, redirect_url: 'https://evil.example/' })],
]) test(`the browser opens the signed-in address itself when ${name}`, async () => {
    const page = loginPage({ fetch });
    await openPortal('/dashboard');
    assert.deepEqual(page.opened, ['/dashboard']);
});

test('the portal files are downloaded meanwhile, and a slow or broken file holds the page for four seconds at most', async () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    const page = loginPage({
        assets: ['/build/a.css', '/build/b.js', '/build/slow.js'],
        fetch: async (url) => {
            if (url === '/build/slow.js') return new Promise(() => {});
            if (url === '/build/b.js') throw new TypeError('network');
            return answer({ ok: true, redirect_url: '/portal' });
        },
    });
    const opening = openPortal('/dashboard');
    await settle();
    assert.deepEqual(page.requests.map(({ url }) => url).sort(), ['/build/a.css', '/build/b.js', '/build/slow.js', '/dashboard']);
    mock.timers.tick(3999);
    await settle();
    assert.deepEqual(page.opened, []);
    mock.timers.tick(1);
    await opening;
    assert.deepEqual(page.opened, ['/portal']);
});

test('the logo covers the login page, notes its start time and can be taken away again', () => {
    const page = loginPage({ fetch: async () => answer({}) });
    assert.equal(showLoginLogo(), true);
    assert.equal(page.overlay.hidden, false);
    assert.equal(page.panel.focused, 1);
    assert.deepEqual([page.card.inert, page.script.inert, page.overlay.inert], [true, false, false]);
    assert.ok(Math.abs(Number(page.stored['adasi:auth-splash:started-at']) - Date.now()) < 5000);
    assert.equal(showLoginLogo(), false, 'one logo at a time');

    hideLoginLogo();
    assert.equal(page.shown(), null);
    assert.deepEqual([page.card.inert, page.already.inert], [false, true], 'what was inert before stays inert');
});

test('the dark theme shows the still wordmark, because the frames are drawn on white', () => {
    const page = loginPage({ theme: 'dark', fetch: async () => answer({}) });
    showLoginLogo();
    assert.equal(page.logo.src, '/wordmark.png');
    assert.equal(page.classes.has('auth-splash__picture--frames'), false);
});

test('the logo that will be shown is the one fetched ahead', () => {
    for (const [options, expected] of [[{}, '/frames.webp'], [{ theme: 'dark' }, '/wordmark.png'], [{ reducedMotion: true }, '/wordmark.png']]) {
        const page = loginPage({ ...options, fetch: async () => answer({}) });
        preloadLoginLogo();
        assert.deepEqual(page.preloaded, [expected]);
    }
});

/** Runs one submit of the login form and returns what happened. */
async function submitLogin(payload, prepared, status = 200) {
    let submitted = 0;
    let onSubmit;
    const page = loginPage({
        fetch: async (url, options) => (options.method === 'POST' ? answer(payload, status < 400, status) : prepared()),
    });
    const button = { dataset: {}, disabled: false, setAttribute() {}, removeAttribute() {}, querySelector: () => null };
    const form = {
        action: `${HOST}/login`, dataset: {}, isConnected: true,
        querySelector: (selector) => (selector.includes('submit') ? button : null),
        querySelectorAll: () => [],
        addEventListener: (type, callback) => { onSubmit = callback; },
    };
    const find = globalThis.document.querySelectorAll;
    globalThis.document.querySelectorAll = (selector) => (selector === 'form[data-login-splash-form]' ? [form] : find(selector));
    globalThis.CSS = { escape: (name) => name };
    globalThis.FormData = class {};
    globalThis.HTMLFormElement = class { submit() { submitted += 1; } };
    bootAuthLoginSplashForms();
    await onSubmit({ defaultPrevented: false, preventDefault() {} });

    return { ...page, button, posts: page.requests.filter(({ options }) => options.method === 'POST').length, submitted };
}

test('a correct password shows the logo, prepares the page and opens it', async () => {
    const page = await submitLogin({ ok: true, splash: true, redirect_url: '/dashboard' }, async () => answer({ ok: true, redirect_url: '/portal' }));
    assert.notEqual(page.shown(), null);
    assert.deepEqual(page.opened, ['/portal']);
    assert.deepEqual([page.posts, page.submitted], [1, 0]);
});

test('a failing background request never sends the password a second time', async () => {
    const page = await submitLogin({ ok: true, splash: true, redirect_url: '/dashboard' }, async () => { throw new TypeError('network'); });
    assert.deepEqual(page.opened, ['/dashboard']);
    assert.deepEqual([page.posts, page.submitted], [1, 0]);
});

test('the second factor page opens at once, without the logo', async () => {
    const page = await submitLogin({ ok: true, splash: false, two_factor: true, redirect_url: '/two-factor-challenge' }, async () => assert.fail('nothing to prepare'));
    assert.equal(page.shown(), null);
    assert.deepEqual(page.opened, ['/two-factor-challenge']);
    assert.equal(page.requests.length, 1);
});

test('a wrong password shows no logo and gives the button back', async () => {
    const page = await submitLogin({ ok: false, errors: { email: ['Wrong'] } }, async () => assert.fail('nothing to prepare'), 422);
    assert.equal(page.shown(), null);
    assert.deepEqual(page.opened, []);
    assert.equal(page.button.disabled, false);
});

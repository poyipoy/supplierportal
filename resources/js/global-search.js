/**
 * Document search dialog, imported on first use (global-search-trigger.js).
 *
 * Server text is only ever written with textContent.
 */
import { AdasiModal } from './adasi-modal.js';

const MIN_LENGTH = 2;

export function moveActive(current, key, count) {
    if (count === 0) return -1;
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;

    return (current + (key === 'ArrowDown' ? 1 : -1) + count) % count;
}

/** Debounce, abort and ordering. It knows nothing about the DOM. */
export function createSearchSession({
    endpoint,
    onState,
    fetchImpl = (...args) => globalThis.fetch(...args),
    setTimer = (callback, ms) => globalThis.setTimeout(callback, ms),
    clearTimer = (id) => globalThis.clearTimeout(id),
    debounceMs = 250,
    slowMs = 300,
    timeoutMs = 15000,
}) {
    let term = null;
    let sequence = 0;
    let controller = null;
    let timers = [];

    const stop = () => {
        sequence += 1;
        timers.forEach(clearTimer);
        timers = [];
        controller?.abort();
        controller = null;
    };

    const run = async () => {
        const current = sequence;
        const wanted = term;
        const isStale = () => current !== sequence;
        const abort = new AbortController();
        controller = abort;
        let timedOut = false;

        timers.push(
            setTimer(() => { if (!isStale()) onState({ kind: 'loading', term: wanted }); }, slowMs),
            setTimer(() => { timedOut = true; abort.abort(); }, timeoutMs),
        );

        let state;
        try {
            const response = await fetchImpl(`${endpoint}?q=${encodeURIComponent(wanted)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: abort.signal,
            });

            if (response.status === 401 || response.status === 419) {
                state = { kind: 'signed-out' };
            } else if (response.status === 429) {
                state = { kind: 'throttled' };
            } else if (!response.ok) {
                state = { kind: 'error' };
            } else {
                const body = await response.json();
                const groups = Array.isArray(body.groups) ? body.groups : [];
                const searched = Array.isArray(body.searched) ? body.searched : [];
                state = groups.length ? { kind: 'results', groups } : { kind: 'none', searched };
            }
        } catch {
            if (isStale() || (abort.signal.aborted && !timedOut)) return;
            state = { kind: 'error' };
        }

        if (isStale()) return;

        timers.forEach(clearTimer);
        timers = [];
        controller = null;
        onState({ ...state, term: wanted });
    };

    return {
        input(value) {
            const next = String(value).trim();
            if (next === term) return;

            stop();
            term = next;

            // By character, as the server counts.
            if ([...next].length < MIN_LENGTH) {
                onState({ kind: next ? 'short' : 'hint', term: next });

                return;
            }

            onState({ kind: 'pending', term: next });
            timers.push(setTimer(run, debounceMs));
        },
        retry() {
            stop();
            onState({ kind: 'pending', term });

            return run();
        },
        cancel() {
            stop();
            term = null;
        },
    };
}

/** Root-relative paths only, so a result can never leave the portal. */
const isPortalPath = (url) => typeof url === 'string' && /^\/(?![/\\])/.test(url);
const CHIP_TONES = new Set(['success', 'warning', 'error', 'info', 'neutral']);

export function createGlobalSearch(win, dialog, {
    modal = AdasiModal.getOrCreateInstance(dialog),
    navigate = (url, label) => (win.AdasiNavigateUrl ? win.AdasiNavigateUrl(url, { label }) : win.location.assign(url)),
    ...sessionOptions
} = {}) {
    const doc = win.document;
    const part = (name) => dialog.querySelector(`[data-global-search-${name}]`);
    const input = part('input');
    const results = part('results');
    const status = part('status');
    const message = part('message');
    const retry = part('retry');
    const spinner = part('spinner');
    const toneIcons = part('icons');
    const isMac = /mac|iphone|ipad/i.test(win.navigator?.platform ?? '');
    const text = (key, values = {}) => {
        const copy = dialog.querySelector(`[data-gs-text="${key}"]`).textContent.trim();

        return Object.entries(values).reduce(
            (result, [name, value]) => result.replace(`:${name}`, () => value),
            isMac ? copy.replace('Ctrl+K', '⌘K') : copy,
        );
    };

    let options = [];
    let active = -1;
    let frame = null;
    let origin = null;

    const element = (tag, className, content) => {
        const node = doc.createElement(tag);
        node.setAttribute('class', className);
        if (content !== undefined) node.textContent = content;

        return node;
    };

    const select = (index) => {
        active = index;
        options.forEach((option, position) => option.node.setAttribute('aria-selected', String(position === index)));

        if (index < 0) {
            input.removeAttribute('aria-activedescendant');

            return;
        }

        input.setAttribute('aria-activedescendant', options[index].node.getAttribute('id'));
        options[index].node.scrollIntoView?.({ block: 'nearest' });
    };

    const clearResults = () => {
        options = [];
        results.replaceChildren();
        results.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        select(-1);
    };

    const say = (copy, announce = true) => {
        message.textContent = copy;
        message.hidden = copy === '';
        status.textContent = announce ? copy : '';
    };

    const open = (option) => {
        // The opened document takes focus, not the frame the search was asked from.
        frame = null;
        origin = null;
        modal.hide();
        navigate(option.url, option.label);
    };

    const optionFor = (item, index) => {
        const link = element('a', 'ui-global-search__option');
        link.setAttribute('id', `global-search-option-${index}`);
        link.setAttribute('role', 'option');
        link.setAttribute('href', item.url);
        link.setAttribute('tabindex', '-1');

        const body = element('span', 'ui-global-search__text');
        body.append(element('span', 'ui-global-search__number', item.number));
        if (item.name) body.append(element('span', 'ui-global-search__name', item.name));
        link.append(body);

        if (item.status) {
            const tone = CHIP_TONES.has(item.status.tone) ? item.status.tone : 'neutral';
            const chip = element('span', `ui-status-chip ui-status-chip--${tone}`);
            const iconTemplate = toneIcons?.content?.querySelector?.(`[data-tone="${tone}"]`);
            if (iconTemplate) chip.append(iconTemplate.cloneNode(true));
            chip.append(element('span', 'tw:truncate', item.status.label));
            link.append(chip);
        }

        const option = { node: link, url: item.url, label: item.number };
        link.addEventListener('click', (event) => {
            // Modified and middle clicks stay the browser's: they open a new tab.
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

            event.preventDefault();
            open(option);
        });
        link.addEventListener('mousemove', () => select(options.indexOf(option)));

        return option;
    };

    const render = (groups) => {
        clearResults();
        let more = false;

        const nodes = groups.map((group, groupIndex) => {
            const items = group.items.filter((item) => isPortalPath(item.url));
            if (!items.length) return null;
            const wrapper = element('div', 'ui-global-search__group');
            const heading = element('div', 'ui-global-search__heading', group.label);
            heading.setAttribute('id', `global-search-group-${groupIndex}`);
            heading.setAttribute('role', 'presentation');
            wrapper.setAttribute('role', 'group');
            wrapper.setAttribute('aria-labelledby', `global-search-group-${groupIndex}`);
            wrapper.append(heading);

            items.forEach((item) => {
                const option = optionFor(item, options.length);
                options.push(option);
                wrapper.append(option.node);
            });

            if (group.has_more) {
                more = true;
                const note = element('p', 'ui-global-search__more', text('more'));
                note.setAttribute('aria-hidden', 'true');
                wrapper.append(note);
            }

            return wrapper;
        }).filter(Boolean);

        results.replaceChildren(...nodes);
        results.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        say('', false);
        status.textContent = [
            options.length === 1 ? text('count_one') : text('count_many', { count: options.length }),
            more ? text('more') : '',
        ].filter(Boolean).join(' ');
        select(options.length ? 0 : -1);
    };

    const session = createSearchSession({
        ...sessionOptions,
        endpoint: dialog.getAttribute('data-global-search-endpoint'),
        onState: (state) => {
            const busy = state.kind === 'pending' || state.kind === 'loading';
            results.setAttribute('aria-busy', String(busy));
            if (spinner) spinner.hidden = !busy;
            retry.hidden = state.kind !== 'error';

            // The previous results stay while the next ones load, with none preselected: a quick Enter must not open one.
            if (state.kind === 'pending') {
                select(-1);
                if (results.hidden) say('', false);

                return;
            }

            if (state.kind === 'loading') {
                select(-1);
                if (results.hidden) {
                    say(text('loading'));
                } else {
                    status.textContent = text('loading');
                }

                return;
            }

            if (state.kind === 'results') {
                render(state.groups);

                return;
            }

            clearResults();

            if (state.kind === 'signed-out') {
                // session-sync.js owns the sign-in dialog that follows.
                say('', false);
            } else if (state.kind === 'none') {
                say([
                    text('none', { term: state.term }),
                    state.searched.length ? text('none_searched', { types: state.searched.join(', ') }) : text('none_nothing'),
                ].join(' '));
            } else if (state.kind === 'hint' || state.kind === 'short') {
                say(text(state.kind), false);
            } else {
                say(text(state.kind));
            }
        },
    });

    input.addEventListener('input', () => session.input(input.value));
    input.addEventListener('keydown', (event) => {
        if (event.isComposing || event.keyCode === 229) return;

        if (event.key === 'Escape') {
            // A search field would otherwise spend the first Escape on clearing itself.
            event.preventDefault();
            modal.hide();
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (active >= 0) open(options[active]);
        } else if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)
            && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && options.length) {
            event.preventDefault();
            select(active < 0 ? 0 : moveActive(active, event.key, options.length));
        }
    });
    retry.addEventListener('click', () => {
        input.focus();
        session.retry();
    });

    dialog.addEventListener('adasi:modal-hidden', () => {
        session.cancel();
        if (spinner) spinner.hidden = true;
        results.setAttribute('aria-busy', 'false');
        clearResults();
        input.value = '';
        say('', false);

        // AdasiModal cannot reach into a frame, so focus goes back by hand.
        if (frame) {
            const [target, targetFrame] = [origin, frame];
            win.setTimeout(() => {
                if (!target?.isConnected) return;
                targetFrame.focus();
                target.focus();
            }, 0);
        }
        frame = null;
        origin = null;
    });

    return {
        open({ returnFocus = null, frameWindow = null } = {}) {
            frame = frameWindow;
            origin = returnFocus;
            session.input('');
            modal.show(null, { returnFocus: frameWindow ? null : returnFocus });
            input.focus();
        },
        focusInput() {
            input.focus();
            input.select();
        },
    };
}

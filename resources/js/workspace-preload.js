/**
 * Loads a page while the user is still pointing at its link, so the click only has to reveal it.
 *
 * Holds at most one page. It does not know about sessions, tabs or the DOM: the shell decides what may be
 * loaded (`canStart`), builds and removes the hidden panel (`mount`, `discard`), and receives the page once
 * through `take()`.
 */
export const PRELOAD_MARKER = 'preload';

const defaultTimers = {
    setTimeout: (fn, ms) => globalThis.setTimeout(fn, ms),
    clearTimeout: (id) => globalThis.clearTimeout(id),
};

export function createMenuPreloader({
    dwellMs = 65,
    ttlMs = 10000,
    canStart = () => true,
    mount,
    discard,
    timers = defaultTimers,
}) {
    let intent = null;
    let held = null;

    const drop = () => {
        if (!held) return;
        const { page, expiryId } = held;
        held = null;
        timers.clearTimeout(expiryId);
        discard(page);
    };

    const start = () => {
        if (!intent?.due || held?.url === intent.url || !canStart()) return;
        drop();
        const { url } = intent;
        const page = mount(url);
        if (page) held = { url, page, expiryId: timers.setTimeout(drop, ttlMs) };
    };

    const forget = () => {
        if (intent) timers.clearTimeout(intent.timerId);
        intent = null;
    };

    return {
        /** The pointer or the keyboard focus reached a link. */
        point(url, delayMs = dwellMs) {
            if (intent?.url !== url) {
                forget();
                intent = { url, due: false, timerId: 0 };
            } else if (intent.due) {
                start();
                return;
            }
            timers.clearTimeout(intent.timerId);
            const pointed = intent;
            const elapse = () => {
                pointed.due = true;
                if (intent === pointed) start();
            };
            if (delayMs > 0) intent.timerId = timers.setTimeout(elapse, delayMs);
            else elapse();
        },
        /** The pointer left the link. A page that is already loading stays available for a moment. */
        leave: forget,
        /** Whatever blocked `canStart` is over. */
        resume: start,
        /** Hands the page over for `url`, or null. The caller owns it from here on. */
        take(url) {
            forget();
            if (held?.url !== url) {
                drop();
                return null;
            }
            const { page, expiryId } = held;
            held = null;
            timers.clearTimeout(expiryId);
            return page;
        },
        clear() {
            forget();
            drop();
        },
    };
}

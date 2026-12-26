// Keeps the "time left" of a quotation deadline current, measured on the server clock.
// The server decides: at the deadline second offers are closed (now >= deadline), the
// same rule as App\Support\Procurement\QuotationDeadline.

const MINUTE = 60_000;

// Must read the same as QuotationDeadline::remainingLabel().
export function formatRemaining(seconds, copy) {
    if (seconds <= 0) return copy.closed;

    const minutes = Math.ceil(seconds / 60);
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor((minutes % 1440) / 60);
    const rest = minutes % 60;

    let parts = [['minute', rest]];
    if (hours > 0) parts = [['hour', hours], ['minute', rest]];
    if (days > 0) parts = [['day', days], ['hour', hours]];

    const time = parts
        .filter(([, count]) => count > 0)
        .map(([unit, count]) => copy[`${unit}_${count === 1 ? 'one' : 'other'}`].replace(':count', String(count)))
        .join(' ');

    return copy.left.replace(':time', time);
}

export function createDeadlineClock({
    element,
    doc = document,
    now = () => Date.now(),
    schedule = (callback, delay) => setTimeout(callback, delay),
    cancel = (timer) => clearTimeout(timer),
}) {
    const copy = JSON.parse(element.dataset.copy);
    const remaining = element.querySelector('[data-deadline-remaining]');
    const { deadlineLock, deadlineReason, deadlineReasonText } = element.dataset;
    const button = deadlineLock ? doc.querySelector(deadlineLock) : null;
    const reason = deadlineReason ? doc.querySelector(deadlineReason) : null;

    let deadline = 0;
    let offset = 0;
    let timer = null;
    let locked = false;

    const read = (deadlineIso, serverNowIso) => {
        deadline = Date.parse(deadlineIso);
        offset = Date.parse(serverNowIso) - now();
    };

    const lock = () => {
        if (!button) return;
        locked = true;
        if (!button.disabled) button.disabled = true;
        if (!reason) return;
        button.setAttribute('aria-describedby', deadlineReason.replace(/^#/, ''));
        // Written only when it changes, so it is announced once.
        if (reason.textContent.trim() !== deadlineReasonText) reason.textContent = deadlineReasonText;
    };

    const unlock = () => {
        if (!locked) return;
        locked = false;
        button.disabled = button.closest('form')?.dataset.quotationCancelled === 'true';
        button.removeAttribute('aria-describedby');
        if (reason) reason.textContent = '';
    };

    const tick = () => {
        if (timer !== null) cancel(timer);
        timer = null;

        const left = deadline - (now() + offset);
        const text = formatRemaining(left / 1000, copy);
        if (remaining.textContent !== text) remaining.textContent = text;

        if (left <= 0) {
            lock();

            return;
        }

        unlock();
        // Wake when the wording changes next, which also lands on the deadline itself.
        timer = schedule(tick, ((left - 1) % MINUTE) + 1);
    };

    // The deadline may have been extended while the page was open.
    const update = (deadlineIso, serverNowIso, label = null) => {
        if (!deadlineIso || !serverNowIso) return;
        const time = element.querySelector('time');
        if (label && time && time !== remaining) {
            time.textContent = label;
            time.setAttribute('datetime', deadlineIso);
        }
        read(deadlineIso, serverNowIso);
        tick();
    };

    read(element.dataset.deadlineAt, element.dataset.serverNow);
    tick();

    return { tick, update };
}

export function bootQuotationDeadlines(root = document) {
    root.querySelectorAll('[data-quotation-deadline]').forEach((element) => {
        if (element.dataset.deadlineBound === 'true') return;
        element.dataset.deadlineBound = 'true';

        const clock = createDeadlineClock({ element });
        // Background tabs and sleeping laptops delay timers.
        document.addEventListener('visibilitychange', clock.tick);
        window.addEventListener('pageshow', clock.tick);
        document.addEventListener('adasi:quotation-availability', (event) => {
            const detail = event.detail || {};
            clock.update(detail.deadline_at, detail.server_now, detail.deadline_label);
        });

        const button = element.dataset.deadlineLock ? document.querySelector(element.dataset.deadlineLock) : null;
        if (button) {
            // The submit guard re-enables every button after a refused request.
            new MutationObserver(() => clock.tick()).observe(button, { attributes: true, attributeFilter: ['disabled'] });
        }
    });

    // The extend dialog comes back open with its errors after a refused full-page post.
    root.querySelectorAll('dialog[data-quotation-deadline-dialog][data-reopen-on-load="true"]').forEach((dialog) => {
        window.AdasiModal?.getOrCreateInstance(dialog)?.show();
    });
}

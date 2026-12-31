import { byId, chipClass, escapeHtml } from './html.js';

/** The PR or PO a conversation is about, with details that unfold. */
export function createContextPanel({ copy, icons }) {
    const contextEl = byId('chatDrawerContext');
    const hide = () => contextEl.classList.add('tw:hidden');

    function render(context) {
        if (!context) {
            hide();
            contextEl.replaceChildren();
            return;
        }

        const fields = (context.fields || []).map((field) => `
            <div class="chat-context-field">
                <div class="tw:text-on-surface-variant">${escapeHtml(field.label)}</div>
                <div class="tw:font-semibold tw:truncate">${escapeHtml(field.value)}</div>
            </div>
        `).join('');
        const link = context.url
            ? `<a href="${escapeHtml(context.url)}" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:bg-surface-container" title="${escapeHtml(copy.open_details)}" aria-label="${escapeHtml(copy.open_context)}">${icons.open}</a>`
            : '';

        contextEl.innerHTML = `
            <div class="chat-context-compact tw:flex tw:justify-between tw:gap-2 tw:items-center">
                <div class="tw:min-w-0">
                    <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                        <span class="${chipClass(context.type === 'PO' ? 'success' : 'primary')}">${escapeHtml(context.type || 'DOC')}</span>
                        <div class="tw:font-bold tw:truncate">${escapeHtml(context.title || '-')}</div>
                    </div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate tw:mt-1">${escapeHtml(context.subtitle || '')}</div>
                </div>
                <div class="tw:flex tw:gap-2 tw:shrink-0">
                    <button type="button" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:bg-surface-container" data-chat-context-toggle title="${escapeHtml(copy.toggle)}" aria-label="${escapeHtml(copy.toggle_context)}">
                        ${icons.toggle}
                    </button>
                    ${link}
                </div>
            </div>
            <div class="chat-context-grid tw:hidden tw:mt-2" id="chatContextDetail">${fields}</div>
        `;
        contextEl.classList.remove('tw:hidden');
    }

    contextEl.addEventListener('click', (event) => {
        if (event.target.closest('[data-chat-context-toggle]')) byId('chatContextDetail').classList.toggle('tw:hidden');
    });

    return { hide, render };
}

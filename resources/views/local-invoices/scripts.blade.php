@once
@push('scripts')
<script>
const applySubmitButtonBusy = (button) => {
    if (!button) return;
    if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
        window.AdasiButton.startLoading(button);
        return;
    }
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const spinner = document.createElement('span');
    spinner.className = 'ui-spinner tw:mr-1.5';
    spinner.setAttribute('aria-hidden', 'true');
    button.prepend(spinner);
};
document.querySelectorAll('.local-invoice-form').forEach(form => form.addEventListener('submit', () => {
    applySubmitButtonBusy(form.querySelector('[type="submit"]'));
}));
document.querySelectorAll('.local-workflow-form').forEach(form => form.addEventListener('submit', async event => {
    event.preventDefault();
    const result = await window.AdasiAlert.confirm({title: form.dataset.confirm, text: @js(__('local_invoice.interaction.recorded_history')), confirmText: @js(__('local_invoice.interaction.confirm'))});
    if (result.isConfirmed) { applySubmitButtonBusy(form.querySelector('[type="submit"]')); form.submit(); }
}));
document.querySelectorAll('[data-print-receipt]').forEach(button => button.addEventListener('click', () => window.print()));
const copyViaFallbackTextarea = (text) => {
    const host = document.querySelector('dialog[open]') || document.body;
    const textArea = document.createElement('textarea');
    textArea.value = text;
    textArea.setAttribute('readonly', 'readonly');
    textArea.style.position = 'fixed';
    textArea.style.left = '-999999px';
    textArea.style.top = '-999999px';
    host.appendChild(textArea);
    textArea.focus({ preventScroll: true });
    textArea.select();
    const ok = document.execCommand('copy');
    textArea.remove();
    if (!ok) {
        throw new Error('execCommand copy returned false');
    }
};
document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-copy-text], [data-copy-target]') : null;
    if (!button) return;
    const targetSelector = button.getAttribute('data-copy-target');
    const targetEl = targetSelector ? document.querySelector(targetSelector) : null;
    const text = targetEl ? (targetEl.value ?? targetEl.textContent) : button.getAttribute('data-copy-text');
    const successMsg = button.getAttribute('data-copy-msg') || @js(__('local_invoice.interaction.bank_copied'));
    if (!text) return;
    try {
        let copied = false;
        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);
                copied = true;
            } catch {
                copied = false;
            }
        }
        if (!copied) {
            copyViaFallbackTextarea(text);
        }
        if (window.AdasiToast) {
            window.AdasiToast.success(successMsg);
        } else if (window.Toast) {
            window.Toast.fire({ icon: 'success', title: successMsg });
        }
    } catch (err) {
        window.AdasiDebug?.error('Failed to copy text: ', err);
        if (window.AdasiToast) {
            window.AdasiToast.error(@js(__('local_invoice.interaction.copy_failed')));
        }
    }
});
</script>
@endpush
@endonce

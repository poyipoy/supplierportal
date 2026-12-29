import { t } from './i18n.js';

/**
 * A page opened before a release can ask for a lazy file the server no longer has. Reloading by itself
 * would discard typed input, so the visitor decides when to reload.
 */
export function installMissingChunkNotice(win = window, translate = t) {
    let shown = false;
    win.addEventListener('vite:preloadError', () => {
        if (shown) return;
        shown = true;

        const notice = {
            type: 'warning',
            message: translate('js.navigation.file_missing'),
            autoClose: 0,
            actions: [{
                label: translate('js.navigation.reload'),
                variant: 'primary',
                dismiss: false,
                onClick: () => {
                    if (win.AdasiUnsaved?.isDirty()) win.AdasiUnsaved.showReloadConfirmation();
                    else win.location.reload();
                },
            }],
        };
        if (win.AdasiToast) win.AdasiToast.show(notice);
        else (win.__adasiToastQueue ??= []).push(notice);
    });
}

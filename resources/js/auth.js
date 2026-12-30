import './debug-logger.js';
import Alpine from '@alpinejs/csp';
import { bootDialogDrag } from './adasi-dialog-drag.js';
import { registerToastCenter } from './toast-center';
import { registerUiPrimitives } from './alpine/ui-primitives.js';
import { registerAuthProfileComponents } from './alpine/auth-profile.js';
import { installAuthAlertBridge } from './auth-alert-bridge';
import { bootAuthGuestSession } from './auth-guest-session';
import { bootAuthLoginSplashForms } from './auth-login-splash';
import './asset-protection';
import './form-a11y';
import { bootFormLabelGuard } from './form-label-guard.js';
import './submit-guard';

window.Alpine = Alpine;

const hasMarker = (selector) => document.querySelector(selector) !== null;

const gatedComponents = [
    ['[x-data^="adasiFileUploadComponent"]', () => import('./file-upload')
        .then((module) => Alpine.data('adasiFileUploadComponent', module.adasiFileUploadComponent))],
    ['[x-data^="searchableSelect"]', () => import('./searchable-select')
        .then((module) => Alpine.data('searchableSelect', module.searchableSelect))],
    ['[x-data^="supplierRegistrationWizard"]', () => import('./alpine/supplier-registration-wizard.js')
        .then((module) => Alpine.data('supplierRegistrationWizard', module.supplierRegistrationWizard))],
].filter(([selector]) => hasMarker(selector)).map(([, load]) => load());

if (gatedComponents.length) {
    await Promise.allSettled(gatedComponents);
}

bootDialogDrag(document, window);
bootFormLabelGuard(document);
registerToastCenter(Alpine);
registerUiPrimitives(Alpine);
registerAuthProfileComponents(Alpine);
installAuthAlertBridge();

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const openDialogTrigger = target.closest('[data-open-ui-dialog]');
    if (openDialogTrigger && openDialogTrigger.dataset.openUiDialog) {
        openDialogTrigger.focus?.({ preventScroll: true });
        window.dispatchEvent(new CustomEvent('open-ui-dialog', { detail: openDialogTrigger.dataset.openUiDialog }));
        return;
    }

    const closeDialogTrigger = target.closest('[data-close-ui-dialog]');
    if (closeDialogTrigger && closeDialogTrigger.dataset.closeUiDialog) {
        window.dispatchEvent(new CustomEvent('close-ui-dialog', { detail: closeDialogTrigger.dataset.closeUiDialog }));
    }
});

Alpine.start();

const bootDeferredAuthModules = () => {
    import('./adasi-tooltip').then((module) => module.bootAdasiTooltips(document));
    if (hasMarker('[data-auth-login-page]')) {
        bootAuthGuestSession(window, document);
    }
    if (hasMarker('form[data-login-splash-form]')) {
        bootAuthLoginSplashForms();
    }
    if (hasMarker('[data-password-assistance]')) import('./password-assistance');
    if (hasMarker('form[data-async-submit]')) import('./async-form-submit');
    if (hasMarker('form[data-locale-switcher], [data-locale-option]')) import('./locale-switcher');
    if (hasMarker('[role="dialog"]')) import('./overlay-modality');
    if (hasMarker('select:not([multiple]):not([data-native-select="true"]):not([x-ref="nativeSelect"]):not([x-ref="nativeMultiSelect"])')) {
        import('./adasi-select').then((module) => {
            window.AdasiSelect = module.AdasiSelect;
            module.bootAdasiSelects(document);
        });
    }
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootDeferredAuthModules, { once: true });
} else {
    bootDeferredAuthModules();
}

const acknowledgeAuthSplashCore = () => {
    queueMicrotask(() => Alpine.nextTick(() => window.AdasiAuthSplash?.markCoreReady()));
};

if (document.readyState !== 'complete' && !window.AdasiAuthSplash?.domReady) {
    document.addEventListener('DOMContentLoaded', acknowledgeAuthSplashCore, { once: true });
} else {
    acknowledgeAuthSplashCore();
}

let telemetryConsentGranted = false;

export function setConsent(granted) {
    telemetryConsentGranted = Boolean(granted);
}

export function hasConsent() {
    if (!telemetryConsentGranted) {
        return false;
    }
    if (typeof navigator !== 'undefined' && navigator.doNotTrack === '1') {
        return false;
    }
    return true;
}

export function hydrateConsentFromDom(doc = typeof document !== 'undefined' ? document : null) {
    if (!doc) {
        telemetryConsentGranted = false;
        return false;
    }
    const meta = doc.querySelector('meta[name="adasi-telemetry-enabled"]');
    const enabled = meta?.getAttribute('content') === '1';
    setConsent(enabled);
    return hasConsent();
}

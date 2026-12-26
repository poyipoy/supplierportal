@once
@push('scripts')
<script nonce="{{ app(\App\Support\Security\CspNonce::class)->get() }}">
    document.addEventListener('click', function (event) {
        var trigger = event.target && event.target.closest ? event.target.closest('[data-error-action]') : null;
        if (!trigger) return;
        var action = trigger.getAttribute('data-error-action');
        if (action === 'reload') {
            window.location.reload();
        } else if (action === 'back') {
            var rawFallback = trigger.getAttribute('data-error-fallback') || '/';
            var safeFallback = '/';
            try {
                var parsed = new URL(rawFallback, window.location.origin);
                if (parsed.origin === window.location.origin && (parsed.protocol === 'http:' || parsed.protocol === 'https:') && !parsed.pathname.startsWith('//')) {
                    safeFallback = parsed.pathname + parsed.search + parsed.hash;
                }
            } catch (e) {
                safeFallback = '/';
            }
            if (window.history.length > 1) {
                window.history.back();
            } else {
                window.location.assign(safeFallback);
            }
        }
    });
</script>
@endpush
@endonce

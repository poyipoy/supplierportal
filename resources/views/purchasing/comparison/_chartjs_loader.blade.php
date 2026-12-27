{{-- Trigger the self-hosted tree-shaken Chart.js Vite chunk lazily without blocking HTML parse. --}}
<script>
(() => {
    if (typeof window === 'undefined') return;
    const boot = () => {
        if (typeof window.Chart === 'function') {
            window.dispatchEvent(new CustomEvent('adasi:chartjs-ready'));
            return;
        }
        window.AdasiLoadChartJs?.();
    };
    if (document.readyState === 'complete') {
        setTimeout(boot, 0);
    } else {
        window.addEventListener('load', () => setTimeout(boot, 0), { once: true });
    }
})();
</script>

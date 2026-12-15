{{-- Defer Chart.js CDN loading until after window.load so slow or unreachable CDN responses never block HTML parsing, app.js module boot, or iframe readiness. --}}
<script>
(() => {
    if (typeof window === 'undefined' || typeof document === 'undefined') return;

    const CHART_JS_SRC = 'https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js';
    const CHART_JS_INTEGRITY = 'sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ';
    const currentNonce = document.currentScript?.nonce || document.currentScript?.getAttribute?.('nonce') || '';

    window.AdasiLoadChartJs = function adasiLoadChartJs() {
        if (typeof window.Chart !== 'undefined') {
            return Promise.resolve(window.Chart);
        }
        if (window.__adasiChartJsPromise) {
            return window.__adasiChartJsPromise;
        }

        window.__adasiChartJsPromise = new Promise((resolve) => {
            const script = document.createElement('script');
            script.src = CHART_JS_SRC;
            script.integrity = CHART_JS_INTEGRITY;
            script.crossOrigin = 'anonymous';
            script.async = true;
            if (currentNonce) {
                script.nonce = currentNonce;
            }
            script.addEventListener('load', () => {
                window.dispatchEvent(new CustomEvent('adasi:chartjs-ready'));
                resolve(window.Chart || null);
            }, { once: true });
            script.addEventListener('error', () => {
                window.__adasiChartJsPromise = null;
                resolve(null);
            }, { once: true });
            (document.head || document.documentElement).appendChild(script);
        });

        return window.__adasiChartJsPromise;
    };

    const scheduleChartJsLoad = () => {
        setTimeout(() => {
            window.AdasiLoadChartJs?.();
        }, 0);
    };

    if (document.readyState === 'complete') {
        scheduleChartJsLoad();
    } else {
        window.addEventListener('load', scheduleChartJsLoad, { once: true });
    }
})();
</script>

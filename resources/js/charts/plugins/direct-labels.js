function readToken(name, fallback) {
    if (typeof document === 'undefined' || typeof getComputedStyle !== 'function') return fallback;
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

export const adasiDirectLabels = {
    id: 'adasiDirectLabels',

    afterDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const { ctx, chartArea } = chart;
        if (!chartArea) return;

        const fontFamily = readToken('--ui-font-sans', 'sans-serif');
        const ink = readToken('--md-on-surface', '#0f172a');

        const isHorizontal = chart.options?.indexAxis === 'y';
        const format = typeof options.format === 'function' ? options.format : (v) => String(v);
        const totals = Array.isArray(options.totals) ? options.totals : null;
        const lastVisibleDatasetIndex = chart.data.datasets.reduce(
            (last, _ds, idx) => (chart.isDatasetVisible(idx) ? idx : last),
            -1,
        );
        if (lastVisibleDatasetIndex < 0) return;

        const meta = chart.getDatasetMeta(lastVisibleDatasetIndex);

        ctx.save();
        ctx.font = `600 11px ${fontFamily}`;
        ctx.fillStyle = ink;

        (meta?.data || []).forEach((bar, index) => {
            if (!bar) return;
            const rawVal = totals ? totals[index] : chart.data.datasets[lastVisibleDatasetIndex].data[index];
            if (rawVal === null || rawVal === undefined || !Number.isFinite(Number(rawVal))) return;
            const label = format(Number(rawVal), index);
            if (isHorizontal) {
                ctx.textAlign = 'left';
                ctx.textBaseline = 'middle';
                const tx = Math.min(chartArea.right + 4, bar.x + 6);
                ctx.fillText(label, tx, bar.y);
            } else {
                ctx.textAlign = 'center';
                ctx.textBaseline = 'bottom';
                ctx.fillText(label, bar.x, Math.max(chartArea.top + 11, bar.y - 4));
            }
        });

        ctx.restore();
    },
};

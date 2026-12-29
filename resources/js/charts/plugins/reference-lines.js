function toFiniteNumber(value) {
    if (value === null || value === undefined || value === '' || typeof value === 'boolean') return null;
    const num = Number(value);
    return Number.isFinite(num) ? num : null;
}

function readToken(name, fallback) {
    if (typeof document === 'undefined' || typeof getComputedStyle !== 'function') return fallback;
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

/**
 * Vertical dashed reference guide lines (for example, 60-day and 90-day delivery SLA targets).
 */
export const adasiReferenceLines = {
    id: 'adasiReferenceLines',

    afterDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const lines = Array.isArray(options.lines) ? options.lines : [];
        if (lines.length === 0) return;

        const { ctx, chartArea, scales } = chart;
        if (!chartArea || !scales?.x) return;

        const xScale = scales.x;
        const defaultColor = options.color || readToken('--md-chart-warning', '#8A5708');
        const fontFamily = readToken('--ui-font-sans', 'sans-serif');

        ctx.save();

        for (const line of lines) {
            const val = toFiniteNumber(line?.value);
            if (val === null) continue;
            const px = xScale.getPixelForValue(val);
            if (!Number.isFinite(px) || px < chartArea.left || px > chartArea.right) continue;

            const stroke = line.color || defaultColor;
            ctx.strokeStyle = stroke;
            ctx.lineWidth = 1.25;
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(px, chartArea.top);
            ctx.lineTo(px, chartArea.bottom);
            ctx.stroke();
            ctx.setLineDash([]);

            if (line.label) {
                ctx.font = `600 11px ${fontFamily}`;
                ctx.fillStyle = stroke;
                ctx.textAlign = 'right';
                ctx.textBaseline = 'top';
                ctx.fillText(String(line.label), px - 4, chartArea.top + 3);
            }
        }

        ctx.restore();
    },
};

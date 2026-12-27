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
 * Horizontal P10-P90 whisker + P25-P75 IQR bar + P50 median diamond + SLA markers.
 * Rows with sample_n < 5 (mode === 'dots') degrade to individual jitter dots + median.
 */
export const adasiWhiskerRange = {
    id: 'adasiWhiskerRange',

    afterDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const rows = Array.isArray(options.rows) ? options.rows : [];
        if (rows.length === 0) return;

        const { ctx, chartArea, scales } = chart;
        if (!chartArea || !scales?.x || !scales?.y) return;

        const xScale = scales.x;
        const yScale = scales.y;
        const barColor = options.barColor || readToken('--md-chart-series-1', '#1F5FA6');
        const whiskerColor = readToken('--md-on-surface-variant', '#526071');
        const medianColor = readToken('--md-on-surface', '#0F172A');
        const surfaceColor = readToken('--md-surface', '#FFFFFF');
        const slaColor = readToken('--md-chart-warning', '#8A5708');
        const fontFamily = readToken('--ui-font-sans', 'sans-serif');

        ctx.save();

        // SLA vertical threshold guides (e.g. 60d / 90d delivery targets).
        const slaLines = Array.isArray(options.slaLines) ? options.slaLines : [];
        for (const sla of slaLines) {
            const val = toFiniteNumber(sla?.value);
            if (val === null) continue;
            const px = xScale.getPixelForValue(val);
            if (px < chartArea.left || px > chartArea.right) continue;
            ctx.strokeStyle = slaColor;
            ctx.lineWidth = 1.25;
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(px, chartArea.top);
            ctx.lineTo(px, chartArea.bottom);
            ctx.stroke();
            ctx.setLineDash([]);

            if (sla.label) {
                ctx.font = `600 11px ${fontFamily}`;
                ctx.fillStyle = slaColor;
                ctx.textAlign = 'right';
                ctx.textBaseline = 'top';
                ctx.fillText(String(sla.label), px - 4, chartArea.top + 3);
            }
        }

        // Clip whisker geometry to the plot area.
        ctx.beginPath();
        ctx.rect(chartArea.left, chartArea.top, chartArea.right - chartArea.left, chartArea.bottom - chartArea.top);
        ctx.clip();

        rows.forEach((row, index) => {
            const cy = yScale.getPixelForValue(index);
            if (!Number.isFinite(cy)) return;

            if (row.mode === 'dots') {
                const rawPoints = Array.isArray(row.raw_days) ? row.raw_days : [];
                rawPoints.forEach((day, dIdx) => {
                    const numDay = toFiniteNumber(day);
                    if (numDay === null) return;
                    const px = xScale.getPixelForValue(numDay);
                    if (!Number.isFinite(px)) return;
                    const jitterY = ((dIdx % 3) - 1) * 3;
                    ctx.beginPath();
                    ctx.arc(px, cy + jitterY, 4, 0, Math.PI * 2);
                    ctx.fillStyle = barColor;
                    ctx.fill();
                    ctx.lineWidth = 1.25;
                    ctx.strokeStyle = surfaceColor;
                    ctx.stroke();
                });
            } else if (row.mode === 'whisker') {
                const v10 = toFiniteNumber(row.p10);
                const v25 = toFiniteNumber(row.p25);
                const v75 = toFiniteNumber(row.p75);
                const v90 = toFiniteNumber(row.p90);
                if (v10 !== null && v25 !== null && v75 !== null && v90 !== null) {
                    const x10 = xScale.getPixelForValue(v10);
                    const x25 = xScale.getPixelForValue(v25);
                    const x75 = xScale.getPixelForValue(v75);
                    const x90 = xScale.getPixelForValue(v90);

                    // P10-P90 whisker line + end caps
                    ctx.strokeStyle = whiskerColor;
                    ctx.lineWidth = 1.75;
                    ctx.beginPath();
                    ctx.moveTo(x10, cy);
                    ctx.lineTo(x90, cy);
                    ctx.moveTo(x10, cy - 5);
                    ctx.lineTo(x10, cy + 5);
                    ctx.moveTo(x90, cy - 5);
                    ctx.lineTo(x90, cy + 5);
                    ctx.stroke();

                    // P25-P75 IQR solid box
                    const boxH = 12;
                    const boxW = Math.max(3, x75 - x25);
                    ctx.fillStyle = barColor;
                    ctx.globalAlpha = 0.85;
                    ctx.fillRect(x25, cy - boxH / 2, boxW, boxH);
                    ctx.globalAlpha = 1;
                }
            }

            // P50 Median diamond marker
            const medianVal = toFiniteNumber(row.p50);
            if (medianVal !== null) {
                const mx = xScale.getPixelForValue(medianVal);
                const r = 5.5;
                ctx.beginPath();
                ctx.moveTo(mx, cy - r);
                ctx.lineTo(mx + r, cy);
                ctx.lineTo(mx, cy + r);
                ctx.lineTo(mx - r, cy);
                ctx.closePath();
                ctx.fillStyle = medianColor;
                ctx.fill();
                ctx.lineWidth = 1.5;
                ctx.strokeStyle = surfaceColor;
                ctx.stroke();
            }
        });

        ctx.restore();
    },
};

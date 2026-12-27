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
 * Connected Trajectory Plot overlay (1:1 Artificial Analysis before -> after shift):
 * Draws faded baseline point (t-1), vector line, and directional arrowhead to current point (t).
 */
export const adasiTrajectoryArrows = {
    id: 'adasiTrajectoryArrows',

    beforeDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const vectors = Array.isArray(options.vectors) ? options.vectors : [];
        if (vectors.length === 0) return;

        const { ctx, chartArea, scales } = chart;
        if (!chartArea || !scales?.x || !scales?.y) return;

        const xScale = scales.x;
        const yScale = scales.y;
        const positiveColor = readToken('--md-chart-ok', '#198754');
        const negativeColor = readToken('--md-chart-ng', '#B12B21');
        const neutralColor = readToken('--md-on-surface-variant', '#526071');
        const surface = readToken('--md-surface', '#FFFFFF');

        ctx.save();
        ctx.beginPath();
        ctx.rect(chartArea.left, chartArea.top, chartArea.right - chartArea.left, chartArea.bottom - chartArea.top);
        ctx.clip();

        for (const v of vectors) {
            const fx = toFiniteNumber(v?.from_x);
            const fy = toFiniteNumber(v?.from_y);
            const tx = toFiniteNumber(v?.to_x);
            const ty = toFiniteNumber(v?.to_y);
            if (fx === null || fy === null || tx === null || ty === null) continue;
            const x1 = xScale.getPixelForValue(fx);
            const y1 = yScale.getPixelForValue(fy);
            const x2 = xScale.getPixelForValue(tx);
            const y2 = yScale.getPixelForValue(ty);
            if (![x1, y1, x2, y2].every(Number.isFinite)) continue;

            const dx = x2 - x1;
            const dy = y2 - y1;
            const dist = Math.hypot(dx, dy);
            if (dist < 3) continue;

            const delta = Number(v.delta_score ?? 0);
            const stroke = delta > 0.5 ? positiveColor : (delta < -0.5 ? negativeColor : neutralColor);

            // Faded baseline dot (t-1)
            ctx.save();
            ctx.globalAlpha = 0.42;
            ctx.beginPath();
            ctx.arc(x1, y1, 4, 0, Math.PI * 2);
            ctx.fillStyle = stroke;
            ctx.fill();
            ctx.lineWidth = 1;
            ctx.strokeStyle = surface;
            ctx.stroke();

            // Connecting shaft stopped slightly before target dot center
            const ux = dx / dist;
            const uy = dy / dist;
            const endX = x2 - ux * 7;
            const endY = y2 - uy * 7;

            ctx.globalAlpha = 0.72;
            ctx.strokeStyle = stroke;
            ctx.lineWidth = 1.5;
            ctx.setLineDash([4, 3]);
            ctx.beginPath();
            ctx.moveTo(x1, y1);
            ctx.lineTo(endX, endY);
            ctx.stroke();
            ctx.setLineDash([]);

            // Directional arrowhead
            const headLen = 7;
            const angle = Math.atan2(dy, dx);
            ctx.fillStyle = stroke;
            ctx.beginPath();
            ctx.moveTo(endX, endY);
            ctx.lineTo(endX - headLen * Math.cos(angle - Math.PI / 6), endY - headLen * Math.sin(angle - Math.PI / 6));
            ctx.lineTo(endX - headLen * Math.cos(angle + Math.PI / 6), endY - headLen * Math.sin(angle + Math.PI / 6));
            ctx.closePath();
            ctx.fill();
            ctx.restore();
        }

        ctx.restore();
    },
};

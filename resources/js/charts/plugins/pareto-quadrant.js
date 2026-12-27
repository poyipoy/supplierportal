function toFiniteNumber(value) {
    if (value === null || value === undefined || value === '' || typeof value === 'boolean') return null;
    const num = Number(value);
    return Number.isFinite(num) ? num : null;
}

/**
 * Compute non-dominated 2D Pareto frontier sorted ascending along X.
 * Mirrors App\Support\Analytics\AnalyticsMath::paretoFrontier().
 */
export function computeParetoFrontier(points, { xDir = 'higher_is_better', yDir = 'higher_is_better' } = {}) {
    if (!Array.isArray(points) || points.length === 0) return [];
    const eligible = [];
    for (const point of points) {
        if (!point || point.is_low_sample) continue;
        const x = toFiniteNumber(point.x);
        const y = toFiniteNumber(point.y);
        if (x === null || y === null) continue;
        eligible.push({ point, x, y });
    }
    if (eligible.length === 0) return [];

    const xHigher = xDir === 'higher_is_better';
    const yHigher = yDir === 'higher_is_better';

    eligible.sort((a, b) => {
        if (a.x !== b.x) return xHigher ? b.x - a.x : a.x - b.x;
        return yHigher ? b.y - a.y : a.y - b.y;
    });

    const frontier = [];
    let bestY = null;
    for (const item of eligible) {
        const betterY = bestY === null || (yHigher ? item.y > bestY : item.y < bestY);
        const last = frontier[frontier.length - 1];
        const same = Boolean(last && last.x === item.x && last.y === item.y);
        if (betterY || same) {
            frontier.push(item);
            bestY = bestY === null ? item.y : (yHigher ? Math.max(bestY, item.y) : Math.min(bestY, item.y));
        }
    }

    frontier.sort((a, b) => a.x - b.x);
    return frontier.map((item) => item.point);
}

function readToken(name, fallback) {
    if (typeof document === 'undefined' || typeof getComputedStyle !== 'function') return fallback;
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

export const adasiParetoQuadrant = {
    id: 'adasiParetoQuadrant',

    beforeDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const { ctx, chartArea, scales } = chart;
        if (!chartArea || !scales?.x || !scales?.y) return;

        const { left, right, top, bottom } = chartArea;
        const xScale = scales.x;
        const yScale = scales.y;

        ctx.save();
        ctx.beginPath();
        ctx.rect(left, top, right - left, bottom - top);
        ctx.clip();

        // Neutral plot ground contrasts against the attractive quadrant without heavy borders.
        const plotGround = options.plotGround || readToken('--md-chart-plot-ground', 'rgba(15, 23, 42, 0.02)');
        ctx.fillStyle = plotGround;
        ctx.fillRect(left, top, right - left, bottom - top);

        const thresholdX = toFiniteNumber(options.thresholdX);
        const thresholdY = toFiniteNumber(options.thresholdY);
        if (thresholdX !== null && thresholdY !== null) {
            const tx = xScale.getPixelForValue(thresholdX);
            const ty = yScale.getPixelForValue(thresholdY);
            const xHigher = (options.xDir || 'higher_is_better') === 'higher_is_better';
            const yHigher = (options.yDir || 'higher_is_better') === 'higher_is_better';

            const qLeft = xHigher ? Math.max(left, Math.min(right, tx)) : left;
            const qRight = xHigher ? right : Math.max(left, Math.min(right, tx));
            const qTop = yHigher ? top : Math.max(top, Math.min(bottom, ty));
            const qBottom = yHigher ? Math.max(top, Math.min(bottom, ty)) : bottom;

            if (qRight > qLeft && qBottom > qTop) {
                ctx.fillStyle = options.quadrantFill || readToken('--md-chart-quadrant-fill', 'rgba(20, 108, 67, 0.09)');
                ctx.fillRect(qLeft, qTop, qRight - qLeft, qBottom - qTop);

                ctx.strokeStyle = options.quadrantBorder || readToken('--md-chart-quadrant-border', 'rgba(20, 108, 67, 0.38)');
                ctx.lineWidth = 1;
                ctx.setLineDash([4, 4]);
                ctx.strokeRect(qLeft + 0.5, qTop + 0.5, qRight - qLeft - 1, qBottom - qTop - 1);
                ctx.setLineDash([]);
            }
        }

        // Dotted Pareto frontier line (1:1 Artificial Analysis 2px dash, 4px gap).
        const frontier = Array.isArray(options.frontierPoints) ? options.frontierPoints : [];
        if (frontier.length >= 2) {
            ctx.beginPath();
            let validCount = 0;
            frontier.forEach((pt) => {
                const vx = toFiniteNumber(pt?.x);
                const vy = toFiniteNumber(pt?.y);
                if (vx === null || vy === null) return;
                const px = xScale.getPixelForValue(vx);
                const py = yScale.getPixelForValue(vy);
                if (!Number.isFinite(px) || !Number.isFinite(py)) return;
                if (validCount === 0) {
                    ctx.moveTo(px, py);
                } else {
                    ctx.lineTo(px, py);
                }
                validCount += 1;
            });
            if (validCount >= 2) {
                ctx.strokeStyle = options.paretoColor || readToken('--md-chart-pareto-line', '#4d4d4d');
                ctx.lineWidth = 1.75;
                ctx.setLineDash([2, 4]);
                ctx.stroke();
                ctx.setLineDash([]);
            }
        }

        // Faded context dots preserve out-of-filter Pareto leaders so filters cannot cherry-pick.
        const contextPoints = Array.isArray(options.contextPoints) ? options.contextPoints : [];
        if (contextPoints.length > 0) {
            const mutedDot = readToken('--md-on-surface-variant', '#526071');
            const halo = readToken('--md-surface', '#ffffff');
            for (const pt of contextPoints) {
                const vx = toFiniteNumber(pt?.x);
                const vy = toFiniteNumber(pt?.y);
                if (vx === null || vy === null) continue;
                const px = xScale.getPixelForValue(vx);
                const py = yScale.getPixelForValue(vy);
                if (!Number.isFinite(px) || !Number.isFinite(py)) continue;
                ctx.save();
                ctx.globalAlpha = 0.34;
                ctx.beginPath();
                ctx.arc(px, py, 4.5, 0, Math.PI * 2);
                ctx.fillStyle = mutedDot;
                ctx.fill();
                ctx.lineWidth = 1.25;
                ctx.strokeStyle = halo;
                ctx.stroke();
                ctx.restore();
            }
        }

        // Subtle in-plot portal attribution at bottom-right corner so top-right leaders stay clear.
        if (options.watermark) {
            ctx.font = `600 11px ${readToken('--ui-font-sans', 'sans-serif')}`;
            ctx.fillStyle = readToken('--md-on-surface-variant', '#526071');
            ctx.textAlign = 'right';
            ctx.textBaseline = 'bottom';
            ctx.fillText(String(options.watermark), right - 6, bottom - 6);
        }

        ctx.restore();
    },
};

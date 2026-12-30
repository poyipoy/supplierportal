function readToken(name, fallback) {
    if (typeof document === 'undefined' || typeof getComputedStyle !== 'function') return fallback;
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

function drawAxisPill(ctx, text, cx, cy, bounds, bg, fg) {
    ctx.save();
    ctx.font = `600 11px ${readToken('--ui-font-sans', 'sans-serif')}`;
    const padX = 5;
    const w = Math.ceil(ctx.measureText(text).width) + padX * 2;
    const h = 18;
    const x = Math.max(bounds.minX, Math.min(bounds.maxX - w, cx - w / 2));
    const y = Math.max(bounds.minY, Math.min(bounds.maxY - h, cy - h / 2));

    ctx.fillStyle = bg;
    ctx.beginPath();
    if (typeof ctx.roundRect === 'function') {
        ctx.roundRect(x, y, w, h, 3);
    } else {
        ctx.rect(x, y, w, h);
    }
    ctx.fill();

    ctx.fillStyle = fg;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(text, x + w / 2, y + h / 2 + 0.5);
    ctx.restore();
}

export const adasiCrosshairXY = {
    id: 'adasiCrosshairXY',

    afterDatasetsDraw(chart, _args, options) {
        if (!options || options.enabled === false) return;
        const active = chart.getActiveElements?.() || [];
        if (active.length === 0) return;

        const { ctx, chartArea, scales, width, height } = chart;
        if (!chartArea || !scales?.x || !scales?.y) return;

        const el = active[0].element;
        if (!el || !Number.isFinite(el.x) || !Number.isFinite(el.y)) return;

        const px = el.x;
        const py = el.y;
        if (px < chartArea.left - 1 || px > chartArea.right + 1 || py < chartArea.top - 1 || py > chartArea.bottom + 1) {
            return;
        }

        const lineColor = options.color || readToken('--md-on-surface-variant', '#526071');
        const pillBg = readToken('--md-on-surface', '#0f172a');
        const pillFg = readToken('--md-surface', '#ffffff');

        ctx.save();
        ctx.strokeStyle = lineColor;
        ctx.lineWidth = 1;
        ctx.setLineDash([3, 3]);

        // Vertical guide
        ctx.beginPath();
        ctx.moveTo(px, chartArea.top);
        ctx.lineTo(px, chartArea.bottom);
        ctx.stroke();

        // Horizontal guide
        ctx.beginPath();
        ctx.moveTo(chartArea.left, py);
        ctx.lineTo(chartArea.right, py);
        ctx.stroke();
        ctx.setLineDash([]);

        const xVal = scales.x.getValueForPixel(px);
        const yVal = scales.y.getValueForPixel(py);
        const formatX = typeof options.formatX === 'function' ? options.formatX : (v) => Number(v).toFixed(1);
        const formatY = typeof options.formatY === 'function' ? options.formatY : (v) => Number(v).toFixed(1);

        if (Number.isFinite(xVal)) {
            const xPillMinY = Math.min(chartArea.bottom + 6, Math.max(chartArea.bottom + 1, height - 19));
            drawAxisPill(
                ctx,
                String(formatX(xVal)),
                px,
                chartArea.bottom + 16,
                { minX: 2, maxX: width - 2, minY: xPillMinY, maxY: height - 1 },
                pillBg,
                pillFg,
            );
        }
        if (Number.isFinite(yVal)) {
            drawAxisPill(
                ctx,
                String(formatY(yVal)),
                Math.max(22, chartArea.left - 24),
                py,
                { minX: 2, maxX: chartArea.left - 2, minY: 2, maxY: height - 2 },
                pillBg,
                pillFg,
            );
        }

        ctx.restore();
    },
};

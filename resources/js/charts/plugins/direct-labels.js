const OFFSETS = [
    [8, -14],   // NE
    [8, 6],     // SE
    [-8, -14],  // NW
    [-8, 6],    // SW
    [0, -18],   // N
    [0, 14],    // S
    [12, -5],   // E
    [-12, -5],  // W
];

function rectsOverlap(a, b, pad) {
    return !(
        a.x + a.w + pad <= b.x
        || b.x + b.w + pad <= a.x
        || a.y + a.h + pad <= b.y
        || b.y + b.h + pad <= a.y
    );
}

/**
 * Greedy 8-direction collision-free placement for scatter point labels.
 * Caps visible permanent labels to prevent dense cluster overplotting.
 */
export function placeLabels(candidates, plotArea, { maxLabels = 8, padding = 3, pointRadius = 6 } = {}) {
    if (!Array.isArray(candidates) || candidates.length === 0 || !plotArea) return [];

    const ordered = [...candidates].sort((a, b) => (b.priority || 0) - (a.priority || 0));
    const placed = [];
    const pointObstacles = candidates.map((c) => ({
        x: c.px - pointRadius,
        y: c.py - pointRadius,
        w: pointRadius * 2,
        h: pointRadius * 2,
    }));

    for (const item of ordered) {
        if (placed.length >= maxLabels) break;
        const w = Math.max(24, Number(item.width) || 64);
        const h = Math.max(12, Number(item.height) || 14);
        let chosen = null;

        for (const [dx, dy] of OFFSETS) {
            const x = dx < 0 ? item.px + dx - w : (dx === 0 ? item.px - w / 2 : item.px + dx);
            const y = item.py + dy;
            const box = { x, y, w, h };

            if (
                box.x < plotArea.left + 2
                || box.x + box.w > plotArea.right - 2
                || box.y < plotArea.top + 2
                || box.y + box.h > plotArea.bottom - 2
            ) {
                continue;
            }

            if (placed.some((p) => rectsOverlap(box, p.box, padding))) continue;
            if (pointObstacles.some((pt) => rectsOverlap(box, pt, 1))) continue;

            chosen = { ...item, box };
            break;
        }

        if (chosen) placed.push(chosen);
    }

    return placed;
}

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

        const mode = options.mode || 'scatter';
        const fontFamily = readToken('--ui-font-sans', 'sans-serif');
        const ink = readToken('--md-on-surface', '#0f172a');
        const halo = readToken('--md-surface', '#ffffff');

        ctx.save();

        if (mode === 'bar-values') {
            const isHorizontal = chart.options?.indexAxis === 'y';
            const format = typeof options.format === 'function' ? options.format : (v) => String(v);
            const totals = Array.isArray(options.totals) ? options.totals : null;
            const lastVisibleDatasetIndex = chart.data.datasets.reduce(
                (last, _ds, idx) => (chart.isDatasetVisible(idx) ? idx : last),
                -1,
            );
            if (lastVisibleDatasetIndex < 0) {
                ctx.restore();
                return;
            }
            const meta = chart.getDatasetMeta(lastVisibleDatasetIndex);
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
            return;
        }

        // Scatter collision-free direct labels (Pareto, pinned, and top outliers only).
        ctx.font = `600 11px ${fontFamily}`;
        const candidates = [];
        const maxLabels = Number(options.maxLabels) || 8;
        const truncate = (text) => (text.length > 26 ? `${text.slice(0, 24)}...` : text);

        chart.data.datasets.forEach((ds, dsIdx) => {
            if (!chart.isDatasetVisible(dsIdx)) return;
            const meta = chart.getDatasetMeta(dsIdx);
            (meta?.data || []).forEach((el, ptIdx) => {
                const raw = ds.data?.[ptIdx];
                if (!raw || typeof raw !== 'object' || !raw.label) return;
                if (!raw.is_pareto && !raw.is_pinned && !raw.is_outlier) return;
                const text = truncate(String(raw.label));
                const priority = (raw.is_pinned ? 100 : 0) + (raw.is_pareto ? 50 : 0) + (raw.is_outlier ? 20 : 0);
                candidates.push({
                    text,
                    px: el.x,
                    py: el.y,
                    width: Math.ceil(ctx.measureText(text).width) + 4,
                    height: 14,
                    priority,
                });
            });
        });

        const placed = placeLabels(candidates, chartArea, { maxLabels });
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.lineWidth = 3;
        ctx.strokeStyle = halo;
        ctx.fillStyle = ink;

        for (const item of placed) {
            ctx.strokeText(item.text, item.box.x + 2, item.box.y + 1);
            ctx.fillText(item.text, item.box.x + 2, item.box.y + 1);
        }

        ctx.restore();
    },
};

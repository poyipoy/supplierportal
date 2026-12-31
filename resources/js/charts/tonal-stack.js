export const TONAL_ALPHAS = [1.0, 0.82, 0.65, 0.50, 0.36, 0.24];

function hexToRgba(color, alpha) {
    const raw = String(color || '').trim();
    const hex = raw.replace('#', '');
    if (/^[0-9a-f]{6}$/i.test(hex)) {
        const r = parseInt(hex.slice(0, 2), 16);
        const g = parseInt(hex.slice(2, 4), 16);
        const b = parseInt(hex.slice(4, 6), 16);
        return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    }
    const rgbMatch = raw.match(/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
    if (rgbMatch) {
        return `rgba(${rgbMatch[1]}, ${rgbMatch[2]}, ${rgbMatch[3]}, ${alpha})`;
    }
    return raw;
}

/**
 * Build Artificial Analysis tonal monochromatic stacked bar datasets:
 * Hue encodes grade/entity tier; luminance/alpha steps encode component weights.
 */
export function buildTonalStackDatasets(rows, components, { colors, hatch } = {}) {
    const surface = colors?.surface || '#FFFFFF';
    const resolveGradeColor = (row) => {
        if (row.grade === 'A') return colors?.ok || '#198754';
        if (row.grade === 'C') return colors?.ng || '#B12B21';
        return colors?.series1 || colors?.primary || '#1F5FA6';
    };

    return components.map((component, compIdx) => {
        const alpha = TONAL_ALPHAS[compIdx % TONAL_ALPHAS.length];
        const isLast = compIdx === components.length - 1;
        return {
            label: component.label,
            stack: 'score-total',
            data: rows.map((row) => Number(row.weighted_kpis?.[component.key] ?? 0)),
            backgroundColor: rows.map((row) => {
                const base = hexToRgba(resolveGradeColor(row), alpha);
                if ((row.is_low_sample || row.is_normalized) && typeof hatch === 'function') {
                    return hatch(base, { alpha: 1 });
                }
                return base;
            }),
            borderColor: surface,
            borderWidth: { top: 0, right: 1, bottom: 0, left: 0 },
            borderSkipped: false,
            borderRadius: isLast ? { topRight: 3, bottomRight: 3 } : 0,
            maxBarThickness: 22,
        };
    });
}

/**
 * Render the stacked-segment legend. When bars change hue per row (scorecard grades) the swatches
 * are neutral steps that only carry the light-to-dark order; a single-hue chart passes `color` so
 * each swatch matches its segment. Built solely via DOM APIs (zero innerHTML).
 */
export function renderGrayscaleLegend(container, components) {
    if (!container) return;
    container.replaceChildren();
    components.forEach((component, idx) => {
        const item = document.createElement('span');
        item.className = 'ui-chart-aa__legend-item';

        const dot = document.createElement('span');
        if (component.color) {
            dot.className = 'ui-chart-aa__legend-dot';
            dot.style.backgroundColor = component.color;
        } else {
            dot.className = `ui-chart-aa__legend-dot ui-chart-aa__tone-gray-${Math.min(6, idx + 1)}`;
        }
        dot.setAttribute('aria-hidden', 'true');

        const label = document.createElement('span');
        label.textContent = component.weightLabel
            ? `${component.label} (${component.weightLabel})`
            : component.label;

        item.append(dot, label);
        container.appendChild(item);
    });
}

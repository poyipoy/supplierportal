const FORMULA_PREFIX = /^[=+\-@\t\r]/;

/**
 * Neutralize spreadsheet formula injection and apply RFC 4180 CSV quoting.
 */
export function escapeCsvCell(value) {
    let text = value === null || value === undefined ? '' : String(value);
    if (FORMULA_PREFIX.test(text)) {
        text = `'${text}`;
    }
    return `"${text.replace(/"/g, '""')}"`;
}

export function buildCsvContent(columns, rows) {
    const lines = [columns.map(escapeCsvCell).join(',')];
    for (const row of rows) {
        lines.push(row.map(escapeCsvCell).join(','));
    }
    return `\uFEFF${lines.join('\r\n')}`;
}

export function downloadCsvFile(columns, rows, filename = 'adasi-chart-data.csv') {
    const csv = buildCsvContent(columns, rows);
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    triggerBlobDownload(blob, sanitizeFilename(filename, '.csv'));
}

function sanitizeFilename(raw, ext) {
    const base = String(raw || 'adasi-chart')
        .toLowerCase()
        .replace(/[^a-z0-9._-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 80) || 'adasi-chart';
    return base.endsWith(ext) ? base : `${base}${ext}`;
}

function triggerBlobDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function formatJakartaStamp(date = new Date()) {
    try {
        const parts = new Intl.DateTimeFormat('sv-SE', {
            timeZone: 'Asia/Jakarta',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
        }).formatToParts(date);
        const get = (t) => parts.find((p) => p.type === t)?.value || '00';
        return `${get('year')}-${get('month')}-${get('day')} ${get('hour')}:${get('minute')} WIB`;
    } catch {
        return date.toISOString().slice(0, 16).replace('T', ' ');
    }
}

function readToken(name, fallback) {
    if (typeof document === 'undefined' || typeof getComputedStyle !== 'function') return fallback;
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

export function buildExportMetaLine(meta = {}) {
    return [meta.subtitle, meta.windowLabel, meta.scopeText]
        .filter(Boolean)
        .join(' · ');
}

/**
 * Screenshot-native 2x DPR PNG frame compositor (Artificial Analysis self-contained export).
 * Runs fully client-side under img-src 'self' data: blob: CSP with zero server overhead.
 */
export async function exportChartFramePng(canvas, meta = {}) {
    if (!canvas || typeof document === 'undefined') return false;

    const dpr = 2;
    const pad = 24;
    const metaLine = buildExportMetaLine(meta);
    const headerH = metaLine ? 76 : 52;
    const legendItems = Array.isArray(meta.legendItems) ? meta.legendItems : [];
    const legendH = legendItems.length > 0 ? 28 : 0;
    const footerH = 34;

    const chartW = Math.max(480, Math.round(canvas.clientWidth || canvas.width || 720));
    const chartH = Math.max(240, Math.round(canvas.clientHeight || canvas.height || 340));
    const totalW = chartW + pad * 2;
    const totalH = pad + headerH + legendH + chartH + footerH + pad;

    const out = document.createElement('canvas');
    out.width = totalW * dpr;
    out.height = totalH * dpr;
    const ctx = out.getContext('2d');
    if (!ctx) return false;

    const font = readToken('--ui-font-sans', 'sans-serif');
    const bg = readToken('--md-surface', '#FFFFFF');
    const ink = readToken('--md-on-surface', '#0F172A');
    const muted = readToken('--md-on-surface-variant', '#526071');
    const border = readToken('--md-outline-variant', '#D8E0EA');

    ctx.scale(dpr, dpr);
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, totalW, totalH);

    // Subtle outer border matching the 1:1 card chrome
    ctx.strokeStyle = border;
    ctx.lineWidth = 1;
    ctx.strokeRect(0.5, 0.5, totalW - 1, totalH - 1);

    // Title + direction cue
    let y = pad;
    ctx.fillStyle = ink;
    ctx.font = `700 18px ${font}`;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillText(String(meta.title || 'ADASI Analytics Chart'), pad, y);

    if (meta.directionLabel) {
        ctx.font = `600 11px ${font}`;
        ctx.fillStyle = muted;
        ctx.textAlign = 'right';
        ctx.fillText(String(meta.directionLabel), totalW - pad, y + 4);
    }

    y += 26;
    if (metaLine) {
        ctx.font = `400 12px ${font}`;
        ctx.fillStyle = muted;
        ctx.textAlign = 'left';
        ctx.fillText(metaLine.slice(0, 140), pad, y);
    }

    y = pad + headerH;

    // Legend strip
    if (legendItems.length > 0) {
        let lx = pad;
        ctx.font = `500 11px ${font}`;
        ctx.textAlign = 'left';
        ctx.textBaseline = 'middle';
        for (const item of legendItems) {
            const label = String(item.label || '');
            const textW = Math.ceil(ctx.measureText(label).width);
            if (lx + 16 + textW > totalW - pad) break;
            ctx.fillStyle = item.color || muted;
            ctx.beginPath();
            ctx.arc(lx + 4, y + 8, 4, 0, Math.PI * 2);
            ctx.fill();
            ctx.fillStyle = ink;
            ctx.fillText(label, lx + 12, y + 8);
            lx += 24 + textW;
        }
        y += legendH;
    }

    // Live chart bitmap
    ctx.drawImage(canvas, pad, y, chartW, chartH);
    y += chartH + 10;

    // Footer divider & attribution stamp
    ctx.strokeStyle = border;
    ctx.beginPath();
    ctx.moveTo(pad, y);
    ctx.lineTo(totalW - pad, y);
    ctx.stroke();

    ctx.font = `400 11px ${font}`;
    ctx.fillStyle = muted;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillText(`ADASI Supplier Portal · ${formatJakartaStamp()}`, pad, y + 8);

    if (meta.footnote) {
        ctx.textAlign = 'right';
        ctx.fillText(String(meta.footnote).slice(0, 80), totalW - pad, y + 8);
    }

    return new Promise((resolve) => {
        out.toBlob((blob) => {
            if (!blob) {
                resolve(false);
                return;
            }
            triggerBlobDownload(blob, sanitizeFilename(meta.filename || meta.title || 'adasi-chart', '.png'));
            resolve(true);
        }, 'image/png');
    });
}

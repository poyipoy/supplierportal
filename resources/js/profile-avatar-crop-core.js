export const MIN_ZOOM = 1;
export const MAX_ZOOM = 3;
export const ZOOM_STEP = 0.05;
export const KEYBOARD_PAN_STEP_PX = 12;
export const KEYBOARD_PAN_FAST_PX = 36;
export const OUTPUT_SIZE = 512;
export const FALLBACK_OUTPUT_SIZE = 256;
export const MAX_FILE_BYTES = 2 * 1024 * 1024;
export const MAX_SOURCE_DIMENSION = 4096;
export const MAX_SOURCE_PIXELS = 12_000_000;
export const ALLOWED_MIME_TYPES = Object.freeze(['image/jpeg', 'image/png']);
export const ALLOWED_EXTENSIONS = Object.freeze(['.jpg', '.jpeg', '.png']);

const DEFAULT_CROP_STATE = Object.freeze({
    zoom: 1,
    offsetX: 0,
    offsetY: 0,
    rotation: 0,
});

function roundTo(value, decimals = 3) {
    const factor = 10 ** decimals;
    return Math.round(value * factor) / factor;
}

function normalizeZero(value) {
    return Object.is(value, -0) ? 0 : value;
}

export function normalizeRotation(degrees) {
    const numeric = Number(degrees);
    if (!Number.isFinite(numeric)) {
        return 0;
    }
    const normalized = ((Math.round(numeric / 90) * 90) % 360 + 360) % 360;
    return normalized === 360 ? 0 : normalized;
}

export function getOrientedDimensions(naturalWidth, naturalHeight, rotation = 0) {
    const width = Number(naturalWidth) || 0;
    const height = Number(naturalHeight) || 0;
    const angle = normalizeRotation(rotation);
    if (angle === 90 || angle === 270) {
        return { width: height, height: width };
    }
    return { width, height };
}

export function normalizeAvatarMime(rawMime) {
    const cleaned = String(rawMime || '').split(';')[0].trim().toLowerCase();
    if (cleaned === 'image/png') {
        return 'image/png';
    }
    if (cleaned === 'image/jpeg' || cleaned === 'image/jpg') {
        return 'image/jpeg';
    }
    return null;
}

export function validateSelectedAvatarFile(file) {
    if (!file || typeof file !== 'object') {
        return { ok: false, code: 'invalid_type' };
    }

    const rawName = String(file.name || '').toLowerCase();
    const matchedExt = ALLOWED_EXTENSIONS.find((ext) => rawName.endsWith(ext)) || '';
    const rawType = String(file.type || '').toLowerCase();

    if (!matchedExt || (rawType !== '' && !ALLOWED_MIME_TYPES.includes(rawType))) {
        return { ok: false, code: 'invalid_type' };
    }

    const inferredMime = matchedExt === '.png' ? 'image/png' : 'image/jpeg';
    if (rawType !== '' && rawType !== inferredMime) {
        return { ok: false, code: 'invalid_type' };
    }

    const size = Number(file.size);
    if (!Number.isFinite(size) || size > MAX_FILE_BYTES) {
        return { ok: false, code: 'too_large' };
    }

    return {
        ok: true,
        mime: rawType || inferredMime,
        extension: matchedExt === '.png' ? '.png' : '.jpg',
    };
}

export function validateImageDimensions(naturalWidth, naturalHeight) {
    const width = Number(naturalWidth);
    const height = Number(naturalHeight);
    if (!Number.isInteger(width) || !Number.isInteger(height) || width <= 0 || height <= 0) {
        return { ok: false, code: 'decode_failed' };
    }
    if (width > MAX_SOURCE_DIMENSION || height > MAX_SOURCE_DIMENSION || width * height > MAX_SOURCE_PIXELS) {
        return { ok: false, code: 'dimensions_exceeded' };
    }
    return { ok: true };
}

export function buildCroppedFilename(originalName, mime) {
    const ext = mime === 'image/png' ? '.png' : '.jpg';
    const raw = String(originalName || '');
    const stripped = raw
        .replace(/[\u0000-\u001f\u007f]/g, '')
        .replace(/^.*[\\/]/, '')
        .replace(/\.[^.]+$/, '')
        .trim();
    const stem = stripped === '' ? 'avatar' : stripped;
    return `${stem}${ext}`;
}

export function createInitialCropState() {
    return { ...DEFAULT_CROP_STATE };
}

export function isDefaultCropState(state) {
    if (!state) return true;
    return (
        Math.abs((Number(state.zoom) || 1) - 1) < 0.001
        && Math.abs(Number(state.offsetX) || 0) < 0.5
        && Math.abs(Number(state.offsetY) || 0) < 0.5
        && normalizeRotation(state.rotation) === 0
    );
}

export function clampZoom(zoom) {
    const numeric = Number(zoom);
    if (!Number.isFinite(numeric)) {
        return MIN_ZOOM;
    }
    return roundTo(Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, numeric)), 3);
}

export function computeCoverScale(naturalWidth, naturalHeight, stageSize, rotation = 0) {
    const stage = Number(stageSize) || 0;
    const { width, height } = getOrientedDimensions(naturalWidth, naturalHeight, rotation);
    if (stage <= 0 || width <= 0 || height <= 0) {
        return 1;
    }
    return Math.max(stage / width, stage / height);
}

export function computePanBounds(naturalWidth, naturalHeight, stageSize, zoom = 1, rotation = 0) {
    const stage = Number(stageSize) || 0;
    const { width, height } = getOrientedDimensions(naturalWidth, naturalHeight, rotation);
    if (stage <= 0 || width <= 0 || height <= 0) {
        return { maxX: 0, maxY: 0 };
    }
    const baseScale = computeCoverScale(naturalWidth, naturalHeight, stage, rotation);
    const totalScale = baseScale * clampZoom(zoom);
    return {
        maxX: normalizeZero(Math.max(0, (width * totalScale - stage) / 2)),
        maxY: normalizeZero(Math.max(0, (height * totalScale - stage) / 2)),
    };
}

export function clampOffset(offsetX, offsetY, bounds) {
    const maxX = Math.max(0, Number(bounds?.maxX) || 0);
    const maxY = Math.max(0, Number(bounds?.maxY) || 0);
    const x = Number.isFinite(Number(offsetX)) ? Number(offsetX) : 0;
    const y = Number.isFinite(Number(offsetY)) ? Number(offsetY) : 0;
    return {
        offsetX: normalizeZero(Math.min(maxX, Math.max(-maxX, x))),
        offsetY: normalizeZero(Math.min(maxY, Math.max(-maxY, y))),
    };
}

export function applyPan(state, dx, dy, imageMetrics, stageSize) {
    const zoom = clampZoom(state?.zoom);
    const rotation = normalizeRotation(state?.rotation);
    const bounds = computePanBounds(
        imageMetrics?.naturalWidth,
        imageMetrics?.naturalHeight,
        stageSize,
        zoom,
        rotation,
    );
    const next = clampOffset(
        (Number(state?.offsetX) || 0) + (Number(dx) || 0),
        (Number(state?.offsetY) || 0) + (Number(dy) || 0),
        bounds,
    );
    return {
        zoom,
        offsetX: next.offsetX,
        offsetY: next.offsetY,
        rotation,
    };
}

export function applyZoom(state, nextZoom, imageMetrics, stageSize, focalPoint = null) {
    const prevZoom = clampZoom(state?.zoom);
    const clampedZoom = clampZoom(nextZoom);
    const rotation = normalizeRotation(state?.rotation);
    const prevOffsetX = Number(state?.offsetX) || 0;
    const prevOffsetY = Number(state?.offsetY) || 0;
    const ratio = prevZoom > 0 ? clampedZoom / prevZoom : 1;

    const focalX = Number.isFinite(Number(focalPoint?.x)) ? Number(focalPoint.x) : 0;
    const focalY = Number.isFinite(Number(focalPoint?.y)) ? Number(focalPoint.y) : 0;

    const rawOffsetX = focalX - (focalX - prevOffsetX) * ratio;
    const rawOffsetY = focalY - (focalY - prevOffsetY) * ratio;

    const bounds = computePanBounds(
        imageMetrics?.naturalWidth,
        imageMetrics?.naturalHeight,
        stageSize,
        clampedZoom,
        rotation,
    );
    const next = clampOffset(rawOffsetX, rawOffsetY, bounds);

    return {
        zoom: clampedZoom,
        offsetX: next.offsetX,
        offsetY: next.offsetY,
        rotation,
    };
}

export function applyRotation(state, deltaDegrees, imageMetrics, stageSize) {
    const zoom = clampZoom(state?.zoom);
    const prevRotation = normalizeRotation(state?.rotation);
    const delta = normalizeRotation(deltaDegrees);
    const nextRotation = normalizeRotation(prevRotation + delta);
    const offsetX = Number(state?.offsetX) || 0;
    const offsetY = Number(state?.offsetY) || 0;

    let rotatedX = offsetX;
    let rotatedY = offsetY;
    if (delta === 90) {
        rotatedX = -offsetY;
        rotatedY = offsetX;
    } else if (delta === 180) {
        rotatedX = -offsetX;
        rotatedY = -offsetY;
    } else if (delta === 270) {
        rotatedX = offsetY;
        rotatedY = -offsetX;
    }

    const bounds = computePanBounds(
        imageMetrics?.naturalWidth,
        imageMetrics?.naturalHeight,
        stageSize,
        zoom,
        nextRotation,
    );
    const next = clampOffset(rotatedX, rotatedY, bounds);

    return {
        zoom,
        offsetX: next.offsetX,
        offsetY: next.offsetY,
        rotation: nextRotation,
    };
}

export function computeDrawTransform({
    naturalWidth,
    naturalHeight,
    stageSize,
    outputSize,
    zoom = 1,
    offsetX = 0,
    offsetY = 0,
    rotation = 0,
}) {
    const stage = Number(stageSize) || 1;
    const output = Number(outputSize) || stage;
    const ratio = output / stage;
    const angle = normalizeRotation(rotation);
    const baseScale = computeCoverScale(naturalWidth, naturalHeight, stage, angle);
    const totalScale = baseScale * clampZoom(zoom) * ratio;
    const drawWidth = (Number(naturalWidth) || 0) * totalScale;
    const drawHeight = (Number(naturalHeight) || 0) * totalScale;

    return {
        translateX: normalizeZero(output / 2 + (Number(offsetX) || 0) * ratio),
        translateY: normalizeZero(output / 2 + (Number(offsetY) || 0) * ratio),
        radians: normalizeZero((angle * Math.PI) / 180),
        drawWidth: normalizeZero(drawWidth),
        drawHeight: normalizeZero(drawHeight),
        drawX: normalizeZero(-drawWidth / 2),
        drawY: normalizeZero(-drawHeight / 2),
    };
}

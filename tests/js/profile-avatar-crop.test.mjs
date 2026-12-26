import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    MAX_FILE_BYTES,
    MAX_SOURCE_DIMENSION,
    MAX_ZOOM,
    MIN_ZOOM,
    applyPan,
    applyRotation,
    applyZoom,
    buildCroppedFilename,
    clampZoom,
    computeCoverScale,
    computeDrawTransform,
    computePanBounds,
    createInitialCropState,
    getOrientedDimensions,
    isDefaultCropState,
    normalizeAvatarMime,
    normalizeRotation,
    validateImageDimensions,
    validateSelectedAvatarFile,
} from '../../resources/js/profile-avatar-crop-core.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('normalizeRotation and getOrientedDimensions handle arbitrary multiples of 90', () => {
    assert.equal(normalizeRotation(0), 0);
    assert.equal(normalizeRotation(90), 90);
    assert.equal(normalizeRotation(-90), 270);
    assert.equal(normalizeRotation(450), 90);
    assert.equal(normalizeRotation(Number.NaN), 0);

    assert.deepEqual(getOrientedDimensions(800, 400, 0), { width: 800, height: 400 });
    assert.deepEqual(getOrientedDimensions(800, 400, 90), { width: 400, height: 800 });
    assert.deepEqual(getOrientedDimensions(800, 400, 180), { width: 800, height: 400 });
    assert.deepEqual(getOrientedDimensions(800, 400, 270), { width: 400, height: 800 });
});

test('validateSelectedAvatarFile enforces extension, MIME consistency, and size limit', () => {
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'photo.JPG', type: 'image/jpeg', size: 1024 }),
        { ok: true, mime: 'image/jpeg', extension: '.jpg' },
    );
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'logo.png', type: 'image/png', size: MAX_FILE_BYTES }),
        { ok: true, mime: 'image/png', extension: '.png' },
    );
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'photo.jpeg', type: '', size: 512 }),
        { ok: true, mime: 'image/jpeg', extension: '.jpg' },
    );
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'anim.gif', type: 'image/gif', size: 512 }),
        { ok: false, code: 'invalid_type' },
    );
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'spoof.png', type: 'image/jpeg', size: 512 }),
        { ok: false, code: 'invalid_type' },
    );
    assert.deepEqual(
        validateSelectedAvatarFile({ name: 'huge.jpg', type: 'image/jpeg', size: MAX_FILE_BYTES + 1 }),
        { ok: false, code: 'too_large' },
    );
});

test('validateImageDimensions guards empty and oversized images', () => {
    assert.deepEqual(validateImageDimensions(512, 512), { ok: true });
    assert.deepEqual(validateImageDimensions(0, 100), { ok: false, code: 'decode_failed' });
    assert.deepEqual(validateImageDimensions(MAX_SOURCE_DIMENSION + 1, 500), { ok: false, code: 'dimensions_exceeded' });
    assert.deepEqual(validateImageDimensions(4000, 3500), { ok: false, code: 'dimensions_exceeded' });
});

test('buildCroppedFilename sanitizes path separators and sets canonical extension', () => {
    assert.equal(buildCroppedFilename('C:\\fakepath\\portrait.jpeg', 'image/jpeg'), 'portrait.jpg');
    assert.equal(buildCroppedFilename('../../dir/avatar.source.JPG', 'image/png'), 'avatar.source.png');
    assert.equal(buildCroppedFilename('.png', 'image/png'), 'avatar.png');
    assert.equal(buildCroppedFilename('   ', 'image/jpeg'), 'avatar.jpg');
});

test('cover scale and pan bounds keep the crop aperture fully covered', () => {
    const cover = computeCoverScale(1200, 600, 300, 0);
    assert.equal(cover, 0.5);

    const bounds1x = computePanBounds(1200, 600, 300, 1, 0);
    assert.deepEqual(bounds1x, { maxX: 150, maxY: 0 });

    const bounds2x = computePanBounds(1200, 600, 300, 2, 0);
    assert.deepEqual(bounds2x, { maxX: 450, maxY: 150 });

    const rotatedBounds = computePanBounds(1200, 600, 300, 1, 90);
    assert.deepEqual(rotatedBounds, { maxX: 0, maxY: 150 });
});

test('applyPan, applyZoom, and applyRotation preserve invariants without mutating input state', () => {
    const initial = createInitialCropState();
    assert.equal(isDefaultCropState(initial), true);

    const metrics = { naturalWidth: 1200, naturalHeight: 600 };
    const stageSize = 300;

    const panned = applyPan(initial, 500, 500, metrics, stageSize);
    assert.deepEqual(initial, { zoom: 1, offsetX: 0, offsetY: 0, rotation: 0 });
    assert.deepEqual(panned, { zoom: 1, offsetX: 150, offsetY: 0, rotation: 0 });
    assert.equal(isDefaultCropState(panned), false);

    // Zooming around center scales offset proportionally and re-clamps.
    const zoomedCenter = applyZoom(panned, 2, metrics, stageSize);
    assert.equal(zoomedCenter.zoom, 2);
    assert.equal(zoomedCenter.offsetX, 300);
    assert.equal(zoomedCenter.offsetY, 0);

    // Zooming around a focal point keeps that image coordinate anchored.
    const zoomedFocal = applyZoom({ zoom: 1, offsetX: 0, offsetY: 0, rotation: 0 }, 2, metrics, stageSize, { x: 50, y: 25 });
    assert.equal(zoomedFocal.offsetX, -50);
    assert.equal(zoomedFocal.offsetY, -25);

    assert.equal(clampZoom(0.2), MIN_ZOOM);
    assert.equal(clampZoom(99), MAX_ZOOM);

    // Rotating +90° maps (offsetX, offsetY) -> (-offsetY, offsetX) and clamps to rotated bounds.
    const rotated = applyRotation({ zoom: 1, offsetX: 120, offsetY: 0, rotation: 0 }, 90, metrics, stageSize);
    assert.deepEqual(rotated, { zoom: 1, offsetX: 0, offsetY: 120, rotation: 90 });

    const rotatedBack = applyRotation(rotated, -90, metrics, stageSize);
    assert.deepEqual(rotatedBack, { zoom: 1, offsetX: 120, offsetY: 0, rotation: 0 });
});

test('computeDrawTransform scales stage and export coordinates proportionally', () => {
    const stageTransform = computeDrawTransform({
        naturalWidth: 1000,
        naturalHeight: 500,
        stageSize: 256,
        outputSize: 256,
        zoom: 1.5,
        offsetX: 32,
        offsetY: -16,
        rotation: 90,
    });
    const exportTransform = computeDrawTransform({
        naturalWidth: 1000,
        naturalHeight: 500,
        stageSize: 256,
        outputSize: 512,
        zoom: 1.5,
        offsetX: 32,
        offsetY: -16,
        rotation: 90,
    });

    assert.equal(exportTransform.translateX, stageTransform.translateX * 2);
    assert.equal(exportTransform.translateY, stageTransform.translateY * 2);
    assert.equal(exportTransform.drawWidth, stageTransform.drawWidth * 2);
    assert.equal(exportTransform.drawHeight, stageTransform.drawHeight * 2);
    assert.equal(exportTransform.drawX, stageTransform.drawX * 2);
    assert.equal(exportTransform.drawY, stageTransform.drawY * 2);
    assert.equal(exportTransform.radians, Math.PI / 2);
});

test('normalizeAvatarMime accepts JPEG/PNG with parameters and rejects unsupported types', () => {
    assert.equal(normalizeAvatarMime('image/jpeg'), 'image/jpeg');
    assert.equal(normalizeAvatarMime('image/png'), 'image/png');
    assert.equal(normalizeAvatarMime('IMAGE/JPEG; charset=utf-8'), 'image/jpeg');
    assert.equal(normalizeAvatarMime('image/jpg'), 'image/jpeg');
    assert.equal(normalizeAvatarMime('image/gif'), null);
    assert.equal(normalizeAvatarMime('image/svg+xml'), null);
    assert.equal(normalizeAvatarMime(''), null);
});

test('avatar cropper Blade and CSS respect ADASI dialog, icon, and token contracts', () => {
    const blade = read('resources/views/profile/partials/update-profile-avatar-form.blade.php');
    assert.match(blade, /x-data="profileAvatarForm"/);
    assert.match(blade, /id="profile-avatar-crop-dialog"/);
    assert.match(blade, /closedby="closerequest"/);
    assert.match(blade, /id="profile-avatar-lightbox-dialog"/);
    assert.match(blade, /closedby="any"/);
    assert.match(blade, /data-profile-avatar-lightbox-edit/);
    assert.match(blade, /name="pencil"/);
    assert.match(blade, /id="profile-avatar-input"[\s\S]*?tabindex="-1"[\s\S]*?aria-hidden="true"/);
    assert.match(blade, /x-bind:aria-valuetext="zoomValueText"/);
    assert.match(blade, /aria-live="polite"/);
    assert.match(blade, /id="profile-avatar-lightbox-dialog"[\s\S]*?modal-dialog-scrollable/);
    assert.match(blade, /x-on:click="panLeft\(\)"/);
    assert.match(blade, /x-on:click="panUp\(\)"/);
    assert.match(blade, /x-on:click="panDown\(\)"/);
    assert.match(blade, /x-on:click="panRight\(\)"/);
    assert.match(blade, /icon="arrow-left"/);
    assert.match(blade, /icon="arrow-up"/);
    assert.match(blade, /icon="arrow-down"/);
    assert.match(blade, /icon="arrow-right"/);
    assert.doesNotMatch(blade, />-90°</);
    assert.doesNotMatch(blade, />\+90°</);
    assert.doesNotMatch(blade, /<x-lucide-|bi bi-/);
    assert.doesNotMatch(blade, /tw:mx-auto.*tw:max-w-/);

    const editBlade = read('resources/views/profile/edit.blade.php');
    assert.match(editBlade, /data-profile-identity-avatar-trigger/);
    assert.doesNotMatch(editBlade, /<x-lucide-|bi bi-/);

    const cropperJs = read('resources/js/profile-avatar-cropper.js');
    assert.match(cropperJs, /panBy\(-12,\s*0\)/);
    assert.match(cropperJs, /panBy\(12,\s*0\)/);
    assert.match(cropperJs, /panBy\(0,\s*-12\)/);
    assert.match(cropperJs, /panBy\(0,\s*12\)/);
    assert.doesNotMatch(cropperJs, /backdrop:\s*['"]static['"]/, 'must preserve closedby contract for Escape dismissal');
    assert.match(cropperJs, /fetch\(actionUrl,\s*\{[\s\S]*?credentials:\s*['"]same-origin['"]/, 'applyCrop must save directly via same-origin fetch');
    assert.match(cropperJs, /resolveEmbedSafeNavigation\(/, 'direct save redirect must stay embed-safe inside Workspace Shell');
    assert.match(cropperJs, /onModalHide\s*=\s*\(event\)\s*=>\s*\{\s*if\s*\(this\.isApplyingCrop\)\s*\{\s*event\.preventDefault\(\);/, 'must prevent Escape/dismiss mid-upload');
    assert.match(cropperJs, /addEventListener\('adasi:modal-hide',\s*internal\.onModalHide\)/, 'must register adasi:modal-hide guard');
    assert.doesNotMatch(cropperJs, /openRecrop/, 'redundant second-step recrop flow must stay removed');
    assert.match(blade, /x-ref="avatarForm"/);
    assert.doesNotMatch(blade, /profile\.avatar_upload|profile\.avatar_recrop/, 'redundant Upload Photo / Adjust Crop buttons must stay removed');

    const css = read('resources/css/app.css');
    const start = css.indexOf('/* Profile avatar interactive crop dialog');
    const end = css.indexOf('dialog.ui-session-modal > .ui-scrim');
    assert.ok(start > 0 && end > start, 'expected .ui-avatar-crop-* and .ui-avatar-lightbox-* block in app.css');
    const block = css.slice(start, end);
    assert.match(block, /\.ui-avatar-lightbox-dialog/);
    assert.match(block, /\.ui-avatar-lightbox-edit-btn/);
    assert.match(block, /\.ui-avatar-crop-stage[\s\S]*?border:\s*1px solid var\(--md-outline-strong\)/);
    assert.match(block, /@media \(forced-colors: active\)/);
    assert.match(block, /dialog\.ui-native-dialog\.ui-avatar-lightbox-dialog button/);
    assert.doesNotMatch(block, /#[0-9a-fA-F]{3,8}\b/, 'crop & lightbox dialog CSS must use tokens only, no raw hex');
    assert.doesNotMatch(block, /!important/, 'crop & lightbox dialog CSS must not use !important');
    assert.doesNotMatch(block, /--md-on-surface\b.*scrim/i);

    assert.match(css, /@import\s+["']\.\/tooltip\.css["'];/, 'app.css must import tooltip.css so AdasiTooltip popovers are styled');
    const iconButtonBlade = read('resources/views/components/ui/icon-button.blade.php');
    assert.match(iconButtonBlade, /data-ui-tooltip/, 'icon-button must use data-ui-tooltip instead of raw browser title');
    assert.doesNotMatch(iconButtonBlade, /title="\{\{\s*\$label\s*\}\}"/, 'icon-button must not emit raw title attribute');
});

@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $avatarInitials = collect(preg_split('/\s+/', trim((string) $user->name)))
        ->filter()
        ->take(2)
        ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
        ->implode('') ?: '?';
    $avatarCropConfig = [
        'hasExistingAvatar' => $user->hasAvatar(),
        'existingUrl' => $user->avatarUrlForSelf(),
        'messages' => [
            'invalidType' => __('profile.avatar_invalid_type'),
            'tooLarge' => __('profile.avatar_too_large'),
            'decodeFailed' => __('profile.avatar_crop_decode_failed'),
            'dimensionsExceeded' => __('profile.avatar_crop_dimensions_exceeded'),
            'exportFailed' => __('profile.avatar_crop_export_failed'),
            'saveFailed' => __('profile.avatar_crop_save_failed'),
            'zoomStatus' => __('profile.avatar_crop_status_zoom'),
            'rotateStatus' => __('profile.avatar_crop_status_rotated'),
            'resetStatus' => __('profile.avatar_crop_status_reset'),
            'savingStatus' => __('profile.avatar_crop_status_saving'),
            'loadingStatus' => __('profile.avatar_crop_loading'),
            'chooseLabel' => __('profile.avatar_choose'),
            'changeLabel' => __('profile.avatar_change'),
            'applyLabel' => __('profile.avatar_crop_apply'),
            'applyingLabel' => __('profile.avatar_crop_applying'),
        ],
    ];
@endphp

<section
    aria-labelledby="profile-avatar-title"
    class="{{ $isFlush ? 'ui-profile-split' : 'tw:grid tw:gap-4 tw:lg:grid-cols-[18rem_minmax(0,32rem)] tw:lg:items-start tw:lg:gap-8' }}"
    x-data="profileAvatarForm"
>
    <script type="application/json" data-alpine-config>{!! json_encode($avatarCropConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    <div class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="liveStatusMessage"></div>
    <div class="tw:min-w-0">
        <h2 id="profile-avatar-title" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ __('profile.avatar_title') }}</h2>
        <p id="profile-avatar-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:text-pretty">{{ __('profile.avatar_help') }}</p>
    </div>

    <div class="tw:min-w-0 tw:max-w-lg">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-4">
            <template x-if="hasActiveAvatar">
                <button
                    type="button"
                    data-ui-avatar
                    data-profile-avatar-preview
                    data-profile-avatar-lightbox-trigger
                    aria-label="{{ __('profile.avatar_view_enlarged') }}"
                    data-ui-tooltip="{{ __('profile.avatar_view_enlarged') }}"
                    class="ui-avatar-trigger ui-focus-ring tw:inline-flex tw:h-16 tw:w-16 tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container"
                    x-on:click="openLightboxFromEvent($event)"
                >
                    <img x-bind:src="activeAvatarUrl" alt="" class="tw:h-full tw:w-full tw:object-cover">
                </button>
            </template>
            <template x-if="hasNoActiveAvatar">
                <span
                    data-ui-avatar
                    data-profile-avatar-preview
                    class="tw:inline-flex tw:h-16 tw:w-16 tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container tw:text-ui-lg tw:font-semibold tw:text-secondary-container-foreground"
                >
                    <span aria-hidden="true">{{ $avatarInitials }}</span>
                    <span class="tw:sr-only">{{ __('common.review.avatar_name', ['name' => $user->name]) }}</span>
                </span>
            </template>

            <div class="tw:min-w-0 tw:flex-1 tw:grid tw:gap-2">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <form
                        x-ref="avatarForm"
                        method="POST"
                        action="{{ route('profile.avatar.store') }}"
                        enctype="multipart/form-data"
                        data-async-submit
                        data-track-unsaved="false"
                        class="tw:flex tw:flex-wrap tw:items-center tw:gap-2"
                    >
                        @csrf
                        <input
                            x-ref="avatarInput"
                            id="profile-avatar-input"
                            name="avatar"
                            type="file"
                            accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                            class="tw:sr-only"
                            tabindex="-1"
                            aria-hidden="true"
                            x-on:change="onFileChange($event)"
                        >
                        <input
                            x-ref="avatarPicker"
                            type="file"
                            accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                            class="tw:sr-only"
                            tabindex="-1"
                            aria-hidden="true"
                            x-on:change="onFileChange($event)"
                        >
                        <x-ui.button type="button" variant="outline" size="sm" aria-describedby="profile-avatar-help" x-on:click="openPickerFromEvent($event)">
                            <x-slot:leading><x-ui.icon name="camera" size="xs" /></x-slot:leading>
                            <span x-text="avatarButtonLabel">{{ $user->hasAvatar() ? __('profile.avatar_change') : __('profile.avatar_choose') }}</span>
                        </x-ui.button>
                    </form>

                    @if($user->hasAvatar())
                        <form
                            method="POST"
                            action="{{ route('profile.avatar.destroy') }}"
                            data-async-submit
                            data-track-unsaved="false"
                            class="tw:inline-flex"
                        >
                            @csrf
                            @method('DELETE')
                            <x-ui.button type="submit" variant="danger-outline" size="sm">
                                <x-slot:leading><x-ui.icon name="trash-2" size="xs" /></x-slot:leading>
                                {{ __('profile.avatar_remove') }}
                            </x-ui.button>
                        </form>
                    @endif
                </div>
                <div role="alert" aria-live="assertive" aria-atomic="true">
                    <p x-show="hasClientError" x-cloak class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" x-text="clientError"></p>
                </div>
                @error('avatar')
                    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </div>
    </div>

    <dialog
        x-ref="lightboxDialog"
        id="profile-avatar-lightbox-dialog"
        class="ui-native-dialog ui-avatar-lightbox-dialog"
        closedby="any"
        aria-labelledby="profile-avatar-lightbox-title"
    >
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="profile-avatar-lightbox-title" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ __('profile.avatar_title') }}</h2>
                    <button
                        type="button"
                        data-ui-modal-close
                        class="ui-focus-ring tw:inline-flex tw:h-9 tw:w-9 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
                        aria-label="{{ __('common.dialog.close') }}"
                        data-ui-tooltip="{{ __('common.dialog.close') }}"
                    >
                        <x-ui.icon name="x" size="sm" />
                    </button>
                </div>

                <div class="modal-body ui-avatar-lightbox-body">
                    <div class="ui-avatar-lightbox-stage">
                        <div class="ui-avatar-lightbox-frame">
                            <img
                                x-bind:src="activeAvatarUrl"
                                alt="{{ __('common.review.avatar_name', ['name' => $user->name]) }}"
                                class="ui-avatar-lightbox-image"
                            >
                        </div>
                        <button
                            x-ref="lightboxEditBtn"
                            type="button"
                            data-profile-avatar-lightbox-edit
                            class="ui-avatar-lightbox-edit-btn ui-focus-ring"
                            aria-label="{{ __('profile.avatar_crop_edit') }}"
                            data-ui-tooltip="{{ __('profile.avatar_crop_edit') }}"
                            x-bind:aria-busy="loadingBusyAttr"
                            x-bind:disabled="isLoadingExisting"
                            x-on:click="editFromLightbox()"
                        >
                            <x-ui.icon name="pencil" size="sm" />
                        </button>
                    </div>

                    <p x-show="isLoadingExisting" x-cloak class="tw:m-0 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.avatar_crop_loading') }}</p>
                    <div role="alert" aria-live="assertive" aria-atomic="true">
                        <p x-show="hasLightboxError" x-cloak class="tw:m-0 tw:text-center tw:text-ui-xs tw:font-semibold tw:text-error" x-text="lightboxError"></p>
                    </div>
                </div>
            </div>
        </div>
    </dialog>

    <dialog
        x-ref="cropDialog"
        id="profile-avatar-crop-dialog"
        class="ui-native-dialog ui-avatar-crop-dialog"
        closedby="closerequest"
        aria-labelledby="profile-avatar-crop-title"
        aria-describedby="profile-avatar-crop-hint"
    >
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="profile-avatar-crop-title" class="tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">{{ __('profile.avatar_crop_title') }}</h2>
                    <button
                        type="button"
                        data-ui-modal-close
                        class="ui-focus-ring tw:inline-flex tw:h-9 tw:w-9 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
                        aria-label="{{ __('common.dialog.close') }}"
                        data-ui-tooltip="{{ __('common.dialog.close') }}"
                        x-bind:disabled="isApplyingCrop"
                    >
                        <x-ui.icon name="x" size="sm" />
                    </button>
                </div>

                <div class="modal-body ui-avatar-crop-body">
                    <p id="profile-avatar-crop-hint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.avatar_crop_hint') }}</p>

                    <div
                        x-ref="cropStage"
                        class="ui-avatar-crop-stage"
                        x-bind:class="cropStageDragClass"
                        tabindex="0"
                        role="group"
                        aria-label="{{ __('profile.avatar_crop_stage_label') }}"
                        x-on:pointerdown="onStagePointerDown($event)"
                        x-on:pointermove="onStagePointerMove($event)"
                        x-on:pointerup="onStagePointerUp($event)"
                        x-on:pointercancel="onStagePointerUp($event)"
                        x-on:wheel="onStageWheel($event)"
                        x-on:keydown="onStageKeydown($event)"
                    >
                        <canvas x-ref="cropCanvas" class="ui-avatar-crop-canvas" aria-hidden="true"></canvas>
                        <div class="ui-avatar-crop-mask" aria-hidden="true">
                            <div class="ui-avatar-crop-aperture">
                                <span class="ui-avatar-crop-grid ui-avatar-crop-grid--v1"></span>
                                <span class="ui-avatar-crop-grid ui-avatar-crop-grid--v2"></span>
                                <span class="ui-avatar-crop-grid ui-avatar-crop-grid--h1"></span>
                                <span class="ui-avatar-crop-grid ui-avatar-crop-grid--h2"></span>
                            </div>
                        </div>
                    </div>

                    <div class="ui-avatar-crop-controls">
                        <div class="ui-avatar-crop-zoom-row">
                            <x-ui.icon-button
                                type="button"
                                icon="zoom-out"
                                variant="outline"
                                size="sm"
                                :label="__('profile.avatar_crop_zoom_out')"
                                x-on:click="zoomOut()"
                                x-bind:disabled="zoomOutDisabled"
                            />
                            <input
                                id="profile-avatar-crop-zoom"
                                type="range"
                                class="ui-avatar-crop-slider ui-focus-ring"
                                min="1"
                                max="3"
                                step="0.01"
                                aria-label="{{ __('profile.avatar_crop_zoom') }}"
                                x-bind:aria-valuetext="zoomValueText"
                                x-bind:disabled="isApplyingCrop"
                                x-bind:value="cropState.zoom"
                                x-on:input="onZoomInput($event)"
                            >
                            <x-ui.icon-button
                                type="button"
                                icon="zoom-in"
                                variant="outline"
                                size="sm"
                                :label="__('profile.avatar_crop_zoom_in')"
                                x-on:click="zoomIn()"
                                x-bind:disabled="zoomInDisabled"
                            />
                            <span class="ui-avatar-crop-zoom-value ui-tabular-nums" x-text="zoomValueText">100%</span>
                        </div>

                        <div class="ui-avatar-crop-actions-row">
                            <div class="ui-avatar-crop-pan-group" role="group" aria-label="{{ __('profile.avatar_crop_pan_group') }}">
                                <x-ui.icon-button
                                    type="button"
                                    icon="arrow-left"
                                    variant="outline"
                                    size="sm"
                                    :label="__('profile.avatar_crop_pan_left')"
                                    x-on:click="panLeft()"
                                    x-bind:disabled="panLeftDisabled"
                                />
                                <x-ui.icon-button
                                    type="button"
                                    icon="arrow-up"
                                    variant="outline"
                                    size="sm"
                                    :label="__('profile.avatar_crop_pan_up')"
                                    x-on:click="panUp()"
                                    x-bind:disabled="panUpDisabled"
                                />
                                <x-ui.icon-button
                                    type="button"
                                    icon="arrow-down"
                                    variant="outline"
                                    size="sm"
                                    :label="__('profile.avatar_crop_pan_down')"
                                    x-on:click="panDown()"
                                    x-bind:disabled="panDownDisabled"
                                />
                                <x-ui.icon-button
                                    type="button"
                                    icon="arrow-right"
                                    variant="outline"
                                    size="sm"
                                    :label="__('profile.avatar_crop_pan_right')"
                                    x-on:click="panRight()"
                                    x-bind:disabled="panRightDisabled"
                                />
                            </div>
                            <x-ui.icon-button
                                type="button"
                                icon="rotate-ccw"
                                variant="outline"
                                size="sm"
                                :label="__('profile.avatar_crop_rotate_left')"
                                x-on:click="rotateLeft()"
                                x-bind:disabled="isApplyingCrop"
                            />
                            <x-ui.icon-button
                                type="button"
                                icon="rotate-cw"
                                variant="outline"
                                size="sm"
                                :label="__('profile.avatar_crop_rotate_right')"
                                x-on:click="rotateRight()"
                                x-bind:disabled="isApplyingCrop"
                            />
                            <x-ui.button type="button" variant="outline" size="sm" x-on:click="resetCrop()" x-bind:disabled="resetDisabled">
                                <x-slot:leading><x-ui.icon name="refresh-cw" size="xs" /></x-slot:leading>
                                <span>{{ __('profile.avatar_crop_reset') }}</span>
                            </x-ui.button>
                        </div>
                    </div>

                    <div role="alert" aria-live="assertive" aria-atomic="true">
                        <p x-show="hasCropError" x-cloak class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" x-text="cropError"></p>
                    </div>
                </div>

                <div class="modal-footer ui-avatar-crop-footer">
                    <div class="ui-avatar-crop-preview">
                        <canvas x-ref="miniPreviewCanvas" class="ui-avatar-crop-mini-canvas" width="72" height="72" aria-hidden="true"></canvas>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.avatar_crop_preview') }}</span>
                    </div>
                    <div class="ui-avatar-crop-footer-actions">
                        <x-ui.button type="button" variant="outline" size="sm" x-on:click="cancelCrop()" x-bind:disabled="isApplyingCrop">
                            {{ __('profile.avatar_crop_cancel') }}
                        </x-ui.button>
                        <x-ui.button
                            type="button"
                            variant="primary"
                            size="sm"
                            x-on:click="applyCrop()"
                            x-bind:disabled="isApplyingCrop"
                            x-bind:aria-busy="applyingBusyAttr"
                        >
                            <x-slot:leading><x-ui.icon name="check" size="xs" /></x-slot:leading>
                            <span x-text="applyButtonLabel">{{ __('profile.avatar_crop_apply') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </div>
        </div>
    </dialog>
</section>

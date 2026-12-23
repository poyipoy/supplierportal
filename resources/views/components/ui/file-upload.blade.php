@props([
    'name',
    'id' => null,
    'label' => null,
    'helper' => null,
    'error' => null,
    'required' => false,
    'requiredWhen' => null,
    'multiple' => false,
    'maxFiles' => 5,
    'showCount' => false,
    'maxSizeMb' => 5,
    // Types whose limit differs from maxSizeMb, e.g. ['csv' => 25].
    'maxSizeMbByExtension' => [],
    'disabled' => false,
    'accept' => null,
    'allowedExtensions' => [],
    'existingFiles' => [],
    'existingFileName' => null,
    'existingFileUrl' => null,
    'layout' => 'stacked',
    'variant' => 'default',
    // Row variant only: whether the document is mandatory for the workflow, even when the native
    // `required` attribute is relaxed because stored files already satisfy it (revisions).
    'mandatory' => null,
])

@php
    $resolvedId = $id ?: preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
    $validationKey = trim(preg_replace('/\[([^\]]*)\]/', '.$1', $name), '.');
    $message = $error ?: (isset($errors) && $errors->has($validationKey) ? $errors->first($validationKey) : null);
    if (! $message && isset($errors) && $errors->has($validationKey . '.*')) {
        $message = $errors->first($validationKey . '.*');
    }
    $helperId = $helper ? $resolvedId . '-help' : null;
    $errorId = $resolvedId . '-error';
    $formatId = $resolvedId . '-format';
    $baseDescriptionIds = implode(' ', array_filter([$helperId, $formatId]));
    $descriptionIdsWithError = implode(' ', array_filter([$helperId, $formatId, $errorId]));

    $normalizedExistingFiles = $existingFiles;
    if (empty($normalizedExistingFiles) && !empty($existingFileName)) {
        $normalizedExistingFiles = [
            [
                'id' => null,
                'name' => $existingFileName,
                'size' => '',
                'url' => $existingFileUrl,
            ]
        ];
    }
    $hasExisting = !empty($normalizedExistingFiles);
    $sizeText = $maxSizeMb.($maxSizeMbByExtension === [] ? '' : ' ('.collect($maxSizeMbByExtension)->map(fn ($size, $extension) => strtoupper($extension).' '.$size)->implode(', ').')');
    $formatText = __('common.upload.format', ['formats' => $accept ? strtoupper(str_replace(['.', ','], ['', ', '], $accept)) : '', 'size' => $sizeText]);
    $inputName = $multiple && !str_ends_with($name, '[]') ? $name . '[]' : $name;
    $isHorizontal = ($layout === 'horizontal');
    $isInfor = ($variant === 'infor');
    $isRow = ($variant === 'row');
    $isMandatory = (bool) ($mandatory ?? $required);

    $uploadMessages = ['dropOutside' => __('common.upload.drop_outside')];
    if ($isRow) {
        $normalizedExtensions = array_map(fn ($extension) => strtolower(ltrim((string) $extension, '.')), (array) $allowedExtensions);
        $fileKind = $normalizedExtensions === ['pdf'] ? 'PDF' : __('common.upload.file');
        $rowLabel = $label ?: __('common.upload.file');
        $chooseText = __('common.upload.choose_type', ['type' => $fileKind]);
        $addText = __('common.upload.add_type', ['type' => $fileKind]);
        $replaceText = __('common.upload.replace_type', ['type' => $fileKind]);
        $rowRulesText = $formatText.' · '.($multiple
            ? __('common.review.upload_maximum', ['count' => $maxFiles])
            : __('common.upload.one_file'));
        $uploadMessages += [
            'statusEmpty' => __('common.upload.status_empty'),
            'statusCount' => __('common.upload.status_count', ['count' => ':count']),
            'statusCountOf' => __('common.upload.status_count_of', ['count' => ':count', 'max' => ':max']),
            'singleOnly' => __('common.upload.single_only', ['count' => ':count']),
            'viewNamed' => __('common.upload.view_named', ['name' => ':name']),
            'excludeNamed' => __('common.upload.exclude_named', ['name' => ':name']),
            'restoreNamed' => __('common.upload.restore_named', ['name' => ':name']),
            'removeNamed' => __('common.upload.remove_named', ['name' => ':name']),
            'chooseText' => $chooseText,
            'addText' => $addText,
            'replaceText' => $replaceText,
            'chooseLabel' => __('common.upload.action_for', ['action' => $chooseText, 'label' => $rowLabel]),
            'addLabel' => __('common.upload.action_for', ['action' => $addText, 'label' => $rowLabel]),
            'replaceLabel' => __('common.upload.action_for', ['action' => $replaceText, 'label' => $rowLabel]),
        ];
    }
@endphp

<div
    x-data="adasiFileUploadComponent({
        multiple: @js($multiple),
        maxFiles: @js($maxFiles),
        maxSizeMb: @js($maxSizeMb),
        maxSizeMbByExtension: @js((object) $maxSizeMbByExtension),
        existingFiles: @js($normalizedExistingFiles),
        allowedExtensions: @js($allowedExtensions),
        serverError: @js($message),
        messages: @js($uploadMessages),
        undoableRemoval: @js($isRow)
    })"
    {{ $attributes->only('class')->class(['tw:h-full tw:min-w-0' => ! $isRow, 'tw:min-w-0' => $isRow]) }}
>
    @unless($isRow)
    <span id="{{ $formatId }}" class="tw:sr-only">
        {{ $formatText }} @if($multiple) · {{ __('common.review.upload_maximum', ['count' => $maxFiles]) }} @endif
    </span>
    @endunless
    {{-- Hidden inputs for retained existing documents (across revisions); excluded rows are not kept --}}
    <template x-for="file in existingFiles" :key="'kept-' + (file.id || file.name)">
        <span>
            <template x-if="file.id && !file.excluded">
                <input type="hidden" name="kept_document_ids[]" :value="file.id">
            </template>
        </span>
    </template>

    @if($isInfor)
        {{-- Compact Infor LN single-row file picker + drag-and-drop bar --}}
        <div class="ui-file-infor" :class="{ 'is-invalid': serverError || clientError, 'is-dragging': isDragging }">
            <div
                x-show="!hasFiles"
                class="ui-file-infor__row"
                @dragover.prevent="isDragging = true"
                @dragleave.prevent="isDragging = false"
                @drop.prevent="handleDrop($event)"
            >
                <button
                    type="button"
                    data-file-upload-trigger
                    @disabled($disabled)
                    @click="$refs.fileInput.click()"
                    class="ui-file-infor__browse ui-motion ui-focus-ring"
                    aria-label="{{ __('common.upload.action_for', ['action' => __('common.upload.choose'), 'label' => $label ?: __('common.upload.file')]) }}"
                    :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
                >
                    <x-ui.icon name="folder-open" size="xs" aria-hidden="true" />
                    <span>{{ __('common.upload.choose') }}</span>
                </button>
                <span class="ui-file-infor__placeholder">
                    {{ __('common.upload.drag') }} · {{ $formatText }}
                </span>
            </div>

            <template x-if="hasFiles">
                <div
                    class="ui-file-infor__selected"
                    @dragover.prevent="if (canAddMore || !isMultiple) isDragging = true"
                    @dragleave.prevent="isDragging = false"
                    @drop.prevent="if (canAddMore || !isMultiple) handleDrop($event)"
                >
                    <div class="ui-file-infor__files">
                        <template x-for="(file, idx) in existingFiles" :key="'infor-exist-' + idx">
                            <div class="ui-file-infor__item">
                                <x-ui.icon name="file-check" size="xs" class="tw:shrink-0 tw:text-success" aria-hidden="true" />
                                <span class="ui-file-infor__name" x-text="file.name" :data-ui-tooltip="file.name" data-ui-tooltip-when="overflow"></span>
                                <template x-if="file.size">
                                    <span class="ui-file-infor__meta ui-tabular-nums" x-text="file.size"></span>
                                </template>
                                <button
                                    type="button"
                                    class="ui-file-infor__icon-btn ui-motion ui-focus-ring"
                                    @click.stop="removeExistingFile(idx)"
                                    title="{{ __('common.upload.remove_saved') }}"
                                    :aria-label="@js(__('common.upload.remove_saved_named', ['name' => ':name'])).replace(':name', () => file.name)"
                                >
                                    <x-ui.icon name="x" size="xs" aria-hidden="true" />
                                </button>
                            </div>
                        </template>
                        <template x-for="(file, idx) in stagedFiles" :key="'infor-staged-' + idx">
                            <div class="ui-file-infor__item">
                                <x-ui.icon name="file-text" size="xs" class="tw:shrink-0 tw:text-primary" aria-hidden="true" />
                                <span class="ui-file-infor__name" x-text="file.name" :data-ui-tooltip="file.name" data-ui-tooltip-when="overflow"></span>
                                <span class="ui-file-infor__meta ui-tabular-nums" x-text="formatBytes(file.size)"></span>
                                <button
                                    type="button"
                                    class="ui-file-infor__icon-btn ui-motion ui-focus-ring"
                                    @click.stop="removeStagedFile(idx)"
                                    title="{{ __('common.upload.cancel_file') }}"
                                    :aria-label="@js(__('common.upload.cancel_file_named', ['name' => ':name'])).replace(':name', () => file.name)"
                                >
                                    <x-ui.icon name="x" size="xs" aria-hidden="true" />
                                </button>
                            </div>
                        </template>
                    </div>
                    <button
                        type="button"
                        data-file-upload-trigger
                        @disabled($disabled)
                        @click="$refs.fileInput.click()"
                        class="ui-file-infor__replace ui-motion ui-focus-ring"
                        @if($multiple) aria-label="{{ __('common.upload.action_for', ['action' => __('common.upload.add'), 'label' => $label ?: __('common.upload.file')]) }}" @else title="{{ __('common.upload.replace_title') }}" @endif
                    >
                        <x-ui.icon :name="$multiple ? 'plus' : 'refresh-cw'" size="xs" aria-hidden="true" />
                        <span>{{ $multiple ? __('common.upload.add') : __('common.upload.replace') }}</span>
                    </button>
                </div>
            </template>
        </div>

        @if($helper)
            <p id="{{ $helperId }}" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:leading-normal">
                {{ $helper }}
            </p>
        @endif

        <input
            x-ref="fileInput"
            id="{{ $resolvedId }}"
            name="{{ $inputName }}"
            type="file"
            class="tw:sr-only"
            @if($requiredWhen !== null)
                @required($required && !$hasExisting)
                :required="({{ $requiredWhen }}) && existingFiles.length === 0"
                :aria-required="Boolean({{ $requiredWhen }}) ? 'true' : 'false'"
            @elseif($required)
                @required(!$hasExisting)
                :required="existingFiles.length === 0"
                aria-required="true"
            @endif
            @disabled($disabled)
            @if($multiple) multiple @endif
            @if($accept) accept="{{ $accept }}" @endif
            :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
            :aria-invalid="(clientError || serverError) ? 'true' : 'false'"
            {{ $attributes->except(['class', 'accept', 'id', 'name', 'type', 'layout', 'variant']) }}
        >

        <p id="{{ $errorId }}" x-show="clientError || serverError" x-text="clientError || serverError" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error tw:mt-1" role="alert">{{ $message }}</p>
    @elseif($isRow)
        {{-- Document checklist row: label, rules, status and action on one line; the whole row is the drop target --}}
        <div
            class="ui-file-row"
            data-file-dropzone
            :class="{ 'is-dragging': isDragging, 'is-invalid': Boolean(serverError || clientError) }"
            @dragenter.prevent="dragEnter($event)"
            @dragover.prevent="dragOver($event)"
            @dragleave="dragLeave($event)"
            @drop.prevent="handleDrop($event)"
        >
            <div class="ui-file-row__head">
                <div class="ui-file-row__title">
                    <label for="{{ $resolvedId }}" class="ui-file-row__label">
                        {{ $rowLabel }}
                        @if($isMandatory)
                            <span class="tw:sr-only">({{ __('common.upload.required') }})</span>
                        @endif
                    </label>
                    <p id="{{ $formatId }}" class="ui-file-row__rules">
                        <span>{{ $rowRulesText }}</span>
                        <span class="ui-file-row__drop-hint">· {{ __('common.upload.drag_row') }}</span>
                    </p>
                    @if($helper)
                        <p id="{{ $helperId }}" class="ui-file-row__helper">{{ $helper }}</p>
                    @endif
                </div>

                <p class="ui-file-row__status" :class="{ 'is-complete': totalFilesCount > 0 }" aria-live="polite" aria-atomic="true">
                    <span class="ui-file-row__status-icon" x-show="totalFilesCount > 0" x-cloak aria-hidden="true">
                        <x-ui.icon name="check" size="sm" />
                    </span>
                    <span x-text="rowStatus">{{ $hasExisting ? '' : __('common.upload.status_empty') }}</span>
                </p>

                <div class="ui-file-row__action">
                    <x-ui.button
                        type="button"
                        variant="outline-primary"
                        size="sm"
                        class="ui-file-row__trigger"
                        data-file-upload-trigger
                        :disabled="$disabled"
                        :aria-label="__('common.upload.action_for', ['action' => $chooseText, 'label' => $rowLabel])"
                        :aria-describedby="$descriptionIdsWithError"
                        x-show="isMultiple ? canAddMore : true"
                        @click="$refs.fileInput.click()"
                        x-bind:aria-label="triggerLabel"
                    >
                        <span x-text="triggerText">{{ $chooseText }}</span>
                    </x-ui.button>
                </div>
            </div>

            <ul class="ui-file-row__files" x-show="hasListedFiles" x-cloak>
                <template x-for="(file, idx) in existingFiles" :key="'row-saved-' + (file.id || file.name) + '-' + idx">
                    <li class="ui-file-row__file" :class="{ 'is-excluded': file.excluded }">
                        <span class="ui-file-row__icon" aria-hidden="true"><x-ui.icon name="file-check" size="sm" /></span>
                        <span class="ui-file-row__name" x-text="file.name"></span>
                        <span class="ui-file-row__meta" x-text="file.excluded ? @js(__('common.upload.excluded_note')) : @js(__('common.upload.saved'))"></span>
                        <span class="ui-file-row__file-actions">
                            <template x-if="file.url && !file.excluded">
                                <a
                                    :href="file.url"
                                    data-pdf-preview
                                    :data-pdf-title="file.name"
                                    :data-pdf-filename="file.name"
                                    class="ui-file-row__link ui-focus-ring"
                                    :aria-label="message('viewNamed', { name: file.name })"
                                >{{ __('common.actions.view') }}</a>
                            </template>
                            <button
                                type="button"
                                class="ui-file-row__link ui-file-row__link--danger ui-focus-ring"
                                data-file-exclude
                                x-show="!file.excluded"
                                @click="removeExistingFile(idx); $nextTick(() => $el.parentElement.querySelector('[data-file-restore]')?.focus())"
                                :aria-label="message('excludeNamed', { name: file.name })"
                            >{{ __('common.upload.exclude') }}</button>
                            <button
                                type="button"
                                class="ui-file-row__link ui-focus-ring"
                                data-file-restore
                                x-show="file.excluded"
                                @click="restoreExistingFile(idx); $nextTick(() => { if (!file.excluded) $el.parentElement.querySelector('[data-file-exclude]')?.focus(); })"
                                :aria-label="message('restoreNamed', { name: file.name })"
                            >{{ __('common.upload.restore') }}</button>
                        </span>
                    </li>
                </template>
                <template x-for="(file, idx) in stagedFiles" :key="'row-new-' + file.name + '-' + file.size + '-' + idx">
                    <li class="ui-file-row__file is-new">
                        <span class="ui-file-row__icon" aria-hidden="true"><x-ui.icon name="file-text" size="sm" /></span>
                        <span class="ui-file-row__name" x-text="file.name"></span>
                        <span class="ui-file-row__meta">
                            <span class="ui-tabular-nums" x-text="formatBytes(file.size)"></span>
                            <span>· {{ __('common.upload.new') }}</span>
                        </span>
                        <span class="ui-file-row__file-actions">
                            <button
                                type="button"
                                class="ui-file-row__link ui-focus-ring"
                                @click="previewStaged(idx)"
                                :aria-label="message('viewNamed', { name: file.name })"
                            >{{ __('common.actions.view') }}</button>
                            <button
                                type="button"
                                class="ui-file-row__link ui-file-row__link--danger ui-focus-ring"
                                @click="removeStagedFile(idx); $nextTick(() => focusTrigger())"
                                :aria-label="message('removeNamed', { name: file.name })"
                            >{{ __('common.upload.remove') }}</button>
                        </span>
                    </li>
                </template>
            </ul>

            <input
                x-ref="fileInput"
                id="{{ $resolvedId }}"
                name="{{ $inputName }}"
                type="file"
                class="tw:sr-only"
                tabindex="-1"
                @if($required)
                    @required(!$hasExisting)
                    :required="includedExistingCount === 0"
                    aria-required="true"
                @endif
                @disabled($disabled)
                @if($multiple) multiple @endif
                @if($accept) accept="{{ $accept }}" @endif
                :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
                :aria-invalid="(clientError || serverError) ? 'true' : 'false'"
                {{ $attributes->except(['class', 'accept', 'id', 'name', 'type', 'layout', 'variant', 'mandatory']) }}
            >

            <p id="{{ $errorId }}" x-show="clientError || serverError" x-text="clientError || serverError" class="ui-file-row__error" role="alert">{{ $message }}</p>
        </div>
    @else
    {{-- Balanced Document Card Container --}}
    <div
        class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container/25 tw:p-4 tw:flex tw:flex-col tw:h-full tw:transition-colors tw:hover:border-outline"
        :class="{ 'tw:border-error tw:bg-error-container/10': serverError || clientError }"
    >
        {{-- Card Header: Title, Status Badge, and Helper Note --}}
        <div>
            <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                <label for="{{ $resolvedId }}" class="tw:text-ui-sm tw:font-bold tw:text-on-surface tw:cursor-pointer tw:mb-0 tw:leading-tight">
                    {{ $label }}
                    @if($requiredWhen !== null)
                        <span x-show="{{ $requiredWhen }}" @if(!$required) style="display: none" @endif>
                            <span class="tw:text-error" aria-hidden="true">*</span>
                            <span class="tw:sr-only">{{ __('common.upload.required') }}</span>
                        </span>
                    @elseif($required)
                        <span class="tw:text-error" aria-hidden="true">*</span>
                        <span class="tw:sr-only">{{ __('common.upload.required') }}</span>
                    @endif
                </label>

                {{-- Dynamic Status Badge --}}
                <div class="tw:shrink-0" aria-live="polite" aria-atomic="true">
                    <template x-if="{{ $showCount ? 'true' : 'hasFiles' }}">
                        @if($multiple || $showCount)
                            <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                                <x-ui.icon name="files" size="sm" />
                                <span><span x-text="totalFilesCount"></span>/{{ $maxFiles }} {{ __('common.upload.files') }}</span>
                            </span>
                        @else
                            <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-success/15 tw:text-success">
                                <x-ui.icon name="check" size="sm" />
                                <span x-text="isExisting ? @js(__('common.upload.saved')) : @js(__('common.upload.ready'))"></span>
                            </span>
                        @endif
                    </template>
                    <template x-if="{{ $showCount ? 'false' : '!hasFiles' }}">
                        @if($requiredWhen !== null)
                            <span x-show="{{ $requiredWhen }}" @if(!$required) style="display: none" @endif class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-error/10 tw:text-error">{{ __('common.upload.required') }}</span>
                            <span x-show="!({{ $requiredWhen }})" @if($required) style="display: none" @endif class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-surface-high tw:text-on-surface-variant">{{ __('common.fields.optional') }}</span>
                        @elseif($required)
                            <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-error/10 tw:text-error">
                                {{ __('common.upload.required') }}
                            </span>
                        @else
                            <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-surface-high tw:text-on-surface-variant">
                                {{ __('common.fields.optional') }}
                            </span>
                        @endif
                    </template>
                </div>
            </div>

            @if($helper)
                <p id="{{ $helperId }}" class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 tw:mb-0 tw:leading-normal">
                    {{ $helper }}
                </p>
            @endif
        </div>

        {{-- Card Body: Centered Expanding Dropzone OR Compact Scrollable File List --}}
        <div class="tw:mt-3 tw:flex-1 tw:flex tw:flex-col tw:justify-start tw:gap-2.5">
            {{-- 1. Full Dropzone (When !hasFiles) - Centered & Expands to Fill Row Height --}}
            <button
                type="button"
                data-file-upload-trigger
                x-show="!hasFiles"
                @disabled($disabled)
                @click="$refs.fileInput.click()"
                @dragover.prevent="isDragging = true"
                @dragleave.prevent="isDragging = false"
                @drop.prevent="handleDrop($event)"
                class="group tw:relative tw:w-full tw:flex tw:flex-col tw:items-center tw:justify-center tw:text-center tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:bg-surface tw:p-4 tw:flex-1 tw:min-h-[110px] tw:transition-colors tw:cursor-pointer tw:hover:border-primary tw:hover:bg-primary/5 tw:focus:outline-hidden tw:focus:ring-2 tw:focus:ring-primary tw:focus:border-primary tw:disabled:cursor-not-allowed tw:disabled:opacity-60"
                :class="{
                    'tw:border-primary tw:bg-primary-container/20': isDragging,
                    'tw:border-error tw:bg-error-container/20': serverError || clientError
                }"
                aria-label="{{ __('common.upload.label', ['label' => $label ?: __('common.upload.file')]) }}"
                :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
            >
                <span class="tw:w-9 tw:h-9 tw:rounded-full tw:bg-primary/10 tw:text-primary tw:flex tw:items-center tw:justify-center tw:mb-1.5 tw:group-hover:bg-primary tw:group-hover:text-primary-foreground tw:transition-colors">
                    <x-ui.icon name="upload-cloud" size="sm" />
                </span>

                <span class="tw:block tw:text-ui-xs tw:font-semibold tw:text-primary tw:group-hover:underline">
                    {{ __('common.upload.choose') }} <span class="tw:text-on-surface-variant tw:font-normal">{{ __('common.upload.drag') }}</span>
                </span>
                <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant tw:mt-1">
                    {{ $formatText }} @if($multiple) · {{ __('common.review.upload_maximum', ['count' => $maxFiles]) }} @endif
                </span>
            </button>

            {{-- 2. File List (When hasFiles) - Max height 144px + Scrollbar + Add/Limit Control --}}
            <template x-if="hasFiles">
                <div class="tw:flex-1 tw:flex tw:flex-col tw:justify-between tw:gap-2">
                    {{-- Scrollable File Items Container --}}
                    <div
                        class="tw:max-h-36 tw:overflow-y-auto tw:space-y-1.5 tw:pr-1 ui-scrollable-list"
                        @dragover.prevent="if (canAddMore || !isMultiple) isDragging = true"
                        @dragleave.prevent="isDragging = false"
                        @drop.prevent="if (canAddMore || !isMultiple) handleDrop($event)"
                    >
                        {{-- 2.1 Existing Saved Files --}}
                        <template x-for="(file, idx) in existingFiles" :key="'exist-' + idx">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:rounded-ui-sm tw:border tw:border-success/30 tw:bg-surface tw:px-2.5 tw:py-2 tw:transition-colors tw:hover:border-success/50">
                                <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0 tw:flex-1">
                                    <div class="tw:w-7 tw:h-7 tw:rounded-full tw:bg-success/10 tw:text-success tw:flex tw:items-center tw:justify-center tw:shrink-0">
                                        <x-ui.icon name="file-check" size="sm" />
                                    </div>
                                    <div class="tw:min-w-0 tw:flex-1">
                                        <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:truncate" x-text="file.name" :data-ui-tooltip="file.name" data-ui-tooltip-when="overflow"></div>
                                        <div class="tw:text-ui-xs tw:text-on-surface-variant tw:flex tw:items-center tw:gap-1.5 tw:mt-0.5">
                                            <template x-if="file.size">
                                                <span class="ui-tabular-nums" x-text="file.size"></span>
                                            </template>
                                            <template x-if="file.size">
                                                <span>·</span>
                                            </template>
                                            <span class="tw:text-success tw:font-semibold tw:inline-flex tw:items-center tw:gap-0.5">
                                                <x-ui.icon name="check" size="sm" />
                                                <span>{{ __('common.upload.saved') }}</span>
                                            </span>
                                            <template x-if="file.url">
                                                <a :href="file.url" data-pdf-preview :data-pdf-title="file.name" :data-pdf-filename="file.name" class="tw:text-primary tw:underline tw:font-semibold tw:ms-1">
                                                    {{ __('common.actions.view') }}
                                                </a>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="ui-motion ui-focus-ring tw:inline-flex tw:min-h-7 tw:min-w-7 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-transparent tw:bg-error-container/30 tw:text-error tw:p-1 tw:text-ui-xs tw:font-semibold tw:hover:bg-error-container tw:hover:text-on-error-container"
                                    @click.stop="removeExistingFile(idx)"
                                    title="{{ __('common.upload.remove_saved') }}"
                                    :aria-label="@js(__('common.upload.remove_saved_named', ['name' => ':name'])).replace(':name', () => file.name)"
                                >
                                    <x-ui.icon name="trash-2" size="sm" />
                                </button>
                            </div>
                        </template>

                        {{-- 2.2 Newly Staged Files (Ready to upload) --}}
                        <template x-for="(file, idx) in stagedFiles" :key="'staged-' + idx">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:rounded-ui-sm tw:border tw:border-primary/30 tw:bg-surface tw:px-2.5 tw:py-2 tw:transition-colors tw:hover:border-primary/50">
                                <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0 tw:flex-1">
                                    <div class="tw:w-7 tw:h-7 tw:rounded-full tw:bg-primary/10 tw:text-primary tw:flex tw:items-center tw:justify-center tw:shrink-0">
                                        <x-ui.icon name="file-up" size="sm" />
                                    </div>
                                    <div class="tw:min-w-0 tw:flex-1">
                                        <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:truncate" x-text="file.name" :data-ui-tooltip="file.name" data-ui-tooltip-when="overflow"></div>
                                        <div class="tw:text-ui-xs tw:text-on-surface-variant tw:flex tw:items-center tw:gap-1.5 tw:mt-0.5">
                                            <span class="ui-tabular-nums" x-text="formatBytes(file.size)"></span>
                                            <span>·</span>
                                            <span class="tw:text-primary tw:font-semibold tw:inline-flex tw:items-center tw:gap-0.5">
                                                <x-ui.icon name="upload-cloud" size="sm" />
                                                <span>{{ __('common.upload.ready') }}</span>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="ui-motion ui-focus-ring tw:inline-flex tw:min-h-7 tw:min-w-7 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-transparent tw:bg-error-container/30 tw:text-error tw:p-1 tw:text-ui-xs tw:font-semibold tw:hover:bg-error-container tw:hover:text-on-error-container"
                                    @click.stop="removeStagedFile(idx)"
                                    title="{{ __('common.upload.cancel_file') }}"
                                    :aria-label="@js(__('common.upload.cancel_file_named', ['name' => ':name'])).replace(':name', () => file.name)"
                                >
                                    <x-ui.icon name="trash-2" size="sm" />
                                </button>
                            </div>
                        </template>
                    </div>

                    {{-- Secondary Action / Limit Notice --}}
                    <div>
                        @if($multiple)
                            {{-- Multi-upload: Can add more files --}}
                            <button
                                type="button"
                                x-show="canAddMore"
                                @disabled($disabled)
                                @click="$refs.fileInput.click()"
                                @dragover.prevent="isDragging = true"
                                @dragleave.prevent="isDragging = false"
                                @drop.prevent="handleDrop($event)"
                                aria-label="{{ __('common.upload.label', ['label' => $label ?: __('common.upload.file')]) }}"
                                :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
                                class="ui-focus-ring tw:w-full tw:flex tw:items-center tw:justify-center tw:gap-1.5 tw:py-1.5 tw:px-3 tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:bg-transparent tw:hover:border-primary tw:hover:bg-primary/5 tw:text-ui-xs tw:font-semibold tw:text-primary tw:cursor-pointer tw:transition-colors tw:disabled:cursor-not-allowed tw:disabled:opacity-60"
                                :class="{ 'tw:border-primary tw:bg-primary/10': isDragging }"
                            >
                                <x-ui.icon name="plus" size="sm" />
                                <span>{{ __('common.upload.add') }} (<span x-text="totalFilesCount"></span>/{{ $maxFiles }})</span>
                            </button>

                            {{-- Multi-upload: Max files limit reached notice --}}
                            <div
                                x-show="!canAddMore"
                                class="tw:text-center tw:py-1.5 tw:px-2.5 tw:rounded-ui-sm tw:bg-surface-container-high/60 tw:border tw:border-outline-variant/60 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant"
                            >
                                <x-ui.icon name="check-circle" size="sm" class="tw:inline tw:text-success tw:me-1" />
                                <span>{{ __('common.review.upload_limit_reached', ['count' => $maxFiles]) }}</span>
                            </div>
                        @else
                            {{-- Single-upload: Replace file action --}}
                            <button
                                type="button"
                                @disabled($disabled)
                                @click="$refs.fileInput.click()"
                                @dragover.prevent="isDragging = true"
                                @dragleave.prevent="isDragging = false"
                                @drop.prevent="handleDrop($event)"
                                aria-label="{{ __('common.upload.label', ['label' => $label ?: __('common.upload.file')]) }}"
                                :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
                                class="ui-focus-ring tw:w-full tw:flex tw:items-center tw:justify-center tw:gap-1.5 tw:py-1.5 tw:px-3 tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:bg-transparent tw:hover:border-primary tw:hover:bg-primary/5 tw:text-ui-xs tw:font-semibold tw:text-primary tw:cursor-pointer tw:transition-colors tw:disabled:cursor-not-allowed tw:disabled:opacity-60"
                                :class="{ 'tw:border-primary tw:bg-primary/10': isDragging }"
                                title="{{ __('common.upload.replace_title') }}"
                            >
                                <x-ui.icon name="refresh-cw" size="sm" />
                                <span>{{ __('common.upload.replace') }}</span>
                            </button>
                        @endif
                    </div>
                </div>
            </template>
        </div>

        {{-- Real Hidden Native File Input --}}
        <input
            x-ref="fileInput"
            id="{{ $resolvedId }}"
            name="{{ $inputName }}"
            type="file"
            class="tw:sr-only"
            @if($requiredWhen !== null)
                @required($required && !$hasExisting)
                :required="({{ $requiredWhen }}) && existingFiles.length === 0"
                :aria-required="Boolean({{ $requiredWhen }}) ? 'true' : 'false'"
            @elseif($required)
                @required(!$hasExisting)
                :required="existingFiles.length === 0"
                aria-required="true"
            @endif
            @disabled($disabled)
            @if($multiple) multiple @endif
            @if($accept) accept="{{ $accept }}" @endif
            :aria-describedby="(clientError || serverError) ? @js($descriptionIdsWithError) : @js($baseDescriptionIds)"
            :aria-invalid="(clientError || serverError) ? 'true' : 'false'"
            {{ $attributes->except(['class', 'accept', 'id', 'name', 'type', 'layout', 'variant']) }}
        >

        {{-- Error Alert / Message --}}
        <p id="{{ $errorId }}" x-show="clientError || serverError" x-text="clientError || serverError" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error tw:mt-2.5" role="alert">{{ $message }}</p>
    </div>
    @endif
</div>

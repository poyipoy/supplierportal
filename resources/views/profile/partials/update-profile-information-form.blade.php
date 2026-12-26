@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $profileNameConfig = [
        'initial' => (string) $user->name,
        'current' => (string) old('name', $user->name),
        'hasErrors' => $errors->has('name'),
    ];
@endphp

<section aria-labelledby="profile-name-title">
    <form
        x-ref="profileNameForm"
        method="POST"
        action="{{ route('profile.update') }}"
        data-track-unsaved="true"
        class="{{ $isFlush ? 'ui-profile-split' : 'tw:grid tw:gap-4 tw:lg:grid-cols-[18rem_minmax(0,32rem)] tw:lg:items-start tw:lg:gap-8' }}"
        x-data="adasiProfileNameForm"
        data-alpine-config="{{ json_encode($profileNameConfig, JSON_UNESCAPED_UNICODE) }}"
        x-on:keydown.window="handleWindowKeydown($event)"
    >
        @csrf
        @method('PATCH')

        <div class="tw:min-w-0">
            <h2 id="profile-name-title" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ __('profile.display_name') }}</h2>
            @if($user->isSupplier())
                <div class="tw:mt-2 tw:flex tw:items-start tw:gap-2 tw:rounded-ui-sm tw:border tw:border-primary/30 tw:bg-primary-container tw:px-3 tw:py-2 tw:text-ui-xs tw:text-primary-container-foreground">
                    <x-ui.icon name="info" size="xs" class="tw:mt-0.5 tw:shrink-0" />
                    <p id="profile-name-help" class="tw:m-0 tw:text-pretty">{{ __('profile.display_name_help') }}</p>
                </div>
            @else
                <p id="profile-name-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:text-pretty">{{ __('profile.display_name_help') }}</p>
            @endif
        </div>

        <div class="tw:min-w-0 tw:max-w-lg">
            <x-ui.input
                id="name"
                name="name"
                type="text"
                :label="__('profile.display_name')"
                :value="old('name', $user->name)"
                maxlength="255"
                autocomplete="name"
                required
                x-model="current"
                x-on:focus="onFocus()"
                x-on:blur="onBlur()"
                x-on:keydown="handleKeydown($event)"
                aria-describedby="profile-name-help{{ $errors->has('name') ? ' name-error' : '' }}"
            />

            <div class="tw:mt-1.5 tw:flex tw:items-center tw:justify-between tw:gap-2 tw:min-h-[1.125rem]">
                <span class="ui-profile-shortcut-hint tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('profile.shortcut_save_hint') }}
                </span>
                <span
                    x-show="showCounter"
                    x-cloak
                    class="ui-tabular-nums tw:ms-auto tw:text-ui-xs"
                    x-bind:class="counterClass"
                    x-text="counterText"
                ></span>
            </div>

            <div class="{{ $isFlush ? 'ui-profile-form-bar' : 'tw:mt-4 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3' }}">
                <span class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs" role="status" aria-live="polite">
                    <span x-show="isDirty" x-cloak class="tw:inline-flex tw:items-center tw:gap-1.5 tw:font-semibold tw:text-warning">
                        <span class="tw:h-2 tw:w-2 tw:rounded-full tw:bg-warning" aria-hidden="true"></span>
                        <span>{{ __('profile.unsaved_changes') }}</span>
                    </span>
                    <span x-show="isClean" class="tw:text-on-surface-variant">{{ __('profile.no_changes') }}</span>
                </span>

                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" x-on:click="discard()" x-bind:disabled="isClean" disabled>
                        {{ __('profile.discard') }}
                    </x-ui.button>
                    <x-ui.button type="submit" size="sm" x-bind:disabled="saveDisabled">
                        <x-slot:leading><x-ui.icon name="check" size="xs" /></x-slot:leading>
                        {{ __('common.review.save_profile') }}
                    </x-ui.button>
                </div>
            </div>
        </div>
    </form>
</section>

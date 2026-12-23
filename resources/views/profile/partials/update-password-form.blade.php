<section>
    <p id="update_password_password_help" class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.password_help') }}</p>
    <form method="POST" action="{{ route('password.update') }}" data-security-password-form>
        @csrf
        @method('PUT')

        <div class="tw:grid tw:gap-4">
            <div class="tw:grid tw:gap-1.5">
                <label for="update_password_current_password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.current_password') }}</label>
                <div class="tw:relative">
                    <input id="update_password_current_password" name="current_password" type="password"
                        class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:ps-3 tw:pe-10 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->updatePassword->has('current_password') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                        autocomplete="current-password" maxlength="255"
                        aria-invalid="{{ $errors->updatePassword->has('current_password') ? 'true' : 'false' }}"
                        @if($errors->updatePassword->has('current_password')) aria-describedby="update_password_current_password_error" @endif required>
                    <button
                        type="button"
                        data-password-toggle="update_password_current_password"
                        data-label-show="{{ __('security.show_password') }}"
                        data-label-hide="{{ __('security.hide_password') }}"
                        aria-label="{{ __('security.show_password') }}"
                        aria-pressed="false"
                        class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-0 tw:flex tw:w-10 tw:cursor-pointer tw:items-center tw:justify-center tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface"
                    >
                        <span data-password-icon-show><x-ui.icon name="eye" size="sm" /></span>
                        <span data-password-icon-hide hidden><x-ui.icon name="eye-off" size="sm" /></span>
                    </button>
                </div>
                @error('current_password', 'updatePassword')<p id="update_password_current_password_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="tw:grid tw:gap-4 tw:md:grid-cols-2">
                <div class="tw:grid tw:gap-1.5">
                    <label for="update_password_password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.new_password') }}</label>
                    <div class="tw:relative">
                        <input id="update_password_password" name="password" type="password"
                            class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:ps-3 tw:pe-10 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->updatePassword->has('password') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                            autocomplete="new-password" minlength="12" maxlength="255"
                            aria-describedby="update_password_password_help{{ $errors->updatePassword->has('password') ? ' update_password_password_error' : '' }}"
                            aria-invalid="{{ $errors->updatePassword->has('password') ? 'true' : 'false' }}" required>
                        <button
                            type="button"
                            data-password-toggle="update_password_password"
                            data-label-show="{{ __('security.show_password') }}"
                            data-label-hide="{{ __('security.hide_password') }}"
                            aria-label="{{ __('security.show_password') }}"
                            aria-pressed="false"
                            class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-0 tw:flex tw:w-10 tw:cursor-pointer tw:items-center tw:justify-center tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface"
                        >
                            <span data-password-icon-show><x-ui.icon name="eye" size="sm" /></span>
                            <span data-password-icon-hide hidden><x-ui.icon name="eye-off" size="sm" /></span>
                        </button>
                    </div>
                    @error('password', 'updatePassword')<p id="update_password_password_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="tw:grid tw:gap-1.5">
                    <label for="update_password_password_confirmation" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.confirm_new') }}</label>
                    <div class="tw:relative">
                        <input id="update_password_password_confirmation" name="password_confirmation" type="password"
                            class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:ps-3 tw:pe-10 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary"
                            autocomplete="new-password" minlength="12" maxlength="255"
                            aria-describedby="update_password_password_help{{ $errors->updatePassword->has('password') ? ' update_password_password_error' : '' }}"
                            aria-invalid="{{ $errors->updatePassword->has('password') ? 'true' : 'false' }}" required>
                        <button
                            type="button"
                            data-password-toggle="update_password_password_confirmation"
                            data-label-show="{{ __('security.show_password') }}"
                            data-label-hide="{{ __('security.hide_password') }}"
                            aria-label="{{ __('security.show_password') }}"
                            aria-pressed="false"
                            class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-0 tw:flex tw:w-10 tw:cursor-pointer tw:items-center tw:justify-center tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface"
                        >
                            <span data-password-icon-show><x-ui.icon name="eye" size="sm" /></span>
                            <span data-password-icon-hide hidden><x-ui.icon name="eye-off" size="sm" /></span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5 tw:py-2.5" data-password-checklist>
                <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('security.password_rules_label') }}</p>
                <ul class="tw:m-0 tw:grid tw:list-none tw:grid-cols-1 tw:gap-1 tw:p-0 tw:text-ui-xs tw:sm:grid-cols-2">
                    @foreach([
                        'length' => __('security.rule_length'),
                        'case' => __('security.rule_case'),
                        'number' => __('security.rule_number'),
                        'symbol' => __('security.rule_symbol'),
                        'match' => __('security.rule_match'),
                    ] as $ruleKey => $ruleLabel)
                        <li class="ui-password-rule tw:flex tw:items-center tw:gap-1.5" data-password-rule="{{ $ruleKey }}" data-passed="false">
                            <span data-rule-check hidden class="tw:inline-flex tw:text-success" aria-hidden="true"><x-ui.icon name="check" size="xs" /></span>
                            <span data-rule-idle class="tw:inline-block tw:h-1.5 tw:w-1.5 tw:rounded-full tw:bg-outline-strong" aria-hidden="true"></span>
                            <span>{{ $ruleLabel }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>

        <div class="tw:mt-5 tw:flex tw:items-center tw:gap-3">
            <x-ui.button type="submit">
                <x-slot:leading><x-ui.icon name="key" size="sm" /></x-slot:leading>
                {{ __('security.update_password') }}
            </x-ui.button>
        </div>
    </form>
</section>

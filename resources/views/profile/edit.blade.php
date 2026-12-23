@extends('layouts.app')

@section('title', __('profile.page_title'))
@section('page-title', __('navigation.profile'))

@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $regionalFormatter ??= app(\App\Services\RegionalDisplayFormatter::class);
    $localeCode = app()->getLocale();

    $createdAtFormatted = $user->created_at ? $regionalFormatter->timestamp($user->created_at) : '-';
    $createdAtRelative = $user->created_at ? $user->created_at->copy()->locale($localeCode)->diffForHumans() : null;
    $lastSignInFormatted = $lastSignInAt ? $regionalFormatter->timestamp($lastSignInAt) : null;
    $lastSignInRelative = $lastSignInAt ? $lastSignInAt->copy()->locale($localeCode)->diffForHumans() : null;
    $twoFactorConfirmedFormatted = ($user->hasTwoFactorAuthentication() && $user->two_factor_confirmed_at)
        ? $regionalFormatter->timestamp($user->two_factor_confirmed_at)
        : null;

    $prefLocale = is_array($userPreferences ?? null) ? (string) ($userPreferences['locale'] ?? $localeCode) : $localeCode;
    $prefLocaleLabel = strtolower($prefLocale) === 'id' ? 'Bahasa Indonesia' : 'English';
    $prefTimezone = is_array($userPreferences ?? null) ? (string) ($userPreferences['timezone'] ?? config('app.timezone', 'Asia/Jakarta')) : (string) config('app.timezone', 'Asia/Jakarta');
    $prefDensity = is_array($userPreferences ?? null) ? (string) ($userPreferences['density'] ?? 'comfortable') : 'comfortable';
    $densityLangKey = 'customization.choices.'.$prefDensity;
    $prefDensityLabel = \Illuminate\Support\Facades\Lang::has($densityLangKey) ? __($densityLangKey) : ucfirst($prefDensity);

    $activePortalLabel = ($activeSupplierScope ?? null) ? \App\Support\PortalContext::label($activeSupplierScope) : null;
    $otherPortalLabel = ($otherSupplierScope ?? null) ? \App\Support\PortalContext::label($otherSupplierScope) : null;
    $supplierDisplayName = ($supplierSummary ?? null)
        ? trim(implode(' ', array_filter([$supplierSummary->company_title, $supplierSummary->company_name])))
        : null;
    $supplierCategory = ($supplierSummary ?? null)
        ? ($supplierSummary->vendor_category ?: $supplierSummary->category)
        : null;
    $primarySupplierProfileUrl = $supplierProfileLinks[0]['url'] ?? null;
    $twoFactorEnabled = $user->hasTwoFactorAuthentication();
    $lowRecoveryCodes = $twoFactorEnabled && $recoveryCodesRemaining !== null && $recoveryCodesRemaining <= 2;
@endphp

@section('content')
<x-account.shell active="profile">
    <div class="{{ $isFlush ? 'ui-profile-workspace' : 'ui-profile-workspace tw:grid tw:gap-5' }}">
        {{-- Conditional security alerts --}}
        @if($user->must_change_password || ($recentFailedSignInsCount ?? 0) > 0)
            <div class="{{ $isFlush ? 'ui-profile-banner-stack' : 'tw:grid tw:gap-2.5' }}">
                @if($user->must_change_password)
                    <x-ui.alert tone="warning" :band="$isFlush">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                            <span>{{ __('finance_controls.password_required') }}</span>
                            <a
                                href="{{ route('profile.security').'#security-password' }}"
                                data-account-top-level="true"
                                class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold tw:text-warning-container-foreground tw:underline"
                            >
                                <span>{{ __('profile.manage_security') }}</span>
                                <x-ui.icon name="arrow-up-right" size="xs" />
                            </a>
                        </div>
                    </x-ui.alert>
                @endif

                @if(($recentFailedSignInsCount ?? 0) > 0)
                    <x-ui.alert tone="warning" :band="$isFlush">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                            <span>{{ __('profile.failed_sign_ins_notice', ['count' => $recentFailedSignInsCount]) }}</span>
                            <a
                                href="{{ route('profile.security').'#security-activity' }}"
                                data-account-top-level="true"
                                class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold tw:text-warning-container-foreground tw:underline"
                            >
                                <span>{{ __('profile.review_security_activity') }}</span>
                                <x-ui.icon name="arrow-up-right" size="xs" />
                            </a>
                        </div>
                    </x-ui.alert>
                @endif
            </div>
        @endif

        {{-- Compact Identity Header Band --}}
        <header class="{{ $isFlush ? 'ui-profile-identity' : 'ui-profile-identity tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-4 tw:border-b tw:border-outline-variant tw:pb-4' }}">
            <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-3.5">
                @if($user->hasAvatar())
                    <button
                        type="button"
                        data-profile-identity-avatar-trigger
                        aria-label="{{ __('profile.avatar_view_enlarged') }}"
                        data-ui-tooltip="{{ __('profile.avatar_view_enlarged') }}"
                        class="ui-avatar-identity-trigger ui-focus-ring"
                    >
                        <x-ui.avatar
                            :name="$user->name"
                            :src="$user->avatarUrlForSelf()"
                            size="xl"
                            data-profile-identity-avatar
                        />
                    </button>
                @else
                    <x-ui.avatar
                        :name="$user->name"
                        :src="$user->avatarUrlForSelf()"
                        size="xl"
                        data-profile-identity-avatar
                    />
                @endif
                <div class="tw:min-w-0">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                        <h1 class="tw:m-0 tw:text-ui-lg tw:font-semibold tw:leading-tight tw:text-on-surface">{{ __('navigation.profile') }}</h1>
                        @if($user->isAuthenticationEligible())
                            <x-ui.status-chip tone="success" size="sm">
                                <x-ui.icon name="circle-check" size="xs" />
                                {{ __('profile.status_active') }}
                            </x-ui.status-chip>
                        @endif
                    </div>
                    <div class="tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-0.5 tw:text-ui-sm">
                        <span class="tw:font-semibold tw:text-on-surface" data-ui-user-display-name>{{ $user->name }}</span>
                        <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                        <span class="tw:text-on-surface-variant">{{ __('navigation.roles.'.$user->role) }}</span>
                        @if($activePortalLabel)
                            <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-primary">{{ $activePortalLabel }}</span>
                        @endif
                    </div>
                    <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.description') }}</p>
                </div>
            </div>

            @if($user->isSupplier() && ($supplierProfileLinks !== [] || ($isDualScopeSupplier ?? false)))
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    @if(($isDualScopeSupplier ?? false) && ($otherSupplierScope ?? null))
                        <form
                            action="{{ route('supplier-context.store') }}"
                            method="POST"
                            target="_top"
                            data-portal-switch-form
                            data-track-unsaved="false"
                            class="tw:m-0"
                        >
                            @csrf
                            <input type="hidden" name="context" value="{{ $otherSupplierScope }}">
                            <x-ui.button type="submit" variant="outline" size="sm">
                                <x-slot:leading><x-ui.icon name="arrow-left-right" size="xs" /></x-slot:leading>
                                {{ __('navigation.switch_to_portal', ['portal' => $otherPortalLabel]) }}
                            </x-ui.button>
                        </form>
                    @endif
                    @foreach($supplierProfileLinks as $profileLink)
                        <x-ui.button :href="$profileLink['url']" variant="outline" size="sm">
                            <x-slot:leading><x-ui.icon name="building-2" size="xs" /></x-slot:leading>
                            {{ $profileLink['label'] }}
                        </x-ui.button>
                    @endforeach
                </div>
            @endif
        </header>

        {{-- Section 1: Account Information (2-Column Key-Value Grid + Security Readiness Strip) --}}
        <section
            aria-labelledby="profile-account-title"
            class="{{ $isFlush ? 'ui-profile-section' : 'tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-5' }}"
        >
            <div class="{{ $isFlush ? 'ui-profile-section__head' : 'tw:mb-4 tw:border-b tw:border-outline-variant tw:pb-3' }}">
                <h2 id="profile-account-title" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">{{ __('profile.account_information') }}</h2>
                <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.account_help') }}</p>
            </div>

            <div class="{{ $isFlush ? 'ui-profile-kv-grid' : 'tw:grid tw:gap-6 tw:md:grid-cols-2' }}">
                {{-- Column 1: Identity & Access --}}
                <div class="{{ $isFlush ? 'ui-profile-kv-group' : 'tw:grid tw:gap-4 tw:content-start tw:min-w-0' }}">
                    <h3 class="{{ $isFlush ? 'ui-profile-kv-group__title' : 'tw:m-0 tw:text-ui-xs tw:font-bold tw:uppercase tw:tracking-wider tw:text-on-surface-variant' }}">
                        {{ __('profile.section_identity_access') }}
                    </h3>

                    <dl class="{{ $isFlush ? 'ui-profile-kv-list' : 'tw:m-0 tw:grid tw:gap-3.5' }}">
                        <div class="tw:min-w-0">
                            <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.login_email') }}</dt>
                            <dd class="tw:m-0 tw:mt-1">
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                    <span class="tw:break-all tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $user->email }}</span>
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:rounded-ui-xs tw:border tw:border-outline-variant tw:bg-surface-low tw:px-1.5 tw:py-0.5 tw:text-[11px] tw:font-semibold tw:text-on-surface-variant">
                                        <x-ui.icon name="lock" size="xs" />
                                        <span>{{ __('profile.email_fixed_badge') }}</span>
                                    </span>
                                    <button
                                        type="button"
                                        data-copy-email-btn
                                        data-copy-email-value="{{ $user->email }}"
                                        data-copy-success-msg="{{ __('profile.email_copied') }}"
                                        data-copy-error-msg="{{ __('profile.email_copy_failed') }}"
                                        data-ui-tooltip="{{ __('profile.copy_email') }}"
                                        aria-label="{{ __('profile.copy_email') }}"
                                        class="ui-profile-copy-btn ui-focus-ring tw:inline-flex tw:h-7 tw:w-7 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface"
                                    >
                                        <span data-copy-icon-default class="tw:inline-flex"><x-ui.icon name="copy" size="xs" /></span>
                                        <span data-copy-icon-done class="tw:hidden tw:text-success"><x-ui.icon name="check" size="xs" /></span>
                                    </button>
                                </div>
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant tw:text-pretty">{{ __('profile.email_help') }}</p>
                                @error('email')
                                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                                @enderror
                            </dd>
                        </div>

                        <div class="tw:min-w-0">
                            <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.role') }}</dt>
                            <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:text-on-surface">{{ __('navigation.roles.'.$user->role) }}</dd>
                        </div>

                        @unless($user->isSupplier())
                            @if($employee)
                                <div class="tw:min-w-0">
                                    <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.employee_record') }}</dt>
                                    <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ $employee->name }}
                                        @if($employee->npk)
                                            <span class="ui-tabular-nums tw:ms-1 tw:text-ui-xs tw:font-normal tw:text-on-surface-variant">({{ $employee->npk }})</span>
                                        @endif
                                    </dd>
                                </div>
                                <div class="tw:min-w-0">
                                    <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.department') }}</dt>
                                    <dd class="tw:m-0 tw:mt-0.5 tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:text-ui-sm tw:text-on-surface">
                                        <span>{{ $employee->departmentRef?->name ?: ($employee->department ?: '-') }}</span>
                                        @foreach($headedDepartments as $deptName)
                                            <x-ui.status-chip tone="info" size="sm">{{ __('profile.department_head') }}: {{ $deptName }}</x-ui.status-chip>
                                        @endforeach
                                        @if($deptHeadApprovalsUrl ?? null)
                                            <a href="{{ $deptHeadApprovalsUrl }}" class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:underline">
                                                <span>{{ __('profile.open_approvals') }}</span>
                                                <x-ui.icon name="arrow-up-right" size="xs" />
                                            </a>
                                        @endif
                                    </dd>
                                </div>
                            @else
                                <div class="tw:min-w-0">
                                    <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.employee_record') }}</dt>
                                    <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.employee_not_linked') }}</dd>
                                </div>
                            @endif
                        @endunless

                        @if($user->isSupplier())
                            <div class="tw:min-w-0">
                                <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.portal_access') }}</dt>
                                <dd class="tw:m-0 tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:text-ui-sm">
                                    @forelse($supplierScopes as $scope)
                                        <x-ui.status-chip :tone="$activeSupplierScope === $scope ? 'info' : 'neutral'" size="sm">
                                            {{ __('profile.scope_'.$scope) }}
                                        </x-ui.status-chip>
                                    @empty
                                        <span class="tw:text-on-surface-variant">{{ __('profile.no_portal_access') }}</span>
                                    @endforelse
                                </dd>
                            </div>

                            @if($supplierSummary ?? null)
                                <div class="tw:min-w-0 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3">
                                    <dt class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">
                                        <span>{{ __('profile.supplier_profiles') }}</span>
                                        @if(($pendingSupplierChangeRequestsCount ?? 0) > 0)
                                            @if($primarySupplierProfileUrl)
                                                <a href="{{ $primarySupplierProfileUrl }}" class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:rounded-ui-xs tw:bg-warning-container tw:px-1.5 tw:py-0.5 tw:text-[11px] tw:font-semibold tw:text-warning-container-foreground tw:no-underline">
                                                    <span>{{ __('profile.pending_change_requests', ['count' => $pendingSupplierChangeRequestsCount]) }}</span>
                                                    <x-ui.icon name="arrow-up-right" size="xs" />
                                                </a>
                                            @else
                                                <x-ui.status-chip tone="warning" size="sm">
                                                    {{ __('profile.pending_change_requests', ['count' => $pendingSupplierChangeRequestsCount]) }}
                                                </x-ui.status-chip>
                                            @endif
                                        @endif
                                    </dt>
                                    <dd class="tw:m-0 tw:mt-1.5 tw:grid tw:gap-1 tw:text-ui-xs">
                                        @if($supplierDisplayName)
                                            <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $supplierDisplayName }}</div>
                                        @endif
                                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-0.5 tw:text-on-surface-variant">
                                            @if($supplierCategory)
                                                <span>{{ __('profile.supplier_category') }}: <strong class="tw:font-semibold tw:text-on-surface">{{ $supplierCategory }}</strong></span>
                                            @endif
                                            @if($supplierSummary->is_pkp !== null)
                                                <span>{{ __('profile.supplier_tax_status') }}: <strong class="tw:font-semibold tw:text-on-surface">{{ $supplierSummary->is_pkp ? __('profile.tax_pkp') : __('profile.tax_non_pkp') }}</strong></span>
                                            @endif
                                        </div>
                                        @if($supplierSummary->pic_name || $supplierSummary->pic_email)
                                            <div class="tw:text-on-surface-variant tw:break-all">
                                                {{ __('profile.supplier_pic') }}:
                                                <strong class="tw:font-semibold tw:text-on-surface">{{ $supplierSummary->pic_name ?: '-' }}</strong>
                                                @if($supplierSummary->pic_email)
                                                    <span>({{ $supplierSummary->pic_email }})</span>
                                                @endif
                                            </div>
                                        @endif
                                        <p class="tw:m-0 tw:mt-1 tw:text-on-surface-variant">{{ __('profile.supplier_profiles_help') }}</p>
                                    </dd>
                                </div>
                            @elseif($supplierProfileLinks !== [])
                                <div class="tw:min-w-0">
                                    <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.supplier_profiles') }}</dt>
                                    <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('profile.supplier_profiles_help') }}</dd>
                                </div>
                            @endif
                        @endif
                    </dl>
                </div>

                {{-- Column 2: Account Activity & Preferences --}}
                <div class="{{ $isFlush ? 'ui-profile-kv-group' : 'tw:grid tw:gap-4 tw:content-start tw:min-w-0' }}">
                    <h3 class="{{ $isFlush ? 'ui-profile-kv-group__title' : 'tw:m-0 tw:text-ui-xs tw:font-bold tw:uppercase tw:tracking-wider tw:text-on-surface-variant' }}">
                        {{ __('profile.section_account_activity') }}
                    </h3>

                    <dl class="{{ $isFlush ? 'ui-profile-kv-list' : 'tw:m-0 tw:grid tw:gap-3.5' }}">
                        <div class="tw:min-w-0">
                            <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.created_at') }}</dt>
                            <dd class="tw:m-0 tw:mt-0.5">
                                <span
                                    class="ui-tabular-nums tw:text-ui-sm tw:text-on-surface"
                                    @if($user->created_at) data-ui-tooltip="{{ $createdAtFormatted }} ({{ $prefTimezone }})" @endif
                                >{{ $createdAtFormatted }}</span>
                                @if($createdAtRelative)
                                    <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $createdAtRelative }}</div>
                                @endif
                            </dd>
                        </div>

                        <div class="tw:min-w-0">
                            <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.last_sign_in') }}</dt>
                            <dd class="tw:m-0 tw:mt-0.5">
                                @if($lastSignInFormatted)
                                    <span
                                        class="ui-tabular-nums tw:text-ui-sm tw:text-on-surface"
                                        data-ui-tooltip="{{ $lastSignInFormatted }} ({{ $prefTimezone }})"
                                    >{{ $lastSignInFormatted }}</span>
                                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-1.5 tw:text-ui-xs tw:text-on-surface-variant">
                                        @if($lastSignInRelative)
                                            <span>{{ $lastSignInRelative }}</span>
                                        @endif
                                        @if(($lastSignInDeviceLabel ?? null) || ($lastSignInIp ?? null))
                                            @if($lastSignInRelative)<span aria-hidden="true">&middot;</span>@endif
                                            @if($lastSignInDeviceLabel ?? null)
                                                <span>{{ $lastSignInDeviceLabel }}</span>
                                            @endif
                                            @if($lastSignInIp ?? null)
                                                <span class="ui-tabular-nums">({{ $lastSignInIp }})</span>
                                            @endif
                                        @endif
                                    </div>
                                @else
                                    <span class="tw:text-ui-sm tw:text-on-surface-variant">{{ __('profile.never_signed_in') }}</span>
                                @endif
                            </dd>
                        </div>

                        @if($twoFactorConfirmedFormatted)
                            <div class="tw:min-w-0">
                                <dt class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('profile.two_factor_activated_at') }}</dt>
                                <dd class="ui-tabular-nums tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:text-on-surface">{{ $twoFactorConfirmedFormatted }}</dd>
                            </div>
                        @endif

                        {{-- F-03: Active Workspace Preferences Quick Glance --}}
                        <div class="tw:min-w-0 tw:border-t tw:border-outline-variant tw:pt-3">
                            <dt class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">
                                <span class="tw:inline-flex tw:items-center tw:gap-1.5">
                                    <x-ui.icon name="globe" size="xs" />
                                    <span>{{ __('profile.workspace_preferences') }}</span>
                                </span>
                                <a href="{{ route('profile.customization').'#language-region' }}" class="ui-focus-ring tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:underline">
                                    {{ __('profile.customize_preferences') }}
                                </a>
                            </dt>
                            <dd class="tw:m-0 tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-0.5 tw:text-ui-xs tw:text-on-surface">
                                <span>{{ $prefLocaleLabel }}</span>
                                <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                                <span class="ui-tabular-nums">{{ $prefTimezone }}</span>
                                <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                                <span>{{ $prefDensityLabel }}</span>
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>

            {{-- F-06: Security Readiness 3-Indicator Strip + Actionable 2FA --}}
            <div
                aria-label="{{ __('profile.security_readiness') }}"
                class="{{ $isFlush ? 'ui-profile-readiness' : 'tw:mt-5 tw:grid tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-4 tw:md:grid-cols-3' }}"
            >
                {{-- 1. Password Status --}}
                <div class="{{ $isFlush ? ($user->must_change_password ? 'ui-profile-readiness__item ui-profile-readiness__item--warn' : 'ui-profile-readiness__item') : ($user->must_change_password ? 'tw:flex tw:flex-col tw:justify-between tw:gap-2 tw:rounded-ui-md tw:border tw:border-warning tw:bg-warning-container tw:p-3 tw:text-warning-container-foreground' : 'tw:flex tw:flex-col tw:justify-between tw:gap-2 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3') }}">
                    <div class="tw:grid tw:gap-1">
                        <div class="tw:flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold {{ $user->must_change_password ? 'tw:text-warning-container-foreground' : 'tw:text-on-surface-variant' }}">
                            <x-ui.icon name="key-round" size="xs" />
                            <span>{{ __('profile.password_status') }}</span>
                        </div>
                        <div class="tw:text-ui-sm tw:font-semibold">
                            {{ $user->must_change_password ? __('profile.password_action_needed') : __('profile.password_ok') }}
                        </div>
                    </div>
                    <div>
                        <a
                            href="{{ route('profile.security').'#security-password' }}"
                            data-account-top-level="true"
                            data-ui-tooltip="{{ __('navigation.account_nav.opens_full_page') }}"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold {{ $user->must_change_password ? 'tw:text-warning-container-foreground tw:underline' : 'tw:text-primary tw:hover:underline' }}"
                        >
                            <span>{{ __('profile.manage_security') }}</span>
                            <x-ui.icon name="arrow-up-right" size="xs" />
                        </a>
                    </div>
                </div>

                {{-- 2. Two-Factor Authentication --}}
                <div class="{{ $isFlush ? (! $twoFactorEnabled || $lowRecoveryCodes ? 'ui-profile-readiness__item ui-profile-readiness__item--warn' : 'ui-profile-readiness__item') : (! $twoFactorEnabled || $lowRecoveryCodes ? 'tw:flex tw:flex-col tw:justify-between tw:gap-2 tw:rounded-ui-md tw:border tw:border-warning tw:bg-warning-container tw:p-3 tw:text-warning-container-foreground' : 'tw:flex tw:flex-col tw:justify-between tw:gap-2 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3') }}">
                    <div class="tw:grid tw:gap-1">
                        <div class="tw:flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold {{ ! $twoFactorEnabled || $lowRecoveryCodes ? 'tw:text-warning-container-foreground' : 'tw:text-on-surface-variant' }}">
                            <x-ui.icon :name="$twoFactorEnabled ? 'shield-check' : 'shield-alert'" size="xs" />
                            <span>{{ __('security.two_factor') }}</span>
                        </div>
                        <div class="tw:text-ui-sm tw:font-semibold">
                            {{ $twoFactorEnabled ? __('security.two_factor_enabled') : __('security.not_enabled') }}
                        </div>
                        @if($lowRecoveryCodes)
                            <div class="ui-tabular-nums tw:text-ui-xs">
                                {{ __('profile.recovery_codes_low', ['count' => $recoveryCodesRemaining]) }}
                            </div>
                        @elseif(! $twoFactorEnabled)
                            <div class="tw:text-ui-xs">{{ __('security.add_code') }}</div>
                        @endif
                    </div>
                    <div>
                        <x-ui.button
                            :href="route('profile.security').'#security-two-factor-title'"
                            variant="outline"
                            size="sm"
                            data-account-top-level="true"
                            :data-ui-tooltip="__('navigation.account_nav.opens_full_page')"
                        >
                            <x-slot:leading><x-ui.icon name="shield" size="xs" /></x-slot:leading>
                            <span>{{ __('profile.manage_security') }}</span>
                            <x-slot:trailing><x-ui.icon name="arrow-up-right" size="xs" /></x-slot:trailing>
                        </x-ui.button>
                    </div>
                </div>

                {{-- 3. Signed-in Devices --}}
                <div class="{{ $isFlush ? 'ui-profile-readiness__item' : 'tw:flex tw:flex-col tw:justify-between tw:gap-2 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3' }}">
                    <div class="tw:grid tw:gap-1">
                        <div class="tw:flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">
                            <x-ui.icon name="monitor-smartphone" size="xs" />
                            <span>{{ __('profile.signed_in_devices') }}</span>
                        </div>
                        <div class="ui-tabular-nums tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            @if(($maxConcurrentSessions ?? 0) > 0)
                                {{ __('profile.signed_in_devices_capped', ['count' => $activeSessionsCount ?? 0, 'max' => $maxConcurrentSessions]) }}
                            @else
                                {{ __('profile.signed_in_devices_count', ['count' => $activeSessionsCount ?? 0]) }}
                            @endif
                        </div>
                    </div>
                    <div>
                        <a
                            href="{{ route('profile.security') }}"
                            data-account-top-level="true"
                            data-ui-tooltip="{{ __('navigation.account_nav.opens_full_page') }}"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:underline"
                        >
                            <span>{{ __('profile.review_devices') }}</span>
                            <x-ui.icon name="arrow-up-right" size="xs" />
                        </a>
                    </div>
                </div>
            </div>
        </section>

        {{-- Section 2: Profile Photo (Jalur 2) --}}
        <div class="{{ $isFlush ? 'ui-profile-section' : 'tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-5' }}">
            @include('profile.partials.update-profile-avatar-form')
        </div>

        {{-- Section 3: Display Name --}}
        <div class="{{ $isFlush ? 'ui-profile-section' : 'tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-5' }}">
            @include('profile.partials.update-profile-information-form')
        </div>
    </div>
</x-account.shell>
@endsection

@push('scripts')
<script>
(() => {
    const destination = @js(route('profile.security').'#active-sessions');
    const forwardActiveSessions = () => {
        if (window.location.hash !== '#active-sessions') {
            return;
        }
        try {
            if (window.self !== window.top) {
                if (
                    window.parent?.location?.origin === window.location.origin
                    && typeof window.parent?.AdasiWorkspaceShell?.breakoutToTop === 'function'
                ) {
                    window.parent.AdasiWorkspaceShell.breakoutToTop(destination);
                    return;
                }
                window.top.location.replace(destination);
                return;
            }
        } catch {
            // Fall back to current window replace when top access is restricted.
        }
        window.location.replace(destination);
    };

    window.addEventListener('hashchange', forwardActiveSessions);
    forwardActiveSessions();

    const computeInitials = (name) => String(name || '')
        .trim()
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('') || '?';

    // Live initials preview while typing Display Name (when no photo is set)
    window.addEventListener('adasi:profile-name-preview', (event) => {
        const nextName = String(event?.detail?.name || '').trim();
        if (!nextName) return;
        document.querySelectorAll('[data-profile-identity-avatar] [data-ui-avatar-initials]').forEach((node) => {
            node.textContent = computeInitials(nextName);
        });
    });

    // 1-click Copy Login Email with fallback + toast feedback
    document.querySelectorAll('[data-copy-email-btn]').forEach((button) => {
        let resetTimer = null;
        const defaultIcon = button.querySelector('[data-copy-icon-default]');
        const doneIcon = button.querySelector('[data-copy-icon-done]');

        const showDone = () => {
            if (defaultIcon && doneIcon) {
                defaultIcon.classList.add('tw:hidden');
                doneIcon.classList.remove('tw:hidden');
                doneIcon.classList.add('tw:inline-flex');
            }
            window.clearTimeout(resetTimer);
            resetTimer = window.setTimeout(() => {
                if (defaultIcon && doneIcon) {
                    doneIcon.classList.add('tw:hidden');
                    doneIcon.classList.remove('tw:inline-flex');
                    defaultIcon.classList.remove('tw:hidden');
                }
            }, 1800);
        };

        button.addEventListener('click', async () => {
            const value = button.getAttribute('data-copy-email-value') || '';
            const okMsg = button.getAttribute('data-copy-success-msg') || '';
            const failMsg = button.getAttribute('data-copy-error-msg') || '';
            let copied = false;

            if (value && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                try {
                    await navigator.clipboard.writeText(value);
                    copied = true;
                } catch {}
            }
            if (!copied && value) {
                try {
                    const helper = document.createElement('textarea');
                    helper.value = value;
                    helper.setAttribute('readonly', '');
                    helper.style.position = 'fixed';
                    helper.style.opacity = '0';
                    document.body.appendChild(helper);
                    helper.select();
                    copied = document.execCommand('copy');
                    helper.remove();
                } catch {}
            }

            if (copied) {
                showDone();
                window.AdasiToast?.success?.(okMsg);
            } else {
                window.AdasiToast?.error?.(failMsg);
            }
        });
    });

    @if(session('status') === 'profile-updated')
    const updatedName = @js($user->name);
    try {
        window.parent?.AdasiWorkspaceShell?.syncUserDisplayName?.(updatedName);
    } catch {}
    document.querySelectorAll('[data-ui-user-display-name]').forEach((node) => {
        node.textContent = updatedName;
        if (node.hasAttribute('data-ui-tooltip')) node.setAttribute('data-ui-tooltip', updatedName);
    });
    document.querySelectorAll('.topbar-user-chip [data-ui-user-chip-name], .sidebar-mobile-user-name').forEach((node) => {
        node.textContent = updatedName;
    });
    document.querySelectorAll('[data-ui-self-avatar-chip] [data-ui-avatar-initials], [data-ui-self-avatar] [data-ui-avatar-initials]').forEach((node) => {
        node.textContent = computeInitials(updatedName);
    });
    @endif

    @if(in_array(session('status'), ['avatar-updated', 'avatar-removed'], true))
    const syncedAvatarUrl = @js($user->avatarUrlForSelf());
    const syncedUserName = @js($user->name);
    try {
        window.parent?.AdasiWorkspaceShell?.syncUserAvatar?.(syncedAvatarUrl, syncedUserName);
    } catch {}
    try {
        window.AdasiWorkspaceShell?.syncUserAvatar?.(syncedAvatarUrl, syncedUserName);
    } catch {}
    @endif
})();
</script>
@endpush

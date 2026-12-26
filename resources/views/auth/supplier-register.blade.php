@extends('layouts.auth')

@section('title', __('registration.title'))

@php
    $currentBank = old('bank_name', '');
    $allStandardBanks = \App\Support\BankList::all();
    $isStandardBank = in_array(strtoupper(trim($currentBank)), array_map('strtoupper', array_map('trim', $allStandardBanks)), true);
    $initialBankSelect = $currentBank === '' ? '' : ($isStandardBank ? $currentBank : 'OTHER');
    $initialOtherBankName = $isStandardBank ? '' : $currentBank;

    $bankOptions = \App\Support\BankList::options($isStandardBank ? $currentBank : null);
    $bankOptions[] = [
        'value' => 'OTHER',
        'label' => __('registration.bank_other'),
        'sublabel' => __('registration.bank_other_help'),
        'badge' => __('registration.manual_entry'),
        'badgeTone' => 'neutral',
        'searchKeywords' => 'lainnya other asing luar negeri manual',
    ];

    $wizardMessages = [
        'common.fields.optional' => __('common.fields.optional'),
        'common.upload.required' => __('common.upload.required'),
        'registration.js.account_required' => __('registration.js.account_required'),
        'registration.js.address_required' => __('registration.js.address_required'),
        'registration.js.bank_required' => __('registration.js.bank_required'),
        'registration.js.before_move' => __('registration.js.before_move'),
        'registration.js.company_required' => __('registration.js.company_required'),
        'registration.js.complete_identity' => __('registration.js.complete_identity'),
        'registration.js.complete_step' => __('registration.js.complete_step'),
        'registration.js.declaration_required' => __('registration.js.declaration_required'),
        'registration.js.documents_missing' => __('registration.js.documents_missing'),
        'registration.js.draft_deleted' => __('registration.js.draft_deleted'),
        'registration.js.draft_restored' => __('registration.js.draft_restored'),
        'registration.js.email_invalid' => __('registration.js.email_invalid'),
        'registration.js.email_required' => __('registration.js.email_required'),
        'registration.js.holder_required' => __('registration.js.holder_required'),
        'registration.js.nib_digits' => __('registration.js.nib_digits'),
        'registration.js.nib_required' => __('registration.js.nib_required'),
        'registration.js.not_attached' => __('registration.js.not_attached'),
        'registration.js.npwp_digits' => __('registration.js.npwp_digits'),
        'registration.js.npwp_required' => __('registration.js.npwp_required'),
        'registration.js.password_confirm_invalid' => __('registration.js.password_confirm_invalid'),
        'registration.js.password_confirm_required' => __('registration.js.password_confirm_required'),
        'registration.js.password_content' => __('registration.js.password_content'),
        'registration.js.password_min' => __('registration.js.password_min'),
        'registration.js.password_required' => __('registration.js.password_required'),
        'registration.js.phone_required' => __('registration.js.phone_required'),
        'registration.js.pic_email_invalid' => __('registration.js.pic_email_invalid'),
        'registration.js.pic_email_required' => __('registration.js.pic_email_required'),
        'registration.js.pic_phone_required' => __('registration.js.pic_phone_required'),
        'registration.js.pic_required' => __('registration.js.pic_required'),
        'registration.js.questionnaire_first' => __('registration.js.questionnaire_first'),
        'registration.js.ready' => __('registration.js.ready'),
        'registration.js.required_continue' => __('registration.js.required_continue'),
        'registration.js.step1_first' => __('registration.js.step1_first'),
        'registration.js.step2_first' => __('registration.js.step2_first'),
        'registration.js.step3_first' => __('registration.js.step3_first'),
        'registration.questionnaire.answer_required' => __('registration.questionnaire.answer_required'),
        'registration.questionnaire.required' => __('registration.questionnaire.required'),
        'registration.required_documents_help' => __('registration.required_documents_help', ['count' => ':count']),
    ];

    $totalSteps = 5;
    $questionnaireKeys = \App\Support\SupplierComplianceQuestionnaire::keys();
    $questionnaireAnswers = \App\Support\SupplierComplianceQuestionnaire::normalize(old('questionnaire', []));

    // Field => wizard step, used to open the earliest step that has a server-side error.
    $fieldSteps = [
        'questionnaire' => 2,
        'nib' => 3, 'npwp' => 3, 'pic_name' => 3, 'pic_email' => 3, 'pic_phone' => 3,
        'bank_name' => 3, 'bank_select' => 3, 'other_bank_name' => 3, 'account_number' => 3, 'account_holder_name' => 3,
        'nib_file' => 4, 'npwp_file' => 4, 'sknr_file' => 4, 'sppkp_file' => 4, 'skd_file' => 4, 'company_profile_file' => 4,
        'cf-turnstile-response' => 5,
    ];
    $errorSteps = collect($errors->keys())
        ->map(fn ($key) => $fieldSteps[\Illuminate\Support\Str::before($key, '.')] ?? 1)
        ->unique()->sort()->values()->all();
    $initialStep = $errorSteps[0] ?? 1;

    $stepper = [
        1 => ['title' => __('registration.stepper.account'), 'help' => __('registration.step1_help'), 'icon' => 'key'],
        2 => ['title' => __('registration.stepper.questionnaire'), 'help' => __('registration.stepper.questionnaire_help'), 'icon' => 'clipboard-check'],
        3 => ['title' => __('registration.stepper.legal'), 'help' => __('registration.step2_help'), 'icon' => 'file-badge'],
        4 => ['title' => __('registration.stepper.documents'), 'help' => __('registration.step3_help'), 'icon' => 'file-text'],
        5 => ['title' => __('registration.stepper.review'), 'help' => __('registration.step4_help'), 'icon' => 'shield-check'],
    ];
@endphp

@section('shell-attributes')
    x-data="supplierRegistrationWizard"
    data-alpine-config-id="adasi-registration-wizard-config"
@endsection

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     LEFT PANEL: ACTIVE ONBOARDING COMPANION (Desktop Sticky)
     â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
@section('brand-panel')
<aside class="auth-brand-panel registration-guide-panel tw:relative tw:flex tw:flex-col tw:justify-between tw:overflow-y-auto tw:border-e tw:border-outline-variant tw:text-on-surface tw:p-8 tw:lg:p-10 tw:xl:p-12 tw:sticky tw:top-0 tw:h-screen tw:z-10" aria-label="{{ __('registration.guide') }}">
    {{-- Brand & Header Section --}}
    <div>
        <div class="tw:flex tw:items-center tw:gap-3">
            <picture class="tw:contents">
                <source srcset="{{ asset('assets/images/logo-adasi-sm.webp') }}" type="image/webp">
                <img src="{{ asset('assets/images/logo-adasi-sm.png') }}" alt="{{ __('common.review.logo') }}" width="39" height="36" decoding="async" class="tw:h-9 tw:w-auto tw:shrink-0" draggable="false">
            </picture>
            <div>
                <div class="tw:text-ui-xs tw:font-bold tw:tracking-wider tw:text-on-surface tw:uppercase">PT Astra Daido Steel Indonesia</div>
                <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('registration.portal') }}</div>
            </div>
        </div>

        <div class="tw:mt-8">
            <span class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-primary">
                <x-ui.icon name="shield-check" size="xs" />
                <span>{{ __('registration.official') }}</span>
            </span>
            <h1 class="tw:m-0 tw:text-ui-xl tw:xl:text-ui-2xl tw:font-bold tw:text-on-surface tw:mt-2 tw:leading-tight tw:text-balance">
                {{ __('registration.join') }}
            </h1>
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:mt-2 tw:leading-relaxed tw:max-w-md tw:text-pretty">
                {{ __('registration.join_help') }}
            </p>
        </div>

        {{-- Vertical Stepper Tracker --}}
        <nav class="tw:mt-8" aria-label="{{ __('registration.steps') }}">
            <ol class="tw:m-0 tw:list-none tw:p-0">
                @foreach ($stepper as $number => $item)
                    <li class="tw:flex tw:gap-3.5">
                        <div class="tw:flex tw:flex-col tw:items-center tw:shrink-0">
                            <button
                                type="button"
                                class="ui-focus-ring tw:flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-full tw:border tw:text-ui-xs tw:font-bold tw:transition-colors"
                                :class="stepMarkerClass({{ $number }})"
                                @click="goToStep({{ $number }})"
                                :aria-current="stepAriaCurrent({{ $number }})"
                                aria-label="{{ __('registration.step') }} {{ $number }}: {{ $item['title'] }}"
                            >
                                <template x-if="hasStepError({{ $number }})">
                                    <x-ui.icon name="circle-alert" size="xs" />
                                </template>
                                <template x-if="isStepComplete({{ $number }})">
                                    <x-ui.icon name="check" size="xs" />
                                </template>
                                <template x-if="isStepUpcomingOrCurrent({{ $number }})">
                                    <span class="tw:tabular-nums">{{ $number }}</span>
                                </template>
                            </button>
                            @unless ($loop->last)
                                <span class="tw:my-1 tw:w-px tw:flex-1 tw:min-h-6" :class="stepLineClass({{ $number }})" aria-hidden="true"></span>
                            @endunless
                        </div>
                        <div class="tw:pt-1.5 tw:pb-4 tw:min-w-0">
                            <div class="tw:text-ui-xs tw:font-semibold" :class="stepLabelClass({{ $number }})">
                                {{ $item['title'] }}
                            </div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5 tw:text-pretty">{{ $item['help'] }}</div>
                            <div x-show="hasStepError({{ $number }})" x-cloak class="tw:mt-1 tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-error">
                                <x-ui.icon name="circle-alert" size="xs" />
                                <span>{{ __('registration.stepper.has_errors') }}</span>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        </nav>
    </div>

    {{-- Contextual Guidance Card (Dynamically updates per step) --}}
    <div class="tw:my-6">
        <div class="tw:p-4 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface">
            {{-- Step 1 Tip --}}
            <div x-show="isStep1" x-cloak>
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:text-ui-xs tw:font-bold">
                    <x-ui.icon name="info" size="xs" />
                    <span>{{ __('registration.guide_credentials') }}</span>
                </div>
                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0 tw:leading-relaxed tw:text-pretty">
                    {{ __('registration.guide_email') }}
                </p>
            </div>

            {{-- Step 2 Tip --}}
            <div x-show="isStep2" x-cloak>
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:text-ui-xs tw:font-bold">
                    <x-ui.icon name="clipboard-check" size="xs" />
                    <span>{{ __('registration.questionnaire.title') }}</span>
                </div>
                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0 tw:leading-relaxed tw:text-pretty">
                    {{ __('registration.questionnaire.help') }}
                </p>
            </div>

            {{-- Step 3 Tip --}}
            <div x-show="isStep3" x-cloak>
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:text-ui-xs tw:font-bold">
                    <x-ui.icon name="credit-card" size="xs" />
                    <span>{{ __('registration.guide_bank') }}</span>
                </div>
                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0 tw:leading-relaxed tw:text-pretty">
                    {{ __('registration.guide_nib') }}
                </p>
            </div>

            {{-- Step 4 Tip --}}
            <div x-show="isStep4" x-cloak>
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:text-ui-xs tw:font-bold">
                    <x-ui.icon name="file-text" size="xs" />
                    <span>{{ __('registration.guide_documents') }}</span>
                </div>
                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0 tw:leading-relaxed tw:text-pretty">
                    {{ __('registration.guide_sknr') }}
                </p>
            </div>

            {{-- Step 5 Tip --}}
            <div x-show="isStep5" x-cloak>
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:text-ui-xs tw:font-bold">
                    <x-ui.icon name="shield-check" size="xs" />
                    <span>{{ __('registration.guide_review') }}</span>
                </div>
                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1.5 tw:mb-0 tw:leading-relaxed tw:text-pretty">
                    {{ __('registration.guide_after') }}
                </p>
            </div>
        </div>
    </div>

    {{-- Bottom Support Card --}}
    <div class="tw:pt-4 tw:border-t tw:border-outline-variant tw:text-ui-xs tw:text-on-surface-variant">
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
            <div class="tw:min-w-0">
                <div class="tw:text-ui-xs tw:font-semibold">{{ __('registration.support') }}</div>
                <div class="tw:text-on-surface tw:font-semibold tw:mt-0.5 tw:break-all">{{ config('support.supplier_email') }}</div>
                @if(config('support.supplier_whatsapp') && config('support.supplier_whatsapp_url'))
                    <a href="{{ config('support.supplier_whatsapp_url') }}" target="_blank" rel="noopener noreferrer" class="ui-focus-ring tw:mt-1 tw:inline-flex tw:items-center tw:gap-1 tw:rounded-ui-xs tw:text-on-surface-variant tw:hover:text-primary">
                        <x-ui.icon name="whatsapp" size="xs" />
                        <span>{{ __('registration.support_whatsapp') }} {{ config('support.supplier_whatsapp') }}</span>
                    </a>
                @endif
            </div>
            <a href="{{ route('login') }}" class="ui-focus-ring tw:shrink-0 tw:rounded-ui-xs tw:text-primary tw:text-ui-xs tw:font-semibold tw:hover:underline">
                {{ __('registration.portal_sign_in') }}
            </a>
        </div>
        <div class="tw:mt-3 tw:text-ui-xs">
            &copy; {{ now()->year }} PT Astra Daido Steel Indonesia. {{ __('registration.rights') }}
        </div>
    </div>
</aside>
@endsection

{{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     RIGHT PANEL: PROGRESSIVE WIZARD FORM
     â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
@section('content')
<style>
    /*
     * layouts.auth paints the shared .auth-brand-panel navy from an inline <head> style that loads
     * after the Tailwind bundle, so a utility class cannot win. The registration guide is a flat,
     * light ERP surface; two classes outrank the layout rule regardless of stylesheet order.
     */
    .auth-brand-panel.registration-guide-panel {
        background: var(--md-surface-container-low);
        color: var(--md-on-surface);
    }
    @media (min-width: 1024px) {
        .auth-shell {
            grid-template-columns: 380px 1fr !important;
        }
        .auth-brand-panel {
            overflow-y: auto !important;
            max-height: 100vh !important;
            position: sticky !important;
            top: 0 !important;
        }
        .auth-form-panel {
            padding: 2.5rem 3rem !important;
            align-items: stretch !important;
            justify-content: flex-start !important;
        }
        .auth-form-surface {
            max-width: 56rem !important;
            width: 100% !important;
            margin: 0 auto !important;
        }
    }
    @media (min-width: 1440px) {
        .auth-shell {
            grid-template-columns: 420px 1fr !important;
        }
        .auth-form-surface {
            max-width: 60rem !important;
        }
    }
    .auth-form-panel {
        align-items: stretch !important;
        justify-content: flex-start !important;
        padding: 1.5rem 1rem !important;
    }
    @media (min-width: 640px) {
        .auth-form-panel {
            padding: 2rem 1.5rem !important;
        }
    }
    .auth-form-surface { max-width: 54rem !important; width: 100% !important; margin: 0 auto !important; }
    @media (min-width: 768px) {
        .reg-tax-grid {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            grid-template-rows: auto auto auto !important;
            column-gap: 1rem !important;
            row-gap: 0.375rem !important;
            align-items: start !important;
        }
        .reg-tax-col {
            display: grid !important;
            grid-row: span 3 !important;
            grid-template-rows: subgrid !important;
            row-gap: 0.375rem !important;
        }
        .reg-tax-header-sync {
            min-height: 48px !important;
            display: flex !important;
            align-items: flex-start !important;
        }
    }
    .form-step-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
        padding: 0.25rem 0.625rem;
        border-radius: var(--md-shape-full);
        font-size: var(--ui-font-size-xs);
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        background: var(--md-primary-container);
        color: var(--md-on-primary-container);
    }
    .lang-toggle-track {
        display: inline-flex;
        align-items: center;
        gap: 0.125rem;
        padding: 0.125rem;
        border-radius: var(--ui-radius-control, var(--md-shape-sm));
        background: var(--md-surface-container);
        border: 1px solid var(--md-outline);
        box-shadow: none;
    }
    .lang-pill-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0.2rem 0.55rem;
        min-height: 1.625rem;
        min-width: 2rem;
        border-radius: var(--md-shape-xs);
        font-size: var(--ui-font-size-xs);
        font-weight: 600;
        letter-spacing: 0.05em;
        line-height: 1;
        border: 1px solid transparent;
        color: var(--md-on-surface-variant);
        background: transparent;
        cursor: pointer;
        outline: none;
        user-select: none;
        transition: background-color var(--ui-motion-fast) var(--ui-easing-standard),
                    color var(--ui-motion-fast) var(--ui-easing-standard),
                    border-color var(--ui-motion-fast) var(--ui-easing-standard);
    }
    .lang-pill-btn.is-active,
    .lang-pill-btn[aria-pressed="true"] {
        background: var(--md-surface);
        color: var(--md-primary);
        font-weight: 700;
        border-color: var(--md-outline);
        box-shadow: 0 1px 2px 0 rgba(15, 23, 42, 0.05);
        cursor: default;
    }
    .lang-pill-btn:disabled,
    .lang-pill-btn[aria-disabled="true"] {
        cursor: default;
    }
    .lang-pill-btn:not(.is-active):not(:disabled):not([aria-disabled="true"]):not([aria-pressed="true"]):hover {
        color: var(--md-on-surface);
        background: rgba(var(--md-on-surface-rgb), 0.05);
        border-color: transparent;
    }
    .lang-pill-btn:not(:disabled):not([aria-disabled="true"]):active {
        background: rgba(var(--md-on-surface-rgb), 0.08);
    }
    .lang-pill-btn:focus-visible {
        outline: 2px solid var(--md-primary);
        outline-offset: 1px;
        z-index: 1;
    }
    @media (prefers-reduced-motion: reduce) {
        .lang-pill-btn {
            transition: none !important;
            transform: none !important;
        }
        .lang-pill-btn:active {
            transform: none !important;
        }
    }
</style>

{{-- Mobile Compact Stepper (Visible only on < 1024px) --}}
<nav class="tw:lg:hidden tw:mb-5 tw:pb-4 tw:border-b tw:border-outline-variant" aria-label="{{ __('registration.steps') }}">
    <ol class="tw:m-0 tw:flex tw:list-none tw:items-center tw:gap-1.5 tw:p-0">
        @foreach ($stepper as $number => $item)
            <li class="tw:flex tw:flex-1 tw:items-center tw:gap-1.5 tw:last:flex-none">
                <button
                    type="button"
                    class="ui-focus-ring tw:flex tw:h-8 tw:w-8 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-full tw:border tw:text-ui-xs tw:font-bold tw:transition-colors"
                    :class="stepMarkerClass({{ $number }})"
                    @click="goToStep({{ $number }})"
                    :aria-current="stepAriaCurrent({{ $number }})"
                    aria-label="{{ __('registration.step') }} {{ $number }}: {{ $item['title'] }}"
                >
                    <template x-if="hasStepError({{ $number }})">
                        <x-ui.icon name="circle-alert" size="xs" />
                    </template>
                    <template x-if="isStepComplete({{ $number }})">
                        <x-ui.icon name="check" size="xs" />
                    </template>
                    <template x-if="isStepUpcomingOrCurrent({{ $number }})">
                        <span class="tw:tabular-nums">{{ $number }}</span>
                    </template>
                </button>
                @unless ($loop->last)
                    <span class="tw:h-px tw:flex-1" :class="stepLineClass({{ $number }})" aria-hidden="true"></span>
                @endunless
            </li>
        @endforeach
    </ol>
    <div class="tw:mt-2.5 tw:flex tw:items-baseline tw:justify-between tw:gap-3">
        <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:text-pretty" x-text="currentStepTitle"></span>
        <span class="tw:shrink-0 tw:text-ui-xs tw:font-semibold tw:tabular-nums tw:text-on-surface-variant">
            {{ __('registration.step') }} <span x-text="step"></span> {{ __('registration.of_total', ['total' => $totalSteps]) }}
        </span>
    </div>
</nav>

{{-- Main Form Header --}}
<header class="tw:mb-6">
    <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
        <div class="tw:flex tw:items-center tw:gap-2.5">
            <div class="form-step-badge">
                <x-ui.icon name="layers" size="xs" />
                <span>{{ __('registration.step') }} <span x-text="step"></span> / {{ $totalSteps }}</span>
            </div>
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:hidden tw:sm:inline">
                {{ __('registration.fields_marked') }} <span class="tw:text-error tw:font-bold">*</span> {{ __('registration.required_text') }}
            </span>
        </div>

        {{-- Language Switcher Toggle --}}
        <div class="lang-toggle-track tw:inline-flex tw:items-center tw:gap-0.5 tw:p-0.5 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline" role="group" aria-label="{{ __('registration.language_selector') }}">
            <button
                type="button"
                data-locale-option="id"
                @click="switchToId($event)"
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2.5 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs"
                :class="idLocaleBtnClass"
                :aria-pressed="idLocalePressed"
                :aria-disabled="idLocaleDisabled"
            >
                <span class="tw:tracking-wider">ID</span>
                <span class="tw:sr-only"> (Bahasa Indonesia)</span>
            </button>
            <button
                type="button"
                data-locale-option="en"
                @click="switchToEn($event)"
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2.5 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs"
                :class="enLocaleBtnClass"
                :aria-pressed="enLocalePressed"
                :aria-disabled="enLocaleDisabled"
            >
                <span class="tw:tracking-wider">EN</span>
                <span class="tw:sr-only"> (English)</span>
            </button>
        </div>
    </div>

    <h2 class="tw:m-0 tw:mt-2 tw:text-ui-xl tw:lg:text-ui-2xl tw:font-bold tw:tracking-tight tw:text-on-surface" x-text="currentStepHeading">
        {{ __('registration.account_profile') }}
    </h2>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant" x-text="currentStepSubheading">
        {{ __('registration.start_help') }}
    </p>
</header>

{{-- Draft Restore Banner (Visible when unsubmitted draft is detected in localStorage) --}}
<div
    x-show="showDraftBanner"
    x-cloak
    class="tw:mb-5 tw:p-3.5 tw:rounded-ui-sm tw:border tw:border-primary/30 tw:bg-primary/5 tw:flex tw:flex-col tw:sm:flex-row tw:sm:items-center tw:sm:justify-between tw:gap-3"
>
    <div class="tw:flex tw:items-start tw:gap-2.5">
        <x-ui.icon name="history" size="sm" class="tw:text-primary tw:shrink-0 tw:mt-0.5" />
        <div>
            <div class="tw:text-ui-xs tw:font-bold tw:text-on-surface">{{ __('registration.draft') }}</div>
            <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                {{ __('registration.draft_help') }}
            </div>
        </div>
    </div>
    <div class="tw:flex tw:items-center tw:gap-2 tw:shrink-0">
        <button
            type="button"
            class="ui-motion ui-focus-ring tw:px-3 tw:py-1.5 tw:rounded-ui-xs tw:bg-button-primary tw:text-button-primary-foreground tw:text-ui-xs tw:font-semibold tw:hover:bg-button-primary-hover tw:active:scale-95"
            @click="restoreDraft()"
        >
            {{ __('registration.restore') }}
        </button>
        <button
            type="button"
            class="ui-motion ui-focus-ring tw:px-2.5 tw:py-1.5 tw:rounded-ui-xs tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:text-ui-xs tw:hover:bg-surface-container"
            @click="discardDraft()"
        >
            {{ __('registration.ignore') }}
        </button>
    </div>
</div>

{{-- Server-Side Error Alert --}}
@if ($errors->any())
    <div class="tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:p-3.5 tw:text-on-error-container tw:mb-5" role="alert" tabindex="-1" data-error-summary="supplierRegistrationForm">
        <div class="tw:flex tw:items-center tw:gap-2 tw:font-semibold tw:text-ui-sm">
            <x-ui.icon name="alert-triangle" size="sm" />
            <span>{{ __('registration.errors') }}</span>
        </div>
        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs">{{ __('registration.errors_jump_help') }}</p>
        <ul class="tw:m-0 tw:mt-2 tw:ps-5 tw:text-ui-xs tw:space-y-1">
            @foreach ($errors->messages() as $field => $messages)
                <li>
                    <button type="button" class="ui-focus-ring tw:border-0 tw:bg-transparent tw:p-0 tw:text-start tw:font-semibold tw:text-on-error-container tw:underline tw:underline-offset-2" data-error-field="{{ $field }}">
                        {{ $messages[0] }}
                    </button>
                </li>
            @endforeach
        </ul>
    </div>
@endif

{{-- Client-side General Error Toast/Notice if validation fails on step change --}}
<div
    x-show="clientStepError"
    x-cloak
    class="tw:mb-4 tw:p-3 tw:rounded-ui-sm tw:bg-error-container/80 tw:text-on-error-container tw:flex tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs"
>
    <div class="tw:flex tw:items-center tw:gap-2">
        <x-ui.icon name="alert-circle" size="sm" class="tw:text-error" />
        <span x-text="clientStepError"></span>
    </div>
    <button type="button" @click="dismissClientStepError()" class="ui-focus-ring tw:inline-flex tw:min-h-7 tw:min-w-7 tw:items-center tw:justify-center tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-on-error-container tw:hover:bg-error/15" aria-label="{{ __('common.actions.close') }}">
        <x-ui.icon name="x" size="xs" />
    </button>
</div>

<form
    id="supplierRegistrationForm"
    method="POST"
    action="{{ route('supplier.register.store') }}"
    enctype="multipart/form-data"
    @submit="handleSubmit($event)"
    @adasi:form-errors="handleServerErrors($event)"
    @adasi:reveal-field="handleRevealField($event)"
    @adasi:form-settled="handleFormSettled()"
    @adasi:form-success="clearStoredDraft()"
    data-async-submit
    data-async-inline-errors="off"
    novalidate
>
    @csrf

    {{-- Async (file-preserving) validation summary is rendered here by async-form-submit.js --}}
    <div data-async-error-summary hidden></div>

    {{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
         STEP 1: ACCOUNT CREDENTIALS & COMPANY PROFILE
         â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
    <div x-show="isStep1" x-cloak data-wizard-step="1" class="tw:space-y-5 tw:transition-opacity tw:duration-200">
        {{-- Section 1.1: Portal Account Credentials --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm tw:mb-1">
                <x-ui.icon name="key" size="sm" />
                <span>{{ __('registration.credentials') }}</span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.credentials_help') }}
            </p>

            <div class="tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                {{-- Official Company Email --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-2">
                    <label for="email" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.email') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="mail" size="sm" />
                        </div>
                        <input
                            id="email"
                            type="email"
                            name="email"
                            autocomplete="username"
                            spellcheck="false"
                            x-model="formData.email"
                            @blur="validateField('email')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="emailInputClass"
                            placeholder="{{ __('registration.email_example') }}"
                            required
                        >
                    </div>
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('registration.email_help') }}</p>
                    <p x-show="errors.email" x-text="errors.email" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('email')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Password (criteria checklist sits on its own row below so both inputs stay aligned) --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <label for="password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.password') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="lock" size="sm" />
                        </div>
                        <input
                            id="password"
                            type="password"
                            :type="passwordInputType"
                            name="password"
                            autocomplete="new-password"
                            x-model="formData.password"
                            @input="onPasswordInput()"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-11 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="passwordInputClass"
                            placeholder="{{ __('registration.password_min') }}"
                            required
                        >
                        <button
                            type="button"
                            class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-1 tw:my-auto tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container"
                            @click="togglePass()"
                            aria-pressed="false"
                            :aria-pressed="passwordTogglePressed"
                            :aria-label="passwordToggleLabel"
                        >
                            <x-ui.icon name="eye" size="sm" x-show="hidePassIcon" />
                            <x-ui.icon name="eye-off" size="sm" x-show="showPass" />
                        </button>
                    </div>

                    <p x-show="errors.password" x-text="errors.password" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('password')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Password Confirmation --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <label for="password_confirmation" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.password_confirm') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="lock" size="sm" />
                        </div>
                        <input
                            id="password_confirmation"
                            type="password"
                            :type="confirmPasswordInputType"
                            name="password_confirmation"
                            autocomplete="new-password"
                            x-model="formData.password_confirmation"
                            @input="validateField('password_confirmation')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-11 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="confirmPasswordInputClass"
                            placeholder="{{ __('registration.repeat_password') }}"
                            required
                        >
                        <button
                            type="button"
                            class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-1 tw:my-auto tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container"
                            @click="toggleConfirmPass()"
                            aria-pressed="false"
                            :aria-pressed="confirmPasswordTogglePressed"
                            :aria-label="confirmPasswordToggleLabel"
                        >
                            <x-ui.icon name="eye" size="sm" x-show="hideConfirmPassIcon" />
                            <x-ui.icon name="eye-off" size="sm" x-show="showConfirmPass" />
                        </button>
                    </div>
                    <p x-show="errors.password_confirmation" x-text="errors.password_confirmation" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                </div>

                {{-- Password criteria checklist (mirrors SupplierRegistrationRequest::registrationPasswordRule) --}}
                <ul class="tw:m-0 tw:flex tw:list-none tw:flex-wrap tw:gap-x-4 tw:gap-y-1 tw:p-0 tw:text-ui-xs tw:md:col-span-2" aria-label="{{ __('registration.password') }}">
                    @foreach ([
                        'passwordValidLength' => __('registration.password_min_short'),
                        'passwordHasMixedCase' => __('registration.password_mixed_case'),
                        'passwordHasNumber' => __('registration.password_numbers'),
                        'passwordHasSymbol' => __('registration.password_symbol'),
                    ] as $criterion => $criterionLabel)
                        <li class="tw:flex tw:items-center tw:gap-1" :class="criterionClass('{{ $criterion }}')">
                            <x-ui.icon name="check-circle" size="xs" x-show="criterionMet('{{ $criterion }}')" />
                            <x-ui.icon name="circle" size="xs" x-show="criterionMissing('{{ $criterion }}')" />
                            <span>{{ $criterionLabel }}</span>
                        </li>
                    @endforeach
                </ul>

                {{-- Rejected re-registration ownership proof (optional unless reusing a rejected email) --}}
                <details class="tw:md:col-span-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container-low tw:p-3.5" @if($errors->has('previous_password') || $errors->has('previous_access_key') || $errors->has('email')) open @endif>
                    <summary class="tw:cursor-pointer tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                        {{ __('registration.reapply_proof_heading') }}
                    </summary>
                    <p class="tw:mt-1 tw:mb-3 tw:text-ui-xs tw:text-on-surface-variant">{{ __('registration.reapply_proof_help') }}</p>
                    <div class="tw:grid tw:gap-3 tw:md:grid-cols-2">
                        <div class="tw:grid tw:content-start tw:gap-1">
                            <label for="previous_password" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ __('registration.previous_password') }}
                            </label>
                            <input
                                id="previous_password"
                                type="password"
                                name="previous_password"
                                autocomplete="current-password"
                                class="ui-motion tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface {{ $errors->has('previous_password') ? 'tw:border-error' : 'tw:border-outline-variant' }}"
                            >
                            @error('previous_password')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="tw:grid tw:content-start tw:gap-1">
                            <label for="previous_access_key" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ __('registration.previous_access_key') }}
                            </label>
                            <input
                                id="previous_access_key"
                                type="text"
                                name="previous_access_key"
                                autocomplete="off"
                                spellcheck="false"
                                class="ui-motion tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:font-mono tw:text-ui-sm tw:text-on-surface {{ $errors->has('previous_access_key') ? 'tw:border-error' : 'tw:border-outline-variant' }}"
                            >
                            @error('previous_access_key')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </details>
            </div>
        </div>

        {{-- Section 1.2: Company Profile & Identity --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm tw:mb-1">
                <x-ui.icon name="building-2" size="sm" />
                <span>{{ __('registration.legal_profile') }}</span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.legal_help') }}
            </p>

            <div class="tw:grid tw:gap-4 tw:md:grid-cols-3 tw:items-start">
                {{-- Entity Legal Form --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-1">
                    <label for="company_title_select" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.legal_form') }} <span class="tw:text-error">*</span>
                    </label>
                    <select
                        id="company_title_select"
                        x-model="formData.company_title"
                        class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                    >
                        <option value="PT">{{ __('registration.legal.pt') }}</option>
                        <option value="CV">{{ __('registration.legal.cv') }}</option>
                        <option value="UD">{{ __('registration.legal.ud') }}</option>
                        <option value="PD">{{ __('registration.legal.pd') }}</option>
                        <option value="VPD">VPD</option>
                        <option value="Firma">{{ __('registration.legal.firma') }}</option>
                        <option value="Koperasi">{{ __('registration.legal.koperasi') }}</option>
                        <option value="Yayasan">{{ __('registration.legal.yayasan') }}</option>
                        <option value="Company">{{ __('registration.legal.company') }}</option>
                        <option value="Other">{{ __('registration.legal.other') }}</option>
                    </select>
                    <input type="hidden" name="company_title" :value="formData.company_title">
                </div>

                {{-- Custom Entity Title (Shown when 'Other' selected) --}}
                <div
                    class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-2"
                    x-show="showOtherCompanyTitle"
                    x-cloak
                >
                    <label for="custom_company_title" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.special_legal_form') }} <span class="tw:text-error">*</span>
                    </label>
                    <input
                        id="custom_company_title"
                        type="text"
                        name="custom_company_title"
                        x-model="formData.custom_company_title"
                        class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                        placeholder="{{ __('registration.legal_example') }}"
                    >
                </div>

                {{-- Registered Company Name --}}
                <div class="tw:grid tw:content-start tw:gap-1.5" :class="companyNameColClass">
                    <label for="company_name" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.company') }} <span class="tw:text-error">*</span>
                    </label>
                    <input
                        id="company_name"
                        type="text"
                        name="company_name"
                        autocomplete="organization"
                        x-model="formData.company_name"
                        @blur="validateField('company_name')"
                        class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                        :class="companyNameInputClass"
                        placeholder="{{ __('registration.company_example') }}"
                        required
                    >
                    <p x-show="errors.company_name" x-text="errors.company_name" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('company_name')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Official Company Address --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-3">
                    <label for="address" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.address') }} <span class="tw:text-error">*</span>
                    </label>
                    <textarea
                        id="address"
                        name="address"
                        autocomplete="street-address"
                        rows="3"
                        x-model="formData.address"
                        @blur="validateField('address')"
                        class="ui-motion tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:p-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                        :class="addressInputClass"
                        placeholder="{{ __('registration.address_example') }}"
                        required
                    ></textarea>
                    <p x-show="errors.address" x-text="errors.address" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('address')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Company Phone / Telephone --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-2">
                    <label for="phone" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.company_phone') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="phone" size="sm" />
                        </div>
                        <input
                            id="phone"
                            type="text"
                            name="phone"
                            autocomplete="tel"
                            x-model="formData.phone"
                            @blur="validateField('phone')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="phoneInputClass"
                            placeholder="{{ __('registration.phone_example') }}"
                            required
                        >
                    </div>
                    <p x-show="errors.phone" x-text="errors.phone" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('phone')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Business Category / Sector --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-1">
                    <label for="category" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.business_sector') }}
                    </label>
                    <input
                        id="category"
                        type="text"
                        name="category"
                        x-model="formData.category"
                        class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                        placeholder="{{ __('registration.sector_example') }}"
                    >
                </div>

                {{-- PKP Status Card --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-3">
                    <label
                        class="tw:flex tw:items-center tw:gap-3 tw:p-3.5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:cursor-pointer tw:hover:bg-surface-container-high/30 tw:transition-colors"
                        for="is_pkp"
                    >
                        <input
                            type="checkbox"
                            name="is_pkp"
                            id="is_pkp"
                            value="1"
                            x-model="formData.is_pkp"
                            class="ui-check tw:mt-0 tw:w-4 tw:h-4"
                        >
                        <div>
                            <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('registration.pkp') }}
                            </span>
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                {{ __('registration.pkp_help') }}
                            </p>
                        </div>
                    </label>
                </div>
            </div>
        </div>
    </div>

    {{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
         STEP 2: LEGAL & TAX IDENTIFICATION, PIC & OFFICIAL BANK
         â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
    {{-- STEP 2: QUALITY & COMPLIANCE QUESTIONNAIRE (answers never block submission) --}}
    <div x-show="isStep2" x-cloak data-wizard-step="2" class="tw:space-y-5 tw:transition-opacity tw:duration-200">
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:mb-1">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="clipboard-check" size="sm" />
                    <span>{{ __('registration.questionnaire.title') }}</span>
                </div>
                <span class="tw:text-ui-xs tw:font-semibold tw:tabular-nums tw:text-on-surface-variant" x-text="questionnaireProgressLabel"></span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant tw:text-pretty">
                {{ __('registration.questionnaire.help') }}
            </p>

            <div class="tw:grid tw:gap-3">
                @foreach ($questionnaireKeys as $index => $questionKey)
                    <fieldset
                        class="tw:m-0 tw:min-w-0 tw:rounded-ui-sm tw:border tw:bg-surface tw:px-4 tw:py-3"
                        :class="questionnaireFieldsetClass('{{ $questionKey }}')"
                    >
                        <legend class="tw:float-left tw:m-0 tw:w-full tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:text-pretty">
                            <span class="tw:tabular-nums tw:text-on-surface-variant">{{ $index + 1 }}.</span>
                            {{ __('registration.questionnaire.questions.'.$questionKey) }}
                            <span class="tw:text-error">*</span>
                        </legend>
                        <div class="tw:clear-both tw:mt-2 tw:flex tw:flex-wrap tw:gap-2">
                            @foreach ([\App\Support\SupplierComplianceQuestionnaire::YES => __('registration.questionnaire.yes'), \App\Support\SupplierComplianceQuestionnaire::NO => __('registration.questionnaire.no')] as $answerValue => $answerLabel)
                                <label
                                    class="tw:inline-flex tw:min-h-10 tw:cursor-pointer tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:px-3.5 tw:text-ui-sm tw:transition-colors"
                                    :class="questionnaireOptionClass('{{ $questionKey }}', '{{ $answerValue }}')"
                                >
                                    <input
                                        type="radio"
                                        name="questionnaire[{{ $questionKey }}]"
                                        value="{{ $answerValue }}"
                                        data-question-key="{{ $questionKey }}"
                                        :checked="isQuestionnaireAnswer('{{ $questionKey }}', '{{ $answerValue }}')"
                                        @change="setQuestionnaireAnswer($event)"
                                        class="ui-check tw:m-0 tw:h-4 tw:w-4"
                                    >
                                    <span>{{ $answerLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                        <p x-show="questionnaireError('{{ $questionKey }}')" x-text="questionnaireError('{{ $questionKey }}')" class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                        @error('questionnaire.'.$questionKey)<p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                    </fieldset>
                @endforeach
            </div>
        </div>
    </div>

    {{-- STEP 3: LEGAL & TAX IDENTIFICATION, PIC & OFFICIAL BANK --}}
    <div x-show="isStep3" x-cloak data-wizard-step="3" class="tw:space-y-5 tw:transition-opacity tw:duration-200">
        {{-- Section 3.1: Legal & Tax Identification --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm tw:mb-1">
                <x-ui.icon name="file-badge" size="sm" />
                <span>{{ __('registration.legal_identification') }}</span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.legal_identifiers_help') }}
            </p>

            <div class="reg-tax-grid tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                {{-- NIB Input with live digit counter --}}
                <div class="reg-tax-col tw:grid tw:content-start tw:gap-1.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2 reg-tax-header-sync" style="min-height: 48px;">
                        <label for="nib" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" style="text-wrap: balance;">
                            {{ __('registration.nib') }} <span class="tw:text-error">*</span>
                        </label>
                        <span
                            class="tw:shrink-0 tw:mt-0.5 tw:text-ui-xs tw:font-semibold tw:tabular-nums"
                            :class="nibCounterClass"
                            x-text="nibCounterText"
                        ></span>
                    </div>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="hash" size="sm" />
                        </div>
                        <input
                            id="nib"
                            type="text"
                            name="nib"
                            x-model="formData.nib"
                            @blur="validateField('nib')"
                            @input="onNibInput($event)"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm ui-tabular-nums tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="nibInputClass"
                            placeholder="{{ __('registration.nib_number') }}"
                            inputmode="numeric"
                            maxlength="13"
                            required
                        >
                    </div>
                    <div class="tw:min-h-0">
                        <p x-show="errors.nib" x-text="errors.nib" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                        @error('nib')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                {{-- NPWP Input with live digit counter --}}
                <div class="reg-tax-col tw:grid tw:content-start tw:gap-1.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2 reg-tax-header-sync" style="min-height: 48px;">
                        <label for="npwp" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" style="text-wrap: balance;">
                            {{ __('registration.tax_number') }} <span class="tw:text-error">*</span>
                        </label>
                        <span
                            class="tw:shrink-0 tw:mt-0.5 tw:text-ui-xs tw:font-semibold tw:tabular-nums"
                            :class="npwpCounterClass"
                            x-text="npwpCounterText"
                        ></span>
                    </div>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="file-text" size="sm" />
                        </div>
                        <input
                            id="npwp"
                            type="text"
                            name="npwp"
                            x-model="formData.npwp"
                            @blur="validateField('npwp')"
                            @input="onNpwpInput($event)"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm ui-tabular-nums tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="npwpInputClass"
                            placeholder="{{ __('registration.npwp_number') }}"
                            inputmode="numeric"
                            maxlength="16"
                            required
                        >
                    </div>
                    <div class="tw:min-h-0">
                        <p x-show="errors.npwp" x-text="errors.npwp" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                        @error('npwp')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 2.2: Person In Charge (PIC) --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm tw:mb-1">
                <x-ui.icon name="user" size="sm" />
                <span>{{ __('registration.contact_section') }}</span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.contact_help') }}
            </p>

            <div class="tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                {{-- PIC Full Name (Span 2 / Full Width) --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-2">
                    <label for="pic_name" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.pic') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="user" size="sm" />
                        </div>
                        <input
                            id="pic_name"
                            type="text"
                            name="pic_name"
                            autocomplete="name"
                            x-model="formData.pic_name"
                            @blur="validateField('pic_name')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="picNameInputClass"
                            placeholder="{{ __('registration.pic_name_example') }}"
                            required
                        >
                    </div>
                    <p x-show="errors.pic_name" x-text="errors.pic_name" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('pic_name')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- PIC Email Address --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <label for="pic_email" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.pic_email') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="mail" size="sm" />
                        </div>
                        <input
                            id="pic_email"
                            type="email"
                            name="pic_email"
                            autocomplete="email"
                            x-model="formData.pic_email"
                            @blur="validateField('pic_email')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="picEmailInputClass"
                            placeholder="pic@perusahaan.co.id"
                            required
                        >
                    </div>
                    <p x-show="errors.pic_email" x-text="errors.pic_email" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('pic_email')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- PIC Phone / WhatsApp --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <label for="pic_phone" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.pic_phone') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="phone" size="sm" />
                        </div>
                        <input
                            id="pic_phone"
                            type="text"
                            name="pic_phone"
                            autocomplete="tel"
                            x-model="formData.pic_phone"
                            @blur="validateField('pic_phone')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="picPhoneInputClass"
                            placeholder="08xxxxxxxxxx"
                            required
                        >
                    </div>
                    <p x-show="errors.pic_phone" x-text="errors.pic_phone" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('pic_phone')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>

        {{-- Section 2.3: Official Bank Account --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm tw:mb-1">
                <x-ui.icon name="credit-card" size="sm" />
                <span>{{ __('registration.bank_section') }}</span>
            </div>
            <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.bank_help') }}
            </p>

            <div class="tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                {{-- Bank Select --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <input type="hidden" name="bank_name" :value="finalBankName">
                    <x-ui.searchable-select
                        name="bank_select"
                        id="bank_select"
                        :label="__('registration.bank')"
                        :placeholder="__('registration.choose_bank')"
                        search-placeholder="{{ __('registration.search_bank') }}"
                        :options="$bankOptions"
                        :value="old('bank_select', $initialBankSelect)"
                        :error="$errors->first('bank_name')"
                        :show-sublabel-on-trigger="false"
                        required
                        x-on:change="onBankChange($event)"
                    />
                    <p x-show="errors.bank_name" x-text="errors.bank_name" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                </div>

                {{-- Account Number --}}
                <div class="tw:grid tw:content-start tw:gap-1.5">
                    <label for="account_number" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.bank_number') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="credit-card" size="sm" />
                        </div>
                        <input
                            id="account_number"
                            type="text"
                            name="account_number"
                            x-model="formData.account_number"
                            @blur="validateField('account_number')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm ui-tabular-nums tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="accountNumberInputClass"
                            placeholder="{{ __('registration.account_number_help') }}"
                            inputmode="numeric"
                            required
                        >
                    </div>
                    <p x-show="errors.account_number" x-text="errors.account_number" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('account_number')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>

                {{-- Expandable Custom Bank Input (when 'OTHER' is selected) --}}
                <div
                    x-show="isOtherBank"
                    x-cloak
                    x-transition:enter="ui-motion tw:transition-all tw:ease-out tw:duration-200"
                    x-transition:enter-start="tw:opacity-0 tw:-translate-y-2"
                    x-transition:enter-end="tw:opacity-100 tw:translate-y-0"
                    class="tw:md:col-span-2 tw:grid tw:gap-1.5 tw:p-3.5 tw:rounded-ui-sm tw:border tw:border-primary/25 tw:bg-primary/5"
                >
                    <label for="other_bank_name" class="tw:text-ui-sm tw:font-semibold tw:text-primary tw:flex tw:items-center tw:gap-1.5">
                        <x-ui.icon name="landmark" size="xs" />
                        <span>{{ __('registration.other_bank') }} <span class="tw:text-error">*</span></span>
                    </label>
                    <input
                        id="other_bank_name"
                        name="other_bank_name"
                        x-ref="otherBankInput"
                        type="text"
                        x-model="formData.other_bank_name"
                        @input="validateField('bank_name')"
                        class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                        placeholder="{{ __('registration.bank_example') }}"
                        :required="isOtherBank"
                    >
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('registration.other_bank_help') }}
                    </p>
                </div>

                {{-- Beneficiary Name (Span 2 / Full Width) --}}
                <div class="tw:grid tw:content-start tw:gap-1.5 tw:md:col-span-2">
                    <label for="account_holder_name" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('registration.account_holder') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                            <x-ui.icon name="building-2" size="sm" />
                        </div>
                        <input
                            id="account_holder_name"
                            type="text"
                            name="account_holder_name"
                            x-model="formData.account_holder_name"
                            @blur="validateField('account_holder_name')"
                            class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            :class="accountHolderInputClass"
                            placeholder="{{ __('registration.account_holder_help') }}"
                            required
                        >
                    </div>
                    <p x-show="errors.account_holder_name" x-text="errors.account_holder_name" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"></p>
                    @error('account_holder_name')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>
    </div>

    {{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
         STEP 3: VERIFICATION DOCUMENTS (DRAG & DROP ZONES)
         â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
    <div x-show="isStep4" x-cloak data-wizard-step="4" class="tw:space-y-5 tw:transition-opacity tw:duration-200">
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:justify-between tw:mb-1">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-primary tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="file-text" size="sm" />
                    <span>{{ __('registration.document_section') }}</span>
                </div>
                <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                    <x-ui.icon name="lock" size="xs" />
                    <span>{{ __('registration.private_storage') }}</span>
                </span>
            </div>
            <p class="tw:m-0 tw:mb-5 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('registration.document_help') }}
            </p>

            {{-- 3.1 Mandatory Documents --}}
            <div class="tw:mb-5">
                <div class="tw:flex tw:items-center tw:gap-2 tw:mb-3">
                    <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold tw:bg-error/10 tw:text-error">
                        {{ __('registration.required_documents') }}
                    </span>
                    <span class="tw:text-ui-xs tw:text-on-surface-variant" x-text="requiredDocumentsHelpText">{{ __('registration.required_documents_help', ['count' => old('is_pkp', false) ? 4 : 3]) }}</span>
                </div>

                <div class="tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                    {{-- NIB File Dropzone --}}
                    <x-ui.file-upload
                        name="nib_file"
                        id="nib_file"
                        :label="__('registration.nib_document')"
                        :helper="__('registration.nib_help')"
                        accept=".pdf,.jpg,.jpeg,.png"
                        :max-size-mb="5"
                        :required="true"
                    />

                    {{-- NPWP File Dropzone --}}
                    <x-ui.file-upload
                        name="npwp_file"
                        id="npwp_file"
                        :label="__('registration.npwp_document')"
                        :helper="__('registration.npwp_help')"
                        accept=".pdf,.jpg,.jpeg,.png"
                        :max-size-mb="5"
                        :required="true"
                    />

                    {{-- SKNR File Dropzone (Full Width Featured) --}}
                    <div class="tw:md:col-span-2">
                        <x-ui.file-upload
                            name="sknr_file"
                            id="sknr_file"
                            :label="__('registration.sknr_document')"
                            :helper="__('registration.sknr_help')"
                            accept=".pdf,.jpg,.jpeg,.png"
                            :max-size-mb="5"
                            :required="true"
                        />
                    </div>
                </div>
            </div>

            {{-- 3.2 Optional Documents --}}
            <div class="tw:pt-4 tw:border-t tw:border-outline-variant">
                <div class="tw:flex tw:items-center tw:gap-2 tw:mb-3">
                    <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold tw:bg-surface-high tw:text-on-surface-variant">
                        {{ __('registration.additional_documents') }}
                    </span>
                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('registration.optional_help') }}</span>
                </div>

                <div class="tw:grid tw:gap-4 tw:md:grid-cols-2 tw:items-start">
                    {{-- SPPKP File Dropzone --}}
                    <x-ui.file-upload
                        name="sppkp_file"
                        id="sppkp_file"
                        :label="__('registration.sppkp')"
                        :helper="__('registration.sppkp_help')"
                        accept=".pdf,.jpg,.jpeg,.png"
                        :max-size-mb="5"
                        :required="(bool) old('is_pkp', false)"
                        required-when="formData.is_pkp"
                    />

                    {{-- SKD File Dropzone --}}
                    <x-ui.file-upload
                        name="skd_file"
                        id="skd_file"
                        :label="__('registration.skd')"
                        :helper="__('registration.skd_help')"
                        accept=".pdf,.jpg,.jpeg,.png"
                        :max-size-mb="5"
                        :required="false"
                    />

                    {{-- Company Profile File Dropzone (optional, larger limit for brochures) --}}
                    <div class="tw:md:col-span-2">
                        <x-ui.file-upload
                            name="company_profile_file"
                            id="company_profile_file"
                            :label="__('registration.company_profile')"
                            :helper="__('registration.company_profile_help')"
                            accept=".pdf,.jpg,.jpeg,.png"
                            :max-size-mb="10"
                            :required="false"
                        />
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
         STEP 4: PRE-FLIGHT REVIEW & CONFIRMATION
         â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
    <div x-show="isStep5" x-cloak data-wizard-step="5" class="tw:space-y-5 tw:transition-opacity tw:duration-200">
        {{-- Section 4 Header --}}
        <div class="tw:p-4 tw:rounded-ui-md tw:bg-primary/10 tw:border tw:border-primary/20 tw:flex tw:items-start tw:gap-3">
            <x-ui.icon name="check-circle" size="md" class="tw:text-primary tw:shrink-0 tw:mt-0.5" />
            <div>
                <div class="tw:text-ui-sm tw:font-bold tw:text-primary">{{ __('registration.review_heading') }}</div>
                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                    {{ __('registration.review_help') }}
                </div>
            </div>
        </div>

        {{-- Summary Card 1: Akun & Profil Perusahaan --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:justify-between tw:mb-3">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-on-surface tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="building-2" size="sm" class="tw:text-primary" />
                    <span>{{ __('registration.company_account') }}</span>
                </div>
                <button
                    type="button"
                    class="ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-primary/10"
                    @click="goToStep(1)"
                >
                    <x-ui.icon name="pencil" size="xs" />
                    <span>{{ __('registration.edit_data') }}</span>
                </button>
            </div>

            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:text-ui-xs">
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.company') }}</span>
                    <span class="tw:font-bold tw:text-on-surface" x-text="summaryCompanyName"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.email') }}</span>
                    <span class="tw:font-semibold tw:text-on-surface" x-text="formData.email"></span>
                </div>
                <div class="tw:sm:col-span-2">
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.address') }}</span>
                    <span class="tw:text-on-surface" x-text="formData.address"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.phone') }}</span>
                    <span class="ui-tabular-nums tw:text-on-surface" x-text="formData.phone"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.sector') }}</span>
                    <span class="tw:text-on-surface" x-text="summarySectorText"></span>
                </div>
            </div>
        </div>

        {{-- Summary Card: Kuesioner Kualitas & Kepatuhan --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:justify-between tw:mb-3">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-on-surface tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="clipboard-check" size="sm" class="tw:text-primary" />
                    <span>{{ __('registration.questionnaire.summary') }}</span>
                </div>
                <button
                    type="button"
                    class="ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-primary/10"
                    @click="goToStep(2)"
                >
                    <x-ui.icon name="pencil" size="xs" />
                    <span>{{ __('registration.edit_data') }}</span>
                </button>
            </div>

            <dl class="tw:m-0 tw:grid tw:gap-1.5 tw:text-ui-xs">
                @foreach ($questionnaireKeys as $index => $questionKey)
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-3 tw:rounded-sm tw:bg-surface tw:p-2">
                        <dt class="tw:text-on-surface tw:text-pretty">{{ $index + 1 }}. {{ __('registration.questionnaire.questions.'.$questionKey) }}</dt>
                        <dd class="tw:m-0 tw:shrink-0 tw:font-semibold tw:text-on-surface" x-text="answerLabel('{{ $questionKey }}')"></dd>
                    </div>
                @endforeach
            </dl>
        </div>

        {{-- Summary Card 2: Legalitas, PIC & Rekening Bank --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:justify-between tw:mb-3">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-on-surface tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="credit-card" size="sm" class="tw:text-primary" />
                    <span>{{ __('registration.legal_pic_bank') }}</span>
                </div>
                <button
                    type="button"
                    class="ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-primary/10"
                    @click="goToStep(3)"
                >
                    <x-ui.icon name="pencil" size="xs" />
                    <span>{{ __('registration.edit_data') }}</span>
                </button>
            </div>

            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-3 tw:text-ui-xs">
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.nib') }}</span>
                    <span class="ui-tabular-nums tw:font-bold tw:text-on-surface" x-text="formData.nib"></span>
                </div>
                <div class="tw:sm:col-span-2">
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.npwp') }}</span>
                    <span class="ui-tabular-nums tw:font-bold tw:text-on-surface" x-text="formData.npwp"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.pic') }}</span>
                    <span class="tw:font-semibold tw:text-on-surface" x-text="formData.pic_name"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.pic_email') }}</span>
                    <span class="tw:text-on-surface" x-text="formData.pic_email"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.pic_phone') }}</span>
                    <span class="ui-tabular-nums tw:text-on-surface" x-text="formData.pic_phone"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.bank') }}</span>
                    <span class="tw:font-semibold tw:text-on-surface" x-text="finalBankName"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.account') }}</span>
                    <span class="ui-tabular-nums tw:font-bold tw:text-on-surface" x-text="formData.account_number"></span>
                </div>
                <div>
                    <span class="tw:text-on-surface-variant tw:block">{{ __('registration.summary.holder') }}</span>
                    <span class="tw:font-semibold tw:text-on-surface" x-text="formData.account_holder_name"></span>
                </div>
            </div>
        </div>

        {{-- Summary Card 3: Dokumen Verifikasi --}}
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-5">
            <div class="tw:flex tw:items-center tw:justify-between tw:mb-3">
                <div class="tw:flex tw:items-center tw:gap-2 tw:text-on-surface tw:font-bold tw:text-ui-sm">
                    <x-ui.icon name="file-text" size="sm" class="tw:text-primary" />
                    <span>{{ __('registration.attached_documents') }}</span>
                </div>
                <button
                    type="button"
                    class="ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-primary/10"
                    @click="goToStep(4)"
                >
                    <x-ui.icon name="pencil" size="xs" />
                    <span>{{ __('registration.edit_documents') }}</span>
                </button>
            </div>

            <div class="tw:space-y-2 tw:text-ui-xs">
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.nib_document') }}</span>
                    <span class="ui-tabular-nums tw:text-primary" x-text="docSummary('nib')"></span>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.npwp_document') }}</span>
                    <span class="ui-tabular-nums tw:text-primary" x-text="docSummary('npwp')"></span>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.sknr_document') }}</span>
                    <span class="ui-tabular-nums tw:text-primary" x-text="docSummary('sknr')"></span>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.sppkp_document') }}</span>
                    <span class="tw:text-on-surface-variant" x-text="docSummary('sppkp')"></span>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.skd_document') }}</span>
                    <span class="tw:text-on-surface-variant" x-text="docSummary('skd')"></span>
                </div>
                <div class="tw:flex tw:items-center tw:justify-between tw:p-2 tw:rounded-sm tw:bg-surface">
                    <span class="tw:font-semibold tw:text-on-surface">{{ __('registration.summary.company_profile_document') }}</span>
                    <span class="tw:text-on-surface-variant" x-text="docSummary('company_profile')"></span>
                </div>
            </div>
        </div>

        {{-- Legal Declaration Statement --}}
        <div class="tw:p-4 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-low">
            <label class="tw:flex tw:items-start tw:gap-3 tw:cursor-pointer" for="legal_declaration">
                <input
                    type="checkbox"
                    id="legal_declaration"
                    x-model="legalDeclaration"
                    class="ui-check tw:mt-0.5 tw:w-4 tw:h-4 tw:shrink-0"
                    required
                >
                <div class="tw:text-ui-xs tw:text-on-surface tw:leading-relaxed">
                    <strong>{{ __('registration.declaration_title') }}</strong>
                    {{ __('registration.declaration') }}
                </div>
            </label>
        </div>

        {{-- Bot Protection Turnstile if configured --}}
        @if (filled(config('auth_security.turnstile.site_key')))
            <div class="tw:flex tw:flex-col tw:items-center tw:pt-2">
                <div class="cf-turnstile" data-sitekey="{{ config('auth_security.turnstile.site_key') }}"></div>
                @error('cf-turnstile-response')<p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
    </div>

    {{-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
         BOTTOM WIZARD ACTION NAVIGATION BAR
         â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• --}}
    <div class="tw:mt-8 tw:pt-5 tw:border-t tw:border-outline-variant tw:flex tw:items-center tw:justify-between tw:gap-4">
        {{-- Previous Button --}}
        <div>
            <button
                type="button"
                x-show="hasPrevStep"
                @click="prevStep()"
                class="ui-motion ui-focus-ring tw:inline-flex tw:h-11 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-5 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container tw:active:scale-95"
            >
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.actions.back') }}</span>
            </button>
        </div>

        {{-- Step Indicator Center --}}
        <div class="tw:text-ui-xs tw:font-semibold tw:tabular-nums tw:text-on-surface-variant">
            {{ __('registration.step') }} <span x-text="step"></span> {{ __('registration.of_total', ['total' => $totalSteps]) }}
        </div>

        {{-- Next or Submit Button --}}
        <div>
            {{-- Next Step Button --}}
            <button
                type="button"
                x-show="hasNextStep"
                @click="nextStep()"
                class="ui-motion ui-focus-ring tw:inline-flex tw:h-11 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:px-6 tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:hover:bg-button-primary-hover tw:active:scale-95"
            >
                <span>{{ __('common.actions.continue') }}</span>
                <x-ui.icon name="arrow-right" size="sm" />
            </button>

            {{-- Final Submit Button --}}
            <button
                type="submit"
                x-show="isLastStep"
                :disabled="submitDisabled"
                class="ui-motion ui-focus-ring tw:inline-flex tw:h-11 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:px-6 tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:hover:bg-button-primary-hover tw:active:scale-95 tw:disabled:opacity-50 tw:disabled:pointer-events-none"
            >
                <template x-if="isSubmitting">
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <span class="ui-spinner" role="status" aria-hidden="true"></span>
                        <span>{{ __('registration.submitting') }}</span>
                    </div>
                </template>
                <template x-if="isNotSubmitting">
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <x-ui.icon name="send" size="sm" />
                        <span>{{ __('registration.submit') }}</span>
                    </div>
                </template>
            </button>
        </div>
    </div>
</form>

<div class="tw:mt-6 tw:pt-4 tw:border-t tw:border-outline-variant tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
    <p class="tw:m-0">
        {{ __('registration.already_registered') }}
        <a href="{{ route('supplier.registration.access-form') }}" class="tw:font-semibold tw:text-primary tw:hover:underline">
            {{ __('registration.check_registration') }}
        </a>
    </p>
    <p class="tw:m-0 tw:mt-1.5">
        <a href="{{ route('login') }}" class="tw:text-on-surface-variant tw:hover:text-primary tw:hover:underline">
            {{ __('registration.back_login') }}
        </a>
    </p>
</div>
<script id="adasi-registration-wizard-i18n" type="application/json">{!! json_encode([
    'locale' => app()->getLocale(),
    'messages' => $wizardMessages,
    'passwordLabels' => [
        'show' => __('auth.login.show_password'),
        'hide' => __('auth.login.hide_password'),
    ],
    'stepTitles' => [
        1 => __('registration.js.step1'),
        2 => __('registration.stepper.questionnaire'),
        3 => __('registration.js.step2'),
        4 => __('registration.js.step3'),
        5 => __('registration.js.step4'),
    ],
    'stepHeadings' => [
        1 => __('registration.account_profile'),
        2 => __('registration.questionnaire.title'),
        3 => __('registration.legal_pic_bank'),
        4 => __('registration.js.heading3'),
        5 => __('registration.js.heading4'),
    ],
    'stepSubheadings' => [
        1 => __('registration.js.help1'),
        2 => __('registration.questionnaire.help'),
        3 => __('registration.js.help2'),
        4 => __('registration.js.help3'),
        5 => __('registration.js.help4'),
    ],
    'summaryLabels' => [
        'categoryGeneral' => __('registration.js.category_general'),
        'pkp' => __('registration.js.pkp_status'),
        'nonPkp' => __('registration.js.non_pkp_status'),
        'yes' => __('registration.questionnaire.yes'),
        'no' => __('registration.questionnaire.no'),
        'notAnswered' => __('registration.questionnaire.not_answered'),
        'questionnaireProgress' => __('registration.questionnaire.progress'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script id="adasi-registration-wizard-config" type="application/json">{!! json_encode([
    'initialStep' => $initialStep,
    'totalSteps' => $totalSteps,
    'errorSteps' => $errorSteps,
    'questionnaireKeys' => $questionnaireKeys,
    'locale' => app()->getLocale(),
    'localeSwitchUrl' => route('locale.switch'),
    'localeFallbackBaseUrl' => url('/locale'),
    'wizardMessages' => $wizardMessages,
    'passwordLabels' => [
        'show' => __('auth.login.show_password'),
        'hide' => __('auth.login.hide_password'),
    ],
    'stepTitles' => [
        1 => __('registration.js.step1'),
        2 => __('registration.stepper.questionnaire'),
        3 => __('registration.js.step2'),
        4 => __('registration.js.step3'),
        5 => __('registration.js.step4'),
    ],
    'stepHeadings' => [
        1 => __('registration.account_profile'),
        2 => __('registration.questionnaire.title'),
        3 => __('registration.legal_pic_bank'),
        4 => __('registration.js.heading3'),
        5 => __('registration.js.heading4'),
    ],
    'stepSubheadings' => [
        1 => __('registration.js.help1'),
        2 => __('registration.questionnaire.help'),
        3 => __('registration.js.help2'),
        4 => __('registration.js.help3'),
        5 => __('registration.js.help4'),
    ],
    'summaryLabels' => [
        'categoryGeneral' => __('registration.js.category_general'),
        'pkp' => __('registration.js.pkp_status'),
        'nonPkp' => __('registration.js.non_pkp_status'),
        'yes' => __('registration.questionnaire.yes'),
        'no' => __('registration.questionnaire.no'),
        'notAnswered' => __('registration.questionnaire.not_answered'),
        'questionnaireProgress' => __('registration.questionnaire.progress'),
    ],
    'formData' => [
        'email' => old('email', ''),
        'password' => '',
        'password_confirmation' => '',
        'company_title' => old('company_title', 'PT'),
        'custom_company_title' => old('custom_company_title', ''),
        'company_name' => old('company_name', ''),
        'address' => old('address', ''),
        'phone' => old('phone', ''),
        'category' => old('category', ''),
        'is_pkp' => (bool) old('is_pkp', false),
        'nib' => old('nib', ''),
        'npwp' => old('npwp', ''),
        'pic_name' => old('pic_name', ''),
        'pic_email' => old('pic_email', ''),
        'pic_phone' => old('pic_phone', ''),
        'bank_select' => old('bank_select', $initialBankSelect),
        'other_bank_name' => old('other_bank_name', $initialOtherBankName),
        'account_number' => old('account_number', ''),
        'account_holder_name' => old('account_holder_name', ''),
        'questionnaire' => (object) $questionnaireAnswers,
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
@endsection

@section('scripts')
@if (filled(config('auth_security.turnstile.site_key')))
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
@endif
@endsection

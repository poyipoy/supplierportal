@extends('layouts.auth')

@section('plain-layout', true)
@section('title', __('auth.feedback.wait_title'))
@section('meta')<meta name="robots" content="noindex, nofollow">@endsection

@section('content')
@php
    $retryAfter = max(0, (int) ($retryAfter ?? 0));
    $waitLabel = $retryAfter > 60 ? trans_choice('auth.feedback.minutes', (int) ceil($retryAfter / 60), ['count' => (int) ceil($retryAfter / 60)]) : ($retryAfter > 0 ? trans_choice('auth.feedback.seconds', $retryAfter, ['count' => $retryAfter]) : __('auth.feedback.wait_moment'));
@endphp

<div aria-labelledby="rate-limit-title">
    <header class="tw:mb-5">
        <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-error">{{ __('auth.rate_limit.request_limited') }}</p>
        <h1 id="rate-limit-title" class="tw:m-0 tw:mt-1.5 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('auth.rate_limit.wait') }}</h1>
        <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('auth.rate_limit.help') }}</p>
    </header>

    <x-ui.alert tone="warning" class="tw:mb-4">
        {{ __('auth.feedback.wait_before') }} <strong id="retry-countdown" data-seconds="{{ $retryAfter }}">{{ $waitLabel }}</strong> {{ __('auth.feedback.wait_after') }}
    </x-ui.alert>

    <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:md:grid-cols-[minmax(0,1fr)_minmax(0,1.25fr)]">
        <button type="button" id="go-back" class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container">
            <x-ui.icon name="arrow-left" size="sm" /> <span class="tw:whitespace-nowrap">{{ __('common.actions.back') }}</span>
        </button>
        <a href="{{ $returnUrl }}" class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:no-underline tw:hover:bg-button-primary-hover">
            <span class="tw:whitespace-nowrap">{{ $returnLabel }}</span>
        </a>
    </div>
    <p class="tw:m-0 tw:mt-4 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">{{ __('auth.rate_limit.support') }}</p>
</div>
@endsection

@section('scripts')
<script>
const countdown = document.getElementById('retry-countdown');
let seconds = Number(countdown.dataset.seconds || 0);
const formatWait = (value) => value > 60 ? window.AdasiI18n.choice('js.wait.minutes', Math.ceil(value / 60)) : value > 0 ? window.AdasiI18n.choice('js.wait.seconds', value) : @js(__('auth.feedback.wait_moment'));
if (seconds > 0) {
    window.setInterval(() => {
        seconds = Math.max(0, seconds - 1);
        countdown.textContent = formatWait(seconds);
    }, 1000);
}
document.getElementById('go-back').addEventListener('click', () => {
    if (window.history.length > 1) { window.history.back(); return; }
    window.location.assign(@json($returnUrl));
});
</script>
@endsection

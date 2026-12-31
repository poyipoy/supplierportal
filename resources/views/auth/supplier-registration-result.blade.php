@extends('layouts.auth')

@section('title', __('registration.status_title'))
@section('page-heading', $approved ? __('registration.approved') : __('registration.rejected'))

@section('content')
<div class="tw:grid tw:gap-4">
    <div>
        <h1 class="tw:m-0 tw:mt-1 tw:text-ui-xl tw:font-bold tw:text-on-surface">{{ $approved ? __('registration.approved') : __('registration.rejected') }}</h1>
        <p class="tw:m-0 tw:mt-2 ui-tabular-nums tw:text-ui-sm tw:text-on-surface-variant">{{ __('common.review.reference') }} {{ $reference }}</p>
        <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('registration.decided_on', ['date' => \App\Support\BusinessTime::format($decidedAt)]) }}</p>
    </div>

    @unless($approved)
        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
            <h2 class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('registration.rejection_reason') }}</h2>
            <p class="tw:m-0 tw:mt-2 tw:whitespace-pre-line tw:text-ui-sm tw:text-on-surface-variant">{{ $rejectionReason ?: __('registration.rejected_fallback') }}</p>
        </div>
    @endunless

    <x-ui.button :href="$approved ? route('login') : route('supplier.register')" variant="primary" size="lg" class="tw:w-full">
        <x-ui.icon :name="$approved ? 'log-in' : 'refresh-cw'" size="sm" />
        <span>{{ $approved ? __('registration.proceed_login') : __('registration.register_again') }}</span>
    </x-ui.button>

    <form method="POST" action="{{ route('supplier.registration.logout') }}">
        @csrf
        <x-ui.button type="submit" variant="secondary" size="lg" class="tw:w-full">{{ __('common.actions.exit') }}</x-ui.button>
    </form>
</div>
@endsection

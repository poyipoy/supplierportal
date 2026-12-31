@extends('layouts.auth')

@section('title', __('auth.confirm.continuing'))
@section('page-heading', __('auth.confirm.continuing'))

@section('content')
<div class="tw:text-center" role="status" aria-live="polite">
    <span class="ui-spinner" aria-hidden="true"></span>
    <h1 class="tw:m-0 tw:mt-4 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('auth.confirm.continuing') }}</h1>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('auth.confirm.wait') }}</p>

    <form id="password-confirmation-continuation" method="POST" action="{{ $action['url'] }}" class="tw:mt-6">
        @csrf
        @if ($action['method'] !== 'POST')<input type="hidden" name="_method" value="{{ $action['method'] }}">@endif
        @foreach ($action['inputs'] as $input)<input type="hidden" name="{{ $input['name'] }}" value="{{ $input['value'] }}">@endforeach
        <noscript><x-ui.button type="submit" variant="primary" size="lg" class="tw:w-full">{{ __('common.actions.continue') }}</x-ui.button></noscript>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.getElementById('password-confirmation-continuation').submit();
});
</script>
@endsection

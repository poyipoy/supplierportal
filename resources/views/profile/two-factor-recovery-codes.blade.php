@extends('layouts.auth')

@section('title', __('security.recovery_title'))

@section('content')
<header class="tw:mb-5">
    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-success">{{ __('security.enabled_short') }}</p>
    <h2 class="tw:m-0 tw:mt-1.5 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('security.save_codes') }}</h2>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('security.codes_help') }}</p>
</header>

<div class="tw:grid tw:grid-cols-2 tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface-container tw:p-3 tw:font-mono tw:text-ui-sm tw:mb-5" id="recoveryCodes">
    @foreach ($codes as $code)<div class="tw:select-all tw:rounded-ui-xs tw:bg-surface tw:border tw:border-outline-variant tw:p-2 tw:text-center">{{ $code }}</div>@endforeach
</div>

<div class="tw:grid tw:gap-3">
    <div class="tw:grid tw:grid-cols-1 tw:gap-2 tw:sm:grid-cols-2">
        <x-ui.button type="button" id="copyRecoveryCodes" variant="outline" class="tw:h-11 tw:w-full">
            <x-slot:leading><x-ui.icon name="clipboard" size="sm" /></x-slot:leading>
            {{ __('security.copy_codes') }}
        </x-ui.button>
        <x-ui.button type="button" id="downloadRecoveryCodes" variant="outline" class="tw:h-11 tw:w-full">
            <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
            {{ __('security.download_codes') }}
        </x-ui.button>
    </div>
    <x-ui.button :href="route('profile.security')" class="tw:h-11 tw:w-full">
        {{ __('security.saved_codes') }}
    </x-ui.button>
</div>
@endsection

@section('scripts')
<script>
(() => {
    const codes = @json($codes);

    document.getElementById('copyRecoveryCodes')?.addEventListener('click', async function () {
        try {
            await navigator.clipboard.writeText(codes.join('\n'));
            window.AdasiToast?.success(@js(__('security.codes_copied')), {
                title: @js(__('security.codes_copied_title')),
                autoClose: 2500,
            });
        } catch (error) {
            window.AdasiToast?.error(@js(__('security.copy_failed')), {
                title: @js(__('security.copy_failed_title')),
                autoClose: 5000,
            });
        }
    });

    document.getElementById('downloadRecoveryCodes')?.addEventListener('click', function () {
        const content = [
            'ADASI Supplier Portal - Two-Factor Recovery Codes',
            'Keep these single-use codes in a secure place.',
            '',
            ...codes,
            '',
        ].join('\n');
        const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = 'adasi-recovery-codes.txt';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        window.AdasiToast?.success(@js(__('security.codes_downloaded')), {
            autoClose: 2500,
        });
    });
})();
</script>
@endsection

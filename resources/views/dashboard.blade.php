<x-app-layout>
    <x-slot name="header">
        <h2 class="tw:font-semibold tw:text-xl tw:text-on-surface tw:leading-tight">
            {{ __('common.labels_review.dashboard') }}
        </h2>
    </x-slot>

    <div class="{{ \App\Support\Ui\Surface::flush() ? '' : 'tw:py-12' }}">
        <div class="{{ \App\Support\Ui\Surface::flush() ? '' : 'tw:max-w-7xl tw:mx-auto tw:sm:px-6 tw:lg:px-8' }}">
            <x-ui.card>
                <div class="tw:text-on-surface">
                    You're logged in!
                </div>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>

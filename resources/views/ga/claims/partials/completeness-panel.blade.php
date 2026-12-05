{{-- Live completeness across all ten daftar nominatif SE-27/PJ.22/1986 columns.
     Status is text + icon, never colour only. Submit is never disabled: server validation is authoritative. --}}
<x-ui.card padding="sm">
    <x-slot:header>
        <h2 id="{{ $panelId ?? 'nominative-completeness' }}-title" class="tw:m-0 tw:text-base tw:font-bold tw:text-on-surface">{{ __('ga.entertainment.completeness_title') }}</h2>
        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums"
           x-text="labels.completenessCount.replace(':filled', completeness.filledCount).replace(':total', completeness.total)"></p>
    </x-slot:header>
    <ul class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-1 tw:text-ui-xs">
        @foreach(['given_on', 'venue', 'address', 'type', 'value', 'total_person', 'relation', 'position', 'company', 'business_type'] as $column)
            <li class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:py-1.5 tw:border-b tw:border-outline-variant tw:last:border-b-0">
                <span class="tw:text-on-surface">{{ __('ga.entertainment.columns.'.$column) }}</span>
                <span x-show="completeness.items[@js($column)]" class="tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold tw:text-success">
                    <x-ui.icon name="check" size="sm" />{{ __('ga.entertainment.filled') }}
                </span>
                <span x-show="!completeness.items[@js($column)]" class="tw:text-on-surface-variant">{{ __('ga.entertainment.missing') }}</span>
            </li>
        @endforeach
    </ul>
    <p class="tw:m-0 tw:mt-3 tw:pt-2.5 tw:border-t tw:border-outline-variant tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.completeness_note') }}</p>
</x-ui.card>

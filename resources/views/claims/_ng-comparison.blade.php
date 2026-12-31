{{-- Ordered versus actual of one claim's NG materials, the same for Purchasing and the supplier.
     $materials comes from ClaimDraftBuilder::materials(). A paired comparison, so a semantic table (AGENTS.md,
     Tabel): a grid row has a fixed height and would cut the QC note. --}}
@php
    $regional = app(\App\Services\RegionalDisplayFormatter::class);
    $size = static fn (string $value): string => \App\Support\Grid\QcLocalGrids::decimal($value, $regional);
    $limit = ['percent' => \App\Models\QcItem::DIFFERENCE_LIMIT_PERCENT];
@endphp

@if($materials === [])
    <p class="tw:m-0 tw:px-3 tw:py-3 tw:text-ui-sm tw:text-on-surface-variant">{{ __('claims.record.no_ng_items') }}</p>
@else
    <div class="ui-table-responsive tw:max-h-[var(--ui-record-grid-height,min(32rem,70dvh))] tw:overflow-auto"
         data-record-fill-scroll tabindex="0" role="region" aria-label="{{ __('claims.comparison.caption') }}">
        <table class="ui-table tw:mb-0 tw:max-sm:[--ui-table-cell-inline:0.5rem]" data-claim-comparison>
            <caption class="tw:sr-only">{{ __('claims.comparison.caption') }}</caption>
            <thead>
                <tr>
                    <th scope="col" class="tw:sticky tw:top-0 tw:text-start">{{ __('claims.comparison.measurement') }}</th>
                    <th scope="col" class="tw:sticky tw:top-0 tw:text-end">{{ __('claims.comparison.ordered') }}</th>
                    <th scope="col" class="tw:sticky tw:top-0 tw:text-end">{{ __('claims.comparison.actual') }}</th>
                    <th scope="col" class="tw:sticky tw:top-0 tw:text-end">{{ __('claims.comparison.difference') }}</th>
                </tr>
            </thead>
            @foreach($materials as $material)
                @php($shape = \App\Models\PrItem::canonicalShape($material['shape']))
                <tbody>
                    <tr>
                        <th scope="rowgroup" colspan="4" class="tw:bg-surface-container tw:text-start tw:font-bold tw:text-on-surface">
                            {{ $material['number'] }}. {{ $material['name'] ?? __('claims.comparison.material_unknown') }}
                            @if($material['shape'])
                                <span class="tw:font-normal tw:text-on-surface-variant">· {{ $shape ? \App\Models\PrItem::shapeLabel($shape) : $material['shape'] }}</span>
                            @endif
                        </th>
                    </tr>
                    <tr>
                        <td colspan="4" class="tw:text-start">
                            <span class="tw:font-semibold">{{ __('qc.record.defect') }}:</span>
                            {{ \App\Enums\QcDefectType::labelFor($material['defect']) ?? __('qc.record.defect_not_recorded') }}
                        </td>
                    </tr>
                    @if($material['note'] !== null)
                        <tr>
                            <td colspan="4" class="tw:text-start">
                                <span class="tw:font-semibold">{{ __('claims.comparison.note') }}:</span>
                                <span class="tw:whitespace-pre-line tw:wrap-anywhere">{{ $material['note'] }}</span>
                            </td>
                        </tr>
                    @endif
                    @forelse($material['lines'] as $line)
                        <tr>
                            <th scope="row" class="tw:text-start tw:font-normal">{{ __(\App\Support\Grid\QcLocalGrids::MEASUREMENT_HEADINGS[$line['field']]) }}</th>
                            <td class="ui-tabular-nums tw:text-end">
                                @if($line['ordered'] === null)
                                    {{ __('claims.comparison.not_measured') }}
                                @elseif($material['from_request'])
                                    {{ __('qc.copy.requested_value', ['value' => $size($line['ordered'])]) }}
                                @else
                                    {{ $size($line['ordered']) }}
                                @endif
                                @if($line['ordered'] !== null && $line['requested'] !== null && $line['requested'] !== $line['ordered'])
                                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ __('qc.copy.requested_value', ['value' => $size($line['requested'])]) }}</span>
                                @endif
                            </td>
                            <td class="ui-tabular-nums tw:text-end">{{ $line['actual'] === null ? __('claims.comparison.not_measured') : $size($line['actual']) }}</td>
                            <td class="ui-tabular-nums tw:text-end">
                                @if($line['percent'] === null)
                                    <span class="tw:text-on-surface-variant">{{ __('qc.record.difference_none') }}</span>
                                @else
                                    {{ \App\Support\Grid\QcLocalGrids::signed($line['percent'], $regional) }}%
                                    @if($line['differs'])
                                        <x-ui.status-chip tone="warning" class="tw:ms-1">{{ __('qc.record.difference_over_option', $limit) }}</x-ui.status-chip>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="tw:text-start tw:text-on-surface-variant">{{ __('claims.comparison.no_measurement') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            @endforeach
        </table>
    </div>
@endif

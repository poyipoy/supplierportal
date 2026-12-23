{{--
    Mission 06B (I-19): reference price captured at PO finalization. Reads the
    immutable snapshot rows only and never calls the live resolver, so a
    reference price created later is never shown as if it applied to this PO.
    Purchasing only; Supplier pages never include this partial.
--}}
@php
    $rp = 'materials.reference_prices';
    $snapshots = $po->referencePriceSnapshots;
    $num = fn ($value) => $value === null ? '—' : \App\Support\NumberFormat::maxDecimals($value, 4);
    $money = fn ($value) => $value === null ? '—' : $regionalFormatter->groupedDecimal($value, 4);
    // PO-source dialogs are collected here and printed after the table (a <dialog> must not sit in a <td>).
    $sourceDialogs = new \ArrayObject;
@endphp
<x-ui.card :title="__($rp.'.snapshot.title')" id="sec-reference-price" class="tw:min-w-0 tw:scroll-mt-24" data-reference-snapshot-panel>
    @if($snapshots->isEmpty())
        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant" data-reference-not-captured>{{ __($rp.'.snapshot.not_captured') }}</p>
    @else
        <p class="tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __($rp.'.snapshot.evaluation_date') }} {{ $regionalFormatter->fixedDate($snapshots->first()->evaluation_date, 'Y-m-d') }}</p>
        <div class="ui-table-responsive" role="region" tabindex="0" aria-label="{{ __($rp.'.snapshot.title') }}">
            <table class="ui-table ui-table--sm tw:align-middle tw:mb-0 tw:text-ui-xs">
                <caption class="tw:sr-only">{{ __($rp.'.snapshot.title') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __($rp.'.snapshot.material') }}</th>
                        <th scope="col" class="tw:text-end">{{ __($rp.'.snapshot.offer') }}</th>
                        <th scope="col" class="tw:text-end">{{ __($rp.'.snapshot.reference') }}</th>
                        <th scope="col" class="tw:text-end">{{ __($rp.'.snapshot.converted') }}</th>
                        <th scope="col" class="tw:text-end">{{ __($rp.'.snapshot.difference') }}</th>
                        <th scope="col" class="tw:text-end">{{ __($rp.'.snapshot.difference_percent') }}</th>
                        <th scope="col">{{ __($rp.'.snapshot.result') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($snapshots as $snapshot)
                        @php
                            $matched = $snapshot->status === \App\Models\AwardReferencePriceSnapshot::STATUS_MATCHED;
                            $isHistoricalRules = $snapshot->snapshot_mode === \App\Models\AwardReferencePriceSnapshot::MODE_HISTORICAL_RULES
                                || $snapshot->mainCalculationSnapshot !== null;
                            $mainCalc = $snapshot->mainCalculationSnapshot;
                            $altCalc = $snapshot->alternativeCalculationSnapshot;
                            $mapSourceLines = static fn ($collection): array => $collection
                                ? $collection->map(static fn ($src): array => [
                                    'source_type' => $src->source_type,
                                    'po_id' => $src->purchase_order_id,
                                    'po_number' => $src->po_number_snapshot,
                                    'supplier_name' => $src->supplier_name_snapshot,
                                    'po_created_at' => $src->po_created_at?->toIso8601String(),
                                    'kg' => $src->source_kg,
                                    'converted_price_per_kg' => $src->converted_price_per_kg,
                                    'is_excluded' => (bool) $src->is_excluded,
                                ])->all()
                                : [];
                            $mainSources = $mapSourceLines($mainCalc?->sources);
                            $altSources = $mapSourceLines($altCalc?->sources);
                        @endphp
                        <tr>
                            <td class="ui-col-data-name">{{ $snapshot->award?->prItem?->material_name ?? '-' }}</td>
                            <td class="tw:text-end ui-tabular-nums">{{ $snapshot->po_currency }} {{ $money($snapshot->offer_price_per_kg) }}</td>
                            <td class="tw:text-end ui-tabular-nums">
                                @if($isHistoricalRules)
                                    @if($matched && $mainCalc)
                                        <div>{{ $snapshot->reference_currency }} {{ $money($snapshot->reference_price_per_kg) }}</div>
                                        @if($mainCalc->category_name_snapshot || $mainCalc->category_key_snapshot)
                                            <div class="tw:text-ui-2xs tw:text-on-surface-variant">
                                                {{ $mainCalc->category_name_snapshot ?? $mainCalc->category_key_snapshot }} · {{ $mainCalc->benchmark_year }} · {{ __($rp.'.historical.basis_short', ['pos' => $mainCalc->po_count, 'kg' => \App\Support\NumberFormat::maxDecimals($mainCalc->total_kg)]) }}
                                            </div>
                                        @endif
                                    @else
                                        <span>—</span>
                                    @endif
                                    @if($altCalc !== null)
                                        <div class="tw:mt-1 tw:pt-1 tw:border-t tw:border-outline-variant/60">
                                            <span class="ui-status-chip ui-status-chip--warning">{{ __($rp.'.historical.supplier_alternative_badge') }}</span>
                                            @if($snapshot->alternative_status === \App\Models\AwardReferencePriceSnapshot::STATUS_MATCHED)
                                                <div>{{ $snapshot->po_currency }} {{ $money($snapshot->alternative_reference_price_per_kg) }}</div>
                                                <div class="tw:text-ui-2xs tw:text-on-surface-variant">{{ $altCalc->category_name_snapshot ?? $altCalc->category_key_snapshot }} · {{ __($rp.'.historical.basis_short', ['pos' => $altCalc->po_count, 'kg' => \App\Support\NumberFormat::maxDecimals($altCalc->total_kg)]) }}</div>
                                            @elseif($snapshot->alternative_reason_code)
                                                <div class="tw:text-ui-2xs tw:text-on-surface-variant">{{ __($rp.'.reasons.'.$snapshot->alternative_reason_code) }}</div>
                                                @if($altCalc->category_name_snapshot || $altCalc->category_key_snapshot)
                                                    <div class="tw:text-ui-2xs tw:text-on-surface-variant">{{ $altCalc->category_name_snapshot ?? $altCalc->category_key_snapshot }}</div>
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                    @include('procurement._reference_source_list', [
                                        'mainSources' => $mainSources,
                                        'altSources' => $altSources,
                                        'currencyLabel' => $snapshot->po_currency,
                                        'dialogKey' => $snapshot->id,
                                        'material' => $snapshot->award?->prItem?->material_name,
                                        'dialogSink' => $sourceDialogs,
                                        'fmt' => $num,
                                        'fmtPrice' => $money,
                                    ])
                                @else
                                    {{ $matched ? $snapshot->reference_currency.' '.$money($snapshot->reference_price_per_kg) : '—' }}
                                @endif
                            </td>
                            <td class="tw:text-end ui-tabular-nums">{{ $matched ? $snapshot->po_currency.' '.$money($snapshot->converted_reference_price_per_kg) : '—' }}</td>
                            <td class="tw:text-end ui-tabular-nums">
                                {{ $money($snapshot->diff_amount_per_kg) }}
                                @if($isHistoricalRules && $snapshot->alternative_diff_amount_per_kg !== null)
                                    <div class="tw:text-ui-2xs tw:text-on-surface-variant">{{ __($rp.'.historical.supplier_alternative_badge') }}: {{ $money($snapshot->alternative_diff_amount_per_kg) }}</div>
                                @endif
                            </td>
                            <td class="tw:text-end ui-tabular-nums">
                                {{ $snapshot->diff_percent === null ? '—' : $num($snapshot->diff_percent).'%' }}
                                @if($isHistoricalRules && $snapshot->alternative_diff_percent !== null)
                                    <div class="tw:text-ui-2xs tw:text-on-surface-variant">{{ $num($snapshot->alternative_diff_percent) }}%</div>
                                @endif
                            </td>
                            <td>
                                @if($matched)
                                    <x-ui.status-chip tone="success" size="sm">{{ __($rp.'.snapshot.matched') }}</x-ui.status-chip>
                                @else
                                    <span class="tw:text-on-surface-variant">{{ __($rp.'.reasons.'.$snapshot->reason_code) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-ui.card>
{!! implode('', $sourceDialogs->getArrayCopy()) !!}

{{--
    Jawaban Supplier Audit read-only (Purchasing & supplier) dengan filter cepat dan bagian yang bisa dilipat.
    Input: $sections dari SupplierAudit::answerSections(); $scale = template skala 0–4 / N/A (default Ya/Tidak).
    Tanpa JS semua bagian tetap terbuka dan terbaca.
--}}
@php
    $scale = (bool) ($scale ?? false);
    $rowMatches = $scale
        ? static fn ($answer) => [
            'low' => $answer->isLowScale(),
            'na' => $answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_NA,
            'empty' => ! $answer->isComplete(),
        ]
        : static fn ($answer) => [
            'no' => $answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_NO,
            'low' => $answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_YES && $answer->score !== null && $answer->score <= 2,
            'empty' => ! $answer->isComplete(),
        ];
    $filterLabels = $scale
        ? [
            'all' => __('supplier_audit.answer_filters.all'),
            'low' => __('supplier_audit.answer_filters.low_scale'),
            'na' => __('supplier_audit.answer_filters.na'),
            'empty' => __('supplier_audit.answer_filters.empty'),
        ]
        : [
            'all' => __('supplier_audit.answer_filters.all'),
            'no' => __('supplier_audit.answer_filters.no'),
            'low' => __('supplier_audit.answer_filters.low'),
            'empty' => __('supplier_audit.answer_filters.empty'),
        ];
    $filterCounts = array_fill_keys(array_keys($filterLabels), 0);
    $sectionFilterCounts = [];
    $parentSiblingsMap = [];
    $rowMatchesMap = [];
    foreach ($sections as $section) {
        if ($section['parent_code'] !== null) {
            $parentSiblingsMap[$section['parent_code']][] = $section['code'];
        }
        $counts = array_fill_keys(array_keys($filterLabels), 0);
        $counts['all'] = $section['answers']->count();
        foreach ($section['answers'] as $answerIdx => $answer) {
            $matches = $rowMatches($answer);
            $rowMatchesMap[$section['code'].':'.$answerIdx] = $matches;
            foreach ($matches as $key => $match) {
                $counts[$key] += $match ? 1 : 0;
            }
        }
        $sectionFilterCounts[$section['code']] = $counts;
        foreach ($counts as $key => $value) {
            $filterCounts[$key] += $value;
        }
    }
    $answersConfig = [
        'sectionCounts' => $sectionFilterCounts,
        'counts' => $filterCounts,
        'parentSiblings' => $parentSiblingsMap,
        'rowMatchesMap' => $rowMatchesMap,
    ];
    $lastParent = null;
@endphp
<div class="tw:grid tw:gap-3" x-data="adasiSupplierAuditAnswers" data-supplier-audit-answers>
    <script type="application/json" data-alpine-config>{!! json_encode($answersConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
        <div class="tw:flex tw:flex-wrap tw:gap-1" role="group" aria-label="{{ __('supplier_audit.answer_filters.label') }}">
            @foreach($filterLabels as $key => $label)
                <button type="button" x-on:click="setFilter(@js($key))" :aria-pressed="isFilterActive(@js($key))" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}"
                    class="ui-focus-ring tw:inline-flex tw:min-h-8 tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:px-2.5 tw:text-ui-xs tw:font-semibold"
                    style="transition-property: background-color, border-color, color; transition-duration: 150ms;"
                    :class="filterBtnClass(@js($key))"
                    data-answer-filter="{{ $key }}">
                    <span>{{ $label }}</span>
                    <span :class="filterCountClass(@js($key))" style="font-variant-numeric: tabular-nums;">{{ $filterCounts[$key] }}</span>
                </button>
            @endforeach
        </div>
        <div class="tw:flex tw:gap-2">
            <x-ui.button type="button" variant="ghost" size="sm" x-on:click="expandAll">{{ __('supplier_audit.answer_filters.expand_all') }}</x-ui.button>
            <x-ui.button type="button" variant="ghost" size="sm" x-on:click="collapseAll">{{ __('supplier_audit.answer_filters.collapse_all') }}</x-ui.button>
        </div>
    </div>

    <p class="tw:m-0 tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:p-4 tw:text-center tw:text-ui-sm tw:text-on-surface-variant" x-show="hasNoMatches" x-cloak role="status">
        {{ __('supplier_audit.answer_filters.none_match') }}
    </p>

    @foreach($sections as $section)
        @if($section['parent_code'] !== null && $section['parent_code'] !== $lastParent)
            @php
                $lastParent = $section['parent_code'];
            @endphp
            <h3 class="tw:m-0 tw:mt-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface" style="text-wrap: balance;"
                x-show="parentVisible(@js($section['parent_code']))">
                {{ $section['parent_code'] }}. {{ $section['parent_title'] }}
            </h3>
        @elseif($section['parent_code'] === null)
            @php $lastParent = $section['code']; @endphp
        @endif

        <details open data-answer-section class="tw:group tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant" x-show="sectionVisible(@js($section['code']))">
            <summary class="ui-focus-ring tw:flex tw:cursor-pointer tw:list-none tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:bg-surface-container tw:px-4 tw:py-2.5">
                <span class="tw:flex tw:items-center tw:gap-2">
                    <x-ui.icon name="chevron-right" size="sm" class="tw:shrink-0 tw:text-on-surface-variant tw:transition-transform tw:group-open:rotate-90" />
                    <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" style="text-wrap: balance;">{{ $section['code'] }}. {{ $section['title'] }}</span>
                </span>
                @if($scale)
                    @php
                        $totals = $section['scale'];
                        $sectionSummary = __('supplier_audit.labels.section_scale', [
                            'total' => $totals['total'],
                            'max' => $totals['max'],
                            'percent' => $totals['achievement'] !== null ? $totals['achievement'].'%' : '—',
                        ]);
                        if ($totals['na'] > 0) {
                            $sectionSummary .= ' · '.__('supplier_audit.labels.na_count').' '.$totals['na'];
                        }
                        if ($totals['empty'] > 0) {
                            $sectionSummary .= ' · '.__('supplier_audit.labels.empty_count').' '.$totals['empty'];
                        }
                    @endphp
                    <span class="tw:text-ui-xs tw:text-on-surface-variant" style="font-variant-numeric: tabular-nums;" data-section-scale>{{ $sectionSummary }}</span>
                @else
                    <span class="tw:text-ui-xs tw:text-on-surface-variant" style="font-variant-numeric: tabular-nums;">
                        {{ __('supplier_audit.labels.yes_count') }} {{ $section['yes'] }} · {{ __('supplier_audit.labels.no_count') }} {{ $section['no'] }} · {{ __('supplier_audit.labels.empty_count') }} {{ $section['empty'] }}
                    </span>
                @endif
            </summary>
            <div class="tw:overflow-x-auto">
                <table class="ui-table tw:align-top tw:m-0 tw:text-ui-sm">
                    <caption class="tw:sr-only">{{ $section['code'] }}. {{ $section['title'] }}</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="tw:w-12">{{ __('supplier_audit.fields.number') }}</th>
                            <th scope="col">{{ __('supplier_audit.fields.criterion') }}</th>
                            @if($scale)
                                <th scope="col" class="tw:w-20 tw:text-end">{{ __('supplier_audit.fields.rating') }}</th>
                            @else
                                <th scope="col" class="tw:w-28">{{ __('supplier_audit.fields.answer') }}</th>
                                <th scope="col" class="tw:w-20 tw:text-end">{{ __('supplier_audit.fields.score') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($section['answers'] as $answerIdx => $answer)
                            @php $matches = $rowMatches($answer); @endphp
                            <tr x-show="rowVisible(@js($section['code'].':'.$answerIdx))" data-answer="{{ $answer->answer ?? 'EMPTY' }}" data-score="{{ $answer->score }}">
                                <td style="font-variant-numeric: tabular-nums;">{{ $scale ? $section['code'].'.'.$answer->criterion_number_snapshot : $answer->criterion_number_snapshot }}</td>
                                <td class="ui-col-data-name" style="text-wrap: pretty;">{{ $answer->criterion_text_snapshot }}</td>
                                @if($scale)
                                    <td class="tw:text-end" style="font-variant-numeric: tabular-nums;">
                                        @if($answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_SCORED)
                                            <span class="tw:font-semibold {{ $matches['low'] ? 'tw:text-error' : 'tw:text-on-surface' }}">{{ $answer->score }}</span>
                                        @elseif($answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_NA)
                                            <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('supplier_audit.fields.na') }}</span>
                                        @else
                                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('supplier_audit.labels.empty_answer') }}</span>
                                        @endif
                                    </td>
                                @else
                                    <td>
                                        @if($answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_YES)
                                            <x-ui.status-chip tone="success" size="sm" icon="check">{{ __('supplier_audit.fields.yes') }}</x-ui.status-chip>
                                        @elseif($answer->answer === \App\Models\SupplierAuditAnswer::ANSWER_NO)
                                            <x-ui.status-chip tone="neutral" size="sm" icon="x">{{ __('supplier_audit.fields.no') }}</x-ui.status-chip>
                                        @else
                                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('supplier_audit.labels.empty_answer') }}</span>
                                        @endif
                                    </td>
                                    <td class="tw:text-end tw:font-semibold {{ $matches['low'] ? 'tw:text-error' : '' }}" style="font-variant-numeric: tabular-nums;">{{ $answer->score ?? '—' }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endforeach
</div>

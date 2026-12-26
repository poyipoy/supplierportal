@extends('layouts.app')
@section('title', __('supplier_audit.title').' · '.$audit->period_label)
@section('page-title', __('supplier_audit.title'))

@section('content')
@php
    // Skala 0–4 / N/A (Checklist Audit Subcont) atau Ya/Tidak + Score 1–5 (template lama).
    $scale = $audit->usesScale();
    $initialAnswers = $audit->answers->mapWithKeys(fn ($answer) => [
        (string) $answer->supplier_audit_criterion_id => $scale
            ? ['rating' => $answer->rating()]
            : ['answer' => $answer->answer, 'score' => $answer->score],
    ]);
    $navSections = $steps->map(fn ($step) => [
        'code' => $step['code'],
        'title' => $step['title'],
        'ids' => $step['sections']->flatMap(fn ($section) => $section['answers']->pluck('supplier_audit_criterion_id'))->map(fn ($id) => (string) $id)->values(),
    ])->values();
    $scoreScale = collect(range(1, 5))->mapWithKeys(fn ($score) => [$score => __('supplier_audit.score_scale.'.$score)]);
    $ratingScale = collect(\App\Models\SupplierAuditAnswer::RATINGS)->map(fn (string $rating) => [
        'value' => $rating,
        'label' => $rating === \App\Models\SupplierAuditAnswer::RATING_NA ? __('supplier_audit.fields.na') : $rating,
        'meaning' => __('supplier_audit.scale.'.strtolower($rating)),
    ]);
    $labels = [
        'progress' => __('supplier_audit.labels.progress', ['filled' => ':filled', 'total' => ':total']),
        'sectionPicker' => __('supplier_audit.form.section_picker', ['current' => ':current', 'total' => ':total']),
        'sectionStates' => [
            'done' => __('supplier_audit.form.section_done'),
            'partial' => __('supplier_audit.form.section_partial'),
            'empty' => __('supplier_audit.form.section_empty'),
            'error' => __('supplier_audit.form.section_error'),
        ],
        'idle' => __('supplier_audit.autosave.idle'),
        'saving' => __('supplier_audit.autosave.saving'),
        'saved' => __('supplier_audit.autosave.saved', ['time' => ':time']),
        'failed' => __('supplier_audit.autosave.failed'),
        'expired' => __('supplier_audit.autosave.session_expired'),
        'incompleteOne' => trans_choice('supplier_audit.form.incomplete', 1, ['count' => ':count']),
        'incompleteMany' => trans_choice('supplier_audit.form.incomplete', 2, ['count' => ':count']),
        'confirmTitle' => __('supplier_audit.confirm.submit_title'),
        'confirmText' => $scale
            ? __('supplier_audit.form.submit_summary_scale', ['scored' => ':scored', 'na' => ':na'])
            : __('supplier_audit.form.submit_summary', ['yes' => ':yes', 'no' => ':no']),
        'confirmYes' => __('supplier_audit.confirm.submit_confirm'),
        'cancel' => __('supplier_audit.actions.close'),
        'allComplete' => __('supplier_audit.form.all_complete'),
        'jumpUnanswered' => __('supplier_audit.form.jump_unanswered'),
    ];
    $config = [
        'scheme' => $scale ? 'scale' : 'yes_no',
        'answers' => $initialAnswers,
        'sections' => $navSections,
        'labels' => $labels,
        'autosaveUrl' => route('local-supplier.supplier-audits.autosave', $audit),
        'savedLabel' => $audit->status !== \App\Models\SupplierAudit::STATUS_ASSIGNED && $audit->updated_at ? $regionalFormatter->businessTime($audit->updated_at, 'H:i') : '',
    ];
@endphp

<div class="tw:grid tw:gap-5 tw:pb-28" x-data="supplierAuditForm" data-ignore-dirty="true" data-supplier-audit-form>
    <script type="application/json" data-alpine-config>{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    <x-ui.page-header :title="__('supplier_audit.title').' · '.$audit->period_label" :description="$audit->template?->title" :eyebrow="__('supplier_audit.eyebrow')">
        <x-slot:status>
            <x-ui.status-chip :tone="\App\Support\StatusHelper::supplierAuditTone($audit->status)">{{ \App\Support\StatusHelper::supplierAuditLabel($audit->status) }}</x-ui.status-chip>
            @if($audit->isLate())
                <x-ui.status-chip tone="error" icon="clock">{{ __('supplier_audit.labels.late') }}</x-ui.status-chip>
            @endif
        </x-slot:status>
        <x-slot:meta>
            <span style="font-variant-numeric: tabular-nums;">
                {{ __('supplier_audit.fields.due_date') }}:
                <strong class="tw:text-on-surface">{{ $audit->due_date ? $regionalFormatter->date($audit->due_date) : __('supplier_audit.fields.no_deadline') }}</strong>
                @if($audit->dueRelativeLabel())
                    <span class="{{ $audit->isLate() ? 'tw:font-semibold tw:text-error' : '' }}">({{ $audit->dueRelativeLabel() }})</span>
                @endif
            </span>
        </x-slot:meta>
        <x-slot:actions>
            <x-ui.button :href="route('local-supplier.supplier-audits.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('supplier_audit.actions.back_to_list') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if($invoiceBlocked)
        <x-ui.alert tone="warning" :title="__('supplier_audit.invoice_block.banner_title')" data-supplier-audit-invoice-block>{{ __('supplier_audit.invoice_block.edit_notice') }}</x-ui.alert>
    @endif
    @if($audit->status === \App\Models\SupplierAudit::STATUS_REVISION_REQUESTED && $audit->revision_note)
        <x-ui.alert tone="warning" :title="__('supplier_audit.fields.revision_note')">{{ $audit->revision_note }}</x-ui.alert>
    @endif

    {{-- HP/tablet: pemilih bagian sticky menggantikan navigasi kiri (U5). --}}
    <div class="tw:sticky tw:top-14 tw:z-10 tw:flex tw:items-center tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-1.5 tw:lg:hidden">
        <button type="button" class="ui-focus-ring tw:flex tw:min-h-11 tw:min-w-0 tw:flex-1 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:text-start tw:text-ui-sm tw:font-semibold tw:text-on-surface"
            x-on:click="openSectionsDialog" aria-haspopup="dialog">
            <span class="tw:min-w-0 tw:flex-1 tw:truncate" x-text="sectionPickerLabel"></span>
            <x-ui.icon name="chevron-down" size="sm" class="tw:shrink-0" />
        </button>
        <span class="tw:shrink-0 tw:text-ui-xs tw:text-on-surface-variant" style="font-variant-numeric: tabular-nums;" x-text="progressFraction">{{ $progress['filled'] }}/{{ $progress['total'] }}</span>
    </div>

    <div class="tw:grid tw:gap-6 tw:lg:grid-cols-[17rem_minmax(0,1fr)]">
        {{-- Navigasi bagian (desktop): panel setinggi ruang antara navbar dan action bar; daftar bergulir sendiri. --}}
        <aside class="tw:hidden tw:min-w-0 tw:lg:block">
            <nav class="tw:sticky tw:top-20 tw:flex tw:flex-col tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface"
                style="max-height: calc(100dvh - 11rem);" aria-labelledby="audit-nav-title" data-section-nav>
                <div class="tw:grid tw:shrink-0 tw:gap-2 tw:border-b tw:border-outline-variant tw:px-3 tw:py-3">
                    <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-2">
                        <h2 id="audit-nav-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier_audit.form.sections') }}</h2>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant" style="font-variant-numeric: tabular-nums;" x-text="progressFraction">{{ $progress['filled'] }}/{{ $progress['total'] }}</span>
                    </div>
                    <progress class="ui-progress tw:h-1.5 tw:w-full"
                        value="{{ $progress['filled'] }}" :value="filled" max="{{ max(1, (int) $progress['total']) }}" :max="maxTotal"
                        aria-label="{{ __('supplier_audit.fields.progress') }}"></progress>
                </div>

                <ol class="ui-scrollable-list tw:m-0 tw:flex tw:min-h-0 tw:flex-1 tw:list-none tw:flex-col tw:gap-px tw:overflow-y-auto tw:overscroll-contain tw:p-1.5" data-section-nav-list>
                    @foreach($navSections as $section)
                        <li class="tw:min-w-0">
                            <a href="#bagian-{{ str_replace('.', '-', $section['code']) }}" x-on:click.prevent="goToSection(@js($section['code']))" data-nav-code="{{ $section['code'] }}"
                                title="{{ $section['code'] }}. {{ $section['title'] }}"
                                class="ui-focus-ring tw:flex tw:min-h-9 tw:min-w-0 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:px-2 tw:py-1.5 tw:text-ui-xs tw:no-underline"
                                style="transition-property: background-color, color; transition-duration: 150ms;"
                                :class="navLinkClass(@js($section['code']))"
                                :aria-current="navAriaCurrent(@js($section['code']))">
                                <span class="tw:inline-flex tw:h-[1.125rem] tw:w-[1.125rem] tw:shrink-0 tw:items-center tw:justify-center tw:rounded-full tw:border"
                                    :class="sectionDotClass({{ $loop->index }})" aria-hidden="true">
                                    <span x-show="sectionIsDone({{ $loop->index }})" x-cloak class="tw:inline-flex"><x-ui.icon name="check" size="xs" /></span>
                                    <span x-show="sectionIsError({{ $loop->index }})" x-cloak class="tw:text-ui-xs tw:font-bold tw:leading-none">!</span>
                                    <span x-show="sectionIsPartial({{ $loop->index }})" x-cloak class="tw:h-1.5 tw:w-1.5 tw:rounded-full tw:bg-primary"></span>
                                </span>
                                <span class="tw:w-5 tw:shrink-0 tw:text-end" style="font-variant-numeric: tabular-nums;">{{ $section['code'] }}</span>
                                <span class="tw:min-w-0 tw:flex-1 tw:truncate">{{ $section['title'] }}</span>
                                <span class="tw:shrink-0 tw:text-ui-xs" style="font-variant-numeric: tabular-nums;"
                                    :class="sectionCountClass({{ $loop->index }})"
                                    x-text="sectionFraction({{ $loop->index }}, {{ count($section['ids']) }})">0/{{ count($section['ids']) }}</span>
                                <span class="tw:sr-only" x-text="sectionStateLabelByIndex({{ $loop->index }})"></span>
                            </a>
                        </li>
                    @endforeach
                </ol>

                <div class="tw:shrink-0 tw:border-t tw:border-outline-variant tw:p-2">
                    <x-ui.button type="button" variant="outline" size="sm" class="tw:w-full tw:justify-center" x-on:click="jumpToUnanswered" x-bind:disabled="isAllComplete">
                        <x-ui.icon name="arrow-down-to-line" size="sm" />
                        <span x-text="jumpButtonLabel">{{ __('supplier_audit.form.jump_unanswered') }}</span>
                    </x-ui.button>
                </div>
            </nav>
        </aside>

        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-5">
            {{-- Panduan Score (U4) & pintasan (U9) --}}
            <div class="tw:grid tw:items-start tw:gap-2 tw:md:grid-cols-2">
                <details open class="tw:group tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface" data-score-guide
                    x-data="adasiSupplierAuditScoreGuide"
                    x-on:toggle="handleToggle">
                    <summary class="ui-focus-ring tw:flex tw:min-h-10 tw:cursor-pointer tw:list-none tw:items-center tw:gap-2 tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        <x-ui.icon name="chevron-right" size="sm" class="tw:transition-transform tw:group-open:rotate-90" />
                        {{ $scale ? __('supplier_audit.scale.title') : __('supplier_audit.score_scale.title') }}
                    </summary>
                    <div class="tw:px-3 tw:pb-3">
                        <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant">{{ $scale ? __('supplier_audit.scale.intro') : __('supplier_audit.score_scale.intro') }}</p>
                        <dl class="tw:m-0 tw:grid {{ $scale ? 'tw:grid-cols-[2rem_1fr]' : 'tw:grid-cols-[1.5rem_1fr]' }} tw:gap-x-2 tw:gap-y-1 tw:text-ui-xs">
                            @if($scale)
                                @foreach($ratingScale as $option)
                                    <dt class="tw:font-semibold tw:text-on-surface" style="font-variant-numeric: tabular-nums;">{{ $option['label'] }}</dt>
                                    <dd class="tw:m-0 tw:text-on-surface-variant">{{ $option['meaning'] }}</dd>
                                @endforeach
                            @else
                                @foreach($scoreScale as $score => $meaning)
                                    <dt class="tw:font-semibold tw:text-on-surface" style="font-variant-numeric: tabular-nums;">{{ $score }}</dt>
                                    <dd class="tw:m-0 tw:text-on-surface-variant">{{ $meaning }}</dd>
                                @endforeach
                            @endif
                        </dl>
                    </div>
                </details>
                <details class="tw:group tw:hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:md:block">
                    <summary class="ui-focus-ring tw:flex tw:min-h-10 tw:cursor-pointer tw:list-none tw:items-center tw:gap-2 tw:px-3 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        <x-ui.icon name="chevron-right" size="sm" class="tw:transition-transform tw:group-open:rotate-90" />
                        {{ __('supplier_audit.form.shortcuts_title') }}
                    </summary>
                    <p class="tw:m-0 tw:px-3 tw:pb-3 tw:text-ui-xs tw:text-on-surface-variant">{{ $scale ? __('supplier_audit.form.shortcuts_scale') : __('supplier_audit.form.shortcuts') }}</p>
                </details>
            </div>

            <form method="POST" action="{{ route('local-supplier.supplier-audits.update', $audit) }}" data-async-submit x-ref="form" novalidate
                x-on:adasi:form-errors="onFormErrors($event)" x-on:adasi:form-settled="submitting = false" class="tw:grid tw:min-w-0 tw:gap-6">
                @csrf
                @method('PUT')
                <input type="hidden" name="action" value="submit">

                @foreach($steps as $step)
                    <section id="bagian-{{ str_replace('.', '-', $step['code']) }}" data-section-code="{{ $step['code'] }}" class="tw:grid tw:scroll-mt-28 tw:gap-3"
                        aria-labelledby="audit-heading-{{ str_replace('.', '-', $step['code']) }}">
                        <h2 id="audit-heading-{{ str_replace('.', '-', $step['code']) }}" tabindex="-1" class="tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface tw:focus:outline-hidden" style="text-wrap: balance;">
                            {{ $step['code'] }}. {{ $step['title'] }}
                        </h2>

                        @foreach($step['sections'] as $section)
                            <x-ui.card padding="none" class="ui-audit-list-card">
                                @if($section['parent_code'] !== null)
                                    <h3 class="tw:m-0 tw:border-b tw:border-outline-variant tw:px-4 tw:py-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ $section['code'] }}. {{ $section['title'] }}
                                    </h3>
                                @endif
                                <ol class="tw:m-0 tw:list-none tw:divide-y tw:divide-outline-variant tw:p-0">
                                    @foreach($section['answers'] as $answer)
                                        @php
                                            $cid = (string) $answer->supplier_audit_criterion_id;
                                            $ref = __('supplier_audit.fields.criterion_ref', ['section' => $section['code'], 'number' => $answer->criterion_number_snapshot]);
                                        @endphp
                                        {{-- Sorotan latar dan ring fokus inset menandai baris kriteria yang aktif. --}}
                                        <li tabindex="0" data-criterion-row="{{ $cid }}" x-on:keydown="onRowKeydown($event, '{{ $cid }}')"
                                            class="ui-audit-row tw:scroll-mt-28 tw:px-4 tw:py-3 tw:focus-within:bg-surface-container tw:focus-visible:outline-2 tw:focus-visible:outline-offset-[-2px] tw:focus-visible:outline-primary"
                                            style="transition-property: background-color; transition-duration: 150ms;"
                                            :class="rowBgClass('{{ $cid }}')">
                                            <p id="crit-{{ $cid }}-text" class="tw:m-0 tw:flex tw:gap-2 tw:text-ui-sm tw:text-on-surface" style="text-wrap: pretty;">
                                                <span class="tw:w-6 tw:shrink-0 tw:font-semibold" style="font-variant-numeric: tabular-nums;">{{ $answer->criterion_number_snapshot }}.</span>
                                                <span>{{ $answer->criterion_text_snapshot }}</span>
                                            </p>

                                            @if($scale)
                                            {{-- Skala 0–4 / N/A: satu pilihan per kriteria; nilai kosong dikirim lebih dulu, radio terpilih menimpanya. --}}
                                            <input type="hidden" name="answers[{{ $cid }}][rating]" value="">

                                            <div class="ui-audit-controls ui-audit-controls--scale">
                                                <div class="ui-audit-scale tw:inline-flex tw:w-full tw:sm:w-auto tw:rounded-ui-sm tw:border tw:border-[var(--ui-input-border)] tw:aria-[invalid=true]:border-error tw:bg-surface"
                                                    role="radiogroup" aria-labelledby="crit-{{ $cid }}-text" aria-invalid="false" data-rating-group
                                                    :aria-invalid="rowInvalidAttr('{{ $cid }}')"
                                                    :aria-describedby="rowDescribedBy('{{ $cid }}')">
                                                    @foreach($ratingScale as $option)
                                                        @php $optionId = 'r'.$cid.'-'.strtolower($option['value']); @endphp
                                                        <span class="ui-audit-scale__item tw:flex tw:flex-1 tw:sm:flex-none @if(! $loop->first) tw:border-s tw:border-outline-variant @endif">
                                                            <input type="radio" class="tw:sr-only tw:peer" name="answers[{{ $cid }}][rating]" id="{{ $optionId }}" value="{{ $option['value'] }}" autocomplete="off"
                                                                @checked($answer->rating() === $option['value'])
                                                                :checked="ratingChecked('{{ $cid }}', @js($option['value']))"
                                                                x-on:change="setRating('{{ $cid }}', @js($option['value']))">
                                                            <label class="ui-audit-scale__option tw:flex tw:w-full tw:min-h-11 tw:sm:min-h-9 tw:sm:min-w-9 tw:items-center tw:justify-center tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:cursor-pointer tw:select-none tw:hover:bg-surface-container tw:peer-checked:bg-primary tw:peer-checked:hover:bg-primary tw:peer-checked:text-primary-foreground" for="{{ $optionId }}" title="{{ $option['label'] }} — {{ $option['meaning'] }}" style="font-variant-numeric: tabular-nums;">
                                                                <span aria-hidden="true">{{ $option['label'] }}</span>
                                                                <span class="tw:sr-only">{{ $option['value'] === \App\Models\SupplierAuditAnswer::RATING_NA ? $option['label'] : __('supplier_audit.labels.rating_option', ['score' => $option['value']]) }}: {{ $option['meaning'] }}</span>
                                                            </label>
                                                        </span>
                                                    @endforeach
                                                </div>
                                            </div>

                                            <p id="crit-{{ $cid }}-error" class="ui-audit-row__error tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"
                                                x-show="rowFlagged('{{ $cid }}')" x-cloak
                                                x-text="ratingErrorText('{{ $cid }}', @js(__('supplier_audit.errors.rating_required', ['criterion' => $ref])))"></p>
                                            @else
                                            {{-- Nilai kosong dikirim lebih dulu; radio terpilih menimpanya. --}}
                                            <input type="hidden" name="answers[{{ $cid }}][answer]" value="">
                                            <input type="hidden" name="answers[{{ $cid }}][score]" value="">

                                            <div class="ui-audit-controls">
                                                <div class="ui-audit-yn" role="radiogroup" aria-labelledby="crit-{{ $cid }}-text" aria-invalid="false"
                                                    :aria-invalid="ynInvalidAttr('{{ $cid }}')"
                                                    :aria-describedby="ynDescribedBy('{{ $cid }}')"
                                                    :class="ynInvalidClass('{{ $cid }}')">
                                                    <input type="radio" class="ui-audit-yn__input" name="answers[{{ $cid }}][answer]" id="a{{ $cid }}-yes" value="YES" autocomplete="off"
                                                        @checked($answer->answer === 'YES') :checked="answerYesChecked('{{ $cid }}')" x-on:change="setAnswer('{{ $cid }}', 'YES')">
                                                    <label class="ui-audit-yn__option ui-audit-yn__option--yes" for="a{{ $cid }}-yes">
                                                        <span class="ui-audit-yn__icon" aria-hidden="true"><x-ui.icon name="check" size="xs" /></span>
                                                        <span class="ui-audit-yn__label">{{ __('supplier_audit.fields.yes') }}</span>
                                                    </label>
                                                    <input type="radio" class="ui-audit-yn__input" name="answers[{{ $cid }}][answer]" id="a{{ $cid }}-no" value="NO" autocomplete="off"
                                                        @checked($answer->answer === 'NO') :checked="answerNoChecked('{{ $cid }}')" x-on:change="setAnswer('{{ $cid }}', 'NO')">
                                                    <label class="ui-audit-yn__option ui-audit-yn__option--no" for="a{{ $cid }}-no">
                                                        <span class="ui-audit-yn__icon" aria-hidden="true"><x-ui.icon name="x" size="xs" /></span>
                                                        <span class="ui-audit-yn__label">{{ __('supplier_audit.fields.no') }}</span>
                                                    </label>
                                                </div>

                                                {{-- U3: Score hanya muncul setelah Ya; slot kanan tetap dicadangkan di desktop. --}}
                                                <div class="ui-audit-controls__score">
                                                    <div class="ui-audit-scale tw:inline-flex tw:w-full tw:sm:w-auto tw:rounded-ui-sm tw:border tw:border-[var(--ui-input-border)] tw:aria-[invalid=true]:border-error tw:bg-surface" role="radiogroup" aria-label="{{ __('supplier_audit.fields.score') }} — {{ $ref }}" aria-invalid="false"
                                                        :aria-invalid="scoreInvalidAttr('{{ $cid }}')"
                                                        :aria-describedby="scoreDescribedBy('{{ $cid }}')"
                                                        x-show="isYesAnswer('{{ $cid }}')"
                                                        x-transition:enter="tw:transition tw:duration-150 tw:ease-out" x-transition:enter-start="tw:opacity-0" x-transition:enter-end="tw:opacity-100"
                                                        @if($answer->answer !== 'YES') style="display: none;" @endif>
                                                        @foreach($scoreScale as $score => $meaning)
                                                            <span class="ui-audit-scale__item tw:flex tw:flex-1 tw:sm:flex-none @if(! $loop->first) tw:border-s tw:border-outline-variant @endif">
                                                                <input type="radio" class="tw:sr-only tw:peer" name="answers[{{ $cid }}][score]" id="s{{ $cid }}-{{ $score }}" value="{{ $score }}" autocomplete="off"
                                                                    @checked($answer->score === $score) @disabled($answer->answer !== 'YES')
                                                                    :checked="scoreChecked('{{ $cid }}', {{ $score }})"
                                                                    :disabled="scoreDisabled('{{ $cid }}')"
                                                                    x-on:change="setScore('{{ $cid }}', {{ $score }})">
                                                                <label class="ui-audit-scale__option tw:flex tw:w-full tw:min-h-11 tw:sm:min-h-9 tw:sm:min-w-9 tw:items-center tw:justify-center tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:transition-colors tw:cursor-pointer tw:select-none tw:hover:bg-surface-container tw:peer-checked:bg-primary tw:peer-checked:hover:bg-primary tw:peer-checked:text-primary-foreground tw:peer-disabled:opacity-50 tw:peer-disabled:cursor-not-allowed" for="s{{ $cid }}-{{ $score }}" title="{{ $score }} — {{ $meaning }}" style="font-variant-numeric: tabular-nums;">
                                                                    <span aria-hidden="true">{{ $score }}</span>
                                                                    <span class="tw:sr-only">{{ __('supplier_audit.labels.score_option', ['score' => $score]) }}: {{ $meaning }}</span>
                                                                </label>
                                                            </span>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            </div>

                                            <p id="crit-{{ $cid }}-error" class="ui-audit-row__error tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"
                                                x-show="rowFlagged('{{ $cid }}')" x-cloak
                                                x-text="ynErrorText('{{ $cid }}', @js(__('supplier_audit.errors.score_required', ['criterion' => $ref])), @js(__('supplier_audit.errors.answer_required', ['criterion' => $ref])))"></p>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            </x-ui.card>
                        @endforeach
                    </section>
                @endforeach
            </form>
        </div>
    </div>

    <x-ui.action-bar>
        <div class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
            <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-2 tw:text-ui-xs" role="status" aria-live="polite" data-autosave-status>
                <span class="tw:truncate" :class="saveStatusClass" x-text="saveStatusText">{{ $config['savedLabel'] ? __('supplier_audit.autosave.saved', ['time' => $config['savedLabel']]) : __('supplier_audit.autosave.idle') }}</span>
                <x-ui.button type="button" variant="outline" size="sm" x-show="isSaveFailed" x-cloak x-on:click="retryNow">{{ __('supplier_audit.autosave.retry') }}</x-ui.button>
                <x-ui.button type="button" variant="outline" size="sm" x-show="isSaveExpired" x-cloak x-on:click="reloadPage">{{ __('supplier_audit.autosave.reload') }}</x-ui.button>
            </div>
            <div class="tw:flex tw:items-center tw:gap-2">
                <span class="tw:hidden tw:text-ui-xs tw:text-on-surface-variant tw:sm:inline" style="font-variant-numeric: tabular-nums;" x-text="progressLabel">{{ __('supplier_audit.labels.progress', $progress) }}</span>
                <x-ui.button type="button" variant="outline" class="tw:lg:hidden" x-on:click="jumpToUnanswered" x-bind:disabled="isAllComplete" :label="__('supplier_audit.form.jump_unanswered')" :icon-only="true">
                    <x-ui.icon name="arrow-down-to-line" size="sm" />
                </x-ui.button>
                <x-ui.button type="button" variant="primary" x-on:click="submit" x-bind:disabled="submitDisabled" data-supplier-audit-submit>
                    <x-ui.icon name="send" size="sm" />
                    <span>{{ __('supplier_audit.actions.submit') }}</span>
                </x-ui.button>
            </div>
        </div>
    </x-ui.action-bar>

    {{-- Daftar bagian untuk layar kecil --}}
    <x-ui.dialog name="supplier-audit-sections" :title="__('supplier_audit.form.sections')" max-width="md">
        <ol class="tw:m-0 tw:grid tw:grid-cols-[minmax(0,1fr)] tw:list-none tw:gap-1 tw:p-0">
            @foreach($navSections as $section)
                <li class="tw:min-w-0">
                    <button type="button" x-on:click="goToSection(@js($section['code']))"
                        :aria-current="navAriaCurrent(@js($section['code']))"
                        :class="mobileSectionClass(@js($section['code']))"
                        class="ui-focus-ring tw:flex tw:min-h-11 tw:w-full tw:items-center tw:gap-3 tw:rounded-ui-sm tw:border tw:px-3 tw:py-2 tw:text-start tw:text-ui-sm">
                        <span class="tw:min-w-0 tw:flex-1">{{ $section['code'] }}. {{ $section['title'] }}</span>
                        <span class="tw:shrink-0 tw:text-ui-xs tw:text-on-surface-variant" style="font-variant-numeric: tabular-nums;" x-text="sectionMobileMeta({{ $loop->index }}, {{ count($section['ids']) }})"></span>
                    </button>
                </li>
            @endforeach
        </ol>
    </x-ui.dialog>
</div>
@endsection

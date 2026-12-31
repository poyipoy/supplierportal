@php
    $mode = $mode ?? 'supplier'; // 'supplier' | 'internal'
    $isInternal = $mode === 'internal';
    $reviewRouteName = $reviewRouteName ?? null;
    $returnTo = ($returnTo ?? 'profile') === 'scorecard' ? 'scorecard' : 'profile';
    $statusToneMap = [
        'active' => 'success',
        'pending' => 'warning',
        'expired' => 'error',
        'unreadable' => 'error',
        'rejected' => 'error',
        'missing' => 'neutral',
    ];
    $totalActivePoints = collect($legalSummary)->sum(fn (array $slot): int => $slot['active'] !== null ? (int) $slot['points'] : 0);
@endphp

<section aria-labelledby="import-legal-docs-heading" class="tw:grid tw:gap-4">
    <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
        <div class="tw:min-w-0">
            <h2 id="import-legal-docs-heading" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">
                {{ __('scorecard.legal.title') }}
            </h2>
            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                {{ $isInternal ? __('scorecard.legal.internal_subtitle') : __('scorecard.legal.supplier_subtitle') }}
            </p>
        </div>
        <div class="tw:flex tw:items-center tw:gap-2">
            <span class="ui-status-chip {{ $totalActivePoints >= 100 ? 'ui-status-chip--success' : ($totalActivePoints > 0 ? 'ui-status-chip--info' : 'ui-status-chip--neutral') }} ui-tabular-nums">
                {{ __('scorecard.legal.active_points_summary', ['points' => $totalActivePoints]) }}
            </span>
        </div>
    </div>

    <div class="tw:grid tw:gap-3 tw:lg:grid-cols-3">
        @foreach($legalSummary as $docType => $slot)
            @php
                $activeDoc = $slot['active'];
                $pendingDoc = $slot['pending'];
                $latestDoc = $slot['latest'];
                $effectiveStatus = (string) $slot['effective_status'];
                $chipTone = $statusToneMap[$effectiveStatus] ?? 'neutral';
                $formIdPrefix = 'legal-doc-'.$docType;
            @endphp
            <article class="tw:flex tw:flex-col tw:justify-between tw:gap-3 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-4">
                <div class="tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <h3 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">
                                {{ __('scorecard.legal.types.'.$docType) }}
                            </h3>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                {{ __('scorecard.legal.weight_points', ['points' => $slot['points']]) }}
                            </p>
                        </div>
                        <x-ui.status-chip :tone="$chipTone" size="sm">
                            {{ __('scorecard.legal.statuses.'.$effectiveStatus) }}
                        </x-ui.status-chip>
                    </div>

                    @if($activeDoc !== null)
                        <dl class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-3 tw:gap-y-1 tw:text-ui-xs">
                            <dt class="tw:font-normal tw:text-on-surface-variant">{{ __('scorecard.legal.fields.document_number') }}</dt>
                            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface tw:wrap-break-word">{{ $activeDoc->document_number ?: '—' }}</dd>
                            <dt class="tw:font-normal tw:text-on-surface-variant">{{ __('scorecard.legal.fields.expires_at') }}</dt>
                            <dd class="tw:m-0 ui-tabular-nums tw:text-on-surface">
                                {{ $activeDoc->expires_at ? $regionalFormatter->date($activeDoc->expires_at) : __('scorecard.legal.no_expiry') }}
                            </dd>
                            <dt class="tw:font-normal tw:text-on-surface-variant">{{ __('scorecard.legal.fields.file') }}</dt>
                            <dd class="tw:m-0 tw:truncate">
                                @if($activeDoc->attachment)
                                    <a
                                        href="{{ route('attachments.show', $activeDoc->attachment) }}"
                                        data-pdf-preview
                                        data-pdf-title="{{ __('scorecard.legal.types.'.$docType) }}"
                                        data-pdf-filename="{{ $activeDoc->attachment->file_name }}"
                                        class="ui-focus-ring tw:text-primary tw:underline tw:underline-offset-2 tw:font-semibold"
                                    >{{ $activeDoc->attachment->file_name }}</a>
                                @else
                                    —
                                @endif
                            </dd>
                        </dl>
                    @elseif($latestDoc !== null && $latestDoc->isRejected())
                        <div class="tw:rounded-ui-sm tw:border tw:border-error tw:bg-error-container tw:text-on-error-container tw:p-2.5 tw:text-ui-xs">
                            <div class="tw:font-semibold tw:text-on-error-container">{{ __('scorecard.legal.rejected_notice') }}</div>
                            @if($latestDoc->review_notes)
                                <div class="tw:mt-1 tw:text-on-error-container">{{ $latestDoc->review_notes }}</div>
                            @endif
                        </div>
                    @elseif($latestDoc !== null && $latestDoc->isVerified() && $latestDoc->isExpiredOn())
                        <div class="tw:rounded-ui-sm tw:border tw:border-error tw:bg-error-container tw:text-on-error-container tw:p-2.5 tw:text-ui-xs">
                            {{ __('scorecard.legal.expired_notice', ['date' => $regionalFormatter->date($latestDoc->expires_at)]) }}
                        </div>
                    @elseif($pendingDoc === null)
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('scorecard.legal.empty_slot') }}
                        </p>
                    @endif

                    @if($pendingDoc !== null)
                        <div class="tw:rounded-ui-sm tw:border tw:border-warning tw:bg-warning-container tw:text-on-warning-container tw:p-2.5 tw:grid tw:gap-2 tw:text-ui-xs">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-1">
                                <span class="tw:font-semibold tw:text-on-warning-container">{{ __('scorecard.legal.pending_review_heading') }}</span>
                                <span class="tw:text-on-warning-container ui-tabular-nums">
                                    {{ $regionalFormatter->timestamp($pendingDoc->created_at, 'datetime_comma') }}
                                </span>
                            </div>
                            <div class="tw:text-on-warning-container">
                                @if($pendingDoc->document_number)
                                    <span>{{ __('scorecard.legal.fields.document_number') }}: <strong class="tw:text-on-warning-container">{{ $pendingDoc->document_number }}</strong> · </span>
                                @endif
                                <span>{{ __('scorecard.legal.fields.expires_at') }}: <strong class="tw:text-on-warning-container ui-tabular-nums">{{ $pendingDoc->expires_at ? $regionalFormatter->date($pendingDoc->expires_at) : __('scorecard.legal.no_expiry') }}</strong></span>
                            </div>
                            @if($pendingDoc->attachment)
                                <div>
                                    <a
                                        href="{{ route('attachments.show', $pendingDoc->attachment) }}"
                                        data-pdf-preview
                                        data-pdf-title="{{ __('scorecard.legal.types.'.$docType) }}"
                                        data-pdf-filename="{{ $pendingDoc->attachment->file_name }}"
                                        class="ui-focus-ring tw:text-primary tw:underline tw:underline-offset-2 tw:font-semibold"
                                    >{{ $pendingDoc->attachment->file_name }}</a>
                                </div>
                            @endif

                            @if($isInternal && $reviewRouteName !== null)
                                <div class="tw:flex tw:flex-wrap tw:items-start tw:gap-2 tw:pt-1">
                                    <form
                                        method="POST"
                                        action="{{ route($reviewRouteName, $pendingDoc) }}"
                                        data-adasi-confirm-submit="confirm"
                                        data-confirm-use-button-submit="true"
                                        data-confirm-title="{{ __('scorecard.legal.confirm_approve_title') }}"
                                        data-confirm-text="{{ __('scorecard.legal.confirm_approve_body', ['doc' => __('scorecard.legal.types.'.$docType)]) }}"
                                        data-confirm-ok="{{ __('scorecard.legal.actions.approve') }}"
                                        data-confirm-cancel="{{ __('common.actions.cancel') }}"
                                    >
                                        @csrf
                                        <input type="hidden" name="decision" value="approve">
                                        <input type="hidden" name="return_to" value="{{ $returnTo }}">
                                        <x-ui.button type="submit" variant="primary" size="sm">
                                            <x-ui.icon name="check" size="sm" />
                                            <span>{{ __('scorecard.legal.actions.approve') }}</span>
                                        </x-ui.button>
                                    </form>

                                    <details class="tw:w-full">
                                        <summary class="ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:cursor-pointer tw:list-none tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-error tw:hover:bg-surface-container">
                                            <x-ui.icon name="x" size="sm" />
                                            <span>{{ __('scorecard.legal.actions.reject') }}</span>
                                        </summary>
                                        <form
                                            method="POST"
                                            action="{{ route($reviewRouteName, $pendingDoc) }}"
                                            class="tw:mt-2 tw:grid tw:gap-2"
                                            data-async-submit
                                            novalidate
                                        >
                                            @csrf
                                            <input type="hidden" name="decision" value="reject">
                                            <input type="hidden" name="return_to" value="{{ $returnTo }}">
                                            <x-ui.textarea
                                                name="review_notes"
                                                id="reject-legal-{{ $pendingDoc->hash }}"
                                                :label="__('scorecard.legal.fields.review_notes')"
                                                :placeholder="__('scorecard.legal.placeholders.review_notes')"
                                                rows="2"
                                                maxlength="1000"
                                                required
                                            />
                                            <div class="tw:flex tw:justify-end">
                                                <x-ui.button type="submit" variant="danger" size="sm">
                                                    {{ __('scorecard.legal.actions.confirm_reject') }}
                                                </x-ui.button>
                                            </div>
                                        </form>
                                    </details>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <details class="tw:border-t tw:border-outline-variant tw:pt-2.5" @if($errors->hasAny(['file', 'doc_type', 'document_number', 'expires_at']) && old('doc_type') === $docType) open @endif>
                    <summary class="ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:cursor-pointer tw:list-none tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-surface-container">
                        <x-ui.icon name="upload" size="sm" />
                        <span>{{ $activeDoc ? __('scorecard.legal.actions.renew') : __('scorecard.legal.actions.upload') }}</span>
                    </summary>
                    <form
                        method="POST"
                        action="{{ $uploadAction }}"
                        enctype="multipart/form-data"
                        class="tw:mt-3 tw:grid tw:gap-3"
                        data-async-submit
                        novalidate
                    >
                        @csrf
                        <input type="hidden" name="doc_type" value="{{ $docType }}">
                        <input type="hidden" name="return_to" value="{{ $returnTo }}">
                        <x-ui.input
                            name="document_number"
                            id="{{ $formIdPrefix }}-number"
                            :label="__('scorecard.legal.fields.document_number')"
                            :placeholder="__('scorecard.legal.placeholders.document_number')"
                            maxlength="120"
                        />
                        <x-ui.date-picker
                            name="expires_at"
                            id="{{ $formIdPrefix }}-expires"
                            :label="__('scorecard.legal.fields.expires_at_optional')"
                        />
                        <x-ui.file-upload
                            variant="infor"
                            name="file"
                            id="{{ $formIdPrefix }}-file"
                            :label="__('scorecard.legal.fields.file')"
                            accept=".pdf,.jpg,.jpeg,.png"
                            :allowed-extensions="['pdf', 'jpg', 'jpeg', 'png']"
                            :max-size-mb="10"
                            required
                        />
                        <div class="tw:flex tw:justify-end">
                            <x-ui.button type="submit" variant="primary" size="sm">
                                <x-ui.icon name="send" size="sm" />
                                <span>{{ $isInternal ? __('scorecard.legal.actions.upload_and_verify') : __('scorecard.legal.actions.submit_for_verification') }}</span>
                            </x-ui.button>
                        </div>
                    </form>
                </details>
            </article>
        @endforeach
    </div>
</section>

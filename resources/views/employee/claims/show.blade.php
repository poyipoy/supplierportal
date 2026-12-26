@extends('layouts.app')
@section('title', __('ga.detail.title', ['number' => $claim->claim_number]))
@section('page-title', $claim->claim_number)

@php
    use App\Models\GaClaim;
    use App\Support\Pdf\FormDocument;
    use App\Support\StatusHelper;

    $resolvedBackUrl = $backUrl ?? route($routePrefix.'.index');
    $claim->loadMissing(['updItems', 'entertainmentDetails.relations', 'advanceClaim.entertainmentDetails.relations', 'advanceSettlement.shortfallClaim.paymentVoucher']);
    $claimBank = $claim->resolvedBankDetails();
    $sfClaim = $claim->advanceSettlement?->shortfallClaim;

    $entertainmentCount = $claim->resolvedEntertainmentDetails()->count();
    $hasLines = $claim->isUpd() || $claim->updItems->isNotEmpty() || $claim->isEntertainmentSales() || $entertainmentCount > 0;
    $hasSettlement = $claim->isAdvanceRequest() || ($claim->isAdvanceShortfall() && $claim->advanceClaim !== null);
    $canResubmit = $claim->status === GaClaim::STATUS_NEED_REVISION && auth()->user()?->can('resubmit', $claim);

    $topTabs = [['id' => 'claim-record', 'label' => __('ga.record.tab_claim')]];
    if ($canResubmit) {
        $topTabs[] = ['id' => 'claim-resubmit', 'label' => __('ga.record.tab_resubmit')];
    }
    $topActive = $canResubmit && $errors->any() ? 'claim-resubmit' : 'claim-record';

    $bottomTabs = [];
    if ($hasLines) {
        $bottomTabs[] = ['id' => 'claim-lines', 'label' => __('ga.record.tab_lines'), 'count' => $claim->updItems->count() ?: $entertainmentCount];
    }
    if ($hasSettlement) {
        $bottomTabs[] = ['id' => 'claim-settlement', 'label' => __('ga.record.tab_settlement')];
    }
    $bottomTabs[] = ['id' => 'claim-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $claim->documents->count()];
    $bottomTabs[] = ['id' => 'claim-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $claim->statusHistories->count()];
    $bottomActive = $bottomTabs[0]['id'];

    $documentGrid = $claim->documents->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::gaClaimDocuments($claim->documents, $regionalFormatter);
    $extrasData = [
        'claim' => $claim,
        'settleUrl' => \Illuminate\Support\Facades\Route::has($routePrefix.'.settlement.create') && auth()->user()->can('settle', $claim) ? route($routePrefix.'.settlement.create', $claim) : null,
        'verifyUrl' => null,
        'nominativePrintUrl' => $claim->paymentVoucher ? route($routePrefix.'.voucher.print', $claim) : null,
        'shortfallShowUrl' => $sfClaim && \Illuminate\Support\Facades\Route::has($routePrefix.'.show') ? route($routePrefix.'.show', $sfClaim) : null,
        'shortfallPrintUrl' => $sfClaim?->paymentVoucher && \Illuminate\Support\Facades\Route::has($routePrefix.'.voucher.print') ? route($routePrefix.'.voucher.print', $sfClaim) : null,
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="claim-ws"
    storage-key="self-service.claim"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$claim->claim_number"
            :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $claim->resolvedDepartmentName(), 'type' => GaClaim::claimTypeLabel($claim->claim_type)])"
            :eyebrow="__('navigation.claim_vouchers')"
            :record-nav="$recordNav ?? null"
            menu-id="claim-detail-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)" size="md">
                    {{ StatusHelper::gaClaimLabel($claim->status) }}
                </x-ui.status-chip>
                @if($claim->isEditedByGa())
                    <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$resolvedBackUrl" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                    {{ __('ga.detail.back') }}
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-pane id="claim-record" :active="$topActive === 'claim-record'">
        @if($errors->any() && $topActive === 'claim-record')
            <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
                <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        @if($claim->isEditedByGa())
            <x-ui.alert tone="info">
                <span class="tw:italic">
                    {{ __('ga.ga_approval.edit.edited_meta', [
                        'name' => $claim->gaEditor?->name ?? 'GA',
                        'date' => $regionalFormatter->timestamp($claim->ga_edited_at),
                    ]) }}
                </span>
            </x-ui.alert>
        @endif

    @if($claim->status === GaClaim::STATUS_NEED_REVISION)
        <x-ui.alert tone="warning" :title="__('ga.detail.revision_request')">
            {{ $claim->revision_reason ?: __('ga.detail.revision_hint') }}
        </x-ui.alert>
    @elseif($claim->isPendingDeptHead())
        @php
            $claimEscalated = $claim->requiresDeptHeadEscalation($claim->department);
            $claimHeadName = $claim->department?->head?->name ?? $claim->department?->head?->user?->name ?? '-';
        @endphp
        <x-ui.alert :tone="$claimEscalated ? 'info' : 'warning'" :title="__($claimEscalated ? 'ga.dept_head.banners.escalated_title' : 'ga.dept_head.banners.pending_title')">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                <div class="tw:grid tw:gap-1">
                    <div>{{ __('ga.dept_head.banners.pending_body', ['voucher' => $claim->paymentVoucher?->voucher_number ?? '-']) }}</div>
                    <div class="tw:text-ui-xs">
                        {{ $claimEscalated
                            ? __('ga.dept_head.banners.escalated_body', ['department' => $claim->resolvedDepartmentName() ?? '-'])
                            : __('ga.dept_head.banners.pending_target', ['department' => $claim->resolvedDepartmentName() ?? '-', 'head' => $claimHeadName]) }}
                    </div>
                </div>
                @can('decideAsDeptHead', $claim)
                    <x-ui.button :href="route('dept-head.approvals.show', $claim)" variant="primary" size="sm">
                        <x-slot:leading><x-ui.icon name="user-check" size="sm" /></x-slot:leading>
                        {{ __('ga.dept_head.actions.open_approval_page') }}
                    </x-ui.button>
                @endcan
            </div>
        </x-ui.alert>
    @elseif($claim->dept_head_approved_at)
        <x-ui.alert tone="success" :title="__($claim->dept_head_escalated ? 'ga.dept_head.banners.approved_escalated_title' : 'ga.dept_head.banners.approved_title')">
            {{ __('ga.dept_head.banners.approved_body', [
                'name' => $claim->deptHeadApprover?->name ?? '-',
                'date' => $regionalFormatter->timestamp($claim->dept_head_approved_at),
                'voucher' => $claim->paymentVoucher?->voucher_number ?? '-',
            ]) }}
        </x-ui.alert>
    @elseif($claim->dept_head_rejected_at)
        <x-ui.alert tone="error" :title="__($claim->dept_head_escalated ? 'ga.dept_head.banners.rejected_escalated_title' : 'ga.dept_head.banners.rejected_title')">
            <div class="tw:grid tw:gap-1">
                <div>
                    {{ __('ga.dept_head.banners.rejected_body', [
                        'name' => $claim->deptHeadRejector?->name ?? '-',
                        'date' => $regionalFormatter->timestamp($claim->dept_head_rejected_at),
                        'voucher' => $claim->paymentVoucher?->voucher_number ?? '-',
                    ]) }}
                </div>
                @if($claim->paymentVoucher?->void_reason)
                    <div class="tw:text-ui-xs"><strong>{{ __('ga.dept_head.modals.reject_reason_label') }}:</strong> {{ $claim->paymentVoucher->void_reason }}</div>
                @endif
            </div>
        </x-ui.alert>
    @elseif($claim->isPendingGa())
        <x-ui.alert tone="warning" :title="__('ga.ga_approval.banners.pending_title')">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                <div>
                    {{ $claim->paymentVoucher
                        ? __('ga.ga_approval.banners.pending_voucher_body', ['voucher' => $claim->paymentVoucher->voucher_number])
                        : __('ga.ga_approval.banners.pending_finance_body') }}
                </div>
                @can('decideAsGa', $claim)
                    <x-ui.button :href="route('ga.approvals.show', $claim)" variant="primary" size="sm">
                        <x-slot:leading><x-ui.icon name="clipboard-check" size="sm" /></x-slot:leading>
                        {{ __('ga.ga_approval.actions.open_approval_page') }}
                    </x-ui.button>
                @endcan
            </div>
        </x-ui.alert>
    @elseif($claim->ga_rejected_at)
        <x-ui.alert tone="error" :title="__('ga.ga_approval.banners.rejected_title')">
            <div class="tw:grid tw:gap-1">
                <div>{{ __('ga.ga_approval.banners.decided_body', ['name' => $claim->gaRejector?->name ?? '-', 'date' => $regionalFormatter->timestamp($claim->ga_rejected_at)]) }}</div>
                @if($claim->paymentVoucher?->void_reason)
                    <div class="tw:text-ui-xs"><strong>{{ __('ga.ga_approval.modals.reject_reason_label') }}:</strong> {{ $claim->paymentVoucher->void_reason }}</div>
                @endif
            </div>
        </x-ui.alert>
    @elseif($claim->ga_approved_at)
        <x-ui.alert tone="success" :title="__('ga.ga_approval.banners.approved_title')">
            {{ __('ga.ga_approval.banners.decided_body', ['name' => $claim->gaApprover?->name ?? '-', 'date' => $regionalFormatter->timestamp($claim->ga_approved_at)]) }}
        </x-ui.alert>
    @endif

        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('ga.detail.number')" :value="$claim->claim_number" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.submission_date')" :value="$regionalFormatter->date($claim->claim_date, 'human')" />
                <x-ui.record-field :label="__('payment_voucher.labels.voucher_number')" :value="$claim->paymentVoucher?->voucher_number" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.employee')" :value="$claim->employee?->name" />
                <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$claim->resolvedDepartmentName()" />
                <x-ui.record-field :label="__('ga.labels.claim_type')" :value="GaClaim::claimTypeLabel($claim->claim_type)" />
                <x-ui.record-field :label="__('payment_voucher.fields.company_branch')" :value="FormDocument::branchLabel($claim->resolvedCompanyBranch())" />
                <x-ui.record-field :label="__('ga.labels.claim_amount')" :numeric="true">
                    <strong class="tw:text-primary">Rp {{ $regionalFormatter->money($claim->amount, 2) }}</strong>
                </x-ui.record-field>
                @if($claim->description)
                    <x-ui.record-field :label="__('ga.detail.remarks')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $claim->description }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>

            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-4">
                <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                    <x-ui.record-field :label="__('ga.labels.claim_status')">
                        <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">{{ StatusHelper::gaClaimLabel($claim->status) }}</x-ui.status-chip>
                        @if($claim->isEditedByGa())
                            <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                        @endif
                    </x-ui.record-field>
                    @if($claim->paymentVoucher)
                    @endif
                </x-ui.record-fields>

                    @if($claim->paymentVoucher)
                        <x-payment.branch-header-picker
                            mode="print-toolbar"
                            :selected="$claim->paymentVoucher->resolvedCompanyBranch()"
                            :print-url="route($routePrefix.'.voucher.print', $claim)"
                            :download-url="route($routePrefix.'.voucher.print', $claim)"
                        :print-label="__('payment_voucher.actions.print_pdf').' ('.$claim->paymentVoucher->voucher_number.')'"
                            id-prefix="claim-show-branch"
                        />
                    @endif
            <x-ui.record-fields :title="__('ga.labels.bank_account')">
                <x-ui.record-field :label="__('payment_voucher.fields.payment_method')" :value="__('payment_voucher.methods.bank')" />
                <x-ui.record-field :label="__('common.labels_review.bank_label')" :value="$claimBank['bank_name']" />
                <x-ui.record-field :label="__('ga.detail.bank_number')" :value="$claimBank['account_number']" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$claimBank['account_holder_name']" />
                @if(! empty($claimBank['label']))
                    <x-ui.record-field :label="__('ga.bank_accounts.label_short')" :value="$claimBank['label']" />
                @endif
            </x-ui.record-fields>
            </div>
        </x-ui.record-columns>
    </x-ui.record-pane>

    @if($canResubmit)
                    @php
                        $resubmitPrefill = [
                            'upd_period' => $claim->upd_period ?? $claim->claim_date?->format('Y-m') ?? \App\Support\BusinessTime::today()->format('Y-m'),
                            'upd_npk' => filled($claim->upd_npk) ? $claim->upd_npk : ($claim->employee?->npk ?? ''),
                            'upd_items' => $claim->updItems->map(static fn ($it): array => [
                                'item_date' => $it->item_date?->toDateString() ?? '',
                                'claim_description' => (string) $it->claim_description,
                                'destination' => (string) ($it->destination ?? ''),
                                'eligibility_code' => (string) ($it->eligibility_code ?: 'E'),
                                'km_over_60' => (string) ($it->km_over_60 ?? ''),
                                'km_before' => $it->km_before !== null ? (string) $it->km_before : '',
                                'km_after' => $it->km_after !== null ? (string) $it->km_after : '',
                                'km_net' => $it->km_net !== null ? (string) $it->km_net : '',
                                'amount' => (string) $it->amount,
                            ])->values()->all(),
                        ];
                        $resubmitType = (string) old('claim_type', $claim->claim_type);
                        $resubmitUpdItems = \App\Support\Ga\ClaimRules::initialUpdItemsForForm(old(), $resubmitPrefill);
                        $resubmitToday = \App\Support\BusinessTime::today()->toDateString();
                    @endphp
        <x-ui.record-pane id="claim-resubmit" :active="$topActive === 'claim-resubmit'">
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.detail.resubmit') }}</h2>
            <div class="tw:max-w-4xl">
                        @php
                            $resubmitFormConfig = [
                                'claimType' => $resubmitType,
                                'updPeriod' => (string) old('upd_period', $resubmitPrefill['upd_period']),
                                'updNpk' => (string) old('upd_npk', $resubmitPrefill['upd_npk']),
                                'updItems' => $resubmitUpdItems,
                                'defaultDate' => $resubmitToday,
                                'labels' => [
                                    'updLineCount' => __('ga.upd.line_count', ['count' => ':count']),
                                    'updRowHeading' => __('ga.upd.row_heading', ['index' => ':index']),
                                    'updRowAdded' => __('ga.upd.row_added'),
                                    'updRowRemoved' => __('ga.upd.row_removed'),
                                    'updRemoveRow' => __('ga.upd.remove_row'),
                                ],
                            ];
                        @endphp
                        <form
                            method="POST"
                            action="{{ route($routePrefix.'.resubmit', $claim) }}"
                            enctype="multipart/form-data"
                            data-async-submit
                            class="tw:grid tw:gap-4"
                            x-data="gaClaimForm"
                        >
                            <script type="application/json" data-alpine-config>{!! json_encode($resubmitFormConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
                            @csrf
                            <x-ga.claim-bank-picker :claim="$claim" id-prefix="ss-resubmit" />
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <div>
                                    <label for="resubmit-claim-type" class="ui-label tw:mb-1.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ __('ga.labels.claim_type') }} <span class="tw:text-error" aria-hidden="true">*</span>
                                    </label>
                                    <select
                                        id="resubmit-claim-type"
                                        name="claim_type"
                                        x-model="claimType"
                                        class="ui-select ui-select--sm @error('claim_type') is-invalid @enderror"
                                        required
                                        @error('claim_type') aria-invalid="true" aria-describedby="resubmit-claim-type-error" @enderror
                                    >
                                        @foreach($claimTypes as $type)
                                            <option value="{{ $type }}" @selected($resubmitType === $type)>
                                                {{ GaClaim::claimTypeLabel($type) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('claim_type')
                                        <p id="resubmit-claim-type-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div x-show="isNotUpd" x-bind:class="updHiddenClass">
                                    <x-ui.date-picker
                                        name="claim_date"
                                        id="resubmit-claim-date"
                                        :label="__('ga.form.event_date')"
                                        :value="old('claim_date', $claim->claim_date?->format('Y-m-d'))"
                                        x-bind:disabled="isUpd"
                                        required
                                    />
                                </div>
                            </div>

                            <div x-show="isNotUpd">
                                <x-ui.input
                                    name="amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    :label="__('ga.form.amount')"
                                    :value="old('amount', $claim->amount)"
                                    x-bind:disabled="isUpd"
                                    required
                                    data-unit="IDR"
                                    class="ui-tabular-nums"
                                />
                            </div>

                            <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isUpd" x-cloak x-bind:disabled="isNotUpd">
                                <legend class="tw:sr-only">{{ __('ga.upd.section_title') }}</legend>
                                @include('ga.claims.partials.upd-fields', [
                                    'prefill' => $resubmitPrefill,
                                    'idPrefix' => 'ss-resubmit-upd',
                                    'valueName' => 'amount',
                                    'showDescriptionField' => false,
                                    'today' => $resubmitToday,
                                ])
                            </fieldset>

                            <x-ui.textarea
                                name="description"
                                :label="__('ga.form.remarks')"
                                :value="old('description', $claim->description)"
                                rows="3"
                                maxlength="1000"
                            />

                            <x-ui.file-upload
                                name="supporting"
                                :label="__('ga.self_service.replace_supporting_label')"
                                :helper="__('ga.form.support_formats')"
                                accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx"
                                :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'doc', 'docx']"
                                :maxSizeMb="10"
                                :required="$claim->documents->isEmpty() && \App\Support\Ga\ClaimRules::requiresSupportingAttachment((string) old('claim_type', $claim->claim_type))"
                                :required-when="$claim->documents->isEmpty() ? '!isSupportingOptional' : null"
                            />

                            <div class="tw:flex tw:justify-end">
                                <x-ui.button type="submit" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="send" size="sm" /></x-slot:leading>
                                    {{ __('ga.detail.resubmit') }}
                                </x-ui.button>
                            </div>
                        </form>
            </div>
        </x-ui.record-pane>
    @endif

    <x-slot:bottom>
        @if($hasLines)
            <x-ui.record-pane id="claim-lines" :active="$bottomActive === 'claim-lines'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'lines'])
            </x-ui.record-pane>
        @endif

        @if($hasSettlement)
            <x-ui.record-pane id="claim-settlement" :active="$bottomActive === 'claim-settlement'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'settlement'])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="claim-documents" :active="$bottomActive === 'claim-documents'">
            <h2 class="tw:sr-only">{{ __('ga.labels.supporting_documents') }}</h2>
            @if($documentGrid === null)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.empty.documents') }}</p>
            @else
                <x-ui.ag-grid
                    id="gaClaimDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    :columns="$documentGrid['columns']"
                    :initial-rows="$documentGrid['rows']"
                    :local-total="$documentGrid['total']"
                    :local-truncated="$documentGrid['truncated']"
                    :aria-label="__('ga.labels.supporting_documents')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>

        <x-ui.record-pane id="claim-timeline" :active="$bottomActive === 'claim-timeline'">
            <x-ui.card :title="__('ga.labels.claim_history')">
            <div class="tw:grid tw:gap-2 tw:text-ui-xs">
                    @forelse($claim->statusHistories as $hist)
                        <div class="tw:rounded-ui-sm tw:bg-surface-container tw:p-2.5">
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <strong class="tw:text-on-surface">{{ GaClaim::eventLabel($hist->event) }}</strong>
                                <span class="tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                            </div>
                            <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                            @if($hist->notes)
                                <div class="tw:mt-1 tw:text-on-surface">{{ $hist->notes }}</div>
                            @endif
                        </div>
                    @empty
                        <p class="tw:m-0 tw:text-on-surface-variant">{{ __('local_invoice.empty.activity') }}</p>
                    @endforelse
            </div>
            </x-ui.card>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

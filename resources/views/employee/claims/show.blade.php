@extends('layouts.app')
@section('title', __('ga.detail.title', ['number' => $claim->claim_number]))
@section('page-title', $claim->claim_number)

@section('content')
@php
    use App\Models\GaClaim;
    use App\Support\StatusHelper;

    $resolvedBackUrl = $backUrl ?? route($routePrefix.'.index');
@endphp

<div class="tw:mx-auto tw:max-w-5xl tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="$claim->claim_number"
        :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $claim->resolvedDepartmentName(), 'type' => GaClaim::claimTypeLabel($claim->claim_type)])"
        :eyebrow="__('navigation.claim_vouchers')"
    >
        <x-slot:status>
            <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                {{ StatusHelper::gaClaimLabel($claim->status) }}
            </x-ui.status-chip>
        </x-slot:status>

        <x-slot:actions>
            <x-ui.button :href="$resolvedBackUrl" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                {{ __('ga.detail.back') }}
            </x-ui.button>

            @if($claim->paymentVoucher)
                <x-ui.button :href="route($routePrefix.'.voucher.print', ['claim' => $claim, 'download' => 1])" variant="outline" size="sm" data-download-pdf data-no-loader>
                    <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                    {{ __('payment_voucher.actions.download_pdf') }}
                </x-ui.button>
                <x-ui.button :href="route($routePrefix.'.voucher.print', $claim)" target="_blank" rel="noopener" variant="primary" size="sm">
                    <x-slot:leading><x-ui.icon name="printer" size="sm" /></x-slot:leading>
                    {{ __('payment_voucher.actions.print_pdf') }} ({{ $claim->paymentVoucher->voucher_number }})
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if($errors->any())
        <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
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
    @endif

    <div class="tw:grid tw:grid-cols-1 tw:lg:grid-cols-12 tw:gap-6">
        <div class="tw:min-w-0 tw:lg:col-span-8 tw:grid tw:gap-6 tw:content-start">
            <x-ui.card :title="__('ga.labels.details')">
                <dl class="tw:m-0 tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4 tw:text-ui-xs">
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.detail.number') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $claim->claim_number }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.submission_date') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $regionalFormatter->date($claim->claim_date, 'human') ?? '-' }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.labels.voucher_number') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ $claim->paymentVoucher?->voucher_number ?? '-' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('local_invoice.labels.department') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:text-on-surface">{{ $claim->resolvedDepartmentName() }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.claim_type') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5">
                            <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                                {{ GaClaim::claimTypeLabel($claim->claim_type) }}
                            </span>
                        </dd>
                    </div>
                    <div class="tw:min-w-0 tw:sm:col-span-3 tw:border-t tw:border-outline-variant tw:pt-3">
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.claim_amount') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-lg tw:font-bold tw:text-primary">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </dd>
                    </div>
                    @if($claim->description)
                        <div class="tw:min-w-0 tw:sm:col-span-3 tw:rounded-ui-sm tw:bg-surface-container tw:p-3">
                            <dt class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.detail.remarks') }}</dt>
                            <dd class="tw:m-0 tw:mt-1 tw:text-on-surface tw:whitespace-pre-line">{{ $claim->description }}</dd>
                        </div>
                    @endif
                </dl>
            </x-ui.card>

            @include('ga.claims.partials.claim-extras', [
                'settleUrl' => \Illuminate\Support\Facades\Route::has($routePrefix.'.settlement.create') && auth()->user()->can('settle', $claim) ? route($routePrefix.'.settlement.create', $claim) : null,
                'verifyUrl' => null,
            ])

            <x-ui.card :title="__('ga.labels.supporting_documents')">
                <div class="tw:grid tw:gap-2.5">
                    @forelse($claim->documents as $doc)
                        <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                            <div class="tw:flex tw:items-center tw:gap-2.5 tw:min-w-0">
                                <x-ui.icon name="file-text" size="md" class="tw:text-primary tw:shrink-0" />
                                <div class="tw:min-w-0">
                                    <span class="tw:block tw:truncate tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ $doc->original_filename }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.labels.revision') }} {{ $doc->revision_number }} · {{ number_format(((int) $doc->file_size) / 1024, 1) }} KB</span>
                                </div>
                            </div>
                            <x-ui.button :href="route('ga-claim-documents.show', $doc)" target="_blank" rel="noopener" variant="outline" size="sm">
                                <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                                {{ __('local_invoice.actions.download') }}
                            </x-ui.button>
                        </div>
                    @empty
                        <p class="tw:m-0 tw:py-3 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('local_invoice.empty.documents') }}
                        </p>
                    @endforelse
                </div>
            </x-ui.card>

            @if($claim->status === GaClaim::STATUS_NEED_REVISION)
                @can('resubmit', $claim)
                    <x-ui.card :title="__('ga.detail.resubmit')">
                        <form
                            method="POST"
                            action="{{ route($routePrefix.'.resubmit', $claim) }}"
                            enctype="multipart/form-data"
                            data-async-submit
                            class="tw:grid tw:gap-4"
                        >
                            @csrf
                            <x-ga.claim-bank-picker :claim="$claim" id-prefix="ss-resubmit" />
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <div>
                                    <label for="resubmit-claim-type" class="ui-label tw:mb-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                        {{ __('ga.labels.claim_type') }} <span class="tw:text-error" aria-hidden="true">*</span>
                                    </label>
                                    <select
                                        id="resubmit-claim-type"
                                        name="claim_type"
                                        class="ui-select ui-select--sm @error('claim_type') is-invalid @enderror"
                                        required
                                        @error('claim_type') aria-invalid="true" aria-describedby="resubmit-claim-type-error" @enderror
                                    >
                                        @foreach($claimTypes as $type)
                                            <option value="{{ $type }}" @selected(old('claim_type', $claim->claim_type) === $type)>
                                                {{ GaClaim::claimTypeLabel($type) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('claim_type')
                                        <p id="resubmit-claim-type-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>

                                <x-ui.date-picker
                                    name="claim_date"
                                    id="resubmit-claim-date"
                                    :label="__('ga.form.event_date')"
                                    :value="old('claim_date', $claim->claim_date?->format('Y-m-d'))"
                                    required
                                />
                            </div>

                            <x-ui.input
                                name="amount"
                                type="number"
                                step="0.01"
                                min="0.01"
                                :label="__('ga.form.amount')"
                                :value="old('amount', $claim->amount)"
                                required
                                class="ui-tabular-nums"
                            />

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
                                :required="$claim->documents->isEmpty()"
                            />

                            <div class="tw:flex tw:justify-end">
                                <x-ui.button type="submit" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="send" size="sm" /></x-slot:leading>
                                    {{ __('ga.detail.resubmit') }}
                                </x-ui.button>
                            </div>
                        </form>
                    </x-ui.card>
                @endcan
            @endif
        </div>

        <div class="tw:min-w-0 tw:lg:col-span-4 tw:grid tw:gap-6 tw:content-start">
            @php $claimBank = $claim->resolvedBankDetails(); @endphp
            <x-ui.card :title="__('ga.labels.bank_account')">
                <dl class="tw:m-0 tw:grid tw:gap-2.5 tw:text-ui-xs">
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.fields.payment_method') }}</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ __('payment_voucher.methods.bank') }}</dd>
                    </div>
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('common.labels_review.bank_label') }}</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claimBank['bank_name'] }}</dd>
                    </div>
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('ga.detail.bank_number') }}</dt>
                        <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-on-surface">{{ $claimBank['account_number'] }}</dd>
                    </div>
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('local_invoice.labels.account_name') }}</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claimBank['account_holder_name'] }}</dd>
                    </div>
                    @if(! empty($claimBank['label']))
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('ga.bank_accounts.label_short') }}</dt>
                            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claimBank['label'] }}</dd>
                        </div>
                    @endif
                </dl>
            </x-ui.card>

            <x-ui.card :title="__('ga.labels.claim_history')">
                <div class="tw:grid tw:gap-2.5 tw:text-ui-xs">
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
        </div>
    </div>
</div>
@endsection

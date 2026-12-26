@extends('layouts.app')
@section('title', __('payment_voucher.detail_page_title', ['number' => $voucher->voucher_number]))
@section('page-title', $voucher->voucher_number)

@php
    use App\Models\GaClaim;
    use App\Models\PaymentVoucher;
    use App\Support\Money;
    use App\Support\Pdf\FormDocument;
    use App\Support\StatusHelper;

    $settledAdvanceNominative = $voucher->gaClaim
        && $voucher->gaClaim->isAdvanceRequest()
        && $voucher->gaClaim->advance_category === GaClaim::ADVANCE_ENTERTAINMENT
        && $voucher->gaClaim->resolvedEntertainmentDetails()->isNotEmpty();
    $voucher->gaClaim?->loadMissing('updItems');
    $updLineCount = $voucher->gaClaim && $voucher->gaClaim->isUpd() ? $voucher->gaClaim->updItems->count() : 0;
    $hasLines = $updLineCount > 0 || $settledAdvanceNominative;

    // Where the source GA claim can be opened from this portal.
    $claimLink = null;
    if ($voucher->isGaClaimVoucher() && $voucher->gaClaim) {
        if (auth()->user()?->isFinance() || auth()->user()?->isAdmin()) {
            $claimLink = route('finance.ga-claims.show', $voucher->gaClaim);
        } elseif (\Illuminate\Support\Facades\Route::has($routePrefix.'.claims.show')) {
            $claimLink = route($routePrefix.'.claims.show', $voucher->gaClaim);
        }
    }

    $topTabs = [['id' => 'pv-record', 'label' => __('finance.voucher.title')]];
    $documentGrid = $voucher->documents->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::voucherDocuments($voucher->documents, $voucher, $routePrefix, $regionalFormatter);
    $bottomTabs = [];
    if ($hasLines) {
        $bottomTabs[] = ['id' => 'pv-lines', 'label' => __('ga.record.tab_lines'), 'count' => $updLineCount ?: null];
    }
    $bottomTabs[] = ['id' => 'pv-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $voucher->documents->count()];
    $bottomActive = $bottomTabs[0]['id'];
@endphp

@section('content')
<x-ui.record-workspace
    id="payment-voucher-ws"
    storage-key="payment-voucher"
    :top-tabs="$topTabs"
    top-active="pv-record"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$voucher->voucher_number"
            :eyebrow="__('payment_voucher.eyebrow')"
            :description="__('payment_voucher.labels.issued_by', [
                'name' => $voucher->creator?->name ?? '-',
                'date' => $voucher->issued_at ? $regionalFormatter->timestamp($voucher->issued_at) : '-',
            ])"
            :record-nav="$recordNav ?? null"
            menu-id="payment-voucher-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)" size="md">
                    {{ StatusHelper::localFinanceLabel($voucher->status) }}
                </x-ui.status-chip>
                @if($voucher->isEditedByGa())
                    <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                    {{ __('payment_voucher.actions.back_list') }}
                </x-ui.button>
            </x-slot:actions>
            @if($claimLink)
                <x-slot:references>
                    <x-ui.grid-command-item :href="$claimLink" icon="external-link">{{ $voucher->gaClaim->claim_number }}</x-ui.grid-command-item>
                </x-slot:references>
            @endif
            @if(! $voucher->isGaClaimVoucher())
                <x-slot:menu>
                    <x-ui.grid-command-item :href="route($routePrefix.'.create', ['duplicate_from' => $voucher->hash])" icon="copy">
                        {{ __('payment_voucher.actions.duplicate') }}
                    </x-ui.grid-command-item>
                </x-slot:menu>
            @endif
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-pane id="pv-record" :active="true">
    @if($voucher->isCancelled())
        <x-ui.alert tone="error" :title="__('payment_voucher.labels.voided_banner')">
            <div class="tw:grid tw:gap-1 tw:mt-1">
                <div>
                    <strong>{{ __('payment_voucher.fields.void_reason') }}:</strong>
                    {{ $voucher->void_reason }}
                </div>
                <div class="tw:text-ui-xs">
                    {{ __('payment_voucher.labels.voided_by', [
                        'name' => $voucher->voider?->name ?? '-',
                        'date' => $voucher->voided_at ? $regionalFormatter->timestamp($voucher->voided_at) : '-',
                    ]) }}
                </div>
            </div>
        </x-ui.alert>
    @elseif($voucher->isPendingApproval() && $voucher->gaClaim?->isPendingGa())
        <x-ui.alert tone="warning" :title="__('ga.ga_approval.banners.pending_title')">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                <div>{{ __('payment_voucher.labels.pending_ga_banner') }}</div>
                @if(auth()->user()?->can('decideAsGa', $voucher->gaClaim))
                    <x-ui.button :href="route('ga.approvals.show', $voucher->gaClaim)" variant="primary" size="sm">
                        <x-slot:leading><x-ui.icon name="clipboard-check" size="sm" /></x-slot:leading>
                        {{ __('ga.ga_approval.actions.open_approval_page') }}
                    </x-ui.button>
                @endif
            </div>
        </x-ui.alert>
    @elseif($voucher->isPendingApproval() && $voucher->gaClaim?->isAdvanceShortfall())
        <x-ui.alert tone="info">
            {{ __('ga.settlement.shortfall_parent_notice', ['number' => $voucher->gaClaim->advanceClaim?->claim_number ?? '-']) }}
        </x-ui.alert>
    @elseif($voucher->isPendingApproval())
        @php
            $pvClaim = $voucher->gaClaim;
            $pvEscalated = $pvClaim?->requiresDeptHeadEscalation($pvClaim->department) ?? false;
        @endphp
        <x-ui.alert :tone="$pvEscalated ? 'info' : 'warning'" :title="__($pvEscalated ? 'ga.dept_head.banners.escalated_title' : 'ga.dept_head.banners.pending_title')">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                <div>
                    {{ __($pvEscalated ? 'payment_voucher.labels.pending_approval_escalated_banner' : 'payment_voucher.labels.pending_approval_banner') }}
                </div>
                @if($pvClaim && $pvClaim->isPendingDeptHead() && auth()->user()?->can('decideAsDeptHead', $pvClaim))
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                        <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#deptHeadApproveModal">
                            <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                            {{ __('ga.dept_head.actions.approve') }}
                        </x-ui.button>
                        <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#deptHeadRejectModal">
                            <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                            {{ __('ga.dept_head.actions.reject') }}
                        </x-ui.button>
                        <x-ui.button :href="route('dept-head.approvals.show', $pvClaim)" variant="outline" size="sm">
                            <x-slot:leading><x-ui.icon name="user-check" size="sm" /></x-slot:leading>
                            {{ __('ga.dept_head.actions.open_approval_page') }}
                        </x-ui.button>
                    </div>
                @endif
            </div>
        </x-ui.alert>
    @elseif($voucher->gaClaim?->dept_head_approved_at)
        <x-ui.alert tone="success">
            {{ __($voucher->gaClaim->dept_head_escalated ? 'payment_voucher.labels.dept_head_escalated_approved_by' : 'payment_voucher.labels.dept_head_approved_by', [
                'name' => $voucher->gaClaim->deptHeadApprover?->name ?? '-',
                'date' => $regionalFormatter->timestamp($voucher->gaClaim->dept_head_approved_at),
            ]) }}
        </x-ui.alert>
    @endif

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="PaymentVoucher::payeeTypeLabel($voucher->payee_type)" :value="$voucher->payee_name_snapshot" />
                <x-ui.record-field :label="__('payment_voucher.labels.department')" :value="PaymentVoucher::departmentLabel($voucher->source_department)" />
                <x-ui.record-field :label="__('payment_voucher.labels.voucher_date')" :value="$regionalFormatter->date($voucher->voucher_date, 'human')" />
                <x-ui.record-field :label="__('payment_voucher.labels.payment_method')" :value="$voucher->isBankMethod() ? __('payment_voucher.methods.bank') : __('payment_voucher.methods.kas')" />
                <x-ui.record-field :label="__('payment_voucher.fields.reference_number')" :value="$voucher->reference_number" :numeric="true" />
                <x-ui.record-field label="NPWP" :value="$voucher->npwp_snapshot" :numeric="true" />
                <x-ui.record-field :label="__('payment_voucher.fields.company_branch')" :value="FormDocument::branchLabel($voucher->resolvedCompanyBranch())" />
                @if($voucher->payee_department_snapshot)
                    <x-ui.record-field :label="__('payment_voucher.labels.department').' ('.__('payment_voucher.payee_types.employee').')'" :value="$voucher->payee_department_snapshot" />
                @endif
                <x-ui.record-field :label="__('payment_voucher.fields.description')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $voucher->description }}</span>
                </x-ui.record-field>
                @if($voucher->notes)
                    <x-ui.record-field :label="__('payment_voucher.fields.notes')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $voucher->notes }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('payment_voucher.record.group_amounts')">
                <x-ui.record-field :label="__('payment_voucher.fields.dpp_amount')" :value="'Rp '.$regionalFormatter->money($voucher->dpp_amount, 2)" :numeric="true" />
                @if(Money::compare((string) $voucher->ppn_amount, Money::ZERO) > 0)
                    <x-ui.record-field :label="__('payment_voucher.fields.ppn_amount')" :value="'+ Rp '.$regionalFormatter->money($voucher->ppn_amount, 2)" :numeric="true" />
                @endif
                @if(Money::compare((string) $voucher->pph_amount, Money::ZERO) > 0)
                    <x-ui.record-field :label="__('payment_voucher.fields.pph_amount')" :numeric="true">
                        <span class="tw:text-error">- Rp {{ $regionalFormatter->money($voucher->pph_amount, 2) }}</span>
                    </x-ui.record-field>
                @endif
                @if(Money::compare((string) $voucher->bank_fee, Money::ZERO) > 0)
                    <x-ui.record-field :label="__('payment_voucher.fields.bank_fee')" :numeric="true">
                        <span class="tw:text-error">- Rp {{ $regionalFormatter->money($voucher->bank_fee, 2) }}</span>
                    </x-ui.record-field>
                @endif
                <x-ui.record-field :label="__('payment_voucher.labels.net_amount')" :numeric="true">
                    <strong class="tw:text-primary">Rp {{ $regionalFormatter->money($voucher->net_amount, 2) }}</strong>
                </x-ui.record-field>
                <x-ui.record-field :label="__('payment_voucher.labels.amount_words')" :value="$voucher->terbilang_snapshot" :wide="true" />
            </x-ui.record-fields>

            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-4">
                <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                    <x-ui.record-field :label="__('local_invoice.labels.status')">
                        <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)">{{ StatusHelper::localFinanceLabel($voucher->status) }}</x-ui.status-chip>
                        @if($voucher->isEditedByGa())
                            <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                        @endif
                    </x-ui.record-field>
                </x-ui.record-fields>

                <x-payment.branch-header-picker
                            mode="print-toolbar"
                            :selected="$voucher->resolvedCompanyBranch()"
                            :print-url="route($routePrefix.'.print', $voucher)"
                            :download-url="route($routePrefix.'.print', $voucher)"
                            id-prefix="pv-show-branch"
                        />
                <div>
                    <x-ui.record-fields :title="__('payment_voucher.labels.bank_snapshot_card')">
                        @if($voucher->isBankMethod())
                            <x-ui.record-field :label="__('payment_voucher.fields.bank_name')" :value="$voucher->bank_name_snapshot" />
                            <x-ui.record-field :label="__('payment_voucher.fields.account_number')" :value="$voucher->bank_account_snapshot" :numeric="true" />
                            <x-ui.record-field :label="__('payment_voucher.fields.account_holder')" :value="$voucher->bank_account_holder_snapshot" />
                        @endif
                    </x-ui.record-fields>
                    @unless($voucher->isBankMethod())
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('payment_voucher.labels.kas_no_bank_notice') }}</p>
                    @endunless
                </div>

                {{-- Void Action (Department-scoped via PaymentVoucherPolicy) --}}
            @can('void', $voucher)
                <x-ui.card :title="__('payment_voucher.labels.audit_card')">
                    <div x-data="adasiRevisionToggle" data-alpine-config="{{ json_encode(['open' => $errors->has('void_reason')], JSON_UNESCAPED_UNICODE) }}" class="tw:grid tw:gap-3">
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('payment_voucher.labels.void_help') }}
                        </p>

                        <div x-show="isClosed">
                            <x-ui.button type="button" variant="danger" size="sm" @click="show()" aria-controls="pv-void-panel" x-bind:aria-expanded="expandedAttr">
                                <x-slot:leading><x-ui.icon name="ban" size="sm" /></x-slot:leading>
                                {{ __('payment_voucher.actions.void') }}
                            </x-ui.button>
                        </div>

                        <form
                            id="pv-void-panel"
                            method="POST"
                            action="{{ route($routePrefix.'.void', $voucher) }}"
                            x-show="open"
                            x-cloak
                            class="tw:grid tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3"
                        >
                            @csrf
                            <x-ui.textarea
                                name="void_reason"
                                :label="__('payment_voucher.fields.void_reason')"
                                :placeholder="__('payment_voucher.fields.void_reason_placeholder')"
                                rows="2"
                                maxlength="500"
                                required
                            />
                            <div class="tw:flex tw:items-center tw:justify-end tw:gap-2">
                                <x-ui.button type="button" size="sm" variant="ghost" @click="hide()">
                                    {{ __('payment_voucher.actions.cancel') }}
                                </x-ui.button>
                                <x-ui.button type="submit" size="sm" variant="danger">
                                    {{ __('payment_voucher.actions.confirm_void') }}
                                </x-ui.button>
                            </div>
                        </form>
                    </div>
                </x-ui.card>
            @endcan
            </div>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        @if($hasLines)
            <x-ui.record-pane id="pv-lines" :active="$bottomActive === 'pv-lines'">
            @if($voucher->gaClaim && $voucher->gaClaim->isUpd())
                @php
                    $voucher->gaClaim->loadMissing('updItems');
                @endphp
                @if($voucher->gaClaim->updItems->isNotEmpty())
                    <x-ui.card :title="__('ga.upd.detail_title')">
                        <div class="tw:grid tw:gap-3">
                            <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-3 tw:text-ui-xs">
                                <div>
                                    <dt class="tw:text-on-surface-variant">{{ __('ga.upd.period') }}</dt>
                                    <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ \App\Support\Pdf\UpdClaimPdf::formatPeriod($voucher->gaClaim->upd_period ?? $voucher->gaClaim->claim_date?->format('Y-m')) }}</dd>
                                </div>
                                <div>
                                    <dt class="tw:text-on-surface-variant">{{ __('ga.upd.npk') }}</dt>
                                    <dd class="tw:m-0 tw:font-semibold ui-tabular-nums tw:text-on-surface">{{ $voucher->gaClaim->upd_npk ?: ($voucher->gaClaim->employee?->npk ?: '-') }}</dd>
                                </div>
                            </dl>
                            <div class="tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant">
                                <table class="ui-table ui-table--sm ui-table--hover tw:w-full tw:m-0 tw:text-ui-xs">
                                    <thead>
                                        <tr class="tw:text-left tw:text-on-surface-variant tw:bg-surface-low">
                                            <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.upd.col_date') }}</th>
                                            <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.upd.col_claim') }}</th>
                                            <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.upd.col_destination') }}</th>
                                            <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-center">{{ __('ga.upd.col_eligibility') }}</th>
                                            <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end">{{ __('ga.upd.col_amount') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($voucher->gaClaim->updItems as $updLine)
                                            <tr class="tw:border-t tw:border-outline-variant">
                                                <td class="tw:px-2.5 tw:py-1.5 ui-tabular-nums">{{ $updLine->item_date ? $regionalFormatter->date($updLine->item_date) : '-' }}</td>
                                                <td class="tw:px-2.5 tw:py-1.5 tw:font-semibold">{{ $updLine->claim_description }}</td>
                                                <td class="tw:px-2.5 tw:py-1.5 tw:text-on-surface-variant">{{ $updLine->destination ?: '-' }}</td>
                                                <td class="tw:px-2.5 tw:py-1.5 tw:text-center">{{ $updLine->eligibility_code }}</td>
                                                <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums tw:font-semibold">Rp {{ $regionalFormatter->money($updLine->amount, 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </x-ui.card>
                @endif
            @endif

            @if($settledAdvanceNominative)
                <x-ui.card :title="__('ga.entertainment.detail_title')">
                    <x-slot:actions>
                        <x-payment.branch-header-picker
                            mode="print-toolbar"
                            :selected="$voucher->resolvedCompanyBranch()"
                            :print-url="route($routePrefix.'.print', $voucher)"
                            :download-url="route($routePrefix.'.print', $voucher)"
                            format="nominative"
                            :print-label="__('ga.entertainment.print_nominative_pdf')"
                            print-variant="outline-primary"
                            id-prefix="pv-show-nominative-branch"
                        />
                    </x-slot:actions>
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('ga.entertainment.intro') }}
                    </p>
                </x-ui.card>
            @endif
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="pv-documents" :active="$bottomActive === 'pv-documents'">
            <h2 class="tw:sr-only">{{ __('payment_voucher.labels.supporting_documents') }}</h2>
            @if($documentGrid === null)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('payment_voucher.labels.no_documents') }}</p>
            @else
                <x-ui.ag-grid
                    id="paymentVoucherDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    :columns="$documentGrid['columns']"
                    :initial-rows="$documentGrid['rows']"
                    :local-total="$documentGrid['total']"
                    :local-truncated="$documentGrid['truncated']"
                    :aria-label="__('payment_voucher.labels.supporting_documents')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($voucher->isPendingApproval() && $voucher->gaClaim?->isPendingDeptHead() && auth()->user()?->can('decideAsDeptHead', $voucher->gaClaim))
    @include('dept-head.approvals._decision-modals', [
        'claim' => $voucher->gaClaim,
        'returnTo' => 'payment_voucher',
    ])
@endif
@endsection

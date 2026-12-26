@extends('layouts.app')

@php $companyName = $profile?->company_name ?: $vendor->name; @endphp
@section('title', $companyName)
@section('page-title', __('supplier_contact.directory.title'))

@section('content')
@php
    $fieldLabels = [
        'pic_name' => __('supplier_contact.fields.name'),
        'pic_email' => __('supplier_contact.fields.email'),
        'pic_phone' => __('supplier_contact.fields.phone'),
        'address' => __('supplier_contact.profile.address'),
        'phone' => __('supplier_contact.profile.phone'),
        'category' => __('supplier_contact.profile.category'),
    ];
    $notSet = __('supplier_contact.common.not_set');
    $phoneHref = $profile?->pic_phone ? preg_replace('/[^0-9+]/', '', $profile->pic_phone) : null;
    $listUrl = \App\Support\PurchasingNavigation::listUrl('purchasing.import-suppliers.index');
    $contactHistoryLocal = $contactRequests->isNotEmpty()
        ? \App\Support\Grid\ProcurementDetailLocalGrids::supplierContactHistory($contactRequests, $regionalFormatter, $vendor, request())
        : null;

    // Header tabs: overview (General | Contact person), the supplier's pending proposal (review), direct edit.
    $topTabs = [['id' => 'supplier-overview', 'label' => __('supplier_contact.record.tab_overview')]];
    if ($pendingRequest) {
        $topTabs[] = ['id' => 'supplier-pending', 'label' => __('supplier_contact.directory.pending_title'), 'count' => 1, 'tone' => 'warning'];
    }
    $topTabs[] = ['id' => 'supplier-edit', 'label' => __('supplier_contact.directory.edit_title')];

    // A failed (non-async) submit re-renders the page on the tab that holds the errors; a pending proposal opens first.
    $topActive = $errors->hasAny(['company_name', 'address', 'phone', 'category', 'pic_name', 'pic_email', 'pic_phone', 'reason'])
        ? 'supplier-edit'
        : ($pendingRequest ? 'supplier-pending' : 'supplier-overview');

    // Bottom pane: one satellite tab per 1:N collection.
    $pendingLegalCount = isset($legalSummary)
        ? collect($legalSummary)->filter(fn (array $slot): bool => $slot['pending'] !== null)->count()
        : 0;
    $bottomTabs = [
        ['id' => 'supplier-scorecard', 'label' => __('scorecard.title')],
        ['id' => 'supplier-legal', 'label' => __('scorecard.legal.tab_label'), ...($pendingLegalCount > 0 ? ['count' => $pendingLegalCount, 'tone' => 'warning'] : [])],
        ['id' => 'supplier-history', 'label' => __('supplier_contact.common.history_title'), 'count' => $contactRequests->count()],
    ];
    $bottomActive = $errors->hasAny(['file', 'doc_type', 'document_number', 'expires_at', 'review_notes', 'decision'])
        ? 'supplier-legal'
        : 'supplier-scorecard';
@endphp

<x-ui.record-workspace
    id="purchasing-import-supplier-ws"
    storage-key="purchasing.import-supplier"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="purchasing-import-supplier-menu"
            :title="$companyName"
            :description="$vendor->email"
            :breadcrumbs="[
                __('supplier_contact.directory.back') => $listUrl,
                $companyName => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            @if($pendingRequest)
                <x-slot:status>
                    <x-ui.status-chip tone="warning" size="md">{{ __('supplier_contact.directory.filter_pending') }}</x-ui.status-chip>
                </x-slot:status>
            @endif
            <x-slot:actions>
                <x-ui.button :href="$listUrl" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier_contact.directory.back') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: the supplier's own fields (General | Contact person). --}}
    <x-ui.record-pane id="supplier-overview" :active="$topActive === 'supplier-overview'">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier_contact.profile.company_name')" :value="$companyName" />
                <x-ui.record-field :label="__('supplier_contact.profile.address')" :value="$profile?->address" :wide="true" />
                <x-ui.record-field :label="__('supplier_contact.profile.category')" :value="$profile?->category" />
                <x-ui.record-field :label="__('supplier_contact.profile.phone')" :value="$profile?->phone" :numeric="true" />
                <x-ui.record-field :label="__('supplier_contact.profile.account_email')" :value="$vendor->email" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('supplier_contact.common.contact_title')">
                <x-ui.record-field :label="__('supplier_contact.fields.name')" :value="$profile?->pic_name" />
                <x-ui.record-field :label="__('supplier_contact.fields.email')">
                    @if($profile?->pic_email)
                        <a href="mailto:{{ $profile->pic_email }}" class="ui-focus-ring tw:text-primary tw:underline tw:underline-offset-2">{{ $profile->pic_email }}</a>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('supplier_contact.fields.phone')" :numeric="true">
                    @if($phoneHref)
                        <a href="tel:{{ $phoneHref }}" class="ui-focus-ring tw:text-primary tw:underline tw:underline-offset-2">{{ $profile->pic_phone }}</a>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: the supplier's pending proposal and the review decision. --}}
    @if($pendingRequest)
        @php $proposed = $pendingRequest->proposed_data ?? []; @endphp
        <x-ui.record-pane id="supplier-pending" :active="$topActive === 'supplier-pending'">
            <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-2">
                <h2 id="pending-contact-title" class="ui-text-balance tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier_contact.directory.pending_title') }}</h2>
                <span class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('supplier_contact.directory.pending_meta', ['date' => $regionalFormatter->timestamp($pendingRequest->requested_at, 'datetime')]) }}
                </span>
            </div>

            <div class="ui-table-responsive">
                <table class="ui-table tw:align-middle tw:m-0 tw:text-ui-sm" aria-labelledby="pending-contact-title">
                    <caption class="tw:sr-only">{{ __('supplier_contact.directory.pending_title') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="tw:w-1/4"><span class="tw:sr-only">{{ __('supplier_contact.common.contact_title') }}</span></th>
                            <th scope="col">{{ __('supplier_contact.directory.current_title') }}</th>
                            <th scope="col">{{ __('supplier_contact.common.proposed') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($fieldLabels as $field => $label)
                            @continue(in_array($field, \App\Models\SupplierChangeRequest::COMPANY_FIELDS, true) && blank($proposed[$field] ?? null))
                            @php
                                $currentValue = $profile?->{$field};
                                $proposedValue = $proposed[$field] ?? null;
                                $changed = (string) $currentValue !== (string) $proposedValue;
                            @endphp
                            <tr>
                                <th scope="row" class="tw:font-normal tw:text-on-surface-variant ui-col-data-name">{{ $label }}</th>
                                <td class="tw:break-all {{ $changed ? 'tw:text-on-surface-variant' : '' }}">{{ $currentValue ?: $notSet }}</td>
                                <td class="tw:break-all">
                                    <span class="{{ $changed ? 'tw:font-semibold tw:text-on-surface' : '' }}">{{ $proposedValue ?: $notSet }}</span>
                                    @if($changed)
                                        <x-ui.status-chip tone="info" size="sm" class="tw:ms-2">{{ __('local_procurement.change_details.changed') }}</x-ui.status-chip>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="tw:flex tw:flex-col tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3 tw:sm:flex-row tw:sm:items-start tw:sm:justify-end">
                <details class="tw:sm:order-1" @if($errors->has('notes')) open @endif>
                    <summary class="ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-md)] tw:cursor-pointer tw:list-none tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline tw:px-3.5 tw:text-ui-sm tw:font-semibold tw:text-error tw:hover:bg-surface-container">
                        <x-ui.icon name="x" size="sm" />
                        <span>{{ __('supplier_contact.directory.reject') }}</span>
                    </summary>
                    <form method="POST" action="{{ route('purchasing.import-suppliers.contact-requests.reject', $pendingRequest) }}" class="tw:mt-3 tw:grid tw:gap-3 tw:sm:w-96" aria-label="{{ __('supplier_contact.directory.reject_title') }}">
                        @csrf
                        <x-ui.textarea name="notes" id="reject-contact-notes" :label="__('supplier_contact.fields.reject_notes')" :placeholder="__('supplier_contact.placeholders.reject_notes')" rows="3" maxlength="1000" required />
                        <div class="tw:flex tw:justify-end">
                            <x-ui.button type="submit" variant="danger">{{ __('supplier_contact.directory.reject_submit') }}</x-ui.button>
                        </div>
                    </form>
                </details>
                <form
                    method="POST"
                    action="{{ route('purchasing.import-suppliers.contact-requests.approve', $pendingRequest) }}"
                    class="tw:sm:order-2"
                    data-adasi-confirm-submit="confirm"
                    data-confirm-use-button-submit="true"
                    data-confirm-title="{{ __('supplier_contact.directory.approve_title') }}"
                    data-confirm-text="{{ __('supplier_contact.directory.approve_body') }}"
                    data-confirm-ok="{{ __('supplier_contact.directory.approve') }}"
                    data-confirm-cancel="{{ __('supplier_contact.directory.cancel') }}"
                >
                    @csrf
                    <x-ui.button type="submit" variant="primary">
                        <x-ui.icon name="check" size="sm" />
                        <span>{{ __('supplier_contact.directory.approve') }}</span>
                    </x-ui.button>
                </form>
            </div>
        </x-ui.record-pane>
    @endif

    {{-- Header tab: set the contact directly (replaces any pending proposal). --}}
    <x-ui.record-pane id="supplier-edit" :active="$topActive === 'supplier-edit'">
        <div>
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier_contact.directory.edit_title') }}</h2>
            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('supplier_contact.directory.edit_help') }}</p>
        </div>
        <form method="POST" action="{{ route('purchasing.import-suppliers.contact.update', $vendor) }}" class="tw:grid tw:max-w-3xl tw:gap-3" novalidate>
            @csrf
            @method('PATCH')
            <x-ui.input name="company_name" id="direct-company-name" :label="__('supplier_contact.profile.company_name')" :value="$profile?->company_name ?: $vendor->name" autocomplete="off" maxlength="255" />
            <x-ui.textarea name="address" id="direct-address" :label="__('supplier_contact.profile.address')" :value="$profile?->address" :placeholder="__('supplier_contact.placeholders.address')" rows="2" maxlength="1000" />
            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <x-ui.input name="phone" id="direct-company-phone" type="tel" :label="__('supplier_contact.profile.phone')" :value="$profile?->phone" :placeholder="__('supplier_contact.placeholders.phone')" autocomplete="off" maxlength="50" />
                <x-ui.input name="category" id="direct-category" :label="__('supplier_contact.profile.category')" :value="$profile?->category" :placeholder="__('supplier_contact.placeholders.category')" autocomplete="off" maxlength="100" />
            </div>
            <x-ui.input name="pic_name" id="direct-pic-name" :label="__('supplier_contact.fields.name')" :value="$profile?->pic_name" :placeholder="__('supplier_contact.placeholders.name')" autocomplete="off" maxlength="100" required />
            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <x-ui.input name="pic_email" id="direct-pic-email" type="email" :label="__('supplier_contact.fields.email')" :value="$profile?->pic_email" :placeholder="__('supplier_contact.placeholders.email')" autocomplete="off" maxlength="100" required />
                <x-ui.input name="pic_phone" id="direct-pic-phone" type="tel" :label="__('supplier_contact.fields.phone')" :value="$profile?->pic_phone" :placeholder="__('supplier_contact.placeholders.phone')" autocomplete="off" maxlength="30" required />
            </div>
            <x-ui.textarea name="reason" id="direct-contact-reason" :label="__('supplier_contact.fields.reason')" :placeholder="__('supplier_contact.placeholders.reason')" rows="2" maxlength="1000" required />
            <div class="tw:flex tw:justify-end">
                <x-ui.button type="submit" variant="outline">{{ __('supplier_contact.directory.save') }}</x-ui.button>
            </div>
        </form>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Supplier scorecard (Import scope) --}}
        <x-ui.record-pane id="supplier-scorecard" :active="$bottomActive === 'supplier-scorecard'">
            <x-ui.supplier-scorecard
                :scorecard="$scorecard ?? null"
                :supplier="$vendor"
                :detail-url="route('purchasing.supplier-scorecards.show', ['vendor' => $vendor, 'period' => $scorecard?->period->months ?? 12])"
                :period-base-url="route('purchasing.import-suppliers.show', $vendor)"
            />
        </x-ui.record-pane>

        {{-- Import legal documents (Business License, Export License, ISO Certificate) --}}
        <x-ui.record-pane id="supplier-legal" :active="$bottomActive === 'supplier-legal'">
            @include('scorecard._legal_documents_panel', [
                'legalSummary' => $legalSummary ?? [],
                'mode' => 'internal',
                'uploadAction' => route('purchasing.import-suppliers.legal-documents.store', $vendor),
                'reviewRouteName' => 'purchasing.import-suppliers.legal-documents.review',
            ])
        </x-ui.record-pane>

        {{-- Contact change history --}}
        <x-ui.record-pane id="supplier-history" :fill="$contactHistoryLocal !== null">
            @if($contactHistoryLocal === null)
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('supplier_contact.profile.history_empty') }}</p>
            @else
                <x-ui.ag-grid
                    id="supplierContactHistoryGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :columns="$contactHistoryLocal['columns']"
                    :initial-rows="$contactHistoryLocal['rows']"
                    :local-total="$contactHistoryLocal['total']"
                    :local-truncated="$contactHistoryLocal['truncated']"
                    :aria-label="__('supplier_contact.common.history_title')"
                />
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

@extends('layouts.app')
@section('title', __('local_procurement.registration.review_title', ['company' => $supplier?->company_name ?? $user->name]))
@section('page-title', __('local_procurement.registration.review_heading'))

@php
    $isPending = $attempt->status === \App\Models\SupplierRegistrationAttempt::STATUS_PENDING;

    // Questionnaire answers of this attempt (never blocks approval).
    $snapshotAnswers = is_array($attempt->snapshot['questionnaire'] ?? null)
        ? \App\Support\SupplierComplianceQuestionnaire::normalize($attempt->snapshot['questionnaire'])
        : \App\Support\SupplierComplianceQuestionnaire::answersFrom($supplier?->compliance_questionnaire);
    $flaggedAnswers = \App\Support\SupplierComplianceQuestionnaire::flagged($snapshotAnswers);

    $topTabs = [
        ['id' => 'registration-record', 'label' => __('local_procurement.registration.tab_record')],
        ['id' => 'registration-questionnaire', 'label' => __('local_procurement.registration.tab_questionnaire'), 'count' => $flaggedAnswers ? count($flaggedAnswers) : null, 'tone' => $flaggedAnswers ? 'warning' : null],
    ];
    if ($isPending) {
        $topTabs[] = ['id' => 'registration-review', 'label' => __('local_procurement.registration.tab_review')];
    }
    $topActive = $isPending && $errors->any() ? 'registration-review' : 'registration-record';

    $documentGrid = \App\Support\Grid\MasterRecordLocalGrids::supplierDocuments(
        $documents,
        $regionalFormatter,
        static fn ($doc): string => \App\Support\PortalPath::routePath('supplier-registrations.document', ['attempt' => $attempt->hash, 'document' => $doc->hash]),
        registrationLabels: true,
    );
    $attemptGrid = \App\Support\Grid\MasterRecordLocalGrids::registrationAttempts($history, (int) $attempt->id, $regionalFormatter);
    $auditGrid = \App\Support\Grid\MasterRecordLocalGrids::registrationAudits($audits, $regionalFormatter);

    $bottomTabs = [
        ['id' => 'registration-documents', 'label' => __('registration.js.step3'), 'count' => $documents->count()],
        ['id' => 'registration-attempts', 'label' => __('local_procurement.registration.attempts'), 'count' => $history->count()],
        ['id' => 'registration-audits', 'label' => __('local_procurement.registration.audit_trail'), 'count' => $audits->count()],
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="supplier-registration-ws"
    storage-key="supplier-registration"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    bottom-active="registration-documents"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$supplier?->company_name ?? $user->name"
            :description="__('local_procurement.registration.reference', ['reference' => $activeAccess?->registration_reference ?? '-', 'attempt' => $attempt->attempt_number, 'date' => $attempt->submitted_at ? $regionalFormatter->timestamp($attempt->submitted_at, 'datetime_comma') : '-'])"
            :eyebrow="__('local_procurement.registration.eyebrow')"
            :record-nav="$recordNav ?? null"
            menu-id="supplier-registration-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::registrationTone($attempt->status)" size="md">
                    {{ \App\Support\StatusHelper::registrationLabel($attempt->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('supplier-registrations.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_procurement.registration.back') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: the registration record (Company & tax | Control | PIC & bank). --}}
    <x-ui.record-pane id="registration-record" :active="$topActive === 'registration-record'">
        @if (session('success'))
            <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
        @endif
        @if (session('error'))
            <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
        @endif

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('local_procurement.registration.company_tax')">
                <x-ui.record-field :label="__('local_procurement.registration.legal_title')" :value="$supplier?->company_title ?: __('local_procurement.registration.not_specified')" />
                <x-ui.record-field :label="__('local_procurement.registration.company_name')" :value="$supplier?->company_name ?? $user->name" />
                <x-ui.record-field :label="__('registration.nib')" :value="$supplier?->nib" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.registration.tax_identity')" :value="$supplier?->npwp" :numeric="true" />
                <x-ui.record-field :label="__('local_procurement.registration.business_category')" :value="$supplier?->category" />
                <x-ui.record-field :label="__('local_invoice.labels.company_phone')" :value="$supplier?->phone" />
                <x-ui.record-field :label="__('local_procurement.registration.portal_email')" :value="$user->email" />
                <x-ui.record-field :label="__('local_procurement.registration.legal_address')" :value="$supplier?->address" :wide="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('local_procurement.registration.application_status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::registrationTone($attempt->status)">
                        {{ \App\Support\StatusHelper::registrationLabel($attempt->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_procurement.registration.pkp')">
                    @if ($supplier?->is_pkp)
                        <x-ui.status-chip tone="success">{{ __('local_procurement.registration.pkp_verified') }}</x-ui.status-chip>
                    @else
                        <x-ui.status-chip tone="neutral">Non-PKP</x-ui.status-chip>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field
                    :label="__('local_procurement.registration.reviewer')"
                    :value="$attempt->reviewed_by ? __('local_procurement.registration.last_review', ['name' => $attempt->reviewer?->name ?? __('local_procurement.registration.reviewer'), 'role' => $attempt->reviewer?->role, 'date' => $attempt->reviewed_at ? $regionalFormatter->timestamp($attempt->reviewed_at, 'datetime_comma') : '-']) : null"
                />
                <x-ui.record-field :label="__('local_procurement.registration.review_notes')" :wide="true">
                    @if ($attempt->reviewer_notes)
                        <span class="tw:whitespace-pre-line">{{ $attempt->reviewer_notes }}</span>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>

            <div class="tw:grid tw:gap-5 tw:min-w-0 tw:content-start">
                <x-ui.record-fields :title="__('local_procurement.registration.pic')">
                    <x-ui.record-field :label="__('common.fields.full_name')" :value="$supplier?->pic_name" />
                    <x-ui.record-field :label="__('common.fields.email')" :value="$supplier?->pic_email" />
                    <x-ui.record-field :label="__('local_procurement.registration.phone')" :value="$supplier?->pic_phone" />
                </x-ui.record-fields>

                <x-ui.record-fields :title="__('local_procurement.registration.bank_details')">
                    <x-ui.record-field :label="__('registration.bank')" :value="$bankAccount?->bank_name" />
                    <x-ui.record-field :label="__('registration.account_number')" :value="$bankAccount?->account_number" :numeric="true" />
                    <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$bankAccount?->account_holder_name" />
                </x-ui.record-fields>
            </div>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: quality & compliance questionnaire of this attempt, plus the supplier's revision notes. --}}
    <x-ui.record-pane id="registration-questionnaire" :active="$topActive === 'registration-questionnaire'">
        <div class="tw:grid tw:gap-4 tw:max-w-4xl">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_procurement.registration.questionnaire') }}</h2>
                @if ($snapshotAnswers !== [])
                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold {{ $flaggedAnswers ? 'tw:text-warning' : 'tw:text-on-surface-variant' }}">
                        <x-ui.icon :name="$flaggedAnswers ? 'alert-triangle' : 'check-circle'" size="xs" />
                        {{ trans_choice('local_procurement.registration.questionnaire_flagged', count($flaggedAnswers), ['count' => count($flaggedAnswers)]) }}
                    </span>
                @endif
            </div>

            @if ($snapshotAnswers === [])
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.questionnaire_missing') }}</p>
            @else
                <dl class="tw:m-0 tw:grid tw:gap-1.5 tw:text-ui-sm">
                    @foreach (\App\Support\SupplierComplianceQuestionnaire::keys() as $index => $questionKey)
                        @php
                            $answer = $snapshotAnswers[$questionKey] ?? null;
                            $isFlagged = \App\Support\SupplierComplianceQuestionnaire::isFlagged($questionKey, $answer);
                        @endphp
                        <div class="tw:flex tw:items-start tw:justify-between tw:gap-3 tw:rounded-ui-xs tw:border tw:px-3 tw:py-2 {{ $isFlagged ? 'tw:border-warning/50 tw:bg-warning/5' : 'tw:border-outline-variant' }}">
                            <dt class="tw:text-on-surface tw:text-pretty">{{ $index + 1 }}. {{ __('registration.questionnaire.questions.'.$questionKey) }}</dt>
                            <dd class="tw:m-0 tw:shrink-0 tw:text-end">
                                <span class="tw:font-semibold tw:text-on-surface">
                                    {{ $answer === null ? __('registration.questionnaire.not_answered') : __('registration.questionnaire.'.$answer) }}
                                </span>
                                @if ($isFlagged)
                                    <span class="tw:mt-0.5 tw:flex tw:items-center tw:justify-end tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-warning">
                                        <x-ui.icon name="alert-triangle" size="xs" />
                                        {{ __('registration.questionnaire.needs_attention') }}
                                    </span>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @endif

            @if (filled($attempt->snapshot['revision_notes'] ?? null))
                <section class="tw:grid tw:gap-1.5">
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_procurement.registration.snapshot_revision_notes') }}</h2>
                    <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant tw:whitespace-pre-line">{{ $attempt->snapshot['revision_notes'] }}</p>
                </section>
            @endif
        </div>
    </x-ui.record-pane>

    {{-- Header tab: reviewer decision (approve & activate, request revision, reject). Pending attempts only. --}}
    @if ($isPending)
        @php
            $snapshotBank = $attempt->submission_snapshot['bank'] ?? [];
            $declarationId = (int) ($attempt->submission_snapshot['documents'][\App\Models\SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING]['document_id'] ?? 0);
            $declarationDoc = $user->supplierMasterDocuments->firstWhere('id', $declarationId);
        @endphp
        <x-ui.record-pane id="registration-review" :active="$topActive === 'registration-review'">
            @if ($errors->any())
                <x-ui.alert tone="error">
                    @foreach ($errors->all() as $err)
                        <div>{{ $err }}</div>
                    @endforeach
                </x-ui.alert>
            @endif

            <div class="tw:grid tw:gap-6 tw:items-start tw:xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                {{-- APPROVE & ACTIVATE (SINGLE REVIEWER) --}}
                <section class="tw:grid tw:gap-3 tw:min-w-0" aria-labelledby="registration-approve-heading">
                    <h2 id="registration-approve-heading" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-base tw:font-bold tw:text-on-surface">
                        <x-ui.icon name="check-circle" size="sm" class="tw:text-success" />
                        {{ __('local_procurement.registration.approve_supplier') }}
                    </h2>
                    <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">
                        {{ __('local_procurement.registration.approve_help', ['attempt' => $attempt->attempt_number, 'email' => $user->email]) }}
                    </p>

                    <form method="POST" action="{{ route('supplier-registrations.approve', $attempt->hash) }}" class="tw:grid tw:gap-4" aria-labelledby="registration-approve-heading">
                        @csrf
                        <input type="hidden" name="scopes[]" value="local">

                        {{-- SCOPE ASSIGNMENT (Public registration is strictly for Local Suppliers) --}}
                        <div class="tw:rounded-ui-xs tw:border tw:border-outline-variant tw:p-4">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:mb-1">
                                <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('local_procurement.registration.assign_scopes') }}</span>
                                <x-ui.status-chip tone="info" size="sm">{{ __('local_procurement.registration.local_only') }}</x-ui.status-chip>
                            </div>
                            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.registration.local_scope') }}</p>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.local_scope_help') }}</p>
                        </div>

                        {{-- VENDOR CATEGORY (decides whether a Surat Jalan is required on invoices) --}}
                        <div class="tw:rounded-ui-xs tw:border tw:border-outline-variant tw:p-4">
                            <label for="approve_vendor_category" class="tw:block tw:text-ui-sm tw:font-bold tw:text-on-surface tw:mb-2">
                                {{ __('local_procurement.registration.assign_vendor_category') }} <span class="tw:text-error">*</span>
                            </label>
                            <select
                                id="approve_vendor_category"
                                name="vendor_category"
                                required
                                @error('vendor_category') aria-invalid="true" aria-describedby="approve_vendor_category_error" @enderror
                                class="ui-motion tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary/20"
                            >
                                <option value="">{{ __('local_procurement.registration.select_vendor_category') }}</option>
                                @foreach (\App\Models\Supplier::VENDOR_CATEGORIES as $vendorCategoryOption)
                                    <option value="{{ $vendorCategoryOption }}" @selected(old('vendor_category', $supplier?->vendor_category) === $vendorCategoryOption)>
                                        {{ \App\Support\StatusHelper::vendorCategoryLabel($vendorCategoryOption) }}
                                    </option>
                                @endforeach
                            </select>
                            @error('vendor_category')
                                <p id="approve_vendor_category_error" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $message }}</p>
                            @enderror
                            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.vendor_category_help') }}</p>
                        </div>

                        {{-- BANK ACCOUNT CONFIRMATION (the reviewer vouches that the SKNR matches the submitted account) --}}
                        <div class="tw:rounded-ui-xs tw:border tw:border-outline-variant tw:p-4">
                            <p class="tw:m-0 tw:mb-2 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('local_procurement.registration.bank_confirm_title') }}</p>
                            <dl class="tw:m-0 tw:mb-3 tw:grid tw:grid-cols-3 tw:gap-x-3 tw:gap-y-1 tw:text-ui-xs">
                                <dt class="tw:text-on-surface-variant">{{ __('local_procurement.vendor_ui.bank_name') }}</dt>
                                <dd class="tw:col-span-2 tw:m-0 tw:font-semibold tw:text-on-surface">{{ $snapshotBank['bank_name'] ?? '-' }}</dd>
                                <dt class="tw:text-on-surface-variant">{{ __('local_procurement.vendor_ui.bank_number') }}</dt>
                                <dd class="tw:col-span-2 tw:m-0 ui-tabular-nums tw:font-semibold tw:text-on-surface">{{ $snapshotBank['account_number'] ?? '-' }}</dd>
                                <dt class="tw:text-on-surface-variant">{{ __('local_invoice.labels.account_name') }}</dt>
                                <dd class="tw:col-span-2 tw:m-0 tw:font-semibold tw:text-on-surface">{{ $snapshotBank['account_holder_name'] ?? '-' }}</dd>
                            </dl>
                            @if ($declarationDoc)
                                <a
                                    href="{{ route('supplier-registrations.document', ['attempt' => $attempt->hash, 'document' => $declarationDoc->hash]) }}"
                                    data-download-pdf
                                    data-no-loader
                                    class="ui-focus-ring tw:mb-3 tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:underline tw:no-underline"
                                >
                                    <x-ui.icon name="download" size="xs" />
                                    <span>{{ __('local_procurement.registration.doc_bank_declaration') }}: {{ $declarationDoc->original_filename }}</span>
                                </a>
                            @else
                                <p class="tw:m-0 tw:mb-3 tw:text-ui-xs tw:font-semibold tw:text-error">{{ __('local_procurement.registration.bank_declaration_missing') }}</p>
                            @endif
                            <label class="tw:flex tw:items-start tw:gap-2.5 tw:cursor-pointer">
                                <input type="checkbox" name="confirm_bank_declaration" value="1" class="ui-check tw:mt-0.5" @disabled(! $declarationDoc)>
                                <span class="tw:text-ui-sm tw:text-on-surface">{{ __('local_procurement.registration.bank_confirm_checkbox') }}</span>
                            </label>
                            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.bank_confirm_help') }}</p>
                        </div>

                        {{-- OPTIONAL APPROVAL NOTES --}}
                        <div>
                            <label for="approval_notes" class="tw:block tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1">
                                {{ __('local_procurement.registration.approval_notes') }}
                            </label>
                            <textarea
                                id="approval_notes"
                                name="notes"
                                rows="2"
                                class="ui-motion tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-2.5 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary"
                                placeholder="{{ __('local_procurement.registration.approval_example') }}"
                            ></textarea>
                        </div>

                        <div class="tw:flex tw:justify-end">
                            <button
                                type="submit"
                                class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:px-5 tw:py-2 tw:rounded-ui-sm tw:bg-success tw:text-on-success tw:text-ui-sm tw:font-semibold tw:border-0 tw:hover:brightness-95 tw:disabled:opacity-50"
                            >
                                <x-ui.icon name="check-circle" size="xs" />
                                <span>{{ __('local_procurement.registration.confirm_approval') }}</span>
                            </button>
                        </div>
                    </form>
                </section>

                <div class="tw:grid tw:gap-6 tw:min-w-0">
                    {{-- REQUEST REVISION --}}
                    <section class="tw:grid tw:gap-3" aria-labelledby="registration-revision-heading">
                        <h2 id="registration-revision-heading" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-base tw:font-bold tw:text-on-surface">
                            <x-ui.icon name="edit" size="sm" class="tw:text-info" />
                            {{ __('local_procurement.registration.revision_title') }}
                        </h2>
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_procurement.registration.revision_help') }}</p>

                        <form method="POST" action="{{ route('supplier-registrations.revision', $attempt->hash) }}" class="tw:grid tw:gap-3" aria-labelledby="registration-revision-heading">
                            @csrf
                            <div>
                                <label for="revision_reason" class="tw:block tw:text-ui-sm tw:font-bold tw:text-on-surface tw:mb-1">
                                    {{ __('local_procurement.registration.revision_reason') }} <span class="tw:text-error">*</span>
                                </label>
                                <textarea
                                    id="revision_reason"
                                    name="reason"
                                    rows="4"
                                    class="ui-motion tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary"
                                    placeholder="{{ __('local_procurement.registration.revision_example') }}"
                                    required
                                ></textarea>
                            </div>
                            <div class="tw:flex tw:justify-end">
                                <button type="submit" class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:px-5 tw:py-2 tw:rounded-ui-sm tw:bg-info tw:text-on-info tw:text-ui-sm tw:font-semibold tw:border-0 tw:hover:brightness-95">
                                    <x-ui.icon name="edit" size="xs" />
                                    <span>{{ __('local_procurement.registration.send_revision') }}</span>
                                </button>
                            </div>
                        </form>
                    </section>

                    {{-- REJECT REGISTRATION --}}
                    <section class="tw:grid tw:gap-3" aria-labelledby="registration-reject-heading">
                        <h2 id="registration-reject-heading" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-base tw:font-bold tw:text-on-surface">
                            <x-ui.icon name="alert-triangle" size="sm" class="tw:text-error" />
                            {{ __('local_procurement.registration.reject_title') }}
                        </h2>
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_procurement.registration.reject_help') }}</p>

                        <form method="POST" action="{{ route('supplier-registrations.reject', $attempt->hash) }}" class="tw:grid tw:gap-3" aria-labelledby="registration-reject-heading">
                            @csrf
                            <div>
                                <label for="reject_reason" class="tw:block tw:text-ui-sm tw:font-bold tw:text-on-surface tw:mb-1">
                                    {{ __('local_procurement.registration.reject_reason') }} <span class="tw:text-error">*</span>
                                </label>
                                <textarea
                                    id="reject_reason"
                                    name="reason"
                                    rows="3"
                                    class="ui-motion tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary"
                                    placeholder="{{ __('local_procurement.registration.reject_example') }}"
                                    required
                                ></textarea>
                            </div>
                            <div class="tw:flex tw:justify-end">
                                <button type="submit" class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:px-5 tw:py-2 tw:rounded-ui-sm tw:bg-error tw:text-on-error tw:text-ui-sm tw:font-semibold tw:border-0 tw:hover:brightness-95">
                                    <x-ui.icon name="x-circle" size="xs" />
                                    <span>{{ __('local_procurement.registration.confirm_rejection') }}</span>
                                </button>
                            </div>
                        </form>
                    </section>
                </div>
            </div>
        </x-ui.record-pane>
    @endif

    <x-slot:bottom>
        <x-ui.record-pane id="registration-documents" :active="true">
            <h2 class="tw:sr-only">{{ __('registration.js.step3') }}</h2>
            @if ($documentGrid['total'] === 0)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.documents_empty') }}</p>
            @else
                <x-ui.ag-grid
                    id="registrationDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    :columns="$documentGrid['columns']"
                    :initial-rows="$documentGrid['rows']"
                    :local-total="$documentGrid['total']"
                    :local-truncated="$documentGrid['truncated']"
                    :aria-label="__('registration.js.step3')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>

        <x-ui.record-pane id="registration-attempts" :active="false">
            <h2 class="tw:sr-only">{{ __('local_procurement.registration.attempts') }}</h2>
            <x-ui.ag-grid
                id="registrationAttemptsGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                :columns="$attemptGrid['columns']"
                :initial-rows="$attemptGrid['rows']"
                :local-total="$attemptGrid['total']"
                :local-truncated="$attemptGrid['truncated']"
                :aria-label="__('local_procurement.registration.attempts')"
                :qbe-open="false"
            />
        </x-ui.record-pane>

        <x-ui.record-pane id="registration-audits" :active="false">
            <h2 class="tw:sr-only">{{ __('local_procurement.registration.audit_trail') }}</h2>
            @if ($auditGrid['total'] === 0)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.registration.audit_empty') }}</p>
            @else
                <x-ui.ag-grid
                    id="registrationAuditsGrid"
                    variant="detail"
                    mode="local"
                    :columns="$auditGrid['columns']"
                    :initial-rows="$auditGrid['rows']"
                    :local-total="$auditGrid['total']"
                    :local-truncated="$auditGrid['truncated']"
                    :aria-label="__('local_procurement.registration.audit_trail')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

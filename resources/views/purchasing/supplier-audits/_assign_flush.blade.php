{{--
    Assign Supplier Audit on the Flush surface, laid out like Create PR (Infor tdpur2600m000): command bar,
    General / Control header and a lines table. Suppliers are added with the Browse/Zoom lookup
    `audit_suppliers`, which lists only local suppliers without an active audit (D7). Each line carries its
    `supplier_ids[]` as a concealed checkbox, so the unsaved-changes guard sees it.
    Behaviour: resources/js/supplier-audit-assign.js.
--}}
@php
    $backUrl = \App\Support\PurchasingNavigation::listUrl('purchasing.supplier-audits.index');
    $eligible = $suppliers->whereNull('active_status')->values();
    $busyCount = $suppliers->count() - $eligible->count();
    $never = __('supplier_audit.create_extra.never_audited');
    $eligibleData = $eligible->map(fn ($s) => ['value' => $s['value'], 'label' => $s['label'], 'email' => $s['email'], 'last' => $s['last_audit'] ?? $never])->values();
    $selected = $eligibleData->whereIn('value', $oldSelected)->values();
    $cannotAssign = ! $template || $eligible->isEmpty();
    $assignDate = app(\App\Services\RegionalDisplayFormatter::class)->timestamp(\App\Support\BusinessTime::now(), 'date');
    $lookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => 'audit_suppliers']);
    $addLabel = __('supplier_audit.create_extra.add_supplier');
@endphp

<div
    class="ui-infor-form ui-flush-edge"
    style="--ui-pr-header-ratio: 52vh"
    data-supplier-audit-assign
    data-summary-template="{{ __('supplier_audit.create_extra.lines_summary', ['selected' => ':selected', 'available' => $eligible->count(), 'busy' => $busyCount]) }}"
    data-remove-template="{{ __('supplier_audit.create_extra.remove_supplier', ['name' => ':name']) }}"
>
    <h1 class="tw:sr-only">{{ __('supplier_audit.create.title') }}</h1>

    <form method="POST" action="{{ route('purchasing.supplier-audits.store') }}" id="supplierAuditAssignForm" data-async-submit data-async-files-hint="false" class="tw:m-0 tw:min-w-0">
        @csrf

        <div class="ui-infor-form__command-bar" role="toolbar" aria-label="{{ __('supplier_audit.create.title') }}">
            <div class="ui-infor-form__command-group">
                <a href="{{ $backUrl }}" class="ui-infor-form__cmd-btn ui-focus-ring" data-ui-tooltip="{{ __('supplier_audit.actions.back_to_list') }}" aria-label="{{ __('supplier_audit.actions.back_to_list') }}">
                    <x-ui.icon name="arrow-left" size="sm" aria-hidden="true" />
                </a>
                <button type="button" class="ui-infor-form__cmd-btn ui-focus-ring" data-audit-clear data-ui-tooltip="{{ __('supplier_audit.actions.clear') }}" aria-label="{{ __('supplier_audit.actions.clear') }}">
                    <x-ui.icon name="undo-2" size="sm" aria-hidden="true" />
                </button>
            </div>
            <span class="ui-infor-form__command-sep" aria-hidden="true"></span>
            <div class="ui-infor-form__command-group">
                <button type="button" class="ui-infor-form__cmd-btn ui-focus-ring" data-audit-add @disabled($eligible->isEmpty())>
                    <x-ui.icon name="file-plus-2" size="sm" aria-hidden="true" />
                    <span>{{ $addLabel }}</span>
                </button>
                <button type="button" class="ui-infor-form__cmd-btn ui-focus-ring" data-audit-add-all @disabled($eligible->isEmpty())>
                    <x-ui.icon name="list-plus" size="sm" aria-hidden="true" />
                    <span>{{ __('supplier_audit.create_extra.add_all') }}</span>
                </button>
            </div>
            <span class="ui-infor-form__command-sep" aria-hidden="true"></span>
            <div class="ui-infor-form__command-group">
                <button type="submit" class="ui-infor-form__cmd-btn ui-focus-ring" data-audit-submit @disabled($cannotAssign)>
                    <x-ui.icon name="send" size="sm" aria-hidden="true" />
                    <span>{{ __('supplier_audit.actions.assign') }}</span>
                    <span class="ui-tabular-nums" data-audit-count>@if($selected->isNotEmpty())({{ $selected->count() }})@endif</span>
                </button>
            </div>
        </div>

        {{-- async-form-submit fills this; without it the summary is prepended above the command bar. --}}
        <div class="tw:mx-4 tw:mt-2" data-async-error-summary hidden></div>

        @if(! $template)
            <x-ui.alert tone="warning" band :title="__('supplier_audit.errors.no_active_template')">{{ __('supplier_audit.create.no_template') }}</x-ui.alert>
        @endif

        <div class="ui-infor-form__header-pane">
            <div class="ui-infor-form__columns">
                <div>
                    <h2 class="ui-infor-form__group-title">{{ __('supplier_audit.create_extra.group_general') }}</h2>
                    <div class="ui-infor-form__field-rows">
                        <div class="ui-infor-form__field-row">
                            <label for="period_label" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('supplier_audit.fields.period') }}</label>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <input type="text" id="period_label" name="period_label" value="{{ old('period_label') }}" required maxlength="100"
                                    class="ui-input ui-input--sm tw:w-56" @error('period_label') aria-invalid="true" @enderror>
                                <x-ui.field-error :messages="$errors->get('period_label')" class="tw:basis-full" />
                            </div>
                        </div>

                        <div class="ui-infor-form__field-row">
                            <span class="ui-infor-form__field-label" aria-hidden="true">{{ __('supplier_audit.fields.due_date') }}</span>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2" role="group" aria-label="{{ __('supplier_audit.fields.due_date') }}">
                                <x-ui.date-picker name="due_date" id="due_date" size="sm" class="tw:w-56"
                                    aria-label="{{ __('supplier_audit.fields.due_date') }}"
                                    :min="\App\Support\BusinessTime::today()->toDateString()" />
                            </div>
                        </div>

                        <div class="ui-infor-form__field-row">
                            <span id="supplierAuditSupplierLabel" class="ui-infor-form__field-label">{{ __('supplier_audit.fields.suppliers') }}</span>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:min-w-0">
                                {{-- Same zoom control as Create PR's Supplier Audience. --}}
                                <span
                                    class="tw:inline-flex"
                                    data-ui-browse-field
                                    data-lookup-entity="audit_suppliers"
                                    data-lookup-url="{{ $lookupUrl }}"
                                    data-lookup-mode="multi"
                                    data-lookup-context="all"
                                    data-lookup-value-key="hash"
                                    data-lookup-title="{{ __('table.lookup.titles.audit_suppliers') }}"
                                    data-lookup-multi-values='@json($selected->pluck('value'))'
                                >
                                    {{-- Error anchor: a `supplier_ids` message belongs under the zoom, not on a table row. Disabled, so never posted. --}}
                                    <input type="hidden" name="supplier_ids" disabled>
                                    <button type="button" id="supplierAuditZoom" class="ui-infor-form__lookup ui-focus-ring" data-ui-browse-trigger
                                        data-ui-tooltip="{{ $addLabel }} (Ctrl+B)" aria-labelledby="supplierAuditSupplierLabel supplierAuditZoom" @disabled($eligible->isEmpty())>
                                        <span class="ui-tabular-nums" data-audit-zoom-count>{{ $selected->count() }}</span>
                                        <x-ui.icon name="text-search" size="sm" class="ui-infor-form__lookup-icon" aria-hidden="true" />
                                    </button>
                                </span>
                                <x-ui.field-error :messages="$errors->get('supplier_ids')" class="tw:basis-full" data-field-error="supplier_ids" />
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <h2 class="ui-infor-form__group-title">{{ __('supplier_audit.create_extra.group_control') }}</h2>
                    <div class="ui-infor-form__field-rows">
                        <div class="ui-infor-form__field-row">
                            <span class="ui-infor-form__field-label">{{ __('supplier_audit.create_extra.assign_date') }}</span>
                            <span class="ui-infor-form__readonly-box ui-infor-form__control--md ui-tabular-nums">
                                <span>{{ $assignDate }}</span>
                                <x-ui.icon name="calendar" size="sm" class="ui-infor-form__lookup-icon" aria-hidden="true" />
                            </span>
                        </div>
                        <div class="ui-infor-form__field-row">
                            <span class="ui-infor-form__field-label">{{ __('supplier_audit.fields.template') }}</span>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <span class="ui-infor-form__description">{{ $template?->title ?? '—' }}</span>
                                @if($template)
                                    <x-ui.status-chip tone="success">v{{ $template->version }} · {{ __('supplier_audit.create_extra.active_badge') }}</x-ui.status-chip>
                                @endif
                            </div>
                        </div>
                        <div class="ui-infor-form__field-row">
                            <span class="ui-infor-form__field-label">{{ __('supplier_audit.fields.status') }}</span>
                            <div><x-ui.status-chip tone="neutral">{{ __('supplier_audit.create_extra.draft') }}</x-ui.status-chip></div>
                        </div>
                    </div>
                    <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __('supplier_audit.create.due_date_help') }}</p>
                </div>
            </div>
        </div>

        <div class="ui-infor-form__lines-pane tw:border-t tw:border-outline-variant">
            <div class="tw:overflow-x-auto" role="region" tabindex="0" aria-label="{{ __('supplier_audit.create_extra.lines_caption') }}">
                <table class="ui-table ui-table--hover ui-table--sm tw:mb-0 tw:w-full tw:align-middle tw:text-ui-xs">
                    <caption class="tw:sr-only">{{ __('supplier_audit.create_extra.lines_caption') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('supplier_audit.fields.supplier') }}</th>
                            <th scope="col">{{ __('supplier_audit.create_extra.col_email') }}</th>
                            <th scope="col">{{ __('supplier_audit.create_extra.col_last_audit') }}</th>
                            <th scope="col" class="tw:w-12"><span class="tw:sr-only">{{ __('common.table.action') }}</span></th>
                        </tr>
                    </thead>
                    <tbody data-audit-rows>
                        @foreach($selected as $row)
                            <tr data-audit-row="{{ $row['value'] }}">
                                <th scope="row" class="tw:text-start tw:font-semibold">{{ $row['label'] }}<input type="checkbox" name="supplier_ids[]" value="{{ $row['value'] }}" checked hidden></th>
                                <td>{{ $row['email'] }}</td>
                                <td>{{ $row['last'] }}</td>
                                <td class="tw:text-end">
                                    <button type="button" class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--danger ui-focus-ring" data-audit-remove aria-label="{{ __('supplier_audit.create_extra.remove_supplier', ['name' => $row['label']]) }}">
                                        <x-ui.icon name="x" size="sm" aria-hidden="true" />
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="tw:m-0 tw:px-4 tw:py-6 tw:text-center tw:text-ui-sm tw:text-on-surface-variant" data-audit-empty @if($selected->isNotEmpty()) hidden @endif>
                {{ $eligible->isEmpty() ? __('supplier_audit.create_extra.empty_none_available') : __('supplier_audit.create_extra.empty_lines') }}
            </p>
            <div class="ui-infor-form__statusbar">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" role="status" aria-live="polite" data-audit-summary>
                    {{ __('supplier_audit.create_extra.lines_summary', ['selected' => $selected->count(), 'available' => $eligible->count(), 'busy' => $busyCount]) }}
                </p>
            </div>
        </div>
    </form>

    <template data-audit-row-template>
        <tr>
            <th scope="row" class="tw:text-start tw:font-semibold"><span data-cell="label"></span><input type="checkbox" name="supplier_ids[]" checked hidden></th>
            <td data-cell="email"></td>
            <td data-cell="last"></td>
            <td class="tw:text-end">
                <button type="button" class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--danger ui-focus-ring" data-audit-remove>
                    <x-ui.icon name="x" size="sm" aria-hidden="true" />
                </button>
            </td>
        </tr>
    </template>
    <script type="application/json" data-audit-suppliers>@json($eligibleData)</script>
</div>

@pushOnce('scripts', 'adasi-lookup-modal')
    <x-ui.lookup-modal />
@endPushOnce

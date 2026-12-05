@extends('layouts.app')
@section('title', __('ga.approval_settings.page_title'))
@section('page-title', __('ga.approval_settings.title'))

@section('content')
@php
    use App\Models\Department;
    use App\Models\GaClaim;

    $isEnabled = (bool) ($config['enabled'] ?? true);
    $enabledTypes = array_values((array) ($config['claim_types'] ?? []));
    $initialEnabled = (bool) old('is_enabled', $isEnabled);
    $initialTypes = array_values((array) old('claim_types', $enabledTypes));
    $totalClaimTypes = count($claimTypes);
    $enabledTypeCount = count($enabledTypes);
    $customOverrideCount = $departments->filter(
        static fn (Department $dept): bool => $dept->deptHeadApprovalMode() !== Department::DEPT_HEAD_MODE_DEFAULT
    )->count();

    $eligiblePendingHashes = [];
    $notRequiredPendingHashes = [];
    foreach ($pendingClaims as $pClaim) {
        $meta = $pendingMeta[$pClaim->id] ?? ['still_required' => true, 'can_bypass' => false];
        if ($meta['can_bypass']) {
            $eligiblePendingHashes[] = $pClaim->hash;
            if (! $meta['still_required']) {
                $notRequiredPendingHashes[] = $pClaim->hash;
            }
        }
    }

    $deptSearchIndex = $departments->mapWithKeys(static function (Department $dept): array {
        $haystack = mb_strtolower(trim($dept->name.' '.($dept->head?->name ?? '')));

        return [
            $dept->hash => [
                'haystack' => $haystack,
                'override' => $dept->deptHeadApprovalMode() !== Department::DEPT_HEAD_MODE_DEFAULT,
            ],
        ];
    })->all();
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.approval_settings.title')"
        :description="__('ga.approval_settings.subtitle')"
        :eyebrow="__('ga.approval_settings.eyebrow')"
    >
        <x-slot:status>
            <x-ui.status-chip :tone="$isEnabled ? 'success' : 'neutral'">
                {{ $isEnabled ? __('ga.approval_settings.status_enabled') : __('ga.approval_settings.status_disabled') }}
            </x-ui.status-chip>
        </x-slot:status>
        <x-slot:actions>
            <x-ui.button :href="route('finance.departments.index')" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="building-2" size="sm" /></x-slot:leading>
                {{ __('navigation.departments') }}
            </x-ui.button>
            <x-ui.button :href="route('finance.ga-claims.advances.index')" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="wallet" size="sm" /></x-slot:leading>
                {{ __('navigation.advance_monitoring') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif
    @if(session('info'))
        <x-ui.alert tone="info">{{ session('info') }}</x-ui.alert>
    @endif
    @if($errors->any() || $errors->deptHeadBypass->any())
        <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach([...$errors->all(), ...$errors->deptHeadBypass->all()] as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    {{-- Section 1: Global Policy & Per-Claim-Type Routing Matrix --}}
    <div
        class="tw:min-w-0"
        x-data="{
            savedEnabled: @js($isEnabled),
            savedTypes: @js($enabledTypes),
            globalEnabled: @js($initialEnabled),
            selectedTypes: @js($initialTypes),
            totalTypes: @js($totalClaimTypes),
            selectedCountTpl: @js(__('ga.approval_settings.selected_count', ['selected' => ':selected', 'total' => ':total'])),
            get activeSelectedCount() {
                return this.globalEnabled ? this.selectedTypes.length : 0;
            },
            get isDirty() {
                if (this.globalEnabled !== this.savedEnabled) return true;
                if (this.selectedTypes.length !== this.savedTypes.length) return true;
                const a = [...this.selectedTypes].sort();
                const b = [...this.savedTypes].sort();
                return a.some((val, idx) => val !== b[idx]);
            },
            selectedSummaryText() {
                return this.selectedCountTpl
                    .replace(':selected', String(this.activeSelectedCount))
                    .replace(':total', String(this.totalTypes));
            },
            resetPolicy() {
                this.globalEnabled = this.savedEnabled;
                this.selectedTypes = [...this.savedTypes];
            }
        }"
    >
        <x-ui.card :title="__('ga.approval_settings.global_section')">
        @if($settingRecord?->updater && $settingRecord?->updated_at)
            <x-slot:actions>
                <span class="tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('ga.approval_settings.last_updated', [
                        'name' => $settingRecord->updater->name,
                        'date' => $regionalFormatter->timestamp($settingRecord->updated_at, 'short_datetime'),
                    ]) }}
                </span>
            </x-slot:actions>
        @endif

        <form
            id="deptHeadGlobalPolicyForm"
            method="POST"
            action="{{ route('finance.approval-settings.update') }}"
            class="tw:grid tw:gap-5"
        >
            @csrf
            @method('PUT')

            <label
                for="dept-head-global-switch"
                class="ui-policy-toggle-row tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-4 tw:rounded-ui-md tw:p-4 tw:cursor-pointer"
                :class="{ 'is-active': globalEnabled }"
            >
                <span class="tw:min-w-0 tw:flex-1 tw:grid tw:gap-1">
                    <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface">
                        {{ __('ga.approval_settings.global_toggle_label') }}
                    </span>
                    <span id="dept-head-global-help" class="tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('ga.approval_settings.global_toggle_help') }}
                    </span>
                </span>
                <span class="tw:inline-flex tw:shrink-0 tw:items-center tw:gap-3">
                    <span
                        class="tw:text-ui-xs tw:font-bold"
                        :class="globalEnabled ? 'tw:text-primary-text' : 'tw:text-on-surface-variant'"
                        x-text="globalEnabled ? @js(__('ga.approval_settings.state_on')) : @js(__('ga.approval_settings.state_off'))"
                    >
                        {{ $initialEnabled ? __('ga.approval_settings.state_on') : __('ga.approval_settings.state_off') }}
                    </span>
                    <input type="hidden" name="is_enabled" value="0">
                    <x-ui.switch
                        id="dept-head-global-switch"
                        name="is_enabled"
                        value="1"
                        switch
                        aria-describedby="dept-head-global-help"
                        x-model="globalEnabled"
                        :checked="$initialEnabled"
                    />
                </span>
            </label>

            <div x-show="!globalEnabled" x-cloak>
                <x-ui.alert tone="info">
                    {{ __('ga.approval_settings.global_off_notice') }}
                </x-ui.alert>
            </div>

            {{-- Preserve selected claim types in POST when fieldset is disabled while Global switch is OFF --}}
            <template x-if="!globalEnabled">
                <div>
                    <template x-for="preservedType in selectedTypes" :key="'keep-' + preservedType">
                        <input type="hidden" name="claim_types[]" :value="preservedType">
                    </template>
                </div>
            </template>

            <fieldset class="tw:m-0 tw:border-0 tw:p-0 tw:grid tw:gap-3" x-bind:disabled="!globalEnabled">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                    <legend class="tw:p-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">
                        {{ __('ga.approval_settings.claim_types_label') }}
                    </legend>
                    <span
                        class="ui-tabular-nums tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-2.5 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant"
                        x-text="selectedSummaryText()"
                    >
                        {{ __('ga.approval_settings.selected_count', ['selected' => $initialEnabled ? count($initialTypes) : 0, 'total' => $totalClaimTypes]) }}
                    </span>
                </div>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('ga.approval_settings.claim_types_help') }}
                </p>

                <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:gap-3">
                    @foreach($claimTypes as $typeIndex => $type)
                        @php
                            $isChecked = in_array($type, $initialTypes, true);
                            $isGaChained = $gaApprovalEnabled && in_array($type, $gaGatedTypes, true);
                            $routeWhenOn = $isGaChained
                                ? __('ga.approval_settings.route_dept_ga_finance')
                                : __('ga.approval_settings.route_dept_finance');
                            $routeWhenOff = $isGaChained
                                ? __('ga.approval_settings.route_ga_finance')
                                : __('ga.approval_settings.route_direct_finance');
                        @endphp
                        <label
                            for="claim-type-policy-{{ $typeIndex }}"
                            class="ui-policy-toggle-row tw:flex tw:items-center tw:justify-between tw:gap-4 tw:rounded-ui-sm tw:px-4 tw:py-3.5 tw:cursor-pointer"
                            :class="{
                                'is-active': globalEnabled && selectedTypes.includes(@js($type)),
                                'is-disabled': !globalEnabled
                            }"
                        >
                            <span class="tw:min-w-0 tw:flex-1 tw:grid tw:gap-1">
                                <span class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-0.5">
                                    <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ GaClaim::claimTypeLabel($type) }}
                                    </span>
                                    <span
                                        class="tw:text-ui-xs tw:font-semibold"
                                        :class="(globalEnabled && selectedTypes.includes(@js($type))) ? 'tw:text-primary-text' : 'tw:text-on-surface-variant'"
                                        x-text="(globalEnabled && selectedTypes.includes(@js($type))) ? @js(__('ga.approval_settings.rule_required')) : @js(__('ga.approval_settings.rule_skipped'))"
                                    >
                                        {{ ($initialEnabled && $isChecked) ? __('ga.approval_settings.rule_required') : __('ga.approval_settings.rule_skipped') }}
                                    </span>
                                </span>
                                <span
                                    class="tw:text-ui-xs tw:text-on-surface-variant"
                                    x-text="(globalEnabled && selectedTypes.includes(@js($type))) ? @js($routeWhenOn) : @js($routeWhenOff)"
                                >
                                    {{ ($initialEnabled && $isChecked) ? $routeWhenOn : $routeWhenOff }}
                                </span>
                            </span>
                            <x-ui.switch
                                id="claim-type-policy-{{ $typeIndex }}"
                                name="claim_types[]"
                                :value="$type"
                                switch
                                x-model="selectedTypes"
                                :checked="$isChecked"
                            />
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </form>

        <x-slot:footer>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                <div class="tw:min-w-0" role="status" aria-live="polite">
                    <span x-show="isDirty" x-cloak class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                        <x-ui.icon name="circle-alert" size="xs" class="tw:text-warning tw:shrink-0" />
                        <span>{{ __('ga.approval_settings.unsaved_changes') }}</span>
                    </span>
                    <span x-show="!isDirty" class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" x-text="selectedSummaryText()">
                        {{ __('ga.approval_settings.selected_count', ['selected' => $initialEnabled ? count($initialTypes) : 0, 'total' => $totalClaimTypes]) }}
                    </span>
                </div>
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <x-ui.button
                        type="button"
                        variant="ghost"
                        size="sm"
                        x-show="isDirty"
                        x-cloak
                        x-on:click="resetPolicy()"
                    >
                        <x-slot:leading><x-ui.icon name="rotate-ccw" size="sm" /></x-slot:leading>
                        {{ __('ga.approval_settings.reset_changes') }}
                    </x-ui.button>
                    <x-ui.button type="submit" form="deptHeadGlobalPolicyForm" variant="primary" size="md">
                        <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                        {{ __('ga.approval_settings.save_global') }}
                    </x-ui.button>
                </div>
            </div>
        </x-slot:footer>
        </x-ui.card>
    </div>

    {{-- Section 2: Per-Department Override --}}
    <div
        class="tw:min-w-0"
        x-data="{
            deptQuery: '',
            deptFilter: 'all',
            depts: @js($deptSearchIndex),
            matchesDept(hash) {
                const item = this.depts[hash];
                if (!item) return true;
                if (this.deptFilter === 'overrides' && !item.override) return false;
                const q = this.deptQuery.trim().toLowerCase();
                return q === '' || item.haystack.includes(q);
            },
            visibleCount() {
                return Object.keys(this.depts).filter((hash) => this.matchesDept(hash)).length;
            }
        }"
    >
        <x-ui.data-table
            :title="__('ga.approval_settings.departments_section')"
            :description="__('ga.approval_settings.departments_help')"
            :empty="$departments->isEmpty()"
            :scrollLabel="__('ga.approval_settings.departments_section')"
        >
            <x-slot:toolbar>
                @if($customOverrideCount > 0)
                    <x-ui.status-chip tone="info">
                        {{ __('ga.approval_settings.dept_override_count', ['count' => $customOverrideCount]) }}
                    </x-ui.status-chip>
                @endif
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <label for="dept-override-search" class="tw:sr-only">{{ __('ga.approval_settings.dept_search_placeholder') }}</label>
                    <input
                        id="dept-override-search"
                        type="search"
                        x-model="deptQuery"
                        placeholder="{{ __('ga.approval_settings.dept_search_placeholder') }}"
                        class="ui-input ui-input--sm tw:w-full tw:sm:w-56"
                        autocomplete="off"
                    >
                    <label for="dept-override-filter" class="tw:sr-only">{{ __('ga.approval_settings.override_col') }}</label>
                    <select
                        id="dept-override-filter"
                        x-model="deptFilter"
                        class="ui-select ui-select--sm tw:w-full tw:sm:w-48"
                    >
                        <option value="all">{{ __('ga.approval_settings.dept_filter_all') }}</option>
                        <option value="overrides">{{ __('ga.approval_settings.dept_filter_overrides') }}</option>
                    </select>
                </div>
            </x-slot:toolbar>

            <x-slot:emptyState>
                <x-ui.empty-state
                    icon="building-2"
                    :title="__('departments.empty.no_departments_title')"
                    :description="__('departments.empty.no_departments_body')"
                />
            </x-slot:emptyState>

            <x-slot:cards>
                @foreach($departments as $dept)
                    @php
                        $mode = $dept->deptHeadApprovalMode();
                        if (! $isEnabled) {
                            $effectiveLabel = __('ga.approval_settings.effective_global_off');
                            $effectiveTone = 'neutral';
                            $effectivelyRequiresDeptHead = false;
                        } elseif ($mode === Department::DEPT_HEAD_MODE_EXEMPT) {
                            $effectiveLabel = __('ga.approval_settings.effective_exempt');
                            $effectiveTone = 'info';
                            $effectivelyRequiresDeptHead = false;
                        } elseif ($mode === Department::DEPT_HEAD_MODE_REQUIRED) {
                            $effectiveLabel = __('ga.approval_settings.effective_required_all', ['total' => $totalClaimTypes]);
                            $effectiveTone = 'warning';
                            $effectivelyRequiresDeptHead = true;
                        } elseif ($enabledTypeCount > 0) {
                            $effectiveLabel = __('ga.approval_settings.effective_follows_global', ['count' => $enabledTypeCount, 'total' => $totalClaimTypes]);
                            $effectiveTone = 'success';
                            $effectivelyRequiresDeptHead = true;
                        } else {
                            $effectiveLabel = __('ga.approval_settings.effective_follows_global_none');
                            $effectiveTone = 'neutral';
                            $effectivelyRequiresDeptHead = false;
                        }
                    @endphp
                    <article
                        class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-3"
                        x-show="matchesDept(@js($dept->hash))"
                    >
                        <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                            <div class="tw:min-w-0">
                                <a href="{{ route('finance.departments.show', $dept) }}" class="tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline ui-focus-ring tw:rounded-xs">
                                    {{ $dept->name }}
                                </a>
                                <div class="tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                    {{ __('departments.fields.active_members') }}: {{ $dept->active_employees_count }}
                                    @if(! $dept->is_active)
                                        · {{ __('departments.status.inactive') }}
                                    @endif
                                </div>
                            </div>
                            <x-ui.status-chip :tone="$effectiveTone">{{ $effectiveLabel }}</x-ui.status-chip>
                        </div>

                        <div class="tw:text-ui-xs">
                            <span class="tw:text-on-surface-variant">{{ __('ga.approval_settings.dept_head_col') }}:</span>
                            @if($dept->hasValidHead())
                                <span class="tw:ms-1 tw:font-semibold tw:text-on-surface">{{ $dept->head->name }}</span>
                            @elseif($dept->head_employee_id !== null)
                                <span class="tw:ms-1"><x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip></span>
                            @else
                                <span class="tw:ms-1 tw:text-on-surface-variant">{{ __('departments.status.no_head') }}</span>
                            @endif
                            @if($effectivelyRequiresDeptHead && ! $dept->hasValidHead())
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning">
                                    {{ __('ga.approval_settings.dept_head_missing_hint') }}
                                </p>
                            @endif
                        </div>

                        <form
                            method="POST"
                            action="{{ route('finance.approval-settings.departments.update', $dept) }}"
                            class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5"
                            x-data="{ saved: @js($mode), mode: @js($mode) }"
                        >
                            @csrf
                            @method('PATCH')
                            <label for="dept-mode-card-{{ $dept->hash }}" class="tw:sr-only">
                                {{ __('ga.approval_settings.override_col') }} {{ $dept->name }}
                            </label>
                            <select
                                id="dept-mode-card-{{ $dept->hash }}"
                                name="dept_head_approval_mode"
                                x-model="mode"
                                class="ui-select ui-select--sm tw:min-w-0 tw:flex-1"
                            >
                                @foreach($departmentModes as $modeOption)
                                    <option value="{{ $modeOption }}" @selected($mode === $modeOption)>
                                        {{ __('departments.dept_head_modes.'.$modeOption) }}
                                    </option>
                                @endforeach
                            </select>
                            <x-ui.button type="submit" variant="outline-primary" size="sm" x-bind:disabled="mode === saved">
                                {{ __('ga.approval_settings.save_department') }}
                            </x-ui.button>
                        </form>
                    </article>
                @endforeach
                <p x-show="visibleCount() === 0" x-cloak class="tw:m-0 tw:py-4 tw:text-center tw:text-ui-sm tw:text-on-surface-variant">
                    {{ __('ga.approval_settings.dept_empty_filter') }}
                </p>
            </x-slot:cards>

            <table class="ui-table ui-table--hover tw:w-full tw:m-0 tw:text-ui-sm">
                <thead>
                    <tr>
                        <th scope="col">{{ __('ga.approval_settings.department_col') }}</th>
                        <th scope="col">{{ __('ga.approval_settings.dept_head_col') }}</th>
                        <th scope="col">{{ __('ga.approval_settings.effective_col') }}</th>
                        <th scope="col" class="tw:text-end">{{ __('ga.approval_settings.override_col') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($departments as $dept)
                        @php
                            $mode = $dept->deptHeadApprovalMode();
                            if (! $isEnabled) {
                                $effectiveLabel = __('ga.approval_settings.effective_global_off');
                                $effectiveTone = 'neutral';
                                $effectivelyRequiresDeptHead = false;
                            } elseif ($mode === Department::DEPT_HEAD_MODE_EXEMPT) {
                                $effectiveLabel = __('ga.approval_settings.effective_exempt');
                                $effectiveTone = 'info';
                                $effectivelyRequiresDeptHead = false;
                            } elseif ($mode === Department::DEPT_HEAD_MODE_REQUIRED) {
                                $effectiveLabel = __('ga.approval_settings.effective_required_all', ['total' => $totalClaimTypes]);
                                $effectiveTone = 'warning';
                                $effectivelyRequiresDeptHead = true;
                            } elseif ($enabledTypeCount > 0) {
                                $effectiveLabel = __('ga.approval_settings.effective_follows_global', ['count' => $enabledTypeCount, 'total' => $totalClaimTypes]);
                                $effectiveTone = 'success';
                                $effectivelyRequiresDeptHead = true;
                            } else {
                                $effectiveLabel = __('ga.approval_settings.effective_follows_global_none');
                                $effectiveTone = 'neutral';
                                $effectivelyRequiresDeptHead = false;
                            }
                        @endphp
                        <tr x-show="matchesDept(@js($dept->hash))">
                            <td>
                                <a href="{{ route('finance.departments.show', $dept) }}" class="tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline ui-focus-ring tw:rounded-xs">
                                    {{ $dept->name }}
                                </a>
                                <div class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                    {{ __('departments.fields.active_members') }}: {{ $dept->active_employees_count }}
                                    @if(! $dept->is_active)
                                        · {{ __('departments.status.inactive') }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                @if($dept->hasValidHead())
                                    <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ $dept->head->name }}</span>
                                @elseif($dept->head_employee_id !== null)
                                    <x-ui.status-chip tone="warning">{{ __('departments.status.invalid_head') }}</x-ui.status-chip>
                                @else
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('departments.status.no_head') }}</span>
                                @endif
                                @if($effectivelyRequiresDeptHead && ! $dept->hasValidHead())
                                    <div class="tw:mt-1 tw:text-ui-xs tw:text-warning">
                                        {{ __('ga.approval_settings.dept_head_missing_hint') }}
                                    </div>
                                @endif
                            </td>
                            <td>
                                <x-ui.status-chip :tone="$effectiveTone">{{ $effectiveLabel }}</x-ui.status-chip>
                            </td>
                            <td class="tw:text-end">
                                <form
                                    method="POST"
                                    action="{{ route('finance.approval-settings.departments.update', $dept) }}"
                                    class="tw:inline-flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2"
                                    x-data="{ saved: @js($mode), mode: @js($mode) }"
                                >
                                    @csrf
                                    @method('PATCH')
                                    <label for="dept-mode-{{ $dept->hash }}" class="tw:sr-only">
                                        {{ __('ga.approval_settings.override_col') }} {{ $dept->name }}
                                    </label>
                                    <select
                                        id="dept-mode-{{ $dept->hash }}"
                                        name="dept_head_approval_mode"
                                        x-model="mode"
                                        class="ui-select ui-select--sm tw:w-48"
                                    >
                                        @foreach($departmentModes as $modeOption)
                                            <option value="{{ $modeOption }}" @selected($mode === $modeOption)>
                                                {{ __('departments.dept_head_modes.'.$modeOption) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-ui.button type="submit" variant="outline-primary" size="sm" x-bind:disabled="mode === saved">
                                        {{ __('ga.approval_settings.save_department') }}
                                    </x-ui.button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    <tr x-show="visibleCount() === 0" x-cloak>
                        <td colspan="4" class="tw:py-6 tw:text-center tw:text-ui-sm tw:text-on-surface-variant">
                            {{ __('ga.approval_settings.dept_empty_filter') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </x-ui.data-table>
    </div>

    {{-- Section 3: Pending Department Head Queue + Audited Bypass --}}
    @if($pendingClaims->isEmpty())
        <x-ui.data-table
            :title="__('ga.approval_settings.bypass_section')"
            :description="__('ga.approval_settings.bypass_help')"
            :empty="true"
            :scrollLabel="__('ga.approval_settings.bypass_section')"
        >
            <x-slot:toolbar>
                <x-ui.status-chip tone="success">
                    {{ __('ga.approval_settings.pending_count_badge', ['count' => 0]) }}
                </x-ui.status-chip>
            </x-slot:toolbar>
            <x-slot:emptyState>
                <x-ui.empty-state
                    icon="circle-check"
                    :title="__('ga.approval_settings.bypass_empty_title')"
                    :description="__('ga.approval_settings.bypass_empty')"
                />
            </x-slot:emptyState>
        </x-ui.data-table>
    @else
        <form
            id="deptHeadBypassForm"
            method="POST"
            action="{{ route('finance.approval-settings.bypass-dept-head') }}"
            class="tw:grid tw:gap-4"
            x-data="{
                selected: @js((array) old('claim_hashes', [])),
                eligible: @js($eligiblePendingHashes),
                notRequired: @js($notRequiredPendingHashes),
                selectedTpl: @js(__('ga.approval_settings.selected_claims_count', ['count' => ':count'])),
                confirmTitle: @js(__('ga.approval_settings.bypass_confirm_title')),
                confirmText: @js(__('ga.approval_settings.bypass_confirm_text')),
                confirmYes: @js(__('ga.approval_settings.bypass_submit')),
                confirmNo: @js(__('local_invoice.actions.cancel')),
                get allEligibleSelected() {
                    return this.eligible.length > 0 && this.eligible.every((h) => this.selected.includes(h));
                },
                toggleAllEligible(checked) {
                    this.selected = checked ? [...this.eligible] : [];
                },
                selectAll() { this.selected = [...this.eligible]; },
                selectNotRequired() { this.selected = [...this.notRequired]; },
                clearAll() { this.selected = []; },
                selectedLabel() {
                    return this.selectedTpl.replace(':count', String(this.selected.length));
                },
                submitWithConfirm(form) {
                    if (this.selected.length === 0) return;
                    if (!form.reportValidity()) return;
                    if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                        window.AdasiAlert.confirm({
                            title: this.confirmTitle,
                            text: this.confirmText,
                            confirmText: this.confirmYes,
                            cancelText: this.confirmNo,
                        }).then((res) => {
                            if (res && res.isConfirmed) {
                                form.submit();
                            }
                        });
                        return;
                    }
                    form.submit();
                }
            }"
            x-on:submit.prevent="submitWithConfirm($el)"
        >
            @csrf

            @if($notRequiredPendingCount > 0)
                <x-ui.alert tone="warning">
                    {{ __('ga.approval_settings.bypass_not_required_notice', ['count' => $notRequiredPendingCount]) }}
                </x-ui.alert>
            @endif

            <x-ui.data-table
                :title="__('ga.approval_settings.bypass_section')"
                :description="__('ga.approval_settings.bypass_help')"
                :scrollLabel="__('ga.approval_settings.bypass_section')"
            >
                <x-slot:toolbar>
                    <x-ui.status-chip :tone="$notRequiredPendingCount > 0 ? 'warning' : 'neutral'">
                        {{ __('ga.approval_settings.pending_count_badge', ['count' => $pendingClaims->count()]) }}
                    </x-ui.status-chip>
                    <x-ui.button type="button" variant="outline" size="sm" x-on:click="selectAll()">
                        {{ __('ga.approval_settings.select_all') }}
                    </x-ui.button>
                    @if($notRequiredPendingCount > 0)
                        <x-ui.button type="button" variant="outline-primary" size="sm" x-on:click="selectNotRequired()">
                            {{ __('ga.approval_settings.select_not_required') }}
                        </x-ui.button>
                    @endif
                    <x-ui.button type="button" variant="ghost" size="sm" x-show="selected.length > 0" x-cloak x-on:click="clearAll()">
                        {{ __('ga.approval_settings.clear_selection') }}
                    </x-ui.button>
                </x-slot:toolbar>

                <x-slot:cards>
                    @foreach($pendingClaims as $pClaim)
                        @php
                            $meta = $pendingMeta[$pClaim->id] ?? ['still_required' => true, 'can_bypass' => false];
                        @endphp
                        <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                            <div class="tw:flex tw:items-start tw:justify-between tw:gap-3">
                                <div class="tw:flex tw:items-start tw:gap-2.5 tw:min-w-0">
                                    @if($meta['can_bypass'])
                                        <input
                                            id="bypass-claim-card-{{ $pClaim->hash }}"
                                            type="checkbox"
                                            value="{{ $pClaim->hash }}"
                                            x-model="selected"
                                            class="ui-check"
                                            aria-label="{{ $pClaim->claim_number }}"
                                        >
                                    @endif
                                    <div class="tw:min-w-0">
                                        <a href="{{ route('finance.ga-claims.show', $pClaim) }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline ui-focus-ring tw:rounded-xs">
                                            {{ $pClaim->claim_number }}
                                        </a>
                                        @if($pClaim->paymentVoucher)
                                            <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">{{ $pClaim->paymentVoucher->voucher_number }}</div>
                                        @endif
                                    </div>
                                </div>
                                <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface tw:shrink-0">
                                    Rp {{ $regionalFormatter->money($pClaim->amount, 2) }}
                                </span>
                            </div>

                            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2">
                                <div class="tw:text-ui-xs">
                                    <span class="tw:font-semibold tw:text-on-surface">{{ $pClaim->employee?->name ?? '-' }}</span>
                                    <span class="tw:text-on-surface-variant"> · {{ $pClaim->resolvedDepartmentName() }} · {{ $pClaim->typeDisplay() }}</span>
                                </div>
                                @if(! $meta['can_bypass'])
                                    <x-ui.status-chip tone="neutral">{{ __('ga.approval_settings.self_claim_cannot_bypass') }}</x-ui.status-chip>
                                @elseif($meta['still_required'])
                                    <x-ui.status-chip tone="warning">{{ __('ga.approval_settings.policy_match_required') }}</x-ui.status-chip>
                                @else
                                    <x-ui.status-chip tone="info">{{ __('ga.approval_settings.policy_match_exempt') }}</x-ui.status-chip>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </x-slot:cards>

                <table class="ui-table ui-table--hover tw:w-full tw:m-0 tw:text-ui-sm">
                    <thead>
                        <tr>
                            <th scope="col" class="tw:w-10">
                                <input
                                    type="checkbox"
                                    class="ui-check"
                                    aria-label="{{ __('ga.approval_settings.select_all') }}"
                                    x-bind:checked="allEligibleSelected"
                                    x-on:change="toggleAllEligible($event.target.checked)"
                                    @disabled(count($eligiblePendingHashes) === 0)
                                >
                            </th>
                            <th scope="col">{{ __('ga.detail.number') }}</th>
                            <th scope="col">{{ __('ga.labels.employee') }}</th>
                            <th scope="col">{{ __('ga.labels.claim_type') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('ga.labels.claim_amount') }}</th>
                            <th scope="col">{{ __('ga.approval_settings.effective_col') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pendingClaims as $pClaim)
                            @php
                                $meta = $pendingMeta[$pClaim->id] ?? ['still_required' => true, 'can_bypass' => false];
                            @endphp
                            <tr>
                                <td>
                                    @if($meta['can_bypass'])
                                        <input
                                            id="bypass-claim-{{ $pClaim->hash }}"
                                            type="checkbox"
                                            name="claim_hashes[]"
                                            value="{{ $pClaim->hash }}"
                                            x-model="selected"
                                            class="ui-check"
                                            aria-label="{{ $pClaim->claim_number }}"
                                        >
                                    @else
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant" title="{{ __('ga.approval_settings.self_claim_cannot_bypass') }}">-</span>
                                    @endif
                                </td>
                                <td>
                                    <a href="{{ route('finance.ga-claims.show', $pClaim) }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline ui-focus-ring tw:rounded-xs">
                                        {{ $pClaim->claim_number }}
                                    </a>
                                    @if($pClaim->paymentVoucher)
                                        <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">{{ $pClaim->paymentVoucher->voucher_number }}</div>
                                    @endif
                                </td>
                                <td>
                                    <div class="tw:font-semibold tw:text-on-surface">{{ $pClaim->employee?->name ?? '-' }}</div>
                                    <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $pClaim->resolvedDepartmentName() }}</div>
                                </td>
                                <td>
                                    <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ $pClaim->typeDisplay() }}</span>
                                </td>
                                <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">
                                    Rp {{ $regionalFormatter->money($pClaim->amount, 2) }}
                                </td>
                                <td>
                                    @if(! $meta['can_bypass'])
                                        <x-ui.status-chip tone="neutral">{{ __('ga.approval_settings.self_claim_cannot_bypass') }}</x-ui.status-chip>
                                    @elseif($meta['still_required'])
                                        <x-ui.status-chip tone="warning">{{ __('ga.approval_settings.policy_match_required') }}</x-ui.status-chip>
                                    @else
                                        <x-ui.status-chip tone="info">{{ __('ga.approval_settings.policy_match_exempt') }}</x-ui.status-chip>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.data-table>

            <section class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:p-4 tw:shadow-ui-surface tw:grid tw:gap-4">
                <div class="tw:grid tw:gap-1.5">
                    <label for="dept-head-bypass-reason" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('ga.approval_settings.bypass_reason_label') }} <span class="tw:text-error" aria-hidden="true">*</span>
                    </label>
                    <textarea
                        id="dept-head-bypass-reason"
                        name="reason"
                        rows="2"
                        maxlength="1000"
                        required
                        placeholder="{{ __('ga.approval_settings.bypass_reason_placeholder') }}"
                        class="ui-textarea @error('reason', 'deptHeadBypass') is-invalid @enderror"
                        @error('reason', 'deptHeadBypass') aria-invalid="true" aria-describedby="dept-head-bypass-reason-error" @enderror
                    >{{ old('reason') }}</textarea>
                    @error('reason', 'deptHeadBypass')
                        <p id="dept-head-bypass-reason-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3">
                    <span class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant" role="status" aria-live="polite" x-text="selectedLabel()">
                        {{ __('ga.approval_settings.selected_claims_count', ['count' => count((array) old('claim_hashes', []))]) }}
                    </span>
                    <x-ui.button type="submit" variant="primary" size="md" x-bind:disabled="selected.length === 0">
                        <x-slot:leading><x-ui.icon name="fast-forward" size="sm" /></x-slot:leading>
                        {{ __('ga.approval_settings.bypass_submit') }}
                    </x-ui.button>
                </div>
            </section>
        </form>
    @endif
</div>
@endsection

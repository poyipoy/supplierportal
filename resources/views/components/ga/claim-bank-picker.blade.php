@props([
    'claim',
    'idPrefix' => 'claim',
])

@php
    $activeBanks = $claim->employee?->activeBankAccounts ?? collect();
    $currentBound = $claim->bankAccount;
    $boundInactive = $currentBound !== null && ! $currentBound->is_active;
    $defaultBankId = (string) old(
        'employee_bank_account_id',
        ($currentBound && $currentBound->is_active ? $currentBound->id : null)
            ?? $activeBanks->firstWhere('is_primary', true)?->id
            ?? $activeBanks->first()?->id
            ?? ''
    );
@endphp

<div>
    <label for="{{ $idPrefix }}-bank-account" class="ui-label tw:mb-1.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
        {{ __('ga.labels.bank_account') }}
        @if($activeBanks->count() > 1 || $boundInactive)
            <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
        @endif
    </label>

    @if($boundInactive)
        <div class="tw:mb-2 tw:p-2.5 tw:rounded-ui-sm tw:bg-warning-container tw:border tw:border-warning tw:text-on-warning-container tw:text-ui-xs" role="alert">
            {{ __('ga.bank_accounts.revision_inactive_warning', ['bank' => $currentBound->bank_name, 'account' => $currentBound->account_number]) }}
        </div>
    @endif

    @if($activeBanks->isEmpty())
        <div class="tw:p-3 tw:rounded-ui-sm tw:bg-error-container tw:border tw:border-error tw:text-on-error-container tw:text-ui-xs" role="alert">
            {{ __('ga.validation.no_active_bank_account') }}
        </div>
    @elseif($activeBanks->count() === 1 && ! $boundInactive)
        @php $onlyBank = $activeBanks->first(); @endphp
        <input type="hidden" name="employee_bank_account_id" value="{{ $onlyBank->id }}">
        <div class="tw:p-2.5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:text-ui-xs tw:text-on-surface">
            <strong>{{ $onlyBank->bank_name }}</strong> · <span class="ui-tabular-nums">{{ $onlyBank->account_number }}</span> ({{ $onlyBank->account_holder_name }})@if($onlyBank->label), {{ $onlyBank->label }}@endif
        </div>
    @else
        <select
            id="{{ $idPrefix }}-bank-account"
            name="employee_bank_account_id"
            class="ui-select ui-select--sm @error('employee_bank_account_id') is-invalid @enderror"
            required
            @error('employee_bank_account_id') aria-invalid="true" aria-describedby="{{ $idPrefix }}-bank-account-error" @enderror
        >
            @foreach($activeBanks as $bank)
                <option value="{{ $bank->id }}" @selected($defaultBankId === (string) $bank->id)>
                    {{ $bank->bank_name }} · {{ $bank->account_number }} ({{ $bank->account_holder_name }})@if($bank->label), {{ $bank->label }}@endif @if($bank->is_primary) [{{ __('ga.bank_accounts.primary_badge') }}]@endif
                </option>
            @endforeach
        </select>
        <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
            {{ __('ga.bank_accounts.select_one_hint') }}
        </p>
    @endif

    @error('employee_bank_account_id')
        <p id="{{ $idPrefix }}-bank-account-error" class="ui-field-error" role="alert">{{ $message }}</p>
    @enderror
</div>

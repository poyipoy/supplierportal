@extends('layouts.app')
@section('title', __('negotiation_flow.settings.title'))
@section('page-title', __('negotiation_flow.settings.title'))

@section('content')
@php
    $selectedApprovers = array_map('intval', old('approver_user_ids', $settings['approver_user_ids']));
    $threshold = old('threshold_idr', $settings['threshold_idr'] !== null ? rtrim(rtrim($settings['threshold_idr'], '0'), '.') : '');
@endphp
<div class="tw:grid tw:gap-6 tw:pb-24">
    <x-ui.page-header
        :title="__('negotiation_flow.settings.title')"
        :description="__('negotiation_flow.settings.help')"
    />

    <form action="{{ route('admin.negotiation-settings.update') }}" method="POST" id="negotiationSettingsForm">
        @csrf
        @method('PUT')

        <x-ui.form-section :title="__('negotiation_flow.settings.title')">
            <div class="tw:grid tw:gap-4">
                <div class="ui-check-group">
                    <input type="hidden" name="is_enabled" value="0">
                    <input class="ui-switch" type="checkbox" name="is_enabled" id="negEnabled" value="1"
                        @checked(old('is_enabled', $settings['is_enabled']))>
                    <label class="tw:cursor-pointer tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="negEnabled">
                        {{ __('negotiation_flow.settings.enabled') }}
                    </label>
                </div>

                <div>
                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="negThreshold">
                        {{ __('negotiation_flow.settings.threshold_idr') }}
                    </label>
                    <input type="text" inputmode="decimal" name="threshold_idr" id="negThreshold"
                        class="ui-input ui-tabular-nums @error('threshold_idr') is-invalid @enderror"
                        value="{{ $threshold }}" autocomplete="off"
                        @error('threshold_idr') aria-invalid="true" aria-describedby="negThresholdError" @enderror>
                    @error('threshold_idr')
                        <div class="ui-field-error" id="negThresholdError">{{ $message }}</div>
                    @enderror
                </div>

                <fieldset class="tw:grid tw:gap-2" @error('approver_user_ids') aria-describedby="negApproversError" @enderror>
                    <legend class="ui-label tw:mb-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_flow.settings.approvers') }}
                    </legend>
                    @foreach ($purchasingUsers as $user)
                        <div class="ui-check-group">
                            <input class="ui-check tw:m-0 tw:shrink-0" type="checkbox" name="approver_user_ids[]" value="{{ $user->id }}"
                                id="negApprover{{ $user->hash }}" @checked(in_array((int) $user->id, $selectedApprovers, true))>
                            <label class="tw:cursor-pointer tw:text-ui-sm tw:text-on-surface" for="negApprover{{ $user->hash }}">
                                {{ $user->name }} <span class="tw:text-on-surface-variant">{{ $user->email }}</span>
                                @unless ($user->is_active && $user->account_status === \App\Models\User::ACCOUNT_STATUS_ACTIVE)
                                    <x-ui.status-chip tone="neutral">{{ __('status.finance.inactive') }}</x-ui.status-chip>
                                @endunless
                            </label>
                        </div>
                    @endforeach
                    @error('approver_user_ids')
                        <div class="ui-field-error" id="negApproversError">{{ $message }}</div>
                    @enderror
                </fieldset>

                <div>
                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="negReason">
                        {{ __('negotiation_flow.settings.reason') }} <span class="tw:text-error" aria-hidden="true">*</span>
                    </label>
                    <textarea name="reason" id="negReason" rows="3" maxlength="1000" required
                        class="ui-textarea @error('reason') is-invalid @enderror"
                        @error('reason') aria-invalid="true" aria-describedby="negReasonError" @enderror>{{ old('reason') }}</textarea>
                    @error('reason')
                        <div class="ui-field-error" id="negReasonError">{{ $message }}</div>
                    @enderror
                </div>
            </div>
        </x-ui.form-section>

        <x-ui.action-bar>
            <x-slot:right>
                <x-ui.button type="submit">
                    <x-ui.icon name="check" size="sm" />
                    {{ __('negotiation_flow.settings.save') }}
                </x-ui.button>
            </x-slot:right>
        </x-ui.action-bar>
    </form>
</div>
@endsection

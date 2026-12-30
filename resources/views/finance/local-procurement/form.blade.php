@extends('layouts.app')

@php
    $isEdit = $purchaseOrder->exists;
    $isLocked = $isEdit && ($purchaseOrder->goodsReceipts()->exists() || $purchaseOrder->invoices()->exists());
    $activeInvoicedTotal = $isEdit ? (float) $purchaseOrder->invoices()->whereNotIn('status', [\App\Models\LocalInvoice::STATUS_REJECTED, \App\Models\LocalInvoice::STATUS_CANCELLED])->sum('invoice_amount') : 0;
    $initialAmount = old('total_amount', $purchaseOrder->total_amount ?? '');
@endphp

@section('title', $isEdit ? __('finance.closure.po_edit') : __('finance.closure.po_create'))
@section('page-title', $isEdit ? __('finance.closure.po_edit') : __('finance.closure.po_create'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="$isEdit ? __('finance.closure.po_edit') : __('finance.closure.po_create')"
        :description="__('common.final_review.po_locked_help')"
        :eyebrow="__('local_procurement.surface.local_audience')"
    >
        <x-slot:actions>
            <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('local_procurement.surface.back_master') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if($errors->any())
        <x-ui.alert tone="error" title="{{ __('local_invoice.labels.errors') }}:" class="tw:mb-2">
            <ul class="tw:mb-0 tw:mt-1.5 tw:list-disc tw:ps-4 tw:space-y-0.5 tw:text-ui-xs">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    <form method="POST" action="{{ $isEdit ? route($routePrefix.'.update', $purchaseOrder) : route($routePrefix.'.store') }}" id="localPoForm">
        @csrf
        @if($isEdit)
            @method('PUT')
        @endif

        <div class="tw:grid tw:gap-6 tw:lg:grid-cols-12 tw:items-start">
            {{-- Kolom Kiri: Form Sections --}}
            <div class="tw:min-w-0 tw:lg:col-span-8">
                {{-- 1. Identitas Dokumen & Supplier --}}
                <x-ui.form-section
                    :title="__('local_invoice.labels.document_identity')"
                    :description="__('local_procurement.list.description')"
                >
                    <div class="{{ \App\Support\Ui\Surface::flush() ? 'ui-field-grid' : 'tw:grid tw:gap-4 tw:sm:grid-cols-2' }}">
                        {{-- Nomor PO --}}
                        <div>
                            <div class="tw:flex tw:items-center tw:justify-between tw:min-h-6 tw:mb-1">
                                <label for="po_number" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">
                                    {{ __('local_invoice.receipt.po_number') }} <span class="tw:text-error">*</span>
                                </label>
                                @if($isLocked)
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground">
                                        <x-ui.icon name="lock" size="sm" />
                                        <span>{{ __('local_procurement.surface.audit_locked') }}</span>
                                    </span>
                                @endif
                            </div>
                            <input
                                type="text"
                                name="po_number"
                                id="po_number"
                                class="ui-input ui-input--sm ui-tabular-nums @error('po_number') is-invalid @enderror"
                                value="{{ old('po_number', $purchaseOrder->po_number) }}"
                                placeholder="{{ __('common.reference_example', ['reference' => 'PO/2026/09/001']) }}"
                                @if($isLocked) readonly @endif
                                required
                            >
                            @error('po_number')
                                <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                            @enderror
                            @if($isLocked)
                                <div class="ui-field-help tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.surface.number_locked') }}</div>
                            @endif
                        </div>

                        {{-- PR Number --}}
                        <div class="tw:min-w-0">
                            @if($isEdit && filled($purchaseOrder->pr_number))
                                <div class="tw:flex tw:items-center tw:justify-between tw:min-h-6 tw:mb-1">
                                    <label for="pr_number" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">{{ __('local_procurement.pr.number_label') }}</label>
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground">
                                        <x-ui.icon name="lock" size="sm" />
                                        <span>{{ __('local_invoice.labels.locked') }}</span>
                                    </span>
                                </div>
                                <input id="pr_number" name="pr_number" value="{{ $purchaseOrder->pr_number }}" readonly maxlength="100" class="ui-input ui-input--sm ui-tabular-nums tw:bg-surface-container">
                                <div class="ui-field-help tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.pr.manual_locked') }}</div>
                            @else
                                <div class="tw:flex tw:items-center tw:justify-between tw:min-h-6 tw:mb-1">
                                    <label for="pr_number" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">{{ __('local_procurement.pr.number_label') }}</label>
                                </div>
                                <x-ui.browse-field
                                    entity="local_prs"
                                    name="pr_number"
                                    id="pr_number"
                                    mode="text"
                                    value-key="code"
                                    :value="old('pr_number', $purchaseOrder->pr_number ?? '')"
                                    :placeholder="__('local_procurement.pr.choose_placeholder')"
                                    :maxlength="100"
                                    input-class="ui-tabular-nums"
                                />
                                @error('pr_number')
                                    <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                                @enderror
                                <div class="ui-field-help tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.pr.manual_hint') }}</div>
                            @endif
                        </div>

                        <div>
                            <div class="tw:flex tw:items-center tw:justify-between tw:min-h-6 tw:mb-1">
                                <label for="supplier_id" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">
                                    {{ __('local_invoice.labels.local_supplier') }} <span class="tw:text-error">*</span>
                                </label>
                                @if($isLocked)
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground">
                                        <x-ui.icon name="lock" size="sm" />
                                        <span>{{ __('local_invoice.labels.locked') }}</span>
                                    </span>
                                @endif
                            </div>
                            @if($isLocked)
                                <input type="hidden" name="supplier_id" value="{{ $purchaseOrder->supplier_id }}">
                                <select id="supplier_id_disabled" class="ui-select ui-select--sm" disabled>
                                    @foreach($suppliers as $supplier)
                                        @if((string)$purchaseOrder->supplier_id === (string)$supplier->id)
                                            <option value="{{ $supplier->id }}" selected>
                                                {{ $supplier->supplier?->company_name ?: $supplier->name }}
                                            </option>
                                        @endif
                                    @endforeach
                                </select>
                                <div class="ui-field-help tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.surface.supplier_locked') }}</div>
                            @else
                                @php
                                    $selectedPoSupplierId = (string) old('supplier_id', $purchaseOrder->supplier_id ?? '');
                                    $selectedPoSupplierObj = $selectedPoSupplierId !== ''
                                        ? collect($suppliers ?? [])->first(fn ($s) => (string) $s->id === $selectedPoSupplierId)
                                        : null;
                                    $selectedPoSupplierLabel = $selectedPoSupplierObj
                                        ? (string) ($selectedPoSupplierObj->supplier?->company_name ?: $selectedPoSupplierObj->name)
                                        : '';
                                @endphp
                                <x-ui.browse-field
                                    entity="suppliers"
                                    name="supplier_id"
                                    id="supplier_id"
                                    mode="select"
                                    context="local"
                                    value-key="id"
                                    :value="$selectedPoSupplierId"
                                    :display-value="$selectedPoSupplierLabel"
                                    :placeholder="__('local_procurement.surface.choose_supplier')"
                                    :required="true"
                                    :input-class="$errors->has('supplier_id') ? 'is-invalid' : ''"
                                />
                                @error('supplier_id')
                                    <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                                @enderror
                            @endif
                        </div>

                        {{-- Tanggal PO --}}
                        <div>
                            <div class="tw:flex tw:items-center tw:justify-between tw:min-h-6 tw:mb-1">
                                <label for="local_po_date" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">
                                    {{ __('local_procurement.labels.po_document_date') }} <span class="tw:text-error">*</span>
                                </label>
                            </div>
                            <x-ui.date-picker
                                id="local_po_date"
                                name="po_date"
                                :value="old('po_date', $purchaseOrder->po_date?->format('Y-m-d') ?? now()->format('Y-m-d'))"
                                required="true"
                                size="sm"
                            />
                            @error('po_date')
                                <div class="tw:text-error tw:text-ui-xs tw:mt-1">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- Nilai PO (IDR) --}}
                        <div>
                            <label for="total_amount" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1">
                                {{ __('local_procurement.surface.po_amount_cap') }} <span class="tw:text-error">*</span>
                            </label>
                            <div class="ui-input-group ui-input-group--sm">
                                <span class="ui-input-group-text tw:font-semibold">Rp</span>
                                <input
                                    type="number"
                                    name="total_amount"
                                    id="total_amount"
                                    min="{{ $isLocked && $activeInvoicedTotal > 0 ? $activeInvoicedTotal : '0.01' }}"
                                    step="0.01"
                                    class="ui-input ui-input--sm ui-tabular-nums @error('total_amount') is-invalid @enderror"
                                    value="{{ $initialAmount }}"
                                    placeholder="0.00"
                                    data-grouped-amount
                                    data-min-message="{{ $isLocked && $activeInvoicedTotal > 0 ? __('finance.closure.plafon_minimum', ['amount' => $regionalFormatter->money($activeInvoicedTotal, 2)]) : __('validation.gt.numeric', ['attribute' => __('local_procurement.surface.po_amount_cap'), 'value' => 0]) }}"
                                    required
                                >
                            </div>
                            @error('total_amount')
                                <div class="tw:text-error tw:text-ui-xs tw:mt-1">{{ $message }}</div>
                            @enderror
                            @if($isLocked && $activeInvoicedTotal > 0)
                                <div class="ui-field-help tw:text-ui-xs tw:text-warning tw:mt-1">
                                    {{ __('finance.closure.plafon_minimum', ['amount' => $regionalFormatter->money($activeInvoicedTotal, 2)]) }}
                                </div>
                            @endif
                        </div>
                    </div>
                </x-ui.form-section>

                {{-- 2. Keterangan & Catatan Operasional --}}
                <x-ui.form-section
                    :title="__('local_procurement.surface.notes_title')"
                    :description="__('local_procurement.list.notes_help')"
                >
                    <div>
                        <label for="description" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1">
                            {{ __('local_procurement.labels.po_description_notes') }}
                        </label>
                        <textarea
                            name="description"
                            id="description"
                            class="ui-textarea @error('description') is-invalid @enderror"
                            rows="4"
                            placeholder="{{ __('local_procurement.surface.notes_placeholder') }}"
                        >{{ old('description', $purchaseOrder->description) }}</textarea>
                        @error('description')
                            <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                        @enderror
                    </div>
                </x-ui.form-section>
            </div>

            {{-- Kolom Kanan: Sticky Sidebar Ringkasan Dokumen PO --}}
            <div class="tw:min-w-0 tw:lg:col-span-4 tw:sticky" style="top: calc(var(--topbar-height, 56px) + 1.25rem)">
                <x-ui.card :title="__('local_procurement.labels.po_document_summary')">
                    <div class="tw:space-y-4">
                        {{-- Kartu Highlight Nilai PO --}}
                        <div class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3.5 tw:space-y-1">
                            <div class="tw:flex tw:items-center tw:justify-between tw:text-ui-xs">
                                <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('local_procurement.surface.po_ceiling') }}</span>
                                <span class="tw:inline-flex tw:items-center tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold tw:bg-primary/10 tw:text-primary">
                                    IDR
                                </span>
                            </div>
                            <div id="sidebar-total-amount" class="ui-tabular-nums tw:font-bold tw:text-primary tw:text-lg tw:sm:text-xl tw:tracking-tight tw:wrap-break-word">
                                Rp {{ $regionalFormatter->money((float) ($initialAmount ?: 0), 0) }}
                            </div>
                        </div>

                        {{-- Metadata Dokumen --}}
                        <div class="tw:space-y-2.5 tw:text-ui-xs">
                            <div class="tw:flex tw:items-center tw:justify-between tw:text-on-surface-variant">
                                <span>{{ __('local_procurement.surface.currency') }}</span>
                                <span class="tw:font-semibold tw:text-on-surface">{{ __('local_procurement.closure.currency_idr') }}</span>
                            </div>

                            <div class="tw:flex tw:items-center tw:justify-between tw:text-on-surface-variant">
                                <span>{{ __('local_procurement.labels.purchase_source') }}:</span>
                                <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-surface-container-high tw:text-on-surface">
                                    {{ __('local_procurement.sources.'.strtolower($purchaseOrder->source ?: 'MANUAL')) }}
                                </span>
                            </div>

                            @if($isEdit)
                                <div class="tw:flex tw:items-center tw:justify-between tw:text-on-surface-variant">
                                    <span>{{ __('local_procurement.labels.po_status') }}:</span>
                                    <x-ui.status-chip :tone="$purchaseOrder->status === 'OPEN' ? 'success' : ($purchaseOrder->status === 'CLOSED' ? 'neutral' : 'error')">
                                        {{ \App\Support\StatusHelper::localFinanceLabel($purchaseOrder->status) }}
                                    </x-ui.status-chip>
                                </div>
                            @endif
                        </div>

                        {{-- Panel Kepatuhan & Audit --}}
                        <div class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container-low tw:p-3 tw:space-y-1.5">
                            <div class="tw:flex tw:items-center tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                <x-ui.icon name="shield-alert" size="sm" class="tw:text-primary" />
                                <span>{{ __('local_procurement.surface.audit_integrity') }}</span>
                            </div>
                            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:leading-relaxed tw:mb-0">
                                {{ __('local_procurement.surface.audit_integrity_help') }}
                            </p>
                        </div>

                        {{-- Tombol Aksi --}}
                        <div class="tw:space-y-2 tw:pt-1">
                            <x-ui.button type="submit" variant="primary" class="tw:w-full tw:justify-center">
                                <x-ui.icon name="check" size="sm" />
                                <span>{{ $isEdit ? __('local_procurement.surface.po_update') : __('local_procurement.surface.po_save') }}</span>
                            </x-ui.button>

                            <x-ui.button :href="route($routePrefix.'.index')" variant="outline" class="tw:w-full tw:justify-center">
                                <x-ui.icon name="x" size="sm" />
                                <span>{{ __('common.labels_review.cancel') }}</span>
                            </x-ui.button>
                        </div>
                    </div>
                </x-ui.card>
            </div>
        </div>
    </form>
</div>

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const amountInput = document.getElementById('total_amount');
        const sidebarAmount = document.getElementById('sidebar-total-amount');

        function formatRupiah(value) {
            if (!value || String(value).trim() === '') {
                return 'Rp 0';
            }
            const trimmed = String(value).trim();
            const parts = trimmed.split('.');
            let intPart = parts[0].replace(/\D/g, '');
            if (!intPart) return 'Rp 0';
            if (intPart.length > 18) {
                intPart = intPart.slice(0, 18);
            }
            const formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            return 'Rp ' + formattedInt;
        }

        function updateAmountDisplay() {
            if (!amountInput || !sidebarAmount) return;
            sidebarAmount.textContent = formatRupiah(amountInput.value);
        }

        if (amountInput) {
            amountInput.addEventListener('input', updateAmountDisplay);
            updateAmountDisplay();
        }
    });
</script>
@endpush
@endsection

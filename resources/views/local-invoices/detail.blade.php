@php
    $totalAmount = (float) $invoice->invoice_amount + (float) $invoice->tax_amount;
    $companyName = $invoice->supplier->supplier?->company_name ?: $invoice->supplier->name;
    $currentRevision = $invoice->revisions->where('revision_number', $invoice->revision_number)->first() ?? $invoice->revisions->first();
    $remDays = $invoice->remainingDays();
    $payment = $invoice->payment;
    $isUnderpaid = $payment && $payment->status === \App\Models\LocalInvoicePayment::STATUS_CORRECTION_REQUIRED;
    $overpaymentRefund = $payment?->overpayment ?? $invoice->overpaymentRefund;
    $isOverpaid = $overpaymentRefund && $overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_OPEN;
    $isSettledOverpaid = $overpaymentRefund && $overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_SETTLED;

    // Satellite data (bounded local grids) is resolved once so the tab counts match the rows rendered below.
    $localInvoiceGrLocal = $invoice->localPurchaseOrder
        ? \App\Support\Grid\FinanceDetailLocalGrids::invoiceGrHistories($invoice->goodsReceiptHistories->sortBy('id'), $regionalFormatter, includeAmount: false, invoice: $invoice, detailRouteName: $portal.'.invoices.gr-history.show', request: request())
        : null;
    $hasTransfers = $payment && $payment->transfers->isNotEmpty();
    $localInvoiceTransfersLocal = $hasTransfers
        ? \App\Support\Grid\FinanceDetailLocalGrids::invoicePaymentTransfers($payment->transfers->sortBy('sequence_no'), $regionalFormatter, $invoice, $portal.'.invoices.transfers.show', request())
        : null;
    $currentDocuments = $currentRevision ? $currentRevision->documents : collect();
    $isLocalOperatorUser = auth()->user()->isLocalOperator();

    // Top pane: the invoice's own record (header tabs). The workflow box is only offered to local operators.
    $topTabs = [['id' => 'invoice-info', 'label' => __('local_invoice.record.tab_invoice')]];
    if ($isLocalOperatorUser) {
        $topTabs[] = ['id' => 'invoice-workflow', 'label' => __('local_invoice.record.tab_workflow')];
    }
    $topTabs[] = ['id' => 'invoice-guidelines', 'label' => __('local_invoice.record.tab_guidelines')];

    // Bottom pane: satellites. Payment opens first when the supplier has a settlement to act on.
    $bottomTabs = [];
    if ($localInvoiceGrLocal !== null) {
        $bottomTabs[] = ['id' => 'invoice-po-gr', 'label' => __('local_invoice.record.tab_po_gr'), 'count' => $localInvoiceGrLocal['total']];
    }
    if ($hasTransfers) {
        $bottomTabs[] = ['id' => 'invoice-payment', 'label' => __('local_invoice.record.tab_payment'), 'count' => $localInvoiceTransfersLocal['total']];
    }
    $bottomTabs[] = ['id' => 'invoice-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $currentDocuments->count()];
    if ($invoice->revisions->count() > 1) {
        $bottomTabs[] = ['id' => 'invoice-revisions', 'label' => __('local_invoice.record.tab_revisions'), 'count' => $invoice->revisions->count()];
    }
    $bottomTabs[] = ['id' => 'invoice-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $invoice->statusHistories->count()];
    $bottomActive = ($hasTransfers && ($isUnderpaid || $isOverpaid)) ? 'invoice-payment' : $bottomTabs[0]['id'];
@endphp

<x-ui.record-workspace
    id="local-invoice-ws"
    storage-key="local.invoice"
    :top-tabs="$topTabs"
    top-active="invoice-info"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        @if($errors->any())
            <div class="tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground tw:p-3.5 tw:text-ui-sm tw:mb-6" role="alert">
                <div class="tw:flex tw:items-center tw:gap-2 tw:font-semibold">
                    <x-ui.icon name="alert-circle" size="sm" />
                    <span>{{ $errors->first() }}</span>
                </div>
            </div>
        @endif

        <x-ui.page-header
            variant="toolbar"
            :title="__('terms.invoice').' '.$invoice->invoice_number"
            :description="__('local_invoice.detail.reference', ['number' => $invoice->submission_number, 'po' => $invoice->po_number])"
            :eyebrow="__('local_invoice.detail.vendor', ['name' => $companyName])"
            :record-nav="$recordNav ?? null"
            menu-id="local-invoice-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="md">
                    {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                </x-ui.status-chip>
            </x-slot:status>

            <x-slot:actions>
                <x-ui.button :href="route($portal.'.invoices.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('common.actions.back') }}</span>
                </x-ui.button>

            @can('cancel', $invoice)
                <form method="POST" action="{{ route('local-supplier.invoices.cancel', $invoice) }}" class="tw:inline" onsubmit="event.preventDefault(); window.AdasiAlert.confirmDanger({title: @js(__('local_invoice.detail.cancel_title')), text: @js(__('local_invoice.detail.cancel_help')), confirmText: @js(__('local_invoice.detail.cancel_yes')), cancelText: @js(__('local_invoice.detail.cancel'))}).then(r => { if (r.isConfirmed) { window.AdasiButton?.submitForm ? window.AdasiButton.submitForm(this) : this.submit(); } });">
                    @csrf
                    <x-ui.button type="submit" variant="danger-outline" size="sm"><x-ui.icon name="x-circle" size="sm" /> {{ __('local_invoice.detail.cancel') }}</x-ui.button>
                </form>
            @endcan

            {{-- Quick action for Supplier on Revision --}}
            @if(in_array($invoice->status, ['NEED_REVISION', 'CANCELLED'], true) && auth()->user()->isSupplier())
                @can('resubmit', $invoice)
                    <x-ui.button :href="route('local-supplier.invoices.revision', $invoice)" variant="primary" size="sm">
                        <x-ui.icon name="file-edit" size="sm" />
                        <span>{{ $invoice->status === 'CANCELLED' ? __('local_invoice.recovery.action') : __('local_invoice.detail.resubmit') }}</span>
                    </x-ui.button>
                @endcan
            @endif
            </x-slot:actions>

            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="local-invoice"
                    :data-entity-hash="$invoice->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'local-invoice', 'hash' => $invoice->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
                <x-ui.grid-command-item icon="receipt" :href="route($portal.'.invoices.receipt', $invoice)">{{ __('local_invoice.detail.receipt') }}</x-ui.grid-command-item>
            </x-slot:references>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: invoice record (billing | amounts | payment schedule), with the payment and revision alerts above it --}}
    <x-ui.record-pane id="invoice-info" :active="true">
    {{-- Supplier Need Revision Alert Banner --}}
    @if($invoice->status === 'NEED_REVISION')
        @php
            $revisionReason = $invoice->statusHistories->where('event', 'revision_requested')->last()?->notes;
        @endphp
        <div class="tw:rounded-ui-md tw:border tw:border-warning-container-foreground/30 tw:bg-warning-container/20 tw:p-4">
            <div class="tw:flex tw:items-start tw:gap-3">
                <div class="tw:w-8 tw:h-8 tw:rounded-full tw:bg-warning-container tw:text-warning-container-foreground tw:flex tw:items-center tw:justify-center tw:shrink-0">
                    <x-ui.icon name="alert-triangle" size="sm" />
                </div>
                <div class="tw:min-w-0 tw:flex-1">
                    <h4 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('finance.labels.invoice_pending') }}</h4>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                        <strong>{{ __('local_invoice.detail.accounting_notes') }}</strong> {{ $revisionReason ?: __('local_invoice.detail.revision_hint') }}
                    </p>
                </div>
                @if(auth()->user()->isSupplier())
                    @can('resubmit', $invoice)
                        <div class="tw:shrink-0">
                            <x-ui.button :href="route('local-supplier.invoices.revision', $invoice)" variant="primary" size="sm">
                                <x-ui.icon name="file-edit" size="sm" /> {{ __('local_invoice.detail.correct_now') }}
                            </x-ui.button>
                        </div>
                    @endcan
                @endif
            </div>
        </div>
    @endif

    {{-- Underpayment Alert Banner --}}
    @if($isUnderpaid)
        @php
            $expectedNet = (float) $payment->expected_amount;
            $alreadyPaid = (float) $payment->actual_paid_total;
            $remainingPayable = max(0.0, $expectedNet - $alreadyPaid);
            $latestTransfer = $payment->transfers->sortByDesc('sequence_no')->first();
        @endphp
        <div class="tw:rounded-ui-md tw:border tw:border-warning-container-foreground/30 tw:bg-warning-container/20 tw:p-4">
            <div class="tw:flex tw:items-start tw:gap-3">
                <div class="tw:w-8 tw:h-8 tw:rounded-full tw:bg-warning-container tw:text-warning-container-foreground tw:flex tw:items-center tw:justify-center tw:shrink-0">
                    <x-ui.icon name="clock" size="sm" />
                </div>
                <div class="tw:min-w-0 tw:flex-1">
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <h4 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('local_invoice.detail.underpaid_title') }}</h4>
                        <span class="tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-bold tw:bg-warning/20 tw:text-warning-container-foreground">
                            {{ __('local_invoice.detail.remaining_settlement') }}
                        </span>
                    </div>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('local_invoice.detail.underpaid_help') }}
                    </p>
                    <div class="tw:mt-3 tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-2 tw:p-2.5 tw:rounded-sm tw:bg-surface tw:border tw:border-outline-variant tw:text-ui-xs ui-tabular-nums">
                        <div>
                            <span class="tw:text-on-surface-variant tw:block tw:text-ui-xs tw:uppercase tw:font-sans tw:font-semibold">{{ __('local_invoice.detail.net_amount') }}</span>
                            <span class="tw:font-bold tw:text-on-surface">Rp {{ $regionalFormatter->number(number_format($expectedNet, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                        <div>
                            <span class="tw:text-success tw:block tw:text-ui-xs tw:uppercase tw:font-sans tw:font-semibold">{{ __('local_invoice.labels.transferred') }}:</span>
                            <span class="tw:font-bold tw:text-success">Rp {{ $regionalFormatter->number(number_format($alreadyPaid, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                        <div>
                            <span class="tw:text-warning-container-foreground tw:block tw:text-ui-xs tw:uppercase tw:font-sans tw:font-semibold">{{ __('local_invoice.labels.remaining_unpaid') }}:</span>
                            <span class="tw:font-bold tw:text-warning-container-foreground">Rp {{ $regionalFormatter->number(number_format($remainingPayable, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                    </div>
                    @if($latestTransfer?->correction_reason)
                        <div class="tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant">
                            <strong>{{ __('local_invoice.detail.deduction_reason') }}</strong> {{ $latestTransfer->correction_reason }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Overpayment Alert Banner --}}
    @if($isOverpaid)
        @php
            $overAmount = (float) $overpaymentRefund->overpayment_amount;
            $expectedNet = $payment ? (float) $payment->expected_amount : (float) ($invoice->invoice_amount + $invoice->tax_amount);
            $alreadyPaid = $payment ? (float) $payment->actual_paid_total : ($expectedNet + $overAmount);
            $adasiBank = config('finance.adasi_refund_account.bank_name', 'Bank Central Asia (BCA)');
            $adasiAccNo = config('finance.adasi_refund_account.account_number', '123-456-7890');
            $adasiAccHolder = config('finance.adasi_refund_account.account_holder', 'PT Astra Daido Steel Indonesia');
            $adasiFinanceContact = config('finance.adasi_refund_account.finance_contact', 'raihan.ramadhan@astra-daido.co.id');
            $adasiFinanceEmail = config('finance.adasi_refund_account.finance_email');
            if (empty($adasiFinanceEmail) && preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', (string) $adasiFinanceContact, $emailMatches)) {
                $adasiFinanceEmail = $emailMatches[0];
            }
            $adasiFinanceWa = config('finance.adasi_refund_account.finance_wa');
        @endphp
        <div class="tw:rounded-ui-md tw:border tw:border-warning-container-foreground/30 tw:bg-warning-container/25 tw:p-5">
            <div class="tw:flex tw:items-start tw:gap-3.5">
                <div class="tw:w-9 tw:h-9 tw:rounded-full tw:bg-warning-container tw:text-warning-container-foreground tw:flex tw:items-center tw:justify-center tw:shrink-0">
                    <x-ui.icon name="alert-triangle" size="sm" />
                </div>
                <div class="tw:min-w-0 tw:flex-1">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                        <h4 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_invoice.detail.overpayment_title') }}</h4>
                        <span class="tw:px-2.5 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground">
                            {{ __('local_invoice.detail.refund_required') }}
                        </span>
                    </div>
                    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('local_invoice.detail.overpayment_help', ['amount' => $regionalFormatter->number(number_format($overAmount, 0, ',', '.'), 'indonesian')]) }}
                    </p>

                    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-3 tw:mt-3 tw:p-3 tw:bg-surface tw:rounded-ui-sm tw:border tw:border-outline-variant/50">
                        <div>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('local_invoice.detail.invoice_amount') }}</span>
                            <span class="ui-tabular-nums tw:font-semibold tw:text-ui-sm tw:text-on-surface">Rp {{ $regionalFormatter->number(number_format($expectedNet, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                        <div>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_transferred') }}</span>
                            <span class="ui-tabular-nums tw:font-semibold tw:text-ui-sm tw:text-on-surface">Rp {{ $regionalFormatter->number(number_format($alreadyPaid, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                        <div>
                            <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:block tw:font-semibold">{{ __('local_invoice.detail.overpayment_amount') }}</span>
                            <span class="ui-tabular-nums tw:font-bold tw:text-ui-sm tw:text-warning-container-foreground">Rp {{ $regionalFormatter->number(number_format($overAmount, 0, ',', '.'), 'indonesian') }}</span>
                        </div>
                    </div>

                    <div class="tw:mt-4 tw:p-4 tw:rounded-ui-sm tw:bg-surface-low tw:border tw:border-outline-variant/60">
                        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:mb-2">
                            <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface tw:flex tw:items-center tw:gap-1.5">
                                <x-ui.icon name="building-2" size="xs" /> {{ __('local_invoice.labels.refund_account') }}
                            </span>
                            @if($adasiAccNo)
                                <button type="button"
                                    class="tw:inline-flex tw:items-center tw:gap-1.5 tw:px-2.5 tw:py-1 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary tw:hover:bg-primary/20 tw:transition-colors"
                                    data-copy-text="{{ $adasiAccNo }}"
                                    title="{{ __('local_invoice.detail.copy_account') }}">
                                    <x-ui.icon name="copy" size="xs" />
                                    <span>{{ __('local_invoice.detail.copy_account') }}</span>
                                </button>
                            @endif
                        </div>
                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:lg:grid-cols-4 tw:gap-3 tw:text-ui-xs">
                            <div>
                                <span class="tw:text-on-surface-variant tw:block">{{ __('common.labels_review.bank') }}</span>
                                <span class="tw:font-semibold tw:text-on-surface">{{ $adasiBank }}</span>
                            </div>
                            <div>
                                <span class="tw:text-on-surface-variant tw:block">{{ __('ga.detail.bank_number') }}</span>
                                <span class="ui-tabular-nums tw:font-bold tw:text-on-surface">{{ $adasiAccNo }}</span>
                            </div>
                            <div>
                                <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.labels.account_name') }}</span>
                                <span class="tw:font-semibold tw:text-on-surface">{{ $adasiAccHolder }}</span>
                            </div>
                            <div>
                                <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.detail.finance_contact') }}</span>
                                @if(!empty($adasiFinanceEmail) || !empty($adasiFinanceWa))
                                    <div class="tw:mt-1.5 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                        @if(!empty($adasiFinanceEmail))
                                            @php
                                                $mailSubject = __('local_invoice.refund_contact.subject', ['invoice' => $invoice->invoice_number ?? '', 'company' => $companyName]);
                                                $mailBody = __('local_invoice.refund_contact.body', [
                                                    'company' => $companyName,
                                                    'invoice' => $invoice->invoice_number ?? '-',
                                                    'submission' => $invoice->submission_number ?? '-',
                                                    'po' => $invoice->po_number ?? '-',
                                                    'expected' => $regionalFormatter->money($expectedNet, 0),
                                                    'actual' => $regionalFormatter->money($alreadyPaid, 0),
                                                    'overpayment' => $regionalFormatter->money($overAmount, 0),
                                                    'bank' => $adasiBank, 'account' => $adasiAccNo, 'holder' => $adasiAccHolder,
                                                ]);
                                                $fullDraftText = __('local_invoice.refund_contact.draft', ['subject' => $mailSubject, 'body' => $mailBody]);
                                                $mailBodyCrLf = str_replace(["\r\n", "\r", "\n"], "\r\n", $mailBody);
                                                $mailUrl = 'mailto:' . $adasiFinanceEmail . '?subject=' . rawurlencode($mailSubject) . '&body=' . rawurlencode($mailBodyCrLf);
                                                $gmailUrl = 'https://mail.google.com/mail/?view=cm&fs=1&to=' . rawurlencode($adasiFinanceEmail) . '&su=' . rawurlencode($mailSubject) . '&body=' . rawurlencode($mailBody);
                                                $outlookUrl = 'https://outlook.office.com/mail/deeplink/compose?to=' . rawurlencode($adasiFinanceEmail) . '&subject=' . rawurlencode($mailSubject) . '&body=' . rawurlencode($mailBody);
                                            @endphp
                                            <textarea id="email-draft-text-{{ $invoice->id }}" class="tw:hidden" aria-hidden="true">{{ $fullDraftText }}</textarea>
                                            <div class="dropdown tw:inline-block">
                                                <button type="button"
                                                    class="tw:inline-flex tw:items-center tw:gap-1.5 tw:px-2 tw:py-1 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:hover:bg-primary/20 tw:text-primary tw:transition-colors"
                                                    data-ui-dropdown-trigger
                                                    popovertarget="dd-inv-email-{{ $invoice->id }}"
                                                    aria-controls="dd-inv-email-{{ $invoice->id }}"
                                                    aria-haspopup="menu"
                                                    aria-expanded="false"
                                                    title="{{ __('local_invoice.refund_contact.email_options', ['email' => $adasiFinanceEmail]) }}">
                                                    <x-ui.icon name="mail" size="sm" class="tw:w-4 tw:h-4 tw:shrink-0" />
                                                    <span>{{ __('common.fields.email') }}</span>
                                                    <x-ui.icon name="chevron-down" size="xs" class="tw:w-3 tw:h-3 tw:shrink-0 tw:opacity-70" />
                                                </button>
                                                <ul id="dd-inv-email-{{ $invoice->id }}" popover="auto" data-ui-dropdown-menu class="dropdown-menu tw:shadow-sm tw:text-ui-xs tw:border tw:border-outline-variant tw:rounded-ui-md tw:py-1 tw:min-w-[220px] tw:z-dropdown">
                                                    <li>
                                                        <a class="dropdown-item tw:flex tw:items-center tw:gap-2 tw:py-1.5 tw:px-3 tw:text-on-surface tw:hover:bg-surface-container"
                                                            href="{{ $gmailUrl }}"
                                                            target="_blank"
                                                            rel="noopener noreferrer">
                                                            <x-ui.icon name="external-link" size="xs" class="tw:text-primary tw:shrink-0" />
                                                            <span>{{ __('local_invoice.refund_contact.gmail') }}</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item tw:flex tw:items-center tw:gap-2 tw:py-1.5 tw:px-3 tw:text-on-surface tw:hover:bg-surface-container"
                                                            href="{{ $outlookUrl }}"
                                                            target="_blank"
                                                            rel="noopener noreferrer">
                                                            <x-ui.icon name="external-link" size="xs" class="tw:text-primary tw:shrink-0" />
                                                            <span>{{ __('local_invoice.refund_contact.outlook') }}</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item tw:flex tw:items-center tw:gap-2 tw:py-1.5 tw:px-3 tw:text-on-surface tw:hover:bg-surface-container"
                                                            href="{{ $mailUrl }}"
                                                            target="_blank"
                                                            rel="noopener noreferrer">
                                                            <x-ui.icon name="mail" size="xs" class="tw:text-primary tw:shrink-0" />
                                                            <span>{{ __('local_invoice.refund_contact.email_app') }}</span>
                                                        </a>
                                                    </li>
                                                    <li><hr class="dropdown-divider tw:my-1 tw:border-outline-variant/60"></li>
                                                    <li>
                                                        <button type="button"
                                                            class="dropdown-item tw:flex tw:items-center tw:gap-2 tw:py-1.5 tw:px-3 tw:text-on-surface tw:hover:bg-surface-container tw:w-full tw:text-left"
                                                            data-copy-target="#email-draft-text-{{ $invoice->id }}"
                                                            data-copy-text="{{ $fullDraftText }}"
                                                            data-copy-msg="{{ __('local_invoice.refund_contact.draft_copied') }}">
                                                            <x-ui.icon name="file-text" size="xs" class="tw:text-primary tw:shrink-0" />
                                                            <span>{{ __('local_invoice.refund_contact.copy_draft') }}</span>
                                                        </button>
                                                    </li>
                                                    <li>
                                                        <button type="button"
                                                            class="dropdown-item tw:flex tw:items-center tw:gap-2 tw:py-1.5 tw:px-3 tw:text-on-surface tw:hover:bg-surface-container tw:w-full tw:text-left"
                                                            data-copy-text="{{ $adasiFinanceEmail }}"
                                                            data-copy-msg="{{ __('local_invoice.refund_contact.email_copied', ['email' => $adasiFinanceEmail]) }}">
                                                            <x-ui.icon name="copy" size="xs" class="tw:text-primary tw:shrink-0" />
                                                            <span>{{ __('local_invoice.refund_contact.copy_email') }}</span>
                                                        </button>
                                                    </li>
                                                </ul>
                                            </div>
                                        @endif
                                        @if(!empty($adasiFinanceWa))
                                            @php
                                                $cleanWa = preg_replace('/[^0-9]/', '', (string) $adasiFinanceWa) ?? '';
                                                if (str_starts_with($cleanWa, '0')) {
                                                    $cleanWa = '62' . substr($cleanWa, 1);
                                                } elseif (str_starts_with($cleanWa, '8')) {
                                                    $cleanWa = '62' . $cleanWa;
                                                }
                                                $hasValidWa = preg_match('/^[1-9][0-9]{7,14}$/', $cleanWa) === 1;
                                                $waText = __('local_invoice.refund_contact.whatsapp_body', [
                                                    'company' => $companyName, 'invoice' => $invoice->invoice_number ?? '-',
                                                    'po' => $invoice->po_number ?? '-', 'amount' => $regionalFormatter->money($overAmount, 0),
                                                    'bank' => $adasiBank, 'account' => $adasiAccNo, 'holder' => $adasiAccHolder,
                                                ]);
                                                $waUrl = $hasValidWa ? ('https://wa.me/' . $cleanWa . '?text=' . rawurlencode($waText)) : null;
                                            @endphp
                                            @if($waUrl)
                                                <a href="{{ $waUrl }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="tw:inline-flex tw:items-center tw:gap-1.5 tw:px-2 tw:py-1 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:hover:bg-success-container/80 tw:text-success-container-foreground tw:no-underline tw:hover:underline tw:transition-colors"
                                                    title="{{ __('local_invoice.refund_contact.whatsapp') }}">
                                                    <x-ui.icon name="whatsapp" size="sm" class="tw:w-4 tw:h-4 tw:shrink-0" />
                                                    <span>WhatsApp</span>
                                                </a>
                                            @endif
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    <p class="tw:m-0 tw:mt-3 tw:text-ui-xs tw:text-on-surface-variant">
                        <strong>{{ __('local_invoice.detail.instructions') }}</strong> {{ __('local_invoice.labels.refund_help') }}
                    </p>
                </div>
            </div>
        </div>
    @endif

    @if($isSettledOverpaid)
        @php
            $proof = $overpaymentRefund->attachments->first();
        @endphp
        <div class="tw:rounded-ui-md tw:border tw:border-success-container-foreground/30 tw:bg-success-container/25 tw:p-5">
            <div class="tw:flex tw:items-start tw:gap-3.5">
                <div class="tw:w-9 tw:h-9 tw:rounded-full tw:bg-success-container tw:text-success-container-foreground tw:flex tw:items-center tw:justify-center tw:shrink-0">
                    <x-ui.icon name="check-circle" size="sm" />
                </div>
                <div class="tw:min-w-0 tw:flex-1">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                        <h4 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_invoice.detail.refund_settlement') }}</h4>
                        <span class="tw:px-2.5 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground">
                            {{ __('local_invoice.detail.verified_settlement') }}
                        </span>
                    </div>
                    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('local_invoice.detail.refund_settled_help') }}
                    </p>

                    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:lg:grid-cols-4 tw:gap-3 tw:mt-3 tw:p-3.5 tw:bg-surface tw:rounded-ui-sm tw:border tw:border-outline-variant/50 tw:text-ui-xs">
                        <div>
                            <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.detail.returned_amount') }}</span>
                            <span class="ui-tabular-nums tw:font-bold tw:text-ui-sm tw:text-success">
                                Rp {{ $regionalFormatter->number(number_format((float) ($overpaymentRefund->refund_amount ?? $overpaymentRefund->overpayment_amount), 0, ',', '.'), 'indonesian') }}
                            </span>
                        </div>
                        <div>
                            <span class="tw:text-on-surface-variant tw:block">{{ __('finance.refund.return_date') }}</span>
                            <span class="tw:font-semibold tw:text-on-surface">
                                {{ $overpaymentRefund->refund_date ? $regionalFormatter->fixedDate($overpaymentRefund->refund_date, 'd M Y') : ($overpaymentRefund->settled_at ? $regionalFormatter->businessTime($overpaymentRefund->settled_at, 'd M Y') : '-') }}
                            </span>
                        </div>
                        <div>
                            <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.labels.finance_notes') }}</span>
                            <span class="tw:text-on-surface">
                                {{ $overpaymentRefund->notes ?: '-' }}
                            </span>
                        </div>
                    </div>

                    @if($proof)
                        <div class="tw:mt-3 tw:flex tw:items-center tw:justify-between tw:p-2.5 tw:rounded-ui-sm tw:bg-surface-low tw:border tw:border-outline-variant/60">
                            <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                                <x-ui.icon name="file-text" size="xs" class="tw:text-primary tw:shrink-0" />
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:truncate" data-ui-tooltip="{{ $proof->file_name }}" data-ui-tooltip-when="overflow">
                                    {{ __('local_invoice.detail.settlement_proof', ['filename' => $proof->file_name]) }}
                                </span>
                            </div>
                            <a href="{{ route('attachments.show', $proof) }}"
                                data-download-pdf
                                data-no-loader
                                class="tw:inline-flex tw:items-center tw:gap-1.5 tw:px-2.5 tw:py-1 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary tw:hover:bg-primary/20 tw:transition-colors tw:shrink-0">
                                <x-ui.icon name="download" size="xs" />
                                <span>{{ __('local_invoice.actions.download_proof') }}</span>
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('local_invoice.labels.billing_information')">
                <x-ui.record-field :label="__('local_invoice.receipt.invoice_number')" :value="$invoice->invoice_number" />
                <x-ui.record-field :label="__('local_invoice.labels.invoice_date')" :value="$regionalFormatter->date($invoice->invoice_date, 'human')" :numeric="true" />
                <x-ui.record-field :label="__('common.labels_review.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($invoice->status)" size="sm">
                        {{ \App\Support\StatusHelper::localInvoiceLabel($invoice->status) }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.receipt.po_number')" :value="$invoice->po_number" />
                <x-ui.record-field :label="__('local_procurement.labels.vendor')">
                    <span>{{ $companyName }}</span>
                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $invoice->supplier->email }}</span>
                </x-ui.record-field>
                @if($invoice->tax_invoice_number)
                    <x-ui.record-field :label="__('local_invoice.detail.tax_number')" :value="$invoice->tax_invoice_number" :numeric="true" />
                @endif
                <x-ui.record-field :label="__('local_invoice.record.physical_documents')">
                    @if($invoice->physical_verified_at)
                        <x-ui.status-chip tone="success" size="sm">
                            <x-ui.icon name="check-circle" size="xs" />
                            <span>{{ __('local_invoice.labels.verified_physical') }}</span>
                        </x-ui.status-chip>
                    @else
                        <x-ui.status-chip tone="neutral" size="sm">
                            <x-ui.icon name="clock" size="xs" />
                            <span>{{ __('local_invoice.detail.await_physical') }}</span>
                        </x-ui.status-chip>
                    @endif
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_invoice.record.group_amounts')">
                <x-ui.record-field :label="__('local_invoice.detail.dpp')" :numeric="true">
                    <span class="tw:block">Rp {{ $regionalFormatter->number(number_format((float) $invoice->invoice_amount, 0, ',', '.'), 'indonesian') }}</span>
                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant" title="{{ __('local_invoice.detail.original_amount') }}">IDR {{ $invoice->invoice_amount }}</span>
                </x-ui.record-field>
                <x-ui.record-field label="PPN" :numeric="true">
                    <span class="tw:block">Rp {{ $regionalFormatter->number(number_format((float) $invoice->tax_amount, 0, ',', '.'), 'indonesian') }}</span>
                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant" title="{{ __('local_invoice.detail.original_amount') }}">IDR {{ $invoice->tax_amount }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('finance.labels.payment_total')" :numeric="true">
                    <span class="tw:block tw:font-bold tw:text-primary">Rp {{ $regionalFormatter->number(number_format((float) $totalAmount, 0, ',', '.'), 'indonesian') }}</span>
                </x-ui.record-field>
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('local_invoice.labels.payment_schedule')">
                @php $term = $invoice->effectivePaymentTermDays(); @endphp
                <x-ui.record-field :label="__('local_invoice.detail.payment_term')">
                    <span title="{{ __('local_invoice.detail.payment_term') }}">{{ $term ? trans_choice('common.final_review.net_days', $term, ['count' => $term]) : '—' }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('local_invoice.labels.due_date')" :value="$invoice->due_date ? $regionalFormatter->date($invoice->due_date, 'human') : null" :numeric="true" />
                @if($invoice->due_date && $remDays !== null)
                    <x-ui.record-field :label="__('local_invoice.record.due_status')">
                        <x-ui.status-chip :tone="$remDays < 0 ? 'error' : ($remDays <= 3 ? 'warning' : 'success')" size="sm">
                            @if($remDays < 0)
                                {{ trans_choice('local_invoice.table.overdue_days', abs($remDays)) }}
                            @elseif($remDays === 0)
                                {{ __('local_invoice.detail.due_today') }}
                            @else
                                {{ trans_choice('local_invoice.table.remaining_days', $remDays) }}
                            @endif
                        </x-ui.status-chip>
                    </x-ui.record-field>
                @endif
                @if($invoice->scheduled_payment_date)
                    <x-ui.record-field :label="__('local_invoice.detail.payment_schedule')" :value="$regionalFormatter->date($invoice->scheduled_payment_date, 'human')" :numeric="true" />
                @endif
                @if($invoice->completed_at)
                    <x-ui.record-field :label="__('local_invoice.detail.payment_completed')" :value="$regionalFormatter->timestamp($invoice->completed_at, 'datetime_comma')" :numeric="true" />
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: operator workflow actions (Accounting/Finance only; empty for Accounting today) --}}
    @if($isLocalOperatorUser)
    <x-ui.record-pane id="invoice-workflow" :active="false">
            {{-- Operator Workflow Actions Box (Only for Accounting/Finance) --}}
            @if(auth()->user()->isLocalOperator())
                <x-ui.card
                    :title="__('finance.labels.workflow_actions')"
                    :description="__('local_invoice.detail.workflow_help')"
                >
                    @if(!empty($workflowActions))
                        <div class="tw:space-y-4">
                            @foreach($workflowActions as $action => $label)
                                @php
                                    $isDestructive = in_array($action, ['reject']);
                                    $isWarning = in_array($action, ['request-revision']);
                                    $isPositive = in_array($action, ['approve', 'physical-verification', 'complete-payment']);
                                    $btnVariant = $isDestructive ? 'danger' : ($isWarning ? 'warning' : 'primary');
                                @endphp

                                <div class="tw:p-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low">
                                    <form
                                        method="POST"
                                        action="{{ route('accounting.invoices.'.$action, $invoice) }}"
                                        class="local-workflow-form"
                                        data-confirm="{{ $label }}?"
                                    >
                                        @csrf

                                        <span class="tw:font-semibold tw:text-ui-xs tw:text-on-surface tw:block tw:mb-2">
                                            {{ $label }}
                                        </span>

                                        @if(in_array($action, ['request-revision', 'reject', 'physical-verification', 'schedule-payment', 'complete-payment']))
                                            <div class="tw:mb-2">
                                                <label for="notes-{{ $action }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                                    {{ __(in_array($action, ['request-revision', 'reject']) ? 'local_invoice.closure.notes_required' : 'local_invoice.closure.notes_optional') }}
                                                    @if(in_array($action, ['request-revision', 'reject'])) <span class="tw:text-error">*</span> @endif
                                                </label>
                                                <textarea
                                                    class="ui-textarea"
                                                    id="notes-{{ $action }}"
                                                    name="notes"
                                                    rows="2"
                                                    maxlength="5000"
                                                    placeholder="{{ __('ga.verification.notes') }}"
                                                    @required(in_array($action, ['request-revision', 'reject']))
                                                >{{ old('notes') }}</textarea>
                                            </div>
                                        @endif

                                        @if($action === 'schedule-payment')
                                            <div class="tw:mb-3">
                                                <label for="scheduled-payment-date" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                                    {{ __('common.final_review.payment_schedule_date') }} <span class="tw:text-error">*</span>
                                                </label>
                                                <x-ui.date-picker
                                                    name="scheduled_payment_date"
                                                    id="scheduled-payment-date"
                                                    :value="old('scheduled_payment_date', $invoice->due_date?->format('Y-m-d'))"
                                                    required
                                                />
                                            </div>
                                        @endif

                                        <x-ui.button
                                            type="submit"
                                            :variant="$btnVariant"
                                            size="sm"
                                            class="tw:w-full"
                                        >
                                            @if($isPositive) <x-ui.icon name="check" size="sm" />
                                            @elseif($isWarning) <x-ui.icon name="file-edit" size="sm" />
                                            @elseif($isDestructive) <x-ui.icon name="x-circle" size="sm" />
                                            @else <x-ui.icon name="play" size="sm" /> @endif
                                            <span>{{ __('local_invoice.detail.confirm_action', ['action' => $label]) }}</span>
                                        </x-ui.button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="tw:text-center tw:py-4">
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">
                                {{ __('local_invoice.detail.no_actions') }}
                            </span>
                        </div>
                    @endif
                </x-ui.card>
            @endif
    </x-ui.record-pane>
    @endif

    {{-- Header tab: physical submission guidelines --}}
    <x-ui.record-pane id="invoice-guidelines" :active="false">
                <div class="ui-density-list tw:text-ui-xs tw:text-on-surface-variant">
                    <div class="tw:flex tw:gap-2.5 tw:items-start">
                        <x-ui.icon name="map-pin" size="sm" class="tw:text-primary tw:mt-0.5 tw:shrink-0" />
                        <div>
                            <strong class="tw:text-on-surface tw:block">{{ __('local_invoice.detail.counter') }}</strong>
                            {{ __('local_invoice.detail.counter_address') }}
                        </div>
                    </div>
                    <div class="tw:flex tw:gap-2.5 tw:items-start">
                        <x-ui.icon name="file-badge" size="sm" class="tw:text-primary tw:mt-0.5 tw:shrink-0" />
                        <div>
                            <strong class="tw:text-on-surface tw:block">{{ __('local_invoice.detail.stamp') }}</strong>
                            {{ __('local_invoice.detail.stamp_help') }}
                        </div>
                    </div>
                    <div class="tw:flex tw:gap-2.5 tw:items-start">
                        <x-ui.icon name="receipt" size="sm" class="tw:text-primary tw:mt-0.5 tw:shrink-0" />
                        <div>
                            <strong class="tw:text-on-surface tw:block">{{ __('local_invoice.detail.receipt_proof') }}</strong>
                            {{ __('local_invoice.receipt.required') }}
                        </div>
                    </div>
                </div>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Satellite: PO and goods receipts --}}
        @if($localInvoiceGrLocal !== null)
            <x-ui.record-pane id="invoice-po-gr" :active="$bottomActive === 'invoice-po-gr'">
                <x-ui.record-columns :count="1">
                    <x-ui.record-fields :title="__('local_invoice.detail.po_gr')">
                        <x-ui.record-field :label="__('local_invoice.receipt.po_number')" :value="$invoice->localPurchaseOrder->po_number" :numeric="true" />
                        <x-ui.record-field :label="__('local_procurement.labels.po_date')" :value="$invoice->localPurchaseOrder->po_date ? $regionalFormatter->date($invoice->localPurchaseOrder->po_date, 'human') : null" :numeric="true" />
                        <x-ui.record-field :label="__('local_procurement.labels.po_total')" :value="'Rp '.$regionalFormatter->number(number_format($invoice->localPurchaseOrder->total_amount, 2, ',', '.'), 'indonesian')" :numeric="true" />
                    </x-ui.record-fields>
                </x-ui.record-columns>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.form.po_reference_help') }}</p>
                    @if($localInvoiceGrLocal['total'] === 0)
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.empty.gr_history') }}</p>
                    @else
                        <x-ui.ag-grid
                            id="localInvoiceGrHistoryGrid"
                            variant="detail"
                            mode="local"
                            drill-action="detail"
                            :columns="$localInvoiceGrLocal['columns']"
                            :initial-rows="$localInvoiceGrLocal['rows']"
                            :local-total="$localInvoiceGrLocal['total']"
                            :local-truncated="$localInvoiceGrLocal['truncated']"
                            :aria-label="__('local_invoice.detail.po_gr')"
                        />
                    @endif
            </x-ui.record-pane>
        @endif

        {{-- Satellite: payment history and bank transfers --}}
        @if($hasTransfers)
            <x-ui.record-pane id="invoice-payment" :active="$bottomActive === 'invoice-payment'">
                <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.payment_history') }}</p>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.labels.bank_transfers_help') }}</p>
                    <x-ui.ag-grid
                        id="localInvoiceTransfersGrid"
                        variant="detail"
                        mode="local"
                        drill-action="detail"
                        :columns="$localInvoiceTransfersLocal['columns']"
                        :initial-rows="$localInvoiceTransfersLocal['rows']"
                        :local-total="$localInvoiceTransfersLocal['total']"
                        :local-truncated="$localInvoiceTransfersLocal['truncated']"
                        :aria-label="__('local_invoice.labels.payment_history')"
                    />
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-outline-variant tw:bg-surface-low tw:px-4 tw:py-2.5 tw:text-ui-xs">
                        <span class="tw:font-bold tw:text-on-surface">{{ __('local_invoice.labels.total_received') }}:</span>
                        <div class="tw:flex tw:items-center tw:gap-3">
                            <span class="ui-tabular-nums tw:font-bold tw:text-ui-sm tw:text-success">
                                Rp {{ $regionalFormatter->number(number_format((float) $payment->actual_paid_total, 0, ',', '.'), 'indonesian') }}
                            </span>
                            @if($payment->status === 'FINALIZED')
                                <span class="tw:text-success tw:font-semibold">{{ __('terms.paid') }}</span>
                            @elseif($payment->status === 'CORRECTION_REQUIRED')
                                <span class="tw:text-warning-container-foreground tw:font-semibold ui-tabular-nums">
                                    {{ __('local_invoice.detail.remaining_amount', ['amount' => $regionalFormatter->number(number_format(max(0.0, (float) $payment->expected_amount - (float) $payment->actual_paid_total), 0, ',', '.'), 'indonesian')]) }}
                                </span>
                            @endif
                        </div>
                    </div>
            </x-ui.record-pane>
        @endif

        {{-- Satellite: documents of the current revision --}}
        <x-ui.record-pane id="invoice-documents" :active="$bottomActive === 'invoice-documents'">
            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.detail.revision_documents', ['number' => $invoice->revision_number]) }}</p>
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('common.final_review.digital_docs') }}</p>
            @include('local-invoices.partials._documents_grid', [
                'documents' => $currentDocuments
            ])
        </x-ui.record-pane>

        {{-- Satellite: revision history (only when more than one revision exists) --}}
        @if($invoice->revisions->count() > 1)
            <x-ui.record-pane id="invoice-revisions" :active="false">
                <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.revision_history') }}</p>
                    <div class="ui-density-list">
                        @foreach($invoice->revisions->sortByDesc('revision_number') as $rev)
                            <div class="tw:border tw:border-outline-variant tw:rounded-ui-sm tw:p-3.5 {{ $rev->revision_number === $invoice->revision_number ? 'tw:bg-surface-low' : 'tw:bg-surface' }}">
                                <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:mb-2">
                                    <div class="tw:flex tw:items-center tw:gap-2">
                                        <span class="tw:font-bold tw:text-ui-xs tw:text-on-surface">{{ __('local_invoice.detail.revision', ['number' => $rev->revision_number]) }}</span>
                                        @if($rev->revision_number === $invoice->revision_number)
                                            <span class="tw:px-2 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">{{ __('local_invoice.labels.active') }}</span>
                                        @endif
                                    </div>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($rev->created_at, 'datetime_comma') }}</span>
                                </div>
                                @if($rev->reason)
                                    <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-2">
                                        <em>{{ __('local_invoice.labels.revision_reason') }}:</em> {{ $rev->reason }}
                                    </div>
                                @endif
                                <div class="tw:flex tw:flex-wrap tw:gap-2">
                                    @foreach($rev->documents as $revDoc)
                                        <a href="{{ route('local-invoice-documents.show', $revDoc) }}" data-pdf-preview class="tw:text-ui-xs tw:text-primary tw:underline tw:hover:text-primary/80">
                                            {{ $docTypeLabels[$revDoc->document_type] ?? __('local_invoice.documents.types.'.$revDoc->document_type) }}
                                        </a>
                                        @if(! $loop->last) <span class="tw:text-on-surface-variant">·</span> @endif
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
            </x-ui.record-pane>
        @endif

        {{-- Satellite: status and verification timeline --}}
        <x-ui.record-pane id="invoice-timeline" :active="false">
            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_invoice.labels.verification_history') }}</p>
                <div class="tw:relative tw:ps-6 ui-density-stack-list tw:before:absolute tw:before:left-2.5 tw:before:top-2 tw:before:bottom-2 tw:before:w-0.5 tw:before:bg-outline-variant">
                    @forelse($invoice->statusHistories as $history)
                        <div class="tw:relative">
                            <div class="tw:absolute tw:-left-6 tw:top-0.5 tw:w-5 tw:h-5 tw:rounded-full tw:bg-surface tw:border-2 tw:border-primary tw:flex tw:items-center tw:justify-center">
                                <div class="tw:w-1.5 tw:h-1.5 tw:rounded-full tw:bg-primary"></div>
                            </div>
                            <div>
                                <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                                    <span class="tw:font-semibold tw:text-ui-sm tw:text-on-surface">
                                        {{ \App\Models\LocalInvoice::eventLabel($history->event) }}
                                    </span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">
                                        {{ $regionalFormatter->timestamp($history->created_at, 'datetime_comma') }}
                                    </span>
                                </div>
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                        {{ __('ga.detail.actor', ['name' => $history->actor->name]) }}
                                    @if($history->to_status)
                                        · {{ __('common.labels_review.status') }} <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($history->to_status)">
                                            {{ \App\Support\StatusHelper::localInvoiceLabel($history->to_status) }}
                                        </x-ui.status-chip>
                                    @endif
                                </div>
                                @if($history->notes)
                                    <div class="tw:mt-2 tw:p-2.5 tw:rounded-sm tw:bg-surface-container tw:text-ui-xs tw:text-on-surface">
                                        {{ $history->notes }}
                                    </div>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.empty.activity') }}</div>
                    @endforelse
                </div>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@include('local-invoices.scripts')

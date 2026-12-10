@php
    $gridId = $gridId ?? '';
    $masterGridId = $masterGridId ?? '';
    $rejectPlaceholder = $rejectPlaceholder ?? __('local_procurement.vendor_ui.reject_example');
@endphp

{{-- Reusable modals rendered outside grid sections so grid shortcuts never fire inside dialogs --}}
<dialog class="ui-native-dialog" id="reviewVendorChangeModal" aria-labelledby="reviewVendorChangeTitle" closedby="any">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 id="reviewVendorChangeTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.change_details.heading') }}</h2>
                    <p id="reviewVendorChangeSubtitle" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant"></p>
                </div>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                <div id="reviewVendorBankDocWrap" hidden>
                    <a id="reviewVendorBankDocLink" href="#" target="_blank" rel="noopener" class="tw:text-primary tw:underline tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold">
                        <x-ui.icon name="file-text" size="xs" />
                        <span id="reviewVendorBankDocLabel"></span>
                    </a>
                </div>
                <div class="ui-table-responsive">
                    <table class="ui-table ui-table--sm ui-table--hover tw:m-0 tw:w-full tw:text-ui-xs tw:align-middle">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('local_procurement.change_details.field') }}</th>
                                <th scope="col">{{ __('local_procurement.change_details.current') }}</th>
                                <th scope="col">{{ __('local_procurement.change_details.proposed') }}</th>
                            </tr>
                        </thead>
                        <tbody id="reviewVendorChangeBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.close') }}</x-ui.button>
            </div>
        </div>
    </div>
</dialog>

<dialog class="ui-native-dialog" id="approveVendorChangeModal" aria-labelledby="approveVendorChangeTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form id="approveVendorChangeForm" method="POST" action="#">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="approveVendorChangeTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_ui.approve_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:grid tw:gap-3">
                    <x-ui.alert tone="info">{{ __('finance_controls.bank_document_select_for_approval') }}</x-ui.alert>
                    <div>
                        <label for="approveVendorBankDocSelect" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('finance_controls.bank_document_label') }} <span class="tw:text-error">*</span>
                        </label>
                        <select id="approveVendorBankDocSelect" name="bank_confirmation_document_id" class="ui-select ui-select--sm" required></select>
                    </div>
                    <div>
                        <label for="approveVendorNotesInput" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('local_invoice.labels.review_notes') }}
                        </label>
                        <textarea id="approveVendorNotesInput" name="notes" class="ui-textarea" rows="2" placeholder="{{ __('local_procurement.vendor_ui.approve_help') }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">{{ __('local_procurement.vendor_ui.approve') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

<dialog class="ui-native-dialog" id="rejectVendorChangeModal" aria-labelledby="rejectVendorChangeTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <form id="rejectVendorChangeForm" method="POST" action="#">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="rejectVendorChangeTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_ui.reject_title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body">
                    <div>
                        <label for="rejectVendorNotesInput" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('finance.labels.rejection_required') }} <span class="tw:text-error">*</span>
                        </label>
                        <textarea id="rejectVendorNotesInput" name="notes" class="ui-textarea" rows="3" required placeholder="{{ $rejectPlaceholder }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="danger" size="sm">{{ __('local_procurement.vendor_ui.reject_submit') }}</x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const reqGrid = document.getElementById(@js($gridId));
    const masterGrid = document.getElementById(@js($masterGridId));
    if (!reqGrid) return;

    const labels = {
        missing: @js(__('local_procurement.change_details.missing')),
        cleared: @js(__('local_procurement.change_details.cleared')),
        selectDoc: @js(__('local_procurement.vendor_ui.document_select')),
        bankDocPrefix: @js(__('finance_controls.bank_document_label')),
    };

    const reviewDialog = document.getElementById('reviewVendorChangeModal');
    const reviewSubtitle = document.getElementById('reviewVendorChangeSubtitle');
    const reviewBody = document.getElementById('reviewVendorChangeBody');
    const bankDocWrap = document.getElementById('reviewVendorBankDocWrap');
    const bankDocLink = document.getElementById('reviewVendorBankDocLink');
    const bankDocLabel = document.getElementById('reviewVendorBankDocLabel');

    const approveDialog = document.getElementById('approveVendorChangeModal');
    const approveForm = document.getElementById('approveVendorChangeForm');
    const approveSelect = document.getElementById('approveVendorBankDocSelect');
    const approveNotes = document.getElementById('approveVendorNotesInput');

    const rejectDialog = document.getElementById('rejectVendorChangeModal');
    const rejectForm = document.getElementById('rejectVendorChangeForm');
    const rejectNotes = document.getElementById('rejectVendorNotesInput');

    let shouldRefreshMaster = false;

    reqGrid.addEventListener('adasi:ag-grid:action', (event) => {
        const detail = event.detail || {};
        const key = detail.action?.key;
        const meta = (detail.rowData || detail.row)?.meta?.change_request;
        const triggerEl = detail.triggerEl || detail.buttonEl || null;
        if (!meta) return;

        if (key === 'approve_direct') {
            shouldRefreshMaster = true;
            return;
        }

        if (key === 'review_diff' && reviewDialog && reviewBody) {
            event.preventDefault();
            if (reviewSubtitle) {
                reviewSubtitle.textContent = `${meta.company_name || ''} · ${meta.change_type_label || ''}`;
            }
            if (bankDocWrap && bankDocLink && bankDocLabel) {
                if (meta.bank_doc_url && meta.bank_doc_name) {
                    bankDocLink.href = meta.bank_doc_url;
                    bankDocLabel.textContent = `${labels.bankDocPrefix}: ${meta.bank_doc_name}`;
                    bankDocWrap.hidden = false;
                } else {
                    bankDocWrap.hidden = true;
                }
            }
            reviewBody.replaceChildren();
            (Array.isArray(meta.diffs) ? meta.diffs : []).forEach((diff) => {
                const tr = document.createElement('tr');
                const tdField = document.createElement('td');
                tdField.className = 'tw:font-semibold tw:text-on-surface ui-col-data-name';
                tdField.textContent = diff.label || diff.key || '';

                const tdCurrent = document.createElement('td');
                tdCurrent.className = 'tw:text-on-surface-variant';
                tdCurrent.textContent = diff.current ?? labels.missing;

                const tdProposed = document.createElement('td');
                tdProposed.className = diff.status === 'changed' ? 'tw:font-semibold tw:text-primary' : 'tw:text-on-surface';
                tdProposed.textContent = diff.proposed ?? labels.cleared;

                tr.append(tdField, tdCurrent, tdProposed);
                reviewBody.appendChild(tr);
            });
            window.AdasiModal?.getOrCreateInstance?.(reviewDialog)?.show(triggerEl);
            return;
        }

        if (key === 'approve_select_doc' && approveDialog && approveForm && approveSelect) {
            event.preventDefault();
            approveForm.action = meta.approve_url || '#';
            if (approveNotes) approveNotes.value = '';
            approveSelect.replaceChildren();
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = labels.selectDoc;
            approveSelect.appendChild(placeholder);
            (Array.isArray(meta.bank_docs) ? meta.bank_docs : []).forEach((doc) => {
                const opt = document.createElement('option');
                opt.value = String(doc.id);
                opt.textContent = doc.name || '';
                approveSelect.appendChild(opt);
            });
            window.AdasiModal?.getOrCreateInstance?.(approveDialog)?.show(triggerEl);
            return;
        }

        if (key === 'reject_change' && rejectDialog && rejectForm) {
            event.preventDefault();
            rejectForm.action = meta.reject_url || '#';
            if (rejectNotes) rejectNotes.value = '';
            window.AdasiModal?.getOrCreateInstance?.(rejectDialog)?.show(triggerEl);
        }
    });

    reqGrid.addEventListener('adasi:ag-grid:loaded', () => {
        if (!shouldRefreshMaster) return;
        shouldRefreshMaster = false;
        masterGrid?.dispatchEvent(new CustomEvent('adasi:ag-grid:refresh'));
    });
});
</script>
@endpush

# Audit ulang teks portal ADASI

## Hasil

Audit ulang menerapkan ASD-STE100 dan Antislop Copywriting. Sebanyak 169 teks tambahan diperbaiki, terdiri atas 145 entri Inggris, 16 entri Indonesia, dan 8 teks fallback JavaScript. Semua usulan yang tercatat diperiksa terhadap nilai kamus aktual.

Pemeriksaan awal audit ulang mencakup 12.920 entri Inggris dan menemukan 641 entri dengan sinyal linter. Setelah perbaikan, pemindaian pada working tree sebelum perubahan lain menemukan 531 entri dengan sinyal. Pemindaian terbaru menemukan 533 dari 12.924 entri. Working tree bertambah karena perubahan lain yang terjadi selama pekerjaan ini. Angka tersebut adalah sinyal otomatis, termasuk bentuk pasif yang sah, format dokumen, status transaksi, dan istilah teknis. Penilaian semantik seluruh entri tersisa belum tuntas.

## Temuan fungsional

- Instruksi GA dan Advance Payment sekarang menjelaskan kondisi persetujuan sebelum masuk DRP Claim. Dasar verifikasi adalah GaClaim::requiresGaApproval(), GaClaim::issuesVoucherOnSubmit(), dan GaClaimService::submitClaim().
- Perpindahan bahasa langsung pada registrasi memperbarui opsi select, label tombol kata sandi, label ringkasan dokumen, dan pesan validasi. Nilai yang dipilih tetap tersimpan. Pengujian browser EN ke ID dan ID ke EN berhasil. Pesan validasi yang sedang tampil juga berpindah bahasa.
- Teks pemasaran umum di halaman masuk diubah menjadi deskripsi fungsi portal.

## Sinyal linter terbaru

| Aturan | Kemunculan |
|---|---:|
| passive-voice | 478 |
| present-perfect | 141 |
| antislop-em-dash | 17 |
| synonym-rotation | 6 |
| long-sentence | 2 |
| semicolon | 1 |

## Perubahan teks yang diterapkan

| Sumber | Key | Sebelum | Sesudah |
|---|---|---|---|
| lang/en/auth.php | auth.feedback.session_ended | Your session has ended. Please sign in again. | Your session ended. Sign in again. |
| lang/en/auth.php | auth.feedback.used_code | The authentication code is invalid or has already been used. | The authentication code is invalid or already used. |
| lang/en/claims.php | claims.copy.a_claim_has_already_been_created_for_this_inspection | A claim has already been created for this inspection. | A claim already exists for this inspection. |
| lang/en/claims.php | claims.copy.this_claim_has_been_completed_and_marked_as_resolved | This claim has been completed and marked as resolved. | This claim is complete and marked as resolved. |
| lang/en/common.php | common.chat.notes_required | Notes are required | Enter notes |
| lang/en/common.php | common.chat.notes_required_message | Notes are required. | Enter notes. |
| lang/en/departments.php | departments.validation.name_required | Department name is required. | Enter the department name. |
| lang/en/departments.php | departments.validation.department_required | Department is required. | Select a department. |
| lang/en/documents.php | documents.sync.reason_required_hint | A reason is required when moving backward or between equivalent statuses. | Enter a reason when moving backward or between equivalent statuses. |
| lang/en/documents.php | documents.sync.reasons.reason_required | A reason is required when downgrading or changing to an equivalent status. | Enter a reason when downgrading or changing to an equivalent status. |
| lang/en/documents.php | documents.sync.reasons.missing_attachment | A valid uploaded file is required before verifying or completing this document. | Upload a valid file before verifying or completing this document. |
| lang/en/documents.php | documents.sync.po_read_only_use_shipment | Document status updates are read-only in Purchase Orders. Open the Shipment detail page to update document statuses. | You can only view document statuses in Purchase Orders. Open the Shipment detail page to update them. |
| lang/en/documents.php | documents.sync.batch_refused_stale | One or more shipment documents changed while you were reviewing them. No changes were saved. Review the refreshed list and try again. | One or more shipment documents changed during your review. No changes were saved. Review the refreshed list. Try again. |
| lang/en/documents.php | documents.sync.batch_refused_invalid | One or more selected shipment documents cannot transition to the requested status. No changes were saved. | One or more selected shipment documents cannot change to the requested status. No changes were saved. |
| lang/en/documents.php | documents.voucher.pending_approval_escalated | Escalated to Finance / Admin approval (Segregation of Duties — payee is Department Head of :department). | Finance or Admin approval required. The payee is the Department Head of :department (Segregation of Duties). |
| lang/en/finance.php | finance.execution_validation.group_paid | Payment group has already been marked as PAID. | This payment group is already PAID. |
| lang/en/finance.php | finance.execution_validation.batch_paid | DRP batch [:number] has already been marked as PAID. | DRP batch [:number] is already PAID. |
| lang/en/finance.php | finance.validation.already_settled | This overpayment has already been settled. | This overpayment is already settled. |
| lang/en/finance_controls.php | finance_controls.bank_fields_required_together | Bank name, account number, account holder name, and bank declaration document are required together for a bank change request. | For a bank change request, enter the bank name, account number, and account holder name. Include the bank declaration document. |
| lang/en/finance_controls.php | finance_controls.bank_snapshot | The approved bank details are missing or have changed. Finance must verify them again before batching. | The approved bank details are missing or changed. Finance must verify them again before creating the batch. |
| lang/en/finance.php | finance.refund_surface.overpayment_help | Overpayments are recorded as separate receivables and require a full refund with transfer proof. | The system records overpayments as separate receivables. A full refund with transfer proof is required. |
| lang/en/finance.php | finance.verify_ui.prereq_body | Section B can be saved once Section A is saved and all required checks pass. You can review or stage tax figures below right now. | Save Section A and ensure all required checks pass before saving Section B. You can review or prepare the tax figures below now. |
| lang/en/finance.php | finance.labels.tax_locked | Section B has been verified and locked. The tax base, PPN, and PPh deductions are final. | Section B is verified and locked. The tax base, PPN, and PPh deductions are final. |
| lang/en/ga.php | ga.entertainment.completeness_note | All columns must be filled across every event before the claim is submitted. | Complete all columns for every event before you submit the claim. |
| lang/en/ga.php | ga.dept_head.panel.no_action_needed | This Advance Payment has already been finalized and no further approval action is needed. | This Advance Payment is final. No further approval action is needed. |
| lang/en/ga.php | ga.ga_approval.modals.reject_reason_placeholder | State clearly why this is rejected or what must be corrected... | State the reason for rejection or specify what needs correction... |
| lang/en/ga.php | ga.form.confirm_immediate_text | The voucher is issued immediately and the claim goes to DRP Claim. Check the amount and destination account first. | Check the amount and destination account. The system issues a voucher when you submit. If GA approval is required, the claim waits for approval before entering DRP Claim. Otherwise it enters DRP Claim immediately. |
| lang/en/ga.php | ga.form.immediate_hint | For this type the voucher is issued as soon as you submit. Finance reviews it in DRP Claim. | The system issues a voucher when you submit. If GA approval is required, the claim waits for approval before entering DRP Claim. Otherwise it enters immediately. Finance reviews it in DRP Claim. |
| lang/en/ga.php | ga.form.advance_pending_hint | A numbered voucher is issued immediately in Pending Dept Head Approval status. It enters DRP Claim only after Department Head approval. | The system issues a numbered voucher in Pending Dept Head Approval status. The claim enters DRP Claim after the required approval. |
| lang/en/ga.php | ga.form.bank_snapshot | *Bank details are captured from the active Master Data Employee. Bank transfer fees for all DRP Claim transfers are Rp 0 under internal policy. | *The system records bank details from the active Master Data Employee. Bank transfer fees for all DRP Claim transfers are Rp 0 under internal policy. |
| lang/en/ga.php | ga.form.bank_security | *The authoritative destination account is taken automatically from Master Data Employee for security and audit. | *The system takes the official destination account from Master Data Employee for security and audit. |
| lang/en/ga.php | ga.form.support_formats | Allowed formats: PDF, JPG, PNG, Excel, Word (maximum 10 MB). Files are stored privately. | Upload PDF, JPG, PNG, Excel, or Word files (maximum 10 MB). The system stores files privately. |
| lang/en/ga.php | ga.notifications.ga_approved_voucher_body | Claim :number was approved by GA. Payment Voucher :voucher is now Final and queued for DRP Claim. | GA approved claim :number. Payment Voucher :voucher is now Final and queued for DRP Claim. |
| lang/en/ga.php | ga.notifications.settlement_ga_approved_body | The settlement for Advance Payment :number was approved by GA and continues to Finance. | GA approved the settlement for Advance Payment :number. The settlement continues to Finance. |
| lang/en/ga.php | ga.notifications.ga_rejected_body | Claim :number was rejected by GA and its voucher, if any, was voided: :reason | GA rejected claim :number and voided its voucher, if any. Reason: :reason |
| lang/en/ga.php | ga.notifications.dept_head_approved_body | Advance Payment :number was approved by Department Head (:approver). Payment Voucher :voucher is now Final and queued for DRP Claim. | Department Head (:approver) approved Advance Payment :number. Payment Voucher :voucher is now Final and queued for DRP Claim. |
| lang/en/ga.php | ga.notifications.dept_head_escalated_approved_body | Advance Payment :number was approved via Finance / Admin escalation (:approver). Payment Voucher :voucher is now Final and queued for DRP Claim. | Finance or Admin (:approver) approved Advance Payment :number via escalation. Payment Voucher :voucher is now Final and queued for DRP Claim. |
| lang/en/ga.php | ga.monitoring.description | Every Advance Payment and its settlement status in one list. Open advances past :days days since disbursement are marked. | View each Advance Payment and its settlement status. The system marks open advances more than :days days after disbursement. |
| lang/en/ga.php | ga.dept_head.banners.escalated_body | The payee is the Department Head of :department, so approval is routed to Finance / Admin. Finance can approve or reject this request directly without escalating to another Finance user. | The payee is the Department Head of :department. Finance or Admin receives the request for approval. Finance can decide directly without escalation to another Finance user. |
| lang/en/ga.php | ga.ga_approval.banners.pending_voucher_body | Payment Voucher :voucher was issued with Pending Approval status and is locked from DRP Claim until GA approves it. | Payment Voucher :voucher is in Pending Approval status. It cannot enter DRP Claim until GA approves it. |
| lang/en/ga.php | ga.dept_head.banners.pending_body | Payment Voucher :voucher has been issued with Pending Approval status and is locked from DRP Claim until approved. | Payment Voucher :voucher is in Pending Approval status. It cannot enter DRP Claim until approval. |
| lang/en/ga.php | ga.ga_approval.modals.reject_voucher | Claim :claim will be CANCELLED and Payment Voucher :voucher will be VOIDED. The employee must submit a new claim if corrections are needed. | The system will cancel claim :claim and void Payment Voucher :voucher. The employee must submit a new claim if corrections are needed. |
| lang/en/ga.php | ga.ga_approval.modals.reject_claim | Claim :claim will be CANCELLED. The employee must submit a new claim if corrections are needed. | The system will cancel claim :claim. The employee must submit a new claim if corrections are needed. |
| lang/en/ga.php | ga.dept_head.modals.reject_consequence | Claim :claim will be CANCELLED and Payment Voucher :voucher will be permanently VOIDED. The employee will need to submit a new request if corrections are needed. | The system will cancel claim :claim and permanently void Payment Voucher :voucher. The employee must submit a new request if corrections are needed. |
| lang/en/js.php | js.validation.required | This field is required. | Complete this field. |
| lang/en/js.php | js.chat.notes_required | Notes are required | Enter notes |
| lang/en/js.php | js.local_import.correct_help | :count spreadsheet rows have problems. Nothing from this import has been saved. Correct the file or its referenced master data, then check it again. | :count spreadsheet rows have problems. Nothing from this import has been saved. Correct the file or its referenced master data. Then check the file again. |
| lang/en/js.php | js.local_import.queued_help | The file has been received and is queued for review. You may close this window. | The file is in the review queue. You may close this window. |
| lang/en/js.php | js.local_import.stale_progress | Progress has not been updated recently. The last reported count is shown while the import status is still being checked. | Progress has not changed recently. The last reported count remains visible while the system checks the import status. |
| lang/en/js.php | js.local_import.previous_import_you | You already saved this file on :date. Registered documents are skipped when you save again. | You already saved this file on :date. The system skips registered documents when you save again. |
| lang/en/js.php | js.local_import.previous_import_other | Another user already saved this file on :date. Registered documents are skipped when you save again. | Another user already saved this file on :date. The system skips registered documents when you save again. |
| lang/en/local_invoice.php | local_invoice.validation.tax_number_duplicate | Tax Invoice number :number has already been used on your invoices. | Tax Invoice number :number is already in use on your invoices. |
| lang/en/local_invoice.php | local_invoice.validation.invoice_duplicate | This invoice number has already been submitted. | You already submitted this invoice number. |
| lang/en/local_invoice.php | local_invoice.validation.cashier_required | Cashier physical receipt is required before Ready to Pay. | The cashier must record physical receipt before Ready to Pay. |
| lang/en/local_invoice.php | local_invoice.documents.upload_rules | Files are stored privately. PDF only, up to 5 MiB per file. Invoice, Tax Invoice and PO: one file each. GR, delivery notes and supporting documents: up to five files per category. | The system stores files privately. Upload PDF files only (up to 5 MiB per file). Invoice, Tax Invoice and PO: one file each. GR, delivery notes and supporting documents: up to five files per category. |
| lang/en/local_procurement.php | local_procurement.vendor_ui.required_note | Fields marked * are required. | Complete all fields marked with *. |
| lang/en/local_procurement.php | local_procurement.validation.po_required | PO Number is required. | Enter the PO number. |
| lang/en/local_procurement.php | local_procurement.validation.gr_required | GR Number is required. | Enter the GR number. |
| lang/en/local_procurement.php | local_procurement.import.field_required | This field is required. | Complete this field. |
| lang/en/local_procurement.php | local_procurement.import.errors_help | The import cannot be confirmed until all errors below are corrected in the spreadsheet: | Correct all these errors in the spreadsheet before you confirm the import. |
| lang/en/local_procurement.php | local_procurement.gr_documents.po_cancelled | The purchase order for GR :number is cancelled, so documents cannot be uploaded. | The purchase order for GR :number is cancelled. You cannot upload documents. |
| lang/en/local_procurement.php | local_procurement.reference.internal_required | Internal PO reference is required. | Select an internal PO reference. |
| lang/en/local_procurement.php | local_procurement.reference.manual_required | Manual PO number is required. | Enter the manual PO number. |
| lang/en/local_procurement.php | local_procurement.reference.manual_gr_required | Manual Goods Receipt (GR) reference is required. | Enter the manual Goods Receipt (GR) reference. |
| lang/en/local_procurement.php | local_procurement.vendor_ui.profile_change_help | Edit only the fields that need updating. Fields that differ from the current details are marked Changed. | Edit only the fields that need changes. The system marks fields that differ from current details as Changed. |
| lang/en/local_procurement.php | local_procurement.vendor_ui.bank_change_help | Request a new payment bank account. The current account stays in use until the request is approved. | Request a new payment bank account. The current account stays in use until approval of the request. |
| lang/en/local_procurement.php | local_procurement.formats.legacy_encoding | CSV was decoded as Windows-1252. Check supplier names and descriptions in the preview before confirming. | The system decoded the CSV as Windows-1252. Check supplier names and descriptions in the preview before you confirm. |
| lang/en/maintenance.php | maintenance.detail.completed_notice | This maintenance is completed. It cannot be reactivated, so create a new record instead. | This maintenance is complete. You cannot reactivate it. Create a new record. |
| lang/en/materials.php | materials.copy.at_least_one_material_is_required_before_submitting | At least one material is required before submitting. | Add at least one material before you submit. |
| lang/en/materials.php | materials.copy.this_dimension_is_required_before_submitting | This dimension is required before submitting. | Enter this dimension before you submit. |
| lang/en/materials.php | materials.copy.shape_is_required_before_submitting | Shape is required before submitting. | Select a shape before you submit. |
| lang/en/materials.php | materials.reference_prices.historical_import.confirm_conflicts_detected | Import cannot be confirmed because validation conflicts were detected. | Validation conflicts prevent import confirmation. |
| lang/en/materials.php | materials.reference_prices.snapshot.not_captured | Reference snapshot not captured — PO finalized before Reference Price was available. | No reference snapshot. The PO was finalized before Reference Price was available. |
| lang/en/negotiation_flow.php | negotiation_flow.errors.approval_reason_required | A reason is required. | Enter a reason. |
| lang/en/negotiation_workspace.php | negotiation_workspace.locks.PR_CANCELLED | You cannot edit this negotiation because the purchase requisition was cancelled. | Commercial changes are locked because the purchase requisition was cancelled. |
| lang/en/negotiation_workspace.php | negotiation_workspace.locks.PO_ISSUED | You cannot edit this negotiation because a purchase order has already been issued. | Commercial changes are locked because a purchase order has already been issued. |
| lang/en/negotiation_workspace.php | negotiation_workspace.locks.EXPIRED | The offer validity period or response deadline ended. Review actions before you continue. | The offer validity period or response deadline expired. Review the available actions before you continue. |
| lang/en/negotiation_workspace.php | negotiation_workspace.locks.RESOLVED | This conversation has been resolved and closed. | This conversation is resolved and closed. |
| lang/en/negotiation_workspace.php | negotiation_workspace.states.error_body | Check your network connection and retry synchronization. | Check your network connection. Then retry synchronization. |
| lang/en/notifications.php | notifications.conversation.note_required | Notes are required for this action. | Enter notes for this action. |
| lang/en/notifications.php | notifications.conversation.completed_pr | The PR is completed. A quotation revision cannot be requested. | The PR is complete. You cannot request a quotation revision. |
| lang/en/notifications.php | notifications.conversation.all_unavailable | This quotation cannot be accepted because all items are marked as not available by the supplier. | You cannot accept this quotation because the supplier marked all items as not available. |
| lang/en/notifications.php | notifications.conversation.expired | This quotation has expired. Ask the supplier to submit a revision before accepting it. | This quotation expired. Ask the supplier to submit a revision before you accept it. |
| lang/en/payment_voucher.php | payment_voucher.labels.voided_banner | This voucher has been voided and cannot be treated as an active payment instruction. | This voucher is void. It is no longer valid as a payment instruction. |
| lang/en/payment_voucher.php | payment_voucher.validation.bank_required | Bank name, account number, and account holder are required for Bank Transfer. | Enter the bank name, account number, and account holder for Bank Transfer. |
| lang/en/payment_voucher.php | payment_voucher.labels.pending_approval_escalated_banner | This voucher is routed to Finance / Admin approval because the payee is the Department Head of their department. Finance can approve or reject it directly without escalating to another Finance user. | The payee is the Department Head of their department. Finance or Admin receives the voucher for approval. Finance can decide directly without escalation to another Finance user. |
| lang/en/profile.php | profile.email_help | Use this email to sign in. It is fixed when the account is created and cannot be changed, including by an administrator. | Use this email to sign in. The email address is fixed when the account is created. Even an administrator cannot change it. |
| lang/en/procurement.php | procurement.ordered_quantity.selection_required | Order quantity selection is required. PO generation for this line is temporarily unavailable because the offered quantity differs from the requested quantity. | Select the order quantity. PO generation for this line is temporarily unavailable because the offered quantity differs from the requested quantity. |
| lang/en/procurement.php | procurement.totals.server_calculated_hint | Totals are calculated by the server without saving and verified again when you save. | The server calculates totals without saving. It verifies the totals again when you save. |
| lang/en/purchasing.php | purchasing.copy.at_least_1_material_row_is_required_before_saving_or_submitting | At least 1 material row is required before saving or submitting. | Add at least 1 material row before you save or submit. |
| lang/en/purchasing.php | purchasing.copy.a_progress_note_or_reason_is_required_when_moving_material_progress_backward | A progress note or reason is required when moving material progress backward. | Enter a progress note or reason when moving material progress backward. |
| lang/en/purchasing.php | purchasing.copy.the_pr_is_completed_a_quotation_revision_cannot_be_requested | The PR is completed. A quotation revision cannot be requested. | The PR is complete. You cannot request a quotation revision. |
| lang/en/purchasing.php | purchasing.copy.the_price_per_kg_field_is_required_for_a_legacy_available_row | The price per kg field is required for a legacy Available row. | Enter the price per kg for a legacy Available row. |
| lang/en/purchasing.php | purchasing.copy.the_price_per_kg_field_is_required_for_an_available_row | The price per kg field is required for an Available row. | Enter the price per kg for an Available row. |
| lang/en/purchasing.php | purchasing.copy.this_quotation_cannot_be_accepted_because_all_items_are_marked_as_not_available_by_the_supplier | This quotation cannot be accepted because all items are marked as not available by the supplier. | You cannot accept this quotation because the supplier marked all items as not available. |
| lang/en/purchasing.php | purchasing.copy.rejection_notes_are_required | Rejection notes are required. | Enter rejection notes. |
| lang/en/purchasing.php | purchasing.copy.revision_notes_are_required | Revision notes are required. | Enter revision notes. |
| lang/en/purchasing.php | purchasing.po_ack.notes_required_hint | A reason is required when proposing a revised delivery date. | Enter a reason when proposing a revised delivery date. |
| lang/en/purchasing.php | purchasing.copy.rejected_revision_required | Rejected — Revision Required | Rejected (Revision Required) |
| lang/en/qc.php | qc.copy.a_shipment_is_required_for_inspection_because_this_purchase_order_has_shipment_items | A shipment is required for inspection because this Purchase Order has shipment items. | Select a shipment for inspection because this Purchase Order has shipment items. |
| lang/en/qc.php | qc.copy.this_po_has_already_been_inspected | This PO has already been inspected. | QC already inspected this PO. |
| lang/en/qc.php | qc.feedback.already_inspected | This shipment for PO :po has already been inspected. | QC already inspected this shipment for PO :po. |
| lang/en/qc.php | qc.dashboard.nothing_waiting_detail | An order appears here when its shipment has arrived and stays until it is inspected. | An order appears here when its shipment arrives. It stays here until inspection is complete. |
| lang/en/smart_panel.php | smart_panel.empty_chain | No linked documents were found in this workflow chain yet. | No linked documents in this workflow chain yet. |
| lang/en/supplier.php | supplier.copy.a_note_reason_is_required_because_progress_is_moving_backward | A note / reason is required because progress is moving backward. | Enter a note or reason because progress is moving backward. |
| lang/en/supplier.php | supplier.copy.currency_is_required | Currency is required. | Select a currency. |
| lang/en/supplier.php | supplier.copy.offer_kg_unit_is_required_for_an_available_item_when_submitting_the_final_quotation | Offer KG/Unit is required for an available item when submitting the final quotation. | Enter Offer KG/Unit for an available item before submitting the final quotation. |
| lang/en/supplier.php | supplier.copy.the_offered_quantity_is_required_for_an_available_item_when_submitting_the_final_quotation | The offered quantity is required for an available item when submitting the final quotation. | Enter the offered quantity for an available item before submitting the final quotation. |
| lang/en/supplier.php | supplier.copy.the_price_per_kg_field_is_required | The price per kg field is required. | Enter the price per kg. |
| lang/en/supplier.php | supplier.copy.the_price_per_kg_field_is_required_for_an_available_item_when_submitting_the_final_quotation | The price per kg field is required for an available item when submitting the final quotation. | Enter the price per kg for an available item before submitting the final quotation. |
| lang/en/supplier.php | supplier.copy.offer_kg_unit_is_required_and_must_be_greater_than_zero_for_a_final_available_offer | Offer KG / Unit is required and must be greater than zero for a final available offer. | Enter an Offer KG / Unit greater than zero for a final available offer. |
| lang/en/supplier.php | supplier.copy.offer_qty_is_required_for_an_available_item | Offer Qty is required for an available item. | Enter Offer Qty for an available item. |
| lang/en/supplier.php | supplier.copy.backward_bulk_progress_notice | A note/reason is required because at least one selected item is moving backward. | Enter a note or reason because at least one selected item is moving backward. |
| lang/en/supplier.php | supplier.copy.payment_terms_are_required | Payment terms are required. | Enter payment terms. |
| lang/en/supplier.php | supplier.copy.quotation_validity_is_required_when_submitting_the_final_quotation | Quotation validity is required when submitting the final quotation. | Enter the quotation validity before submitting the final quotation. |
| lang/en/supplier.php | supplier.copy.imported_values_are_mapped_by_pr_item_id_and_are_not_committed_to_database_until_saved | Imported values are mapped by PR Item ID and are not committed to database until saved. | The system maps imported values by PR Item ID. The database stores the values only after you save. |
| lang/en/supplier.php | supplier.copy.only_fills_offer_fields_that_are_still_empty_existing_values_entered_in_the_form_are_preserved | Only fills offer fields that are still empty. Existing values entered in the form are preserved. | Fills empty offer fields only. Existing form values remain unchanged. |
| lang/en/supplier_audit.php | supplier_audit.errors.replace_reason_required | A reason is required to replace the published result. | Enter a reason to replace the published result. |
| lang/en/supplier_audit.php | supplier_audit.create.description | One audit is created for each selected supplier. Suppliers that still have an active audit are skipped. | The system creates one audit for each selected supplier. It skips suppliers with an active audit. |
| lang/en/supplier_audit.php | supplier_audit.create.due_date_help | Optional. After the deadline, the supplier cannot submit new invoices until the audit is submitted. | Optional. After the deadline, the supplier cannot submit new invoices until it submits the audit. |
| lang/en/supplier_audit.php | supplier_audit.deadline.change_help | Leave empty to remove the deadline. A supplier past the deadline cannot submit new invoices until the audit is submitted. | Leave empty to remove the deadline. A supplier past the deadline cannot submit new invoices until it submits the audit. |
| lang/en/supplier_audit.php | supplier_audit.scale.intro | Choose one score from 0 to 4 for each criterion, or N/A when the criterion does not apply. N/A is excluded from the maximum score. | Choose one score from 0 to 4 for each criterion. Select N/A if the criterion does not apply. The system excludes N/A from the maximum score. |
| lang/en/supplier_audit.php | supplier_audit.form.submit_summary | Yes :yes · No :no. After submitting, the form is locked until Purchasing requests a revision. | Yes :yes · No :no. After submission, you cannot edit the form until Purchasing requests a revision. |
| lang/en/supplier_audit.php | supplier_audit.form.submit_summary_scale | Scored :scored · N/A :na. After submitting, the form is locked until Purchasing requests a revision. | Scored :scored · N/A :na. After submission, you cannot edit the form until Purchasing requests a revision. |
| lang/en/supplier_contact.php | supplier_contact.validation.phone_format | Use digits with an optional leading +. Spaces, dots, dashes, and brackets are allowed. | Use digits with an optional leading +. You may use spaces, dots, dashes, and brackets. |
| lang/en/supplier_requests.php | supplier_requests.availability.pr_cancelled_banner | This Purchase Requisition was cancelled by Purchasing while your form was open. Submission and draft saving have been disabled. | Purchasing cancelled this Purchase Requisition while your form was open. You cannot submit or save a draft. |
| lang/en/supplier_requests.php | supplier_requests.availability.invitation_cancelled_banner | This Purchase Requisition is now cancelled for your account and is no longer accepting quotations. Submission and draft saving have been disabled. | This Purchase Requisition is now cancelled for your account. You cannot submit quotations or save a draft. |
| lang/en/navigation.php | navigation.workspace_shell.pinned_close_protected | Pinned session is protected. Unpin it first to close. | Unpin this session before you close it. |
| lang/en/purchasing.php | purchasing.js.export_form_invalid | Requisition entries are invalid. A blank template was downloaded. | Requisition entries are invalid. You downloaded a blank template. |
| lang/en/purchasing.php | purchasing.js.export_form_failed | Could not include form entries. A blank template was downloaded. | The system could not include form entries. You downloaded a blank template. |
| lang/en/supplier.php | supplier.js.export_form_invalid | Quotation entries are invalid. A blank template was downloaded. | Quotation entries are invalid. You downloaded a blank template. |
| lang/en/supplier.php | supplier.js.export_form_failed | Could not include form entries. A blank template was downloaded. | The system could not include form entries. You downloaded a blank template. |
| lang/id/ga.php | ga.form.confirm_immediate_text | Voucher langsung terbit dan klaim masuk DRP Claim. Periksa nominal dan rekening tujuan lebih dulu. | Periksa nominal dan rekening tujuan. Sistem menerbitkan voucher saat Anda mengajukan klaim. Jika persetujuan GA diperlukan, klaim menunggu persetujuan sebelum masuk DRP Claim. Jika tidak, klaim langsung masuk DRP Claim. |
| lang/id/ga.php | ga.form.immediate_hint | Untuk tipe ini voucher terbit begitu diajukan. Finance memeriksanya di DRP Claim. | Sistem menerbitkan voucher saat Anda mengajukan klaim. Jika persetujuan GA diperlukan, klaim menunggu persetujuan sebelum masuk DRP Claim. Jika tidak, klaim langsung masuk DRP Claim. Finance memeriksanya di DRP Claim. |
| lang/id/ga.php | ga.form.advance_pending_hint | Nomor voucher langsung terbit berstatus Menunggu Persetujuan Dept Head. Klaim baru masuk DRP Claim setelah disetujui Dept Head. | Sistem menerbitkan voucher bernomor dengan status Menunggu Persetujuan Dept Head. Klaim masuk DRP Claim setelah persetujuan yang diperlukan. |
| resources/js/negotiation/composer.js |  | You have read-only access to this conversation. | You can only read this conversation. |
| resources/js/negotiation/dialogs.js |  | Action was rejected by the server. | The server rejected the action. |
| resources/js/negotiation/workspace.js |  | Your session has expired. Please sign in again. | Your session expired. Sign in again. |
| resources/js/smart-panel.js |  | No linked documents were found in this workflow chain yet. | No linked documents in this workflow chain yet. |
| resources/js/workspace-shell.js |  | Pinned session is protected. Unpin it first to close. | Unpin this session before you close it. |
| resources/js/pr-form-export.js |  | Requisition entries are invalid. A blank template was downloaded without your entered data. | Requisition entries are invalid. You downloaded a blank template. |
| resources/js/pr-form-export.js |  | Could not include your current form entries. A blank template was downloaded instead. | The system could not include form entries. You downloaded a blank template. |
| public/assets/js/adasi-alert.js |  | This field is required. | Complete this field. |
| lang/en/ga.php | ga.form.confirm_advance_title | Submit Advance Payment and issue pending voucher? | Submit Advance Payment and issue the voucher? |
| lang/en/ga.php | ga.form.confirm_advance_text | The voucher will be issued with Pending Department Head Approval status and locked from DRP Claim until approved. Check the amount and destination account first. | Check the amount and destination account. The system issues a voucher when you submit. If Department Head approval is required, the voucher remains pending until the required approval. Otherwise the claim enters DRP Claim immediately. |
| lang/en/ga.php | ga.form.submit_advance | Submit & issue pending voucher | Submit & issue voucher |
| lang/id/ga.php | ga.form.confirm_advance_title | Ajukan Advance Payment dan terbitkan voucher pending? | Ajukan Advance Payment dan terbitkan voucher? |
| lang/id/ga.php | ga.form.confirm_advance_text | Voucher akan terbit dengan status Menunggu Persetujuan Dept Head dan dikunci dari DRP Claim hingga disetujui. Periksa nominal dan rekening tujuan lebih dulu. | Periksa nominal dan rekening tujuan. Sistem menerbitkan voucher saat pengajuan. Jika persetujuan Dept Head diperlukan, voucher menunggu persetujuan sebelum klaim masuk DRP Claim. Jika tidak, klaim langsung masuk DRP Claim. |
| lang/id/ga.php | ga.form.submit_advance | Ajukan & terbitkan voucher (Menunggu Dept Head) | Ajukan & terbitkan voucher |
| lang/en/registration.php | registration.js.help1 | Complete access credentials and your legal company profile to begin onboarding. | Complete your account details and legal company profile to start registration. |
| lang/en/registration.php | registration.guide_credentials | Credentials & Profile Guide | Account & Company Profile Guide |
| lang/en/registration.php | registration.step1_help | Login credentials, legal identity & contacts | Account details, legal identity & contacts |
| lang/en/registration.php | registration.credentials_help | This email and password will be your official access identity for the ADASI supplier portal. | Use this email and password to sign in to the ADASI Supplier Portal. |
| lang/en/registration.php | registration.legal_help | Legal identity information matching the company deed and active business licenses. | Enter legal details that match the company deed and active business licenses. |
| lang/en/registration.php | registration.guide_email | Your registered email becomes the official username after approval. Ensure the company name exactly matches the legal deed or latest NIB. | Your registered email becomes your username after approval. Enter the company name exactly as it appears on the legal deed or latest NIB. |
| lang/en/registration.php | registration.company_phone | Company / Office Telephone Number | Company Phone Number |
| lang/en/registration.php | registration.legal.other | Other (Custom Title) | Other Legal Form |
| lang/id/registration.php | registration.guide_credentials | Panduan Kredensial & Profil | Panduan Akun & Profil Perusahaan |
| lang/id/registration.php | registration.step1_help | Kredensial login, legalitas entitas & kontak | Data akun, legalitas perusahaan & kontak |
| lang/id/registration.php | registration.credentials | 1. Kredensial Akun Portal (Login) | 1. Data Akun Portal |
| lang/id/registration.php | registration.credentials_help | Email dan kata sandi ini akan menjadi identitas akses resmi Anda ke Supplier Portal ADASI. | Gunakan email dan kata sandi ini untuk masuk ke Supplier Portal ADASI. |
| lang/id/registration.php | registration.legal_help | Informasi legalitas entitas sesuai Akta Pendirian Perusahaan dan perizinan berusaha aktif. | Isi data legalitas sesuai akta pendirian perusahaan dan izin usaha yang masih berlaku. |
| lang/id/registration.php | registration.guide_email | Email terdaftar menjadi username resmi setelah disetujui. Pastikan nama perusahaan sesuai persis dengan akta atau NIB terbaru. | Email terdaftar menjadi nama pengguna setelah pendaftaran disetujui. Isi nama perusahaan sesuai akta atau NIB terbaru. |
| lang/id/registration.php | registration.company_phone | Nomor Telepon Kantor / Perusahaan | Nomor Telepon Perusahaan |
| lang/id/registration.php | registration.legal.other | Jabatan Lainnya... | Bentuk Badan Hukum Lainnya |
| lang/en/navigation.php | navigation.brand_heading | Growing together with trusted partners. | Manage supplier transactions. |
| lang/en/navigation.php | navigation.brand_description | The official portal for building transparent, lasting partnerships with our suppliers. | The official ADASI portal for quotations, purchase orders, shipments, invoices and supplier information. |
| lang/id/navigation.php | navigation.brand_heading | Tumbuh bersama mitra terpercaya. | Kelola transaksi supplier. |
| lang/id/navigation.php | navigation.brand_description | Portal resmi untuk menjalin kerja sama yang transparan dan berkelanjutan dengan para supplier. | Portal resmi ADASI untuk penawaran, PO, pengiriman, invoice, dan informasi supplier. |

## Batas verifikasi

Audit menerapkan aturan struktural dan prinsip kosakata sederhana dari skill. Kamus resmi ASD-STE100 tidak tersedia sehingga kesesuaian setiap kata terhadap kamus resmi belum diverifikasi. Pengujian browser mencakup halaman publik registrasi dan login. Pemeriksaan lintas seluruh role, PDF/print, serta staging dan produksi belum dilakukan.

## Verifikasi akhir

- 21 tes PHP terjemahan lulus (172.558 assertions).
- 174 tes JavaScript terarah lulus, termasuk regresi locale-switcher.
- Build Vite, kompilasi Blade, Pint, sintaks PHP, dan git diff --check lulus.
- Tes JavaScript workspace-shell yang lebih luas menemukan dua assertion CSS yang juga gagal ketika dievaluasi terhadap CSS asli HEAD. CSS tersebut tidak diubah dalam audit ini.
- Pengujian fitur awal menghasilkan 55 lulus dan empat gagal. Dua assertion istilah Vendor Profile sudah diselaraskan dengan Supplier Profile. Dua kegagalan lain berkaitan dengan enum status lama dan assertion lebar CSS registrasi. Kedua sumber tersebut sudah ada pada HEAD sebelum audit ulang.
- Dalam browser, opsi badan hukum, nama aksesibilitas tombol kata sandi, dan pesan validasi yang sudah tampil berubah ketika locale diganti tanpa reload. Konsol tidak menampilkan error atau warning pada pemeriksaan itu.
- Pengujian fitur akhir terarah lulus 7 tes (79 assertions) yang mencakup persetujuan GA, UPD, impor quotation, locale registrasi dan navigasi Supplier. Pemeriksaan keamanan database pengujian juga lulus sebelum tes tersebut.
- Kompilasi Blade terakhir dan pembaruan graphify selesai.

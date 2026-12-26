# English portal copy audit: ASD-STE100

Audit date: 23 December 2026.

## Cakupan audit

Auditor menggunakan skill ASD-STE100 v0.4.1 dan antislop-copywriting. Kamus bahasa Inggris dibaca langsung dari PHP. Setiap nilai diperiksa dengan linter bawaan skill dan tambahan pemeriksaan istilah, urutan instruksi, serta pola copy. Pemindai literal proyek juga dijalankan pada sumber Blade, JavaScript dan PHP.

| Hasil | Jumlah |
|---|---:|
| Entri kamus Inggris | 12,920 |
| Berkas kamus Inggris | 51 |
| Entri dengan sinyal otomatis | 732 |
| No automated finding | 12,166 |
| Requires context review | 606 |
| Proposed rewrite | 125 |
| Context or contract review | 23 |
| Kandidat literal sumber perlu peninjauan | 15,009 |
| Kandidat literal yang tampak seperti prosa | 1,244 |
| Kandidat prosa dengan sinyal STE | 35 |

Jumlah temuan aturan dapat melebihi jumlah entri karena satu teks dapat memicu beberapa aturan. Sinyal linter perlu dinilai berdasarkan konteks, khususnya untuk status transaksi, nama dokumen, format plural dan istilah teknis. Kamus resmi ASD tidak tersedia pada skill, sehingga kepatuhan kosakata resmi belum diverifikasi.

## Sinyal menurut aturan

| Aturan | Jumlah kemunculan |
|---|---:|
| passive-voice | 638 |
| present-perfect | 168 |
| antislop-em-dash | 43 |
| synonym-rotation | 7 |
| instruction-sequence | 7 |
| long-sentence | 5 |
| semicolon | 4 |
| marketing-adjective | 1 |
| antislop-copy | 1 |
| nominalization | 1 |

## Usulan perbaikan dan catatan kontrak

| Lokasi | Teks asli | Usulan atau catatan | Alasan |
|---|---|---|---|
| lang/en/admin.php / copy.keep_the_title_specific_and_the_body_operationally_useful | Keep the title specific and the body operationally useful. | Use a specific title. Include information that users need to do their work. | Replace abstract phrasing with direct instructions. |
| lang/en/admin.php / copy.two_factor_authentication_has_been_reset_for_this_user | Two-factor authentication has been reset for this user. | Two-factor authentication is reset for this user. | Describe the current state. |
| lang/en/annual_rates.php / conflict | These annual rates have changed. Reload the year, review the latest values, and save again. | These annual rates changed. Reload the year. Review the latest values. Save again. | Use simple past and separate ordered steps. |
| lang/en/auth.php / feedback.stale_challenge | This sign-in challenge is no longer available. | This sign-in verification request is no longer valid. | Use a specific term for the expired challenge. |
| lang/en/auth.php / confirmation.incorrect | The entered password is incorrect. | The password is incorrect. | Remove redundant modifier. |
| lang/en/auth.php / confirmation.required | Password confirmation required. | Confirm your password. | Use a direct instruction. |
| lang/en/auth.php / registration_session.expired | Your registration session has expired or been revoked. Please verify your reference and access key. | Your registration session expired or was revoked. Verify your reference and access key. | Use simple past while preserving both possible causes. |
| lang/en/auth.php / password | The provided password is incorrect. | The password is incorrect. | Remove redundant modifier. |
| lang/en/auth.php / password_assistance.description | For security reasons, password reset requests are handled manually by our internal team. Please contact the support team using your registered company email address. | For security, our internal team handles password reset requests manually. Contact the support team with your registered company email address. | Name the actor and use a direct instruction. |
| lang/en/auth.php / feedback.verification_sent | A new verification link has been sent to your email address. | We sent a new verification link to your email address. | Use active voice. |
| lang/en/documents.php / po.notes.signed_copy | Please attach a signed and stamped copy of Purchase Order upon submitting invoice or tax invoice to ensure seamless payment processing. | Attach a signed and stamped copy of the Purchase Order when you submit an invoice or tax invoice. | Preserve the document requirement and remove the unsupported processing-quality claim. |
| lang/en/exports.php / advanced.csv_delimiter_semicolon | Semicolon (;) (Excel Indonesia) | Tinjau konteks sebelum perubahan. | The semicolon is a literal delimiter option and part of the export contract. |
| lang/en/finance.php / drp_ui.bank_details | Account: :bank — :account (:holder) | Tinjau konteks sebelum perubahan. | Pinned exact display format in TranslationContentTest. The dash separates data fields. |
| lang/en/finance.php / drp_ui.transfer_details | Transfer Reference: :reference — Date: :date | Tinjau konteks sebelum perubahan. | Data-field separator. Check print and layout contracts before altering punctuation. |
| lang/en/finance.php / drp_ui.adjustment_help | Adjust the transfer amount when the actual supplier transfer differs from the invoice voucher. Overpayments are recorded automatically for refund. | Adjust the transfer amount if the actual supplier transfer differs from the invoice voucher. The system automatically records overpayments for refund. | Use active voice and preserve the condition. |
| lang/en/finance.php / drp_ui.overpayment_notice | Excess funds are recorded as an OPEN supplier overpayment receivable. The supplier receives refund instructions for the official ADASI account. | The system records excess funds as an OPEN supplier overpayment receivable. The supplier receives refund instructions for the official ADASI account. | Name the actor and retain the status. |
| lang/en/finance.php / drp_ui.description | Type: :type — Created: :date by :name | Tinjau konteks sebelum perubahan. | Data-field separator. |
| lang/en/finance.php / drp_ui.confirm_payment_help | After confirmation, payments are recorded for the active invoices / claims in this batch. Any underpayment remains open for correction on the same invoice settlement. | After confirmation, the system records payments for the active invoices or claims in this batch. Any underpayment remains open for correction on the same invoice settlement. | Use active voice and preserve correction scope. |
| lang/en/finance.php / invoice_ui.locked_details | Verified by :name on :date. All physical document and reference checks are read-only. | Tinjau konteks sebelum perubahan. | Verification and document checks may refer to different operations. Confirm domain meaning before unifying synonyms. |
| lang/en/finance.php / invoice_ui.reference | Submission: :number — Supplier: :supplier | Tinjau konteks sebelum perubahan. | Data-field separator. |
| lang/en/finance.php / execution_validation.date | Transfer date is required. | Enter the transfer date. | Use an imperative. |
| lang/en/finance.php / validation.voucher_date | Voucher date is required. | Enter the voucher date. | Use an imperative. |
| lang/en/finance.php / validation.short_reason | A short transfer reason is required. | Enter the reason for the short transfer. | Name the required reason. |
| lang/en/finance.php / validation.correction_reason | Correction reason is required. | Enter the correction reason. | Use an imperative. |
| lang/en/finance.php / validation.transfer_reference | Transfer reference is required and may not exceed 100 characters. | Enter the transfer reference. Use no more than 100 characters. | Separate requirement and limit. |
| lang/en/finance.php / labels.physical_received_help | Record the receipt of physical invoice documents by the cashier / Finance. The due date is calculated automatically at this point. | Record the receipt of physical invoice documents by the cashier or Finance. The system calculates the due date automatically at this point. | Name the actor and preserve the timing. |
| lang/en/finance.php / verify_ui.tax_preview_note | Live estimate; server computes final exact precision on Save Section B. | Live estimate. The server calculates the final exact amount when you select Save Section B. | Separate estimate and authoritative calculation. |
| lang/en/ga.php / detail.description | Employee: :name (:department) — Type: :type | Tinjau konteks sebelum perubahan. | Data-field separator. |
| lang/en/ga.php / detail.basic_hint | Confirm the initial physical document checks before Finance verification. | Tinjau konteks sebelum perubahan. | Initial checks and Finance verification refer to distinct stages. |
| lang/en/ga.php / receipt.company_title | PT Astra Daido Steel Indonesia — General Affairs | Tinjau konteks sebelum perubahan. | Company/document heading, review fixed print format. |
| lang/en/ga.php / advance.dept_head_escalation_notice | Because the payee is the Department Head of :department, approval routes to Finance / Admin (Finance can approve or reject directly without escalating to another Finance user). | The payee is the Department Head of :department. The request goes to Finance or Admin for approval. Finance can approve or reject it directly without escalation to another Finance user. | Split the reason, approval route and exception. |
| lang/en/ga.php / dept_head.banners.maker_checker_notice | You submitted this escalated request, so another Finance or Admin user must perform the decision (maker-checker control). | You submitted this escalated request. Another Finance or Admin user must make the decision under the maker-checker control. | Use a direct verb and preserve separation of duties. |
| lang/en/js.php / local_import.errors_summary_item | :label · :column — :errors errors in :rows rows | Tinjau konteks sebelum perubahan. | Compact data separator. |
| lang/en/js.php / local_import.ready_help | Check the reviewed data, then select Save. Nothing has been saved yet. | Check the reviewed data. Then select Save. Nothing has been saved yet. | Separate steps and retain the unsaved state. |
| lang/en/js.php / local_import.recovery_saving | Saving — cannot be cancelled | Saving. You cannot cancel now. | Use separate state and restriction. |
| lang/en/local_invoice.php / history.refund_settled | Overpayment refund of Rp :amount was completed by Finance ADASI. | ADASI Finance completed the overpayment refund of Rp :amount. | Use active voice. |
| lang/en/local_invoice.php / history.refund_settled_with_notes | Overpayment refund of Rp :amount was completed by Finance ADASI. Notes: :notes. | ADASI Finance completed the overpayment refund of Rp :amount. Notes: :notes. | Use active voice. |
| lang/en/local_invoice.php / refund_contact.body | Dear ADASI Finance & Accounting Team,<br><br>We would like to confirm the refund of an overpayment on our invoice.<br><br>INVOICE & PAYMENT DETAILS<br>Supplier: :company<br>Invoice: :invoice<br>Submission: :submission<br>Purchase Order: :po<br>Net Invoice Amount: Rp :expected<br>Total Transferred by ADASI: Rp :actual<br>Overpayment: Rp :overpayment<br><br>REFUND DETAILS<br>ADASI Destination Account: :bank - :account (:holder)<br>Sender Bank:<br>Sender Account Number:<br>Sender Account Holder:<br>Transfer Date:<br>Refund Amount: Rp :overpayment<br><br>Please find the transfer proof attached for verification. Kindly review and confirm receipt of the refund.<br><br>Thank you for your assistance.<br><br>Sincerely,<br>:company | Tinjau konteks sebelum perubahan. | Email template with separate field lines. The linter combined field labels as a sentence. Preserve all template fields. |
| lang/en/local_invoice.php / detail.refund_settled_help | The overpayment refund for this invoice has been settled and verified by ADASI Finance. | ADASI Finance verified and settled the overpayment refund for this invoice. | Name the actor. |
| lang/en/local_invoice.php / validation.tax_number_required | Tax Invoice number is required for PKP suppliers. | Enter the Tax Invoice number for PKP suppliers. | Preserve conditional requirement. |
| lang/en/local_invoice.php / validation.invoice_number_required | Invoice number is required. | Enter the invoice number. | Use an imperative. |
| lang/en/local_invoice.php / validation.invoice_date_required | Invoice date is required. | Enter the invoice date. | Use an imperative. |
| lang/en/local_invoice.php / validation.dpp_required | Invoice DPP amount is required. | Enter the invoice DPP amount. | Use an imperative. |
| lang/en/local_invoice.php / validation.check_notes | Notes are mandatory when [:check] is marked NOT OK. | Enter notes when [:check] is marked NOT OK. | Use a direct instruction and retain the condition. |
| lang/en/local_invoice.php / form.delivery_rule | Physical documents are accepted only on Wednesdays at the PT ADASI cashier counter. | Deliver physical documents to the PT ADASI cashier counter on Wednesdays only. | Use a direct instruction and preserve day restriction. |
| lang/en/local_invoice.php / receipt.company_title | PT Astra Daido Steel Indonesia — Supplier Portal | Tinjau konteks sebelum perubahan. | Company/document heading, review fixed print format. |
| lang/en/local_procurement.php / vendor_ui.bank_document_missing | No bank declaration letter yet. Upload it in the Legal Documents tab, then select it here. | No bank declaration letter is available. Upload it in the Legal Documents tab. Then select it here. | Separate ordered instructions. |
| lang/en/local_procurement.php / change_details.missing | — No Data Yet — | Tinjau konteks sebelum perubahan. | Decorative empty-state separator. Review render before changing. |
| lang/en/local_procurement.php / registration.approved_bank_pending | The supplier was approved, but the bank account stayed pending: it was not confirmed, or no matching bank declaration (SKNR) backs it. Verify it through Master Data Supplier before any payment. | The supplier is approved. The bank account remains pending because it lacks confirmation or a matching bank declaration (SKNR). Verify the account in Master Data Supplier before any payment. | Clarify account status and retain alternative prerequisites. |
| lang/en/local_procurement.php / gr_documents.formats | Upload one PDF whose name matches the GR number (for example GR-2026-001.pdf), or a ZIP archive of GR PDFs (maximum 20 MB, with each PDF at most 5 MB). | Upload one PDF with a name that matches the GR number (for example GR-2026-001.pdf). Or upload a ZIP archive of GR PDFs. The archive limit is 20 MB. Each PDF must be at most 5 MB. | Separate options and limits. |
| lang/en/local_procurement.php / formats.legacy_encoding | CSV was decoded as Windows-1252. Check supplier names and descriptions in the preview before confirming. | Tinjau konteks sebelum perubahan. | Checking preview and confirming save are different actions. |
| lang/en/local_procurement.php / mmt.row_hint | Check one PO row, then choose Record Details in the toolbar to see Goods Receipts, linked invoices, and PO PDF attachments. | Check one PO row. Then select Record Details in the toolbar to see Goods Receipts, linked invoices, and PO PDF attachments. | Separate ordered instructions. |
| lang/en/maintenance.php / page.create_description | Write the notice users will see, choose what it blocks, then save it as a draft, schedule it or activate it now. | Write the notice users will see. Select what the notice blocks. Then save it as a draft, schedule it, or activate it now. | Separate ordered steps. |
| lang/en/materials.php / reference_prices.reasons.material_unmapped | Reference Price Not Available — Material Not Mapped | Reference price unavailable. The material has no mapping. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.offered_dimension_missing | Reference Price Not Available — Offered Dimension Missing | Reference price unavailable. The offered dimension is missing. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.no_price_for_material | Reference Price Not Available — No Price for Material | Reference price unavailable. No price is available for this material. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.dimension_not_covered | Reference Price Not Available — Dimension Not Covered | Reference price unavailable. The price does not cover this dimension. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.period_not_effective | Reference Price Not Available — No Price Effective on This Date | Reference price unavailable. No price applies on this date. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.exchange_rate_unavailable | Reference Price Not Available — Exchange Rate Unavailable | Reference price unavailable. The exchange rate is unavailable. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.ambiguous_configuration | Reference Price Not Available — Ambiguous Configuration | Reference price unavailable. The configuration is ambiguous. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.shape_unsupported | Reference Price Not Available — Shape Not Supported | Reference price unavailable. The shape is unsupported. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.dimension_missing | Reference Price Not Available — Key Dimension Missing | Reference price unavailable. The key dimension is missing. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.missing_dimension | Reference Price Not Available — Key Dimension Missing | Reference price unavailable. The key dimension is missing. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.dimension_out_of_range | Reference Price Not Available — Dimension Out of Range | Reference price unavailable. The dimension is outside the range. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.rule_not_found | Reference Price Not Available — No Matching Category Rule Found | Reference price unavailable. No category rule matches. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.no_rule | Reference Price Not Available — No Matching Category Rule Found | Reference price unavailable. No category rule matches. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.rule_inactive | Reference Price Not Available — Matching Category Rule Is Inactive | Reference price unavailable. The matching category rule is inactive. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.no_historical_po | Reference Price Not Available — No Historical Purchase Orders Found | Reference price unavailable. No historical Purchase Orders were found. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.no_eligible_historical_line | Reference Price Not Available — No Eligible Historical PO Lines | Reference price unavailable. No historical PO lines are eligible. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.insufficient_convertible_history | Reference Price Not Available — Insufficient Convertible Currency History | Reference price unavailable. Convertible currency history is insufficient. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.reasons.historical_material_unmapped | Reference Price Not Available — Historical Material Not Mapped to Master | Reference price unavailable. The historical material has no mapping to master data. | Separate availability state and reason. Preserve the exact reason. |
| lang/en/materials.php / reference_prices.rules.delete_confirm_text | Deleting :key (:name) removes this dimension band from future reference price evaluations. Historical PO records remain intact. Use Deactivate if you only want to pause it temporarily. | Tinjau konteks sebelum perubahan. | Delete, remove, and deactivate can refer to distinct operations. Review domain context before replacement. |
| lang/en/navigation.php / logout | Logout | Sign out | Use the same action label as security and maintenance. |
| lang/en/navigation.php / workspace_shell.status_stale | Updated in another session — click refresh when ready | Data changed in another session. Select Refresh when ready. | Separate status and action. |
| lang/en/navigation.php / workspace_shell.status_hibernated | Paused in background — reloads automatically on focus | Paused in the background. The page reloads automatically on focus. | Separate status and automatic behavior. |
| lang/en/negotiation_workspace.php / summary_fallback | Active commercial correspondence and document timeline. | Commercial messages and document history. | Use common terms. |
| lang/en/negotiation_workspace.php / locks.PR_CANCELLED | This negotiation is locked because the purchase requisition was cancelled. | You cannot edit this negotiation because the purchase requisition was cancelled. | Describe the restriction and its cause. |
| lang/en/negotiation_workspace.php / locks.PO_ISSUED | This negotiation is locked because a purchase order has already been issued. | You cannot edit this negotiation because a purchase order has already been issued. | Use a direct restriction. Retain current relevance of issuance. |
| lang/en/negotiation_workspace.php / locks.AWARDED | This quotation has an active award assignment and cannot be modified. | You cannot modify this quotation because it has an active award assignment. | Use a clear causal statement. |
| lang/en/negotiation_workspace.php / locks.EXPIRED | The offer validity or response deadline has passed. Review actions before continuing. | The offer validity period or response deadline ended. Review actions before you continue. | Use simple past and retain both possible causes. |
| lang/en/negotiation_workspace.php / locks.default | Commercial edits are currently locked for this thread. | You cannot edit commercial terms in this conversation now. | Use direct wording for the current restriction. |
| lang/en/negotiation_workspace.php / states.agreed_title | Deal Agreed | Offer Agreed | Use precise domain terminology. |
| lang/en/negotiation_workspace.php / states.agreed_body | Offer v:version has been agreed as the final commercial baseline. | Offer v:version is the agreed final commercial baseline. | Describe the current state. |
| lang/en/negotiation_workspace.php / states.rejected_body | This quotation negotiation has been closed as rejected. | This quotation negotiation is closed with rejected status. | Describe the current status. |
| lang/en/negotiation_workspace.php / states.sync_backoff | Connection unstable — retrying | Connection unstable. Retrying. | Separate state and automatic action. |
| lang/en/negotiation_workspace.php / states.sync_offline | Offline — sync paused | Offline. Sync paused. | Separate states. |
| lang/en/negotiation_workspace.php / states.sync_paused | Session paused — sign in to resume | Session paused. Sign in to resume. | Separate state and action. |
| lang/en/negotiation_workspace.php / states.sync_stopped | Sync stopped — reload page | Sync stopped. Reload the page. | Separate state and action. |
| lang/en/negotiation_workspace.php / mounts.attachments_note | Attachments are filtered strictly by your channel visibility. | You can only see attachments in channels that you can access. | Describe the access rule. |
| lang/en/negotiation_workspace.php / dialogs.network_safe_to_retry | Delivery uncertain. Latest state is unchanged; you may retry safely with the same request key. | Delivery uncertain. The latest state is unchanged. You may retry safely with the same request key. | Remove semicolon and preserve uncertainty and permission. |
| lang/en/negotiation_workspace.php / dialogs.reason_required | A reason is required. | Enter a reason. | Use a direct instruction. |
| lang/en/negotiation_workspace.php / composer.read_only | You have read-only access to this conversation. | You can only read this conversation. | Use a direct capability statement. |
| lang/en/procurement.php / incoterms.CFR | CFR — Cost and Freight | Tinjau konteks sebelum perubahan. | Standard trade term and expansion. |
| lang/en/procurement.php / incoterms.CIF | CIF — Cost, Insurance and Freight | Tinjau konteks sebelum perubahan. | Standard trade term and expansion. |
| lang/en/procurement.php / incoterms.FOB | FOB — Free On Board | Tinjau konteks sebelum perubahan. | Standard trade term and expansion. |
| lang/en/purchasing.php / copy.progress_summary | {0} No items — :stage\|{1} :count item — :stage\|[2,*] :count items — :stage | Tinjau konteks sebelum perubahan. | Plural-selection placeholders and data separator. |
| lang/en/purchasing.php / copy.import_ready_status | Select an Excel or CSV file, then choose Parse & Validate. | Select an Excel or CSV file. Then select Parse & Validate. | Separate ordered actions. |
| lang/en/purchasing.php / copy.type_to_display_pr_options_then_select_one_option | Type to display PR options, then select one option. | Type to display PR options. Then select one option. | Separate ordered actions. |
| lang/en/purchasing.php / quotation_history.table_description | Each supplier's current quoted price per KG against the last price ADASI actually bought from that supplier (PO) with the same key dimension (thickness for Flat, outer diameter for Round/Hollow). | Compare each supplier's current quoted price per KG with the last ADASI purchase price from that supplier (PO). Use the same key dimension: thickness for Flat, outer diameter for Round or Hollow. | Separate comparison basis and dimensional condition. |
| lang/en/qc.php / copy.each_shipment_item_must_be_inspected_exactly_once_duplicate_lines_were_submitted | Each shipment item must be inspected exactly once, and duplicate lines were submitted. | Inspect each shipment item exactly once. Your submission contains duplicate lines. | Separate the requirement and error. |
| lang/en/qc.php / copy.evidence_photos_are_required_for_every_ng_item | Evidence photos are required for every NG item. | Upload evidence photos for every NG item. | Use a direct instruction. |
| lang/en/qc.php / notify.ng_body | Material from :po was marked NG by QC. Please submit a claim to the supplier. | QC marked material from :po as NG. Submit a claim to the supplier. | Use active voice and separate subsequent action. |
| lang/en/qc.php / entry.line_missing | Line :position: :measurement has not been measured. | Line :position: :measurement is missing. | State the next action while retaining line and measurement placeholders. |
| lang/en/qc.php / entry.too_many_photos | One save can carry :limit photos and :count are selected. Remove some now and add them later in the NG Evidence tab. | You selected :count photos. You can save up to :limit photos at a time. Remove some photos now. Add them later in the NG Evidence tab. | Separate status, limit and ordered instructions. |
| lang/en/registration.php / onboarding | Supplier Onboarding | Supplier Registration | Use the established domain term. |
| lang/en/registration.php / portal | Supplier Onboarding Portal | Supplier Registration Portal | Use the established domain term. |
| lang/en/registration.php / join | Join the ADASI Supply Chain Network | Register as a Supplier | Use a specific action. |
| lang/en/registration.php / join_help | Register your company's legal identity to partner in Astra-standard import and local steel procurement. | Tinjau konteks sebelum perubahan. | Review the claim about import and local procurement against the public Local Supplier registration contract before rewriting. |
| lang/en/registration.php / start_help | Complete your access credentials and legal company profile to begin ADASI supplier onboarding. | Complete your account details and legal company profile to start ADASI Supplier Registration. | Replace onboarding jargon. |
| lang/en/registration.php / draft_help | A draft of text data from a previous session is stored on this device. Restore it? | This device stores a text draft from a previous session. Restore the draft? | Use a concrete actor and explicit reference. |
| lang/en/registration.php / errors | Please correct the following input errors: | Correct the following input errors. | Use a direct instruction. |
| lang/en/registration.php / credentials | Portal Account Credentials (Login) | Portal Account Details | Use a direct heading. |
| lang/en/registration.php / legal_form | Entity Legal Form | Legal Form of Company | Use a clear noun phrase. |
| lang/en/registration.php / company | Company Registered Name | Registered Company Name | Use natural modifier order. |
| lang/en/registration.php / phone | Company Phone / Telephone | Company Phone Number | Remove redundant synonyms. |
| lang/en/registration.php / received_help | Your application has been saved and is waiting for review. Your portal account will become active after approval. | Your application is saved and awaiting review. Your portal account will become active after approval. | Describe the current state and preserve the approval condition. |
| lang/en/registration.php / js.draft_restored | The form draft was restored. | Draft restored. | Use a short status message. |
| lang/en/registration.php / js.draft_deleted | The form draft was deleted. | Draft deleted. | Use a short status message. |
| lang/en/registration.php / js.email_required | Portal login email is required. | Enter the portal login email. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.password_required | Password is required. | Enter the password. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.password_confirm_required | Password confirmation is required. | Confirm the password. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.company_required | Company registered name is required. | Enter the registered company name. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.address_required | Company legal address is required. | Enter the legal company address. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.phone_required | Company telephone number is required. | Enter the company telephone number. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.nib_required | NIB is required. | Enter the NIB. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.npwp_required | NPWP / NIK is required. | Enter the NPWP / NIK. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.pic_required | PIC full name is required. | Enter the full name of the PIC. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.pic_email_required | PIC email is required. | Enter the PIC email address. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.pic_phone_required | PIC phone/WhatsApp number is required. | Enter the PIC phone/WhatsApp number. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.account_required | Bank account number is required. | Enter the bank account number. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / js.holder_required | Bank account holder name is required. | Enter the bank account holder name. | Use a direct instruction. Preserve the required field. |
| lang/en/registration.php / important_key | IMPORTANT: Save or print your Access Key now. It is shown only once. If you lose it, you can still track your status by signing in with your registered email and password. | Save or print your Access Key now. The portal shows it only once. If you lose it, you can still track your status with your registered email and password. | Use active voice and preserve recovery options. |
| lang/en/registration.php / thanks | Thank you, :company. Your registration application has been received and queued for review. | Thank you, :company. Your registration application is in the review queue. | Describe the current state. |
| lang/en/registration.php / under_review | Our Procurement and Finance reviewers are verifying your company information and legal documents. You will be notified once a decision is made. | Our Procurement and Finance reviewers are checking your company information and legal documents. We will notify you when they make a decision. | Name the reviewers and notifier. |
| lang/en/registration.php / congratulations | Your supplier account has been approved by ADASI. Sign in with email :email and the password created during registration. | ADASI approved your supplier account. Sign in with email :email and the password you created during registration. | Use active voice. |
| lang/en/registration.php / feedback.resubmitted | Your revised registration has been submitted successfully for review. | Your revised registration is submitted for review. | Describe the successful submission as a current state. |
| lang/en/registration.php / feedback.exited | You have exited your registration session. | You exited your registration session. | Use simple past. |
| lang/en/registration.php / marked | Fields marked * are required. | Complete all fields marked with *. | Use a direct instruction. |
| lang/en/registration.php / email_help | Used to sign in to the portal after your registration is approved. | Use this email address to sign in after approval of your registration. | Use an imperative and retain the condition. |
| lang/en/security.php / known_devices_help | Browsers and devices that have signed in to your account. Removing a device signs out its active and remembered sessions and triggers a new-device alert on its next sign-in. | Browsers and devices used to sign in to your account. If you remove a device, the system ends its active and remembered sessions. The next sign-in on that device triggers a new-device alert. | Use distinct conditions and consequences. |
| lang/en/security.php / sessions_help | Devices currently signed in to your account. Up to :count sessions can stay active at once — signing in on a new device beyond that limit will automatically sign the oldest one out. | Devices with active sign-in sessions. Up to :count sessions can stay active at once. If you exceed this limit by signing in on a new device, the oldest session ends automatically. | Separate session count from eviction condition. |
| lang/en/security.php / session_modal.reminder_bar_text | Your session is paused. Copy your unsaved data, or click Reconnect to resume working without reloading. | Your session is paused. Copy your unsaved data or select Reconnect to resume work without reloading the page. | Use consistent action label and explicit reference. |
| lang/en/shipments.php / copy.monitor_physical_deliveries_across_suppliers_verify_shipping_documentation_sets_and_confirm_port_war | Monitor physical deliveries across suppliers, verify shipping documentation sets, and confirm port/warehouse arrivals. | Tinjau konteks sebelum perubahan. | Document verification and arrival confirmation are different operations. |
| lang/en/shipments.php / copy.commercial_invoice_required_body | Upload the Commercial Invoice in the shipping documents section before submitting this shipment. Save it as a draft first, then upload the invoice on the shipment page. | Before submitting this shipment, upload the Commercial Invoice in the shipping documents section. First save the shipment as a draft. Then upload the invoice on the shipment page. | Preserve required sequence. |
| lang/en/shipments.php / audit_ui.not_ready_hidden | {1} :count item is hidden because its Supplier Progress is not "Ready to Ship" yet.\|[2,*] :count items are hidden because their Supplier Progress is not "Ready to Ship" yet. | Tinjau konteks sebelum perubahan. | Plural branches are separate messages. Check each branch separately. |
| lang/en/supplier_audit.php / export.vendor_header | Supplier: :supplier — Period: :period | Tinjau konteks sebelum perubahan. | Fixed workbook heading format. Review export contract before alteration. |
| lang/en/table.php / lookup.help_text | Click the left triangle on a row to pick immediately, or check a row and click OK (double-click or Enter also confirms). Use [A] boxes or Search... to filter, and Arrow/Page keys or the right rail to scroll. | Select the left triangle on a row to choose it immediately. Or check a row and select OK. Double-click or Enter also confirms the selection. Use [A] boxes or Search... to filter. Use Arrow/Page keys or the right rail to scroll. | Separate alternative selection methods and navigation. |
| lang/en/table.php / inline.partial_saved | Saved :saved row(s); :failed row(s) need attention. | Saved :saved row(s). :failed row(s) need attention. | Remove semicolon. |

## Konsistensi istilah lintas modul

- Gunakan Sign out untuk aksi keluar akun (navigation.logout, security.sign_out, maintenance.sign_out).
- Gunakan Supplier Registration pada pendaftaran publik (registration.onboarding, registration.portal, terms.supplier_registration).
- Review penggunaan Retry dan Try again pada tombol yang menjalankan ulang operasi. Pertahankan Reload dan Refresh jika keduanya memicu operasi berbeda.
- Pertahankan perbedaan antara verification, approval dan confirmation ketika mewakili tahap bisnis yang berbeda. Jangan menyamakan ketiganya berdasarkan linter saja.
- Pertahankan Purchase Order, Purchase Requisition, GR, DRP, PPN, PPh, QC, NG dan nama status yang dikunci tes/glosarium.

## Berkas audit

- [Inventaris bahasa Inggris](ASD-STE100-EN-COPY-INVENTORY.csv) mencakup setiap entri kamus, key, teks, temuan, bukti dan usulan.
- [Daftar kandidat teks langsung](ASD-STE100-EN-INLINE-REVIEW.csv) mencakup semua kandidat sumber yang belum terklasifikasi, lokasi dan sinyal linter. Bahasa serta keterjangkauan runtime kandidat ini belum dipastikan.

## Verifikasi dan batas cakupan

- Linter bawaan lulus selftest. Semua entri Inggris diproses per nilai, sehingga pemeriksaan panjang kalimat tidak menggabungkan key terpisah.
- Usulan diperiksa agar placeholder tetap sama. Literal pemisah data, format cetak dan istilah bisnis harus mengikuti kontrak aplikasi.
- Inventaris mencakup entri yang tidak dipanggil secara statis. Key dinamis tetap mungkin aktif.
- Penyaringan otomatis selesai. Peninjauan semantik seluruh temuan, penggunaan kamus resmi, dan audit browser lintas role belum selesai.
- Audit hanya membuat laporan dan inventaris. Teks aplikasi belum diubah.
- Pemeriksaan ulang CSV menemukan 8 key hasil flatten yang bertumpuk pada navigation.roles.*. Inventaris mempertahankan kedua kemunculan. Periksa resolusi key Laravel sebelum mengubah label tersebut.
- Pemeriksaan ulang atas 125 usulan menemukan nol perubahan placeholder. Seluruh path kandidat literal ditemukan. `git diff --check` lulus.

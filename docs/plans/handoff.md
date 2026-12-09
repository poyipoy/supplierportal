# Handoff: Grid-First Workspace Contract (lanjutan PR-4 dan seterusnya)

Ditulis 8 Desember 2026 untuk agent yang melanjutkan pekerjaan ini. Branch: `infor-ln-table-standardization`. Semua pekerjaan PR-0 sampai PR-3 **belum di-commit** (ada di working tree).

## Lokasi dokumen

| Dokumen | Path | Peran |
|---|---|---|
| Rencana aktif (sumber keputusan) | `C:\Users\BAHRIALGI\.claude\plans\modern-web-guidance-grilling-accessibil-breezy-hummingbird.md` | Keputusan D1–D12, temuan F12–F29, pemetaan command bar, pola L/Q/W/M/360, klasifikasi 41 view, Lampiran A (aksi header → command bar), aturan verifikasi |
| Rencana awal (yang direvisi) | `grid_first_filter_plan.md` (root repo) | §5.3 matriks per halaman: kolom QBE yang sudah `filterable` (M ✔) dan residual ⚠/X. Dipakai untuk deep-link per halaman |
| Kontrak desain | `DESIGN.md` §6.2 (baris "Command bar grid"), §6.3 Ghost Allow-List | Daftar halaman termigrasi dan aturan visual |
| Kontrak komponen | `resources/views/components/ui/CLAUDE.md` (entri `ag-grid`) | Props/slot `command-bar` |
| Transkrip sesi sebelumnya | `C:\Users\BAHRIALGI\.claude\projects\c--laragon-www-adasi-portal-supplier\bcbfb37c-f68b-41f1-b930-8b45290101ce.jsonl` | Detail bila ada yang tidak jelas |

## Status

| PR | Isi | Status |
|---|---|---|
| PR-0 | Fondasi: `x-ui.ag-grid command-bar`, `x-ui.grid-command`, `grid-command-menu`, `grid-command-item`, `grid-page-title`, `x-export.grid-menu`, `advanced-modal triggers="external"`, `adasi-ag-find.js`, `adasi-ag-deeplink.js`, lang `table.toolbar.*` | Selesai |
| PR-1 | Pilot `purchasing/po/index` | Selesai |
| PR-2 | Export saja: `purchasing/quotations`, `purchasing/shipments`, `supplier/po`, `qc/inspections` | Selesai |
| PR-3 | Export + Create: `purchasing/pr`, `supplier/shipments`, `payment-vouchers/_content` + `index` | Selesai |
| PR-4 | Daftar sederhana (pola L, 11 view) | PR-4 selesai |
| PR-5 | Aksi, status, navigasi, antrean non-DRP (10 item) | PR-5 selesai |
| PR-6 | Keluarga DRP (D10), Workbench (W, D9), audit `local-invoices/filters` + `table` | PR-6 selesai |
| Wave E | Penutup: hapus slot lama, tes arsitektur `GridFirstWorkspaceContractTest`, update AGENTS/CLAUDE/DESIGN, salin rencana ke `docs/plans/GRID-FIRST-WORKSPACE-CONTRACT-PLAN.md` | Belum |

View yang sudah memakai `command-bar` dapat dicek dengan `grep -rl "command-bar" resources/views --include=*.blade.php | grep -v components`.

### Pembagian PR-4 sampai PR-6 (Keputusan final)

- **PR-4, daftar sederhana (pola L, 11 view):**
  `purchasing/periods/index`, `purchasing/claims/index` (2 grid, tab), `supplier/claims/index`, `shared/outstanding-materials/_table` + `purchasing/outstanding-materials/index` + `supplier/outstanding-materials/index`, `supplier/quotations/period`, `admin/users/index`, `admin/auth-audit-logs/index`, `admin/material-hs-code/index` (2 grid, tab, 2 filter-bar), `ga/employees/index`, `employee/claims/index`, `finance/overpayments/index`.
- **PR-5, banyak aksi, status, navigasi, antrean non-DRP (10 item):**
  `finance/local-procurement/index` + `_gr_table`, `purchasing/reference-prices/_content` (3 grid, server-tabs), `local-supplier/purchase-orders/index`, `finance/ga-claims/index`, `finance/vendors/index`, `purchasing/local-vendors/index`, `finance/ga-claims/advances/_content` (server-tabs), `ga/approvals/_content` (server-tabs), `dept-head/approvals/_content` (server-tabs), `purchasing/supplier-audits/_queue_content` (server-tabs `?queue=`), `supplier-registrations/_attempts_content` (server-tabs).
- **PR-6, keluarga DRP, workbench, Local Invoices:**
  `finance/drp/paid` + `_paid_table_content` (D10), `purchasing/drp/paid` + `_paid_table_content` (D10, read-only), `finance/drp/supplier` (2 grid, W, D9), `finance/drp/ga` (2 grid, W, D9), `purchasing/drp/supplier` + `purchasing/drp/ga` (W, read-only), `purchasing/po/consolidate-awards` (W), `local-invoices/filters` + `table` (audit `gridMode` per pemanggil terlebih dahulu).
- **Di luar cakupan (tetap seperti sekarang):** `purchasing/comparison/_vs_best_content`, `supplier/price-history`, F5 (`arrival=this_week`), dan D11 (pola 360).

## Keputusan yang dikonfirmasi & yang masih terbuka

- **Dikonfirmasi:** D1–D8, D9 (maksimal 2 perintah teks langsung per grid pada halaman Workbench tanpa atribut `create`), D10 (rancangan DRP Paid sesudah), D11 (ditunda / di luar run ini), D12 (`…` khusus perintah pembuka dialog).
- **Di luar run ini / terbuka:**
  1. `arrival=this_week` di dashboard (F5) — jangan disentuh.
  2. Urutan kolom default PO (F9).
  3. Letak kartu export nominatif di tab Claims Payment Vouchers (tetap di pane).
  4. Commit/branch baseline (F11): working tree punya ±85 berkas berubah; tanpa commit/push/stash/reset/clean tanpa instruksi.

## Audit PR-4

| View | Controller@Method & Route | `table_key` | Aksi Header Sekarang → Tujuan | Field Filter Bar & Padanan (QBE / Chip / X) | Export Key & ExportFilters | `server-tabs` | Tes Terdampak / Asersi Markup Lama | Status |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `purchasing/periods/index` | `Purchasing\PeriodController@index` (`purchasing.periods.index`, grid `purchasing.periods.grid-data`) | `purchasing.periods` | `Add Period` (`[data-ui-modal-open="#createModal"]`) → `create` (`+ New`, modal `#createModal`) | Tidak ada filter bar. QBE: `name`, `year`, `status` (`open\|closed`), `creator_name` | Tidak ada | Tidak | `Wave1BGridEndpointsTest` (grid-data) | Selesai |
| `purchasing/claims/index` | `Purchasing\MaterialClaimController@index` (`purchasing.claims.index`, grid `claims.action-needed.grid-data`, `claims.history.grid-data`) | `purchasing.claims.action_needed`, `purchasing.claims.history` | Tidak ada aksi header (`x-ui.page-header` → `x-ui.grid-page-title`; tab `action`/`history` tetap di atas pane) | Tidak ada filter bar. QBE tab 1: `po_number`, `supplier_name`, `status` (`claim_needed\|waiting_qc`); tab 2: `claim_number`, `po_number`, `supplier_name`, `created_at`, `deadline`, `status` | Tidak ada | Tidak | `ClaimAndInspectionListLayoutTest`, `RegionalMaterialClaimDataTablesContractTest`, `MaterialClaimSecurityAndUiTitleTest` | Selesai |
| `supplier/claims/index` | `Supplier\ClaimController@index` (`supplier.claims.index`, grid `supplier.claims.grid-data`) | `supplier.claims` | Tidak ada aksi header (`x-ui.page-header` → `x-ui.grid-page-title`; breadcrumb + alert tetap di luar grid) | Tidak ada filter bar. QBE: `claim_number`, `po_number`, `created_at`, `deadline`, `status` | Tidak ada | Tidak | `MaterialClaimSecurityAndUiTitleTest`, `SupplierDataIsolationTest` | Selesai |
| `shared/outstanding-materials/_table` + `purchasing/outstanding-materials/index` + `supplier/outstanding-materials/index` | `Purchasing\OutstandingMaterialController@index` (`purchasing.outstanding-materials.index`) & `Supplier\OutstandingMaterialController@index` (`supplier.outstanding-materials.index`) via `OutstandingMaterialGridBuilder` | `purchasing.outstanding_materials`, `supplier.outstanding_materials` | Kedua wrapper hapus `x-ui.page-header` (tanpa aksi) → `x-ui.grid-page-title` | `#outstandingFilterForm` / `#supplierOutstandingFilterForm`: `search`/`q` → Find (`initialSearch`), `status` → QBE `status` (`initialFilters`, `ALLOWED_STATUSES`), `supplier_id` (purchasing, hashid, 404 jika digit) → chip scope `supplier_id` | Tidak ada | Tidak | `Procurement/OutstandingMaterialsColumnHeaderTest` (`status=overdue`, `search=...`) | Selesai |
| `supplier/quotations/period` | `Supplier\QuotationController@period` (`supplier.quotations.period`, grid `supplier.quotations.period.grid-data`) | `supplier.quotations.period` | `Back to Periods` (`supplier.quotations.index`) → `<x-slot:references>`; Export modal button → `<x-slot:export>` (`<x-export.grid-menu>`), `<x-export.advanced-modal triggers="external">` di luar `<section>` | `#supplierPeriodFilterBar`: `search` / `pr_number` → Find (`initialSearch`) atau QBE `pr_number`, `status` → QBE `status` (`initialFilters`); Export `grid-map`: `status`, `@search` (+ `initial-filters period_id`; unmapped `pr_number`/`updated_at`/`item_count` tampilkan warning) | `supplier.quotations`, `QuotationExportFilters` (`schema(true)`) | Tidak | `QuotationAvailabilityTest`, `DetailExportSecurityTest` | Selesai |
| `admin/users/index` | `Admin\UserController@index` (`admin.users.index`, grid `admin.users.grid-data`) | `admin.users` | `Add User` (`admin.users.create`) → `create` (`+ New`) | `#usersFilterBar`: `search` → Find, `role` → QBE `role`, `status` (`1`/`0` → `active`/`inactive`) → QBE `status` (`initialFilters`) | Tidak ada | Tidak | `Auth/AdminCredentialChangeTest`, `Auth/EmailVerificationTest`, `TableCoreUiContractTest` | Selesai |
| `admin/auth-audit-logs/index` | `Admin\AuthAuditLogController@index` (`admin.auth-audit-logs.index`, grid `admin.auth-audit-logs.grid-data`) | `admin.auth_audit_logs` | Tidak ada aksi header (`x-ui.page-header` → `x-ui.grid-page-title`) | `#authAuditFilterBar`: `email`/`search` → Find (`initialSearch`), `event` → QBE `event` (`initialFilters`), `user_id` (hashid, 404 jika invalid) → chip scope `user_id`, `date_from`/`date_to` → chip scope (`created_at` QBE tanggal tetap aktif); QBE: `event`, `user_name`, `created_at`, `email_attempted`, `ip_address` | Tidak ada | Tidak | `Auth/AuthAuditSecurityTest` | Selesai |
| `admin/material-hs-code/index` | `Admin\MaterialHsCodeController@index` (`admin.material-hs-code.index`, `purchasing.master-data.material-hs-code.index`; grid `MaterialMasterController@gridData`, `HsCodeRuleController@gridData`) | `admin.material_masters`, `admin.hs_code_rules` | `x-ui.page-header` (tanpa aksi) → `x-ui.grid-page-title`; tombol `#btnAddMaterial` & `#btnAddRule` pindah ke slot `create` per grid (modal `_material_form` & `_rule_form` di luar `<section>`) | `#materialsFilterBar`: `search` → Find, `status`, `category` (`hs_category`), `density` (`density_profile`), `manufacturer` (`manufacturer_scope`) → QBE; `#rulesFilterBar`: `search` → Find, `status`, `category` (`material_category`), `shape` → QBE | Tidak ada | Tidak | `AdminMaterialHsCodeTest` (baris 426 assert `ui-filter-bar--embedded` → perlu update!), `Procurement/MasterDataAccessTest` | Selesai |
| `ga/employees/index` | `Ga\EmployeeController@index` (`ga.employees.index`, `finance.employees.index` via `EmployeeGridBuilder`) | `ga.employees` | `Back` (`ga.dashboard` / `finance.payment-vouchers.index?tab=claims`) → `<x-slot:references>`; `Add Employee` (`#addEmployeeModal`) → `<x-slot:create>` (`+ New`) | `#gaEmployeesFilterForm`: `search`/`q` → Find (`initialSearch`), `status` (`active\|inactive`, mis. `?status=active` dari GA Dashboard) → QBE `status` (`initialFilters`), `department` (hashid, 404 jika invalid) → chip scope `department` (kolom `department` tetap filterable teks QBE) | Tidak ada | Tidak | `GridSingleSearchContractTest` (hapus entri L103), `Ga/EmployeeAccountProvisioningTest`, `Ga/EmployeeMultiBankAccountTest`, `GaClaimWorkflowTest`, `Department/DepartmentMembershipTest` | Selesai |
| `employee/claims/index` | `Ga\SelfServiceClaimController@index` (`employee.claims.index`, `qc.claims.index` via `SelfServiceClaimGridBuilder`) | `employee.claims` | `Submit Claim Voucher` (`route($routePrefix.'.create')` jika `$employee?->is_active`) → `<x-slot:create>` (`+ New`) | `#selfServiceClaimsFilter`: `q` → Find (`search-name="q"`, `initialSearch`), `claim_type` → QBE `claim_type` (`initialFilters`), `status` → QBE `status` (`initialFilters`; validasi `Rule::in` tetap menolak enum invalid) | Tidak ada | Tidak | `GridSingleSearchContractTest` (hapus entri L102), `Ga/UnifiedClaimVoucherWorkflowTest` (L644 `INVALID_STATUS`) | Selesai |
| `finance/overpayments/index` | `Finance\LocalInvoiceSettlementController@overpayments` (`finance.overpayments.index`, grid `finance.overpayments.grid-data` via `FinanceOverpaymentGridBuilder`) | `finance.overpayments` | Tidak ada aksi header (`x-ui.page-header` → `x-ui.grid-page-title`; modal `#settleOverpaymentModal` di luar `<section>`) | `#overpaymentFilterForm`: `q` (mis. tautan DRP Show `?q=`) → Find (`search-name="q"`, `initialSearch`), `status` (`OPEN\|SETTLED`) → QBE `status` (`initialFilters`), `supplier_id` (hashid, 404 jika invalid/non-lokal) → chip scope `supplier_id`, `date_from`/`date_to` → chip scope (`recorded_at` QBE tanggal tetap aktif) | Tidak ada | Tidak | `GridSingleSearchContractTest` (hapus entri L104), `LocalInvoice/LocalSupplierOverpaymentTransparencyTest`, `Maintenance/StaffMaintenanceAccessTest` | Selesai |

## Resep migrasi satu halaman (pola yang sudah terbukti di PR-1..3)

1. **Controller `index`:** validasi filter request lewat helper `*ExportFilters::validated()` yang ada. Hitung:
   - `initialFilters` (`['kolom' => ['op' => 'eq'|'contains', 'val' => ...]]`, hanya kolom yang `filterable` di `TableViewRegistry`/`GridColumnMap`);
   - `initialSearch` (`search` atau `q`);
   - `scopeChips` (`[['name','value','label','valueLabel']]`) untuk kriteria tanpa kolom. Tanggal ditampilkan lewat `BusinessTime::parseDate()` + `$regionalFormatter->date()`; hashid supplier/departemen lewat resolver yang ada (digit mentah → 404).
2. **View:**
   - Ganti `x-ui.page-header` dengan `<x-ui.grid-page-title :title>`.
   - Hapus `x-ui.filter-bar` beserta script inline-nya.
   - Grid memakai `command-bar searchable search-name search-placeholder search-label :initial-search :initial-filters :scope-chips`.
   - Slot: `create` (`<x-ui.grid-command create :href :aria-label>`; `aria-label` diawali kata "New"/"Baru", WCAG 2.5.3), `export` (`<x-export.grid-menu :export-key>`), `references`/`commands` (`<x-ui.grid-command-item>`), `help` (deskripsi lama), `scope` (hidden input yang harus bertahan saat Hapus filter: `data-filter-bar-preserve="true"`).
3. **Export:** `<x-export.advanced-modal triggers="external" grid-source="#gridId" :grid-map="[...]">` dirender **di luar** `<section>` grid. Format map: `'kolom' => 'param'`, `'@search' => 'q'`, `'@param:tab' => false`. Kolom tanggal QBE sengaja tidak dipetakan (jadi peringatan). Pada fragmen server-tabs, letakkan modal di dalam fragmen agar ter-bind ulang.
4. **Lang:** key baru di `lang/en` **dan** `lang/id`.
5. **Tes:**
   - Perbarui tes yang mengasersi markup lama (cari dengan `grep -rl "<nama view atau route>.index" tests/`).
   - Tambah tes fitur per PR mengikuti `tests/Feature/Grid/GridFirstExportPagesTest.php` / `GridFirstCreatePagesTest.php`: tanpa filter bar/page-header, satu `<h1`, satu New, deep-link → `initialFilters`/scope input, status invalid → `assertSessionHasErrors`, hashid mentah → 404.
   - Hapus entri view itu dari `GridSingleSearchContractTest` bila ada.
6. **Dokumen:** tambah halaman ke daftar "Sudah dimigrasi" di DESIGN.md §6.2 dan `components/ui/CLAUDE.md`.

## Aturan kerja (wajib)

- Baca `AGENTS.md` dan `claudes-cognitive-framework-for-laravel-development.md` lebih dulu. Balas pengguna dalam Bahasa Indonesia.
- Jangan commit/push/reset/clean/stash. Jangan `migrate`/`db:wipe`/truncate DB aplikasi.
- Tes berjalan serial pada MySQL `adasi_portal_test`. Cek proses php test lain sebelum menjalankan suite. Pakai `npm.cmd`. Untuk `node --test`, beri nama berkas eksplisit.
- **Jangan menyentuh berkas sesi paralel:** `resources/css/adasi-select.css`, `resources/js/adasi-select.js`, `resources/js/grid/adasi-ag-select-filter.js`, `tests/js/adasi-ag-grid.test.mjs`, `tests/js/adasi-select.test.mjs`, `public/assets/images/edited_ga.svg`; juga `adasi-ag-columns.js`, `adasi-ag-date-input.js`, `adasi-ag-qbe.js`, `adasi-modal.js` kecuali memang diperlukan dan sudah dicek diff-nya.
- Penulisan berkas lewat skrip: assert ukuran/kecocokan, pertahankan line ending (baca/tulis bytes).
- Jalankan `graphify query` sebelum grep pertama; `graphify update .` setelah mengubah kode.
- Hook GateGuard meminta pernyataan fakta sebelum Write pertama per berkas: nyatakan perilaku, tes yang ada, dan instruksi pengguna, lalu ulangi.

## Kegagalan yang sudah diketahui (bukan akibat PR-1..3, belum dibuktikan di checkout bersih)

- `WorkspaceShellSecurityTest::test_embedded_async_json_redirect_preserves_embed_param_for_eligible_target` mengembalikan 422 di `payment-vouchers.store`. Jalur itu tidak diubah; kemungkinan fixture kurang dokumen pendukung wajib.
- `ShipmentDocumentsAndQcIntegrationTest::test_pending_reupload_preserves_history…`, `UserCustomizationTest`.
- `pint --test` pada `SupplierPurchaseOrderController.php` sudah gagal sejak HEAD.
- `VendorMasterV2Test` memiliki 3 kegagalan pra-ada (`Undefined array key "bank_confirmation_document_id"` di `tests/Feature/VendorMasterV2Test.php:343, 434, 490` pada `VendorChangeRequestService`).
- `SupplierRegistrationSecurityTest::test_production_registration_accepts_compliant_password_without_breach_lookup` (`L216`, endpoint publik `supplier.register.store` yang tidak disentuh PR-5) gagal 422 karena `Password123!` ditolak validasi kebocoran password.
- `PurchasingDrpReadOnlyTest::test_sidebar_organization_for_purchasing` (`L417`, mengharapkan grup sidebar "Local Invoice"): commit `6f158e03` menghapus grup `navigation.local_invoice` dari sidebar Purchasing setelah tes ini terakhir diubah di `8b1de3a5`; sidebar/layout tidak punya diff di working tree. Pra-ada, bukan akibat PR-6.
- `LocalInvoicePdfOnlyTest::form exposes pdf only hints…` (urutan `aria-describedby` `file_X-help file_X-format file_X-error`) dan `LocalPoZipStorageMessageTest::storage failure during processing…` (pesan JSON berbahasa Inggris padahal locale `id`): berkas terkait (`local-invoices/form`, `x-ui.file-upload`, `LocalPoDocumentBatchController`, `ApplyUserLocale`, `UserPreferenceService`, lang `po_documents`) tidak ada di diff. Di luar PR-6; belum dibandingkan dengan checkout bersih.

## Verifikasi per PR

```
php -l <berkas PHP berubah>
php artisan test tests/Feature/Grid/<tes PR baru>.php
php artisan test <tes yang menyentuh view/route terkait> tests/Feature/Architecture/GridSingleSearchContractTest.php tests/Feature/Architecture/TableCoreUiContractTest.php tests/Feature/SupplierDataIsolationTest.php tests/Feature/HashidUrlSecurityTest.php tests/Unit/TranslationParityTest.php
node --test tests/js/app-lazy-modules.test.mjs tests/js/adasi-ag-commands.test.mjs tests/js/advanced-export-grid-state.test.mjs tests/js/localization.test.mjs
npm.cmd run build ; php artisan view:cache ; vendor/bin/pint --test <berkas berubah> ; git diff --check ; graphify update .
```

## Audit PR-5

| View | Controller & Method | Route | `table_key` | Aksi Header Sekarang -> Tujuan | Filter Bar & Padanan (QBE / Chip / X) | Export Key & Filters | Server-Tabs | Tes Terdampak |
|---|---|---|---|---|---|---|---|---|
| `finance/local-procurement/index` + `_gr_table` | `LocalProcurementController@index` / `LocalGoodsReceiptTableController@gridData` | `finance.local-procurement.index`, `purchasing.local-procurement.index` (`_gr_table`: `*.show`, `*.goods-receipts.grid-data`) | `local_procurement.purchase_orders`, `local_procurement.goods_receipts` | 4 outline modal (`Upload PO…`, `Upload GR…`, `Impor PO…`, `Impor GR…`) -> menu `commands` (`Actions`); `+` (`*.create`) -> `+ New`; modal tetap di luar `<section>` grid & MMT (`$suppliers`, `$grPoOptions` dipertahankan) | PO: `q` -> Find (`q`), `status` -> QBE `status`, `supplier_id` -> chip `supplier_id` (404 non-local), `date_from`/`date_to` -> QBE `po_date` (`gte`/`lte`/`inRange`); GR `_gr_table`: `search` -> Find (`search`), `status` -> QBE `status` | Tidak ada | Tidak (`_gr_table` juga dipakai di MMT satelit) | `GridSingleSearchContractTest` (`#localPoFilterForm`), `LocalPoGrTableTest`, `MmtWorkspaceTest` |
| `purchasing/reference-prices/_content` + `index` | `MaterialReferencePriceController@index` / `@gridData` | `purchasing.master-data.reference-prices.index`, `admin.reference-prices.index` | `purchasing.reference_prices`, `purchasing.reference_prices.benchmark`, `purchasing.reference_prices.legacy` | Hapus `x-ui.page-header` & toggle JS `data-reference-prices-*`; per tab: `rules` (`Add category…` + `Import excel…` / `Download template`), `benchmark` (`Import benchmark…` + `Add`), `legacy` (`Add` -> `+ New`); chip `Company-wide` dipindah aman dari slot grid invalid | `rules`: `search` -> Find; `benchmark`: `search` -> Find, `po_status` -> QBE `po_status`, `source` & `currency` (ubah konversi header/nominal) -> scope chips (+ validasi `shape`/`source`/`currency`/`po_status`); `legacy`: `search` -> Find, `shape`/`status` -> QBE (`currency` chip bila diisi) | Tidak ada | Ya (`?tab=rules\|benchmark\|legacy`) | `GridSingleSearchContractTest` (`#benchmarkRefFilterForm`), `ReferencePriceRulesManagementTest`, `ReferencePriceTest` |
| `local-supplier/purchase-orders/index` | `LocalSupplier\PurchaseOrderController@index` | `local-supplier.purchase-orders.index` | `local_supplier.purchase_orders` | Status blok invoice Supplier Audit (`$supplierAuditInvoiceBlock`) -> slot `status` pada `x-ui.grid-page-title` (`<x-ui.alert>`); `Submit invoice` -> `+ New` (`disabled` / `aria-disabled="true"` saat diblokir); `Dashboard` -> `references` | `q` -> Find (`q`), `status` -> QBE `status`, `date_from`/`date_to` -> QBE `po_date` | Tidak ada | Tidak (MMT master-detail) | `GridSingleSearchContractTest` (`#supplierPoFilterForm`), `MmtWorkspaceTest`, `SupplierAuditInvoiceBlockTest` |
| `finance/ga-claims/index` | `FinanceGaClaimController@index` (sudah redirect ke `finance.payment-vouchers.index?tab=claims`), grid `FinanceGaClaimGridBuilder` | `finance.ga-claims.index`, `finance.ga-claims.grid-data` | `finance.ga_claims` | Hapus `x-ui.page-header`; `Dashboard` & `Manage DRP` -> `references` (view legacy di disk dirapikan & diselaraskan) | `search`/`q` -> Find (`q`), `status` -> QBE `status`, `employee_id` & `department` -> chip / QBE sesuai controller | Tidak ada (nominative POST export terpisah) | Tidak | `GridSingleSearchContractTest` (`#gaClaimsFilterForm`) |
| `finance/vendors/index` & `purchasing/local-vendors/index` | `FinanceVendorController@index`, `PurchasingLocalVendorController@index` | `finance.vendor-master.index`, `purchasing.local-vendors.index` | `finance.vendors`, `purchasing.local_vendors` | Hapus `x-ui.page-header`; `Dashboard` -> `references` (card Pending Change Requests + modal detail/reject tetap utuh) | `q` -> Find (`q`), `vendor_category` -> QBE `vendor_category`, `is_pkp` -> QBE `is_pkp` | Tidak ada | Tidak | `GridSingleSearchContractTest` (`#financeVendorFilterForm`, `#localVendorFilterForm`), `VendorMasterViewsTest` |
| `finance/ga-claims/advances/_content` + `index` | `AdvanceMonitoringController@index` | `finance.ga-claims.advances.index` | `finance.ga_advances` | `Approval settings` (`finance.approval-settings.index`) -> `references`; Export (`finance.ga-advances`) -> `<x-export.grid-menu>` + `<x-export.advanced-modal triggers="external">` | `q` -> Find (`q`), `category` -> QBE `advance_category`, `disbursed_from`/`disbursed_to` -> QBE `disbursed_on`, `department` & `overdue` -> scope chips; `queue` -> preserved input `<x-slot:scope>` | `finance.ga-advances` (`AdvanceMonitoringFilters`) | Ya (`?queue=`) | `GridSingleSearchContractTest` (`#advanceMonitoringFilterForm`), `AdvanceMonitoringPageTest`, `AdvanceMonitoringExportTest` |
| `ga/approvals/_content` + `index` | `GaApprovalController@index` | `ga.approvals.index` | `ga.approvals` | Tidak ada tombol aksi header (`x-ui.page-header` -> `x-ui.grid-page-title` + summary tab/card tetap) | `q` -> Find (`q`), `type` (`settlement` chip jika special-case atau `claim_type` QBE untuk tipe standar); QBE `claim_type`, `status`; `tab` -> preserved input `<x-slot:scope>` | Tidak ada | Ya (`?tab=pending\|history`) | `GridSingleSearchContractTest` (`#gaApprovalsFilterForm`), `GaApprovalTest` |
| `dept-head/approvals/_content` + `index` | `DeptHeadApprovalController@index` | `dept-head.approvals.index` | `dept_head.approvals` | Tidak ada tombol aksi header (`x-ui.page-header` -> `x-ui.grid-page-title`) | `q` -> Find (`q`), `claim_type` -> QBE `claim_type`, `department` & `category` -> scope chips; `tab` -> preserved input `<x-slot:scope>` | Tidak ada | Ya (`?tab=pending\|history`) | `GridSingleSearchContractTest` (`#deptHeadApprovalsFilterForm`), `DeptHeadApprovalServerTabsTest` (`#deptHeadApprovalsFilterForm`, `data-server-tabs-form`, `data-server-tabs-reset`) |
| `purchasing/supplier-audits/_queue_content` + `index` | `Purchasing\SupplierAuditController@index` | `purchasing.supplier-audits.index` | `purchasing.supplier_audits` | `+ New` (`purchasing.supplier-audits.create`) masuk slot `create` di `_queue_content`; hapus `x-ui.page-header` | Find baru (`search`); `period` -> QBE `period_label`, `supplier` -> chip `supplier` (pertahankan abort 404 hashid); `queue` -> preserved input `<x-slot:scope>` | Tidak ada | Ya (`?queue=review\|waiting\|late\|done\|all`) | `GridSingleSearchContractTest` (`#supplierAuditFilterForm`), `SupplierAuditServerTabsTest` (`data-server-tabs-form`) |
| `supplier-registrations/_attempts_content` + `index` | `SupplierRegistrationReviewController@index` | `supplier-registrations.index` | `supplier_registrations.attempts` | Tanpa aksi tulis; hapus `x-ui.page-header` | `search` -> Find (`search`); `status` -> preserved input `<x-slot:scope>` + nav server tetap | Tidak ada | Ya (`?status=`) | `GridSingleSearchContractTest` (`#registrationAttemptsFilterForm`), `SupplierRegistrationServerTabsTest` (`data-server-tabs-form`) |

### Progres halaman PR-5

| Item | Status | Catatan |
|---|---|---|
| `finance/local-procurement/index` + `_gr_table` | Selesai | `command-bar`, `+ New PO`, menu Actions (`…`), MMT + `_gr_table` detail `searchable`; 28 tes terkait lolos |
| `purchasing/reference-prices/_content` + `index` | Selesai | 3 tab server-tabs (`rules`, `benchmark`, `legacy`); tombol header dihapus; `+ New` + menu Actions + chip `source`/`shape`/`currency`; 56 tes lolos |
| `local-supplier/purchase-orders/index` | Selesai | MMT `command-bar`, status blok audit -> slot `status` alert, `+ New` `aria-disabled` saat diblokir, `Dashboard` -> `References`; 25 tes lolos |
| `finance/ga-claims/index` | Selesai | `command-bar`, `Dashboard` & `Manage DRP` -> `References`, `employee_id`/`department` chips, `status` QBE; tes GA Claims & `GridSingleSearchContractTest` lolos |
| `finance/vendors/index` + `purchasing/local-vendors/index` | Selesai | `command-bar`, `Dashboard` -> `References`, card Pending Change Requests utuh, QBE `vendor_category` & `is_pkp`; `VendorMasterViewsTest` & Grid Endpoints lolos (`VendorMasterV2Test` 3 kegagalan `bank_confirmation_document_id` sudah ada pada service upstream) |
| `finance/ga-claims/advances/_content` + `index` | Selesai | `command-bar`, `Approval settings` -> `References`, `finance.ga-advances` `grid-menu` + `advanced-modal` (`triggers="external"`) di luar `<section>` dengan `:grid-map`, `queue` preserved, `department`/`overdue` chips |
| `ga/approvals/_content` + `index` | Selesai | `command-bar`, QBE `claim_type` & `status`, `tab` preserved; `GaApprovalTest` 16 tes lolos |
| `dept-head/approvals/_content` + `index` | Selesai | `command-bar`, QBE `claim_type`, `department`/`category` chips, `tab` preserved; `DeptHeadApprovalServerTabsTest` diperbarui & lolos |
| `purchasing/supplier-audits/_queue_content` + `index` | Selesai | `command-bar`, `+ New` masuk slot `create` per antrean, Find `search` baru, `period_label` QBE, `supplier` chip 404-safe, `queue` preserved |
| `supplier-registrations/_attempts_content` + `index` | Selesai | `command-bar` Find `search`, nav status `<nav aria-label>` server tetap, `status` preserved, tanpa aksi tulis |

### Review & hardening pasca-review PR-5 (`PR-5 selesai`)

- **Code & Grid Runtime (`code-reviewer` + `a11y-architect`):**
  - Perbaikan operator skalar `eq`/`neq` di `PurchasingLocalVendorGridBuilder::applySubqueryEnum()`, `ReferencePriceGridBuilder::executeBenchmark()` (`po_status`), dan `OutstandingMaterialGridBuilder::matchesCriterion()` (`status`) agar memeriksa `$criterion->op === GridFilterCriterion::OP_IN` secara eksplisit (mengatasi `[] ?? [...]` yang selalu mengevaluasi `[]`).
  - `adasi-ag-dom.js`: `hasActiveFiltering()` mengecualikan input `[data-filter-bar-preserve="true"]` agar tab/antrean kosong tidak menampilkan false-positive `"No matching records"`.
  - `adasi-ag-grid.js` + `adasi-ag-interactions.js`: melewati fetch `/grid-data` duplikat saat mount bila `state.filters` hanya berasal dari `deepLinkFilters` SSR tanpa override saved view lain.
  - `adasi-ag-columns.js` + `adasi-ag-qbe.js`: menambahkan `greaterThanOrEqual`/`lessThanOrEqual` (`gte`/`lte`) ke `filterOptions` tanggal & `COLUMN_OPERATORS_BY_TYPE.date`.
  - `adasi-ag-actions.js` + `local-po-gr-table.js` + `purchasing/reference-prices/index.blade.php`: mengekspos `triggerEl` yang terlihat untuk item menu kebab sehingga modal GR & Reference Prices memulihkan fokus ke tombol kebab setelah ditutup.
  - `finance/local-procurement/index.blade.php`: memakai `local_procurement.empty.po` saat kosong tanpa filter aktif.
  - Query dropdown lama yang tidak lagi dirender (`$rules` di `MaterialReferencePriceController`, `$filterDepartments` di `AdvanceMonitoringController` dan `DeptHeadApprovalController`, `$periodOptions` di `SupplierAuditController`) dihapus.
- **WCAG 2.2 AA (`a11y-architect`):**
  - Hierarki heading diperbaiki: `_import_recovery.blade.php` (`h6`→`h3`, `h3`→`h4`), `finance/vendors/index` & `purchasing/local-vendors/index` modal approve/reject (`h5`→`h2`), dan `purchasing/reference-prices/_content` preview card (`h3`→`h2`).
  - `ag-grid.blade.php`: `<search data-adasi-grid-find>` diberi `aria-label`; `:search-label` bersih (`table.search.*_label`) di `ga/approvals`, `dept-head/approvals`, dan `supplier-registrations`; `supplier-registrations/index` memakai `<nav aria-label>` dan `role="status"` untuk banner sukses.
  - `local-supplier/purchase-orders/index`: tombol `+ New` berstatus `aria-disabled="true"` diberi `:data-ui-tooltip` agar alasan blokir terbaca lewat fokus keyboard; hardcoded label di `reference-prices/index` dipindahkan ke kamus EN/ID.
- **Security (`security-reviewer`):**
  - `MaterialReferencePriceController::importConfirm()` + `ReferencePriceRuleImportService::commit()`: tambah `'integer'` pada `import_id`, validasi kepemilikan `uploaded_by === actor->id`, dan penguncian `lockForUpdate()` dalam transaksi DB.
  - `DeptHeadApprovalController::resolveDepartmentFilterParam()`: batas departemen untuk non-Finance/non-Admin (`headedActiveDepartmentIds()`, 404 di luar lingkup).
  - `SupplierAuditGridBuilder::resolveSupplierFilter()`: `trim()` dan wajib `isLocalEligible()`; `PurchasingLocalVendorGridBuilder` & `PurchasingLocalVendorController::index()` diselaraskan dengan `User::localEligible()`.
  - `MaterialReferencePriceController`, `SupplierAuditController::gridData()`, `SupplierRegistrationReviewController`, `_attempts_content.blade.php`, `_status_nav.blade.php`, dan `finance/ga-claims/index.blade.php`: validasi skalar/enum dan guard `is_string()` agar parameter array (`?status[]=`, `?search[]=`, `?tab[]=`) mengembalikan 422, bukan HTTP 500.
  - `ExportDownloadController`: menambahkan `AdvanceMonitoringExport::class` ke `LOCAL_EXPORT_CLASSES` agar user Finance dapat melihat dan mengunduh ekspor `finance.ga-advances` miliknya.
- **Temuan Non-Blocking yang Dicatat untuk Tahap Lanjut:**
  - Resource non-Hashid pada model lama (`{rule}` pada `ReferencePriceRule` dan `{request}` pada `SupplierChangeRequest` beserta modal Approve/Reject di Vendor Master) tetap memakai ID integer — sengaja dibiarkan di luar cakupan migrasi command bar agar kontrak API rute lama tidak berubah.
  - Pembersihan opsional controller `AdasiAdvancedExport.destroy()` pada fragment swap `AdasiServerTabs` sebelum DOM replacement (`server-tabs.js`).
  - Lanjut ke **PR-6**: Audit & migrasi keluarga DRP (`D10`), Workbench (`W`, `D9`), dan `local-invoices/filters` + `table` (`gridMode`), lalu cek browser Chrome DevTools MCP (PR-2..PR-6).

## Audit PR-6

Temuan yang menentukan item 7: bila `filter-bar-selector` diisi, grid membaca kriteria dari form eksternal dan mengabaikan `<search data-adasi-grid-find>` (`resources/js/grid/adasi-ag-dom.js:357`). Find + filter bar eksternal tidak bisa digabung tanpa mengubah runtime grid, jadi halaman yang masih punya kriteria tanpa padanan QBE/chip memakai `command-bar` **tanpa** `searchable` dan tetap terikat ke filter bar lamanya.

| View | Controller@method & route | `table_key` | Aksi header -> tujuan | Filter bar -> QBE / chip / X | Export key | Server-tabs | Tes terdampak |
|---|---|---|---|---|---|---|---|
| `finance/drp/paid` + `_paid_table_content` | `Finance\FinanceDrpPaidController@index` / `@gridData` (`finance.drp.paid.index`, `finance.drp.paid.grid-data`) | `finance.drp.paid` | `Dashboard`, `DRP Supplier`, `DRP Claim`, `Overpayment Refund` (+badge) -> `references` (hitungan lebih bayar di `trailing`); 3 `x-ui.metric-card` dihapus; alert lebih bayar `role="status"` (n > 0) di slot `status` `x-ui.grid-page-title` dengan tautan `?overpayment_status=open`; `Export Transfer` tetap di bar seleksi (satu-satunya primary); modal `#markPaidModal-*` / `#drpPaidDynamicModals` di luar `<section>` | `q` -> Find (`search-name="q"`); `type` -> QBE `batch_type` (`eq`); `tab` -> nav server `data-server-tabs-nav` (`aria-current`, `data-tab-count`) + input `scope` preserved; `date_from`/`date_to`, `overpayment_status` -> chip; kolom baru `created_at` (date, filter `date`) | Tidak ada | Ya (`?tab=unpaid\|paid\|all`) | `FinanceDrpPaidTest` (`data-tab-count`, `viewData('metrics')`), `Wave2BBulkGridEndpointsTest`, `GridSingleSearchContractTest` |
| `purchasing/drp/paid` + `_paid_table_content` | `Purchasing\PurchasingDrpController@indexPaid` / `@paidGridData` (`purchasing.drp.paid.index`) | `purchasing.drp.paid` | `Dashboard`, `DRP Supplier`, `DRP Claim` -> `references`; metric-card dihapus; tanpa aksi tulis | sama dengan Finance (tanpa overpayment) | Tidak ada | Ya | `PurchasingDrpReadOnlyTest`, `GridSingleSearchContractTest` |
| `finance/drp/supplier` | `Finance\FinanceDrpController@indexSupplier` (`finance.drp.supplier`, grid `*.supplier.candidates.grid-data`, `*.supplier.batches.grid-data`) | `finance.drp.supplier_candidates`, `finance.drp.supplier_batches` | `Dashboard`, `DRP Claim` -> `references` (grid kandidat); bulk `#drpSupplierCreateForm` & `#btnExportTransfer` tetap di bar seleksi | `supplier_id` (hashid, 404) -> chip; `due_date_from/to` -> QBE `due_date`; `verification_date_from/to` -> QBE `verification_date` (`gte`/`lte`/`between`); filter bar + `bindLive` dihapus | Tidak ada | Tidak | `FinanceDrpCandidatesTest`, `GridSingleSearchContractTest` |
| `finance/drp/ga` | `Finance\FinanceDrpController@indexGa` (`finance.drp.ga`) | `finance.drp.ga_candidates`, `finance.drp.ga_batches` | `Dashboard`, `Payment Vouchers`, `DRP Supplier`, `DRP Paid` -> `references`; alert alur GA tetap; bulk tetap | `q` -> Find; `claim_type` -> QBE `claim_type` (`eq`) | Tidak ada | Tidak | `FinanceDrpCandidatesTest`, `GridSingleSearchContractTest` |
| `purchasing/drp/supplier`, `purchasing/drp/ga` | `Purchasing\PurchasingDrpController@indexSupplier` / `@indexGa` | `purchasing.drp.supplier`, `purchasing.drp.ga` | tombol navigasi -> `references`; alert read-only GA tetap; tanpa aksi tulis | Tidak ada filter bar (QBE saja) | Tidak ada | Tidak | `PurchasingDrpReadOnlyTest` |
| `purchasing/po/consolidate-awards` | `Purchasing\AwardConsolidationController@create` / `@gridData` (`purchasing.purchase-orders.consolidate-awards*`) | `purchasing.po.consolidate_awards` | `Purchase Orders` -> `references`; `#mixedLogisticsWarning`, `[data-consolidate-selected-weight]`, `#awardConsolidationForm` utuh | `search` -> Find; `supplier_id` (hashid, 404) & `currency` -> chip; QBE `supplier` tetap | Tidak ada | Tidak | `Wave2BBulkGridEndpointsTest`, `ItemLevelPoGenerationTest`, `Procurement/PoLogisticsGuardTest`, `PoGenerationKillSwitchTest` |
| `local-supplier/invoices/index` (+ `local-invoices/table`) | `LocalSupplier\InvoiceController@index` / `@gridData` | `local_supplier.invoices` | `Dashboard` -> `references`; `Submit invoice` -> `+ New` (`aria-disabled` + tooltip saat blok audit); banner blok audit -> slot `status` | `q` -> Find; `status` -> QBE `status`; `from`/`to` -> QBE `submitted_at`; `due_from`/`due_to`, `overpayment_status` -> chip (supplier tidak punya `overdue`/`history`/`supplier`) | Tidak ada | Tidak | `LocalInvoiceScopeIsolationTest`, `LocalSupplierOverpaymentTransparencyTest`, `SupplierAuditInvoiceBlockTest` |
| `accounting/invoices/index` (3 route: register, physical-verification, payment-schedule) | `Accounting\InvoiceController@index` | `accounting.local_invoices` | `Dashboard` -> `references`; `x-ui.page-header` -> `x-ui.grid-page-title` | **Filter bar dipertahankan** (`overdue`, `history` tanpa padanan; kandidat allowlist Wave E). Grid `command-bar` tanpa `searchable`, tetap `filter-bar-selector="#invoiceFilterForm"` | Tidak ada | Tidak | `LocalInvoiceTest`, `RegionalInvoiceCalendarDisplayTest` |
| `finance/invoices/index` | `Finance\FinanceInvoiceController@index` | `finance.local_invoices` | `Dashboard`, `Manage DRP` -> `references` | **Filter bar dipertahankan** (`overdue`; Wave E) | Tidak ada | Tidak | `FinanceVerificationV2Test`, `LocalInvoiceRegisterPaymentTermsTest` |
| `finance/master-invoices/index` + `_content` | `Finance\FinanceInvoiceController@masterInvoice` (`finance.master-invoices.index`) | `finance.master_invoices` | `Dashboard` -> `references`; Export (`finance.local-invoices`) -> `<x-export.grid-menu>` + `advanced-modal triggers="external"` di fragmen, di luar `<section>` (filter-selectors & `payment_status` preserved tetap) | **Filter bar dipertahankan** (`overdue`; Wave E); nav status server tetap | `finance.local-invoices` (`LocalInvoiceExportFilters`) | Ya (`?payment_status=`) | `AdvancedExportUiTest`, `PaymentForecastAndReportingTest` |
| Tidak berubah | `accounting/reports/index` (filters tanpa `gridMode`), `accounting/dashboard`, `finance/dashboard`, `local-supplier/dashboard` (table fallback) | - | - | - | - | - | dikunci oleh tes pemisahan di `GridFirstPR6PagesTest` |

### Progres halaman PR-6

| Item | Status | Catatan |
|---|---|---|
| `finance/drp/paid` + `_paid_table_content` | Selesai | D10 penuh; validasi enum tidak peka huruf besar/kecil (regex `/i`) agar tautan lama `?type=supplier` tetap jalan; array -> 422 |
| `purchasing/drp/paid` + `_paid_table_content` | Selesai | read-only, `selectable=false`, tanpa route tulis |
| `finance/drp/supplier` | Selesai | `supplier_id` chip (hashid 404), QBE `due_date`/`verification_date` |
| `finance/drp/ga` | Selesai | Find `q`, QBE `claim_type`, 422 untuk array/enum asing |
| `purchasing/drp/supplier` + `purchasing/drp/ga` | Selesai | References; alert info read-only GA di slot `status` `grid-page-title` |
| `purchasing/po/consolidate-awards` | Selesai | Find `search`, chip `supplier_id`/`currency`; daftar `$suppliers` dihapus dari controller |
| `local-invoices/filters` + `table` (4 pemanggil `gridMode`) | Selesai | Prop opsional `gridCommandBar`, `gridSearchable`, `gridInitialSearch`, `gridInitialFilters`, `gridScopeChips`, `gridCreate` (`href`, `label`, `disabled`, `tooltip`, `describedby`), `gridReferences`, `gridExportKey`, `gridHelp`; default = keluaran legacy. Supplier: migrasi penuh. Accounting/Finance/Master: filter bar tetap (`overdue`/`history` = kandidat allowlist Wave E) |

### Review & hardening pasca-review PR-6 (`PR-6 selesai`)

- **Review subagent (code-reviewer, a11y-architect, security-reviewer):** 0 temuan kritis/tinggi/sedang.
- **Diperbaiki:**
  - Alert info read-only `purchasing/drp/ga` sempat hilang saat konversi; dikembalikan ke slot `status` `x-ui.grid-page-title` (dikunci `GridFirstPR6PagesTest`).
  - `+ New` invoice supplier yang diblokir audit: alasan kini deskripsi persisten (`aria-describedby="supplierAuditInvoiceBlockMessage"` ke paragraf banner), bukan hanya tooltip. Id banner opt-in lewat `supplierAuditBlockMessageId`, jadi `local-supplier/dashboard` dan `purchase-orders/index` tidak berubah.
  - Badge hitungan lebih bayar di menu References `aria-hidden="true"` (kalimat sr-only sudah memuat hitungan; sebelumnya dibaca dua kali).
  - `paidQueryRules()` memakai regex `/i` sehingga `?tab=PAID`, `?type=supplier`, `?overpayment_status=OPEN` tetap 200 seperti sebelum PR-6.
  - `resources/js/app.js`: `adasi:server-tabs:updated` memanggil `AdasiAdvancedExport.initialize(root)` (idempoten per root) agar modal export di fragmen `finance/master-invoices` (dan advances PR-5) aktif setelah swap.
  - `GridCommandBarComponentTest` disesuaikan dengan `aria-label` pada `<search>` (perbaikan D12 PR-5).
- **Dicatat, tidak diubah (pra-ada sebelum PR-6 atau di luar cakupan):**
  - `#mixedLogisticsWarning` (consolidate-awards) ditampilkan dengan toggle `tw:hidden` pada elemen `role="status"`; pembaca layar bisa tidak mengumumkannya. Juga `role` ganda dengan `x-ui.alert`. Ada sejak HEAD.
  - Tombol bulk `Export Transfer` (`finance/drp/supplier`, `ga`, `_paid_table_content`) memakai `disabled` native + `title`; alasan tidak terjangkau keyboard. Ada sejak HEAD; kandidat pola `aria-disabled` + `aria-describedby` di Wave E.
  - `[data-consolidate-selected-weight]` tidak diumumkan (bukan live region). Ada sejak HEAD.
  - Dialog bantuan bawaan `x-ui.ag-grid` berada di dalam `<section>` dengan heading `<h3>` (komponen PR-0); selaraskan dengan D12 di Wave E.
  - Tautan tab `_paid_status_nav` membawa filter saat halaman dimuat; chip yang dihapus pengguna bisa muncul lagi saat pindah tab. Opsi Wave E: tab hanya membawa `q`, atau `server-tabs.js` menggabungkan input scope yang hidup.
  - `AwardConsolidationController::gridData` dan `FinanceDrpController::supplier*GridData` tidak memvalidasi di depan (aman karena guard `is_string`/hashid 404, tetapi input salah diabaikan, bukan 422). Kandidat konsistensi Wave E.
- **Cek browser (8 Desember 2026):** MCP Chrome DevTools gagal tersambung (`CONNECT_TIMEOUT`), jadi dipakai harness loopback pra-autentikasi (`php -S` + Chrome headless sendiri via CDP, GET saja, setiap request di-rollback, tanpa screenshot; dibongkar setelahnya). 18 halaman PR-1..PR-6 (finance, purchasing, local supplier; accounting dilewati karena DB dev tidak punya user accounting) x 1440/1024/390 px:
  - satu `<h1>` per halaman; tidak ada error konsol; tidak ada overflow horizontal di 390 px; tidak ada target command bar/tab/chip di bawah 24x24 px;
  - kontras minimum (light/dark): h1 14,66/16,21; perintah command bar 6,42/9,22; tab server 5,57/7,31; chip 10,91/10,02;
  - filter bar hanya tersisa di `finance/invoices` dan `finance/master-invoices` (sesuai keputusan Wave E); chip `date_from` muncul pada deep link DRP Paid, `?type=supplier` (huruf kecil) dimuat 200;
  - interaksi: tab server DRP Paid memindahkan `aria-current`, fokus tetap di tab, grid boot ulang; Find DRP GA membuka `<search>` dan memfokuskan input; Advanced export… `finance/master-invoices` terbuka setelah swap fragmen (modal di luar `<section>`); urutan Tab di consolidate-awards: navigasi -> command bar -> header kolom, semua dengan cincin fokus;
  - baris AG Grid dirender (DRP Paid `tab=all` 12 batch + baris total; invoice supplier 2 baris + total);
  - **belum dicek:** pembaca layar sungguhan, dan `+ New` invoice dalam keadaan diblokir audit (DB dev tidak punya audit lewat deadline; dikunci oleh `GridFirstPR6PagesTest`).
  - Catatan: dialog bantuan/personalisasi bawaan `x-ui.ag-grid` berada di dalam `<section>` (komponen PR-0; lihat butir Wave E di atas). `components/ui/ag-grid.blade.php` sedang diubah sesi paralel (mtime 8 Des 20:40, diff +347/-41); satu request sempat 500 `Undefined variable $shortcutGroups` saat berkas itu sedang ditulis, lalu 200 setelahnya.
- **Langkah berikut:** Wave E (lihat tabel Status) setelah cek browser.

Laporan akhir: apa yang berubah, verifikasi yang benar-benar dijalankan, dan risiko/hal terbuka. Bila skill `modern-web-guidance` dipakai, tutup dengan bagian `### Modern Web Guidance` berisi kutipan verbatim dari guide yang di-retrieve ulang. Cek browser (Chrome DevTools MCP, 1440/1024/390 px, light/dark, keyboard-only) untuk PR-2..6 juga menunggu akhir PR-6.

# Grid-First Filter Contract — Rencana Implementasi

> Cakupan: seluruh halaman AG Grid yang masih memiliki filter bar di atas grid (30 view Blade terverifikasi + partial `local-invoices/filters`), dengan **Purchase Orders sebagai pilot**. Keputusan Anda: *Grid-first* (A1), *export prefill dari state grid* (A2), *semua halaman dalam satu rangkaian PR* (A3).

![Kondisi saat ini — Purchase Orders](/C:/Users/BAHRIALGI/.gemini/antigravity/brain/a56beaa5-fe8e-41c5-b959-63e769ec322c/.user_uploaded/media_1796689344036_2d4b8608.png)

## 1. Goal Description

Setelah tabel dimigrasi ke AG Grid (QBE row, Views, Columns, saved views), halaman daftar masih membawa "sisa" panel lama: filter bar (search + dropdown Status/Supplier + Reset) yang **menggandakan** filter kolom QBE. Hasilnya tiga lapis kontrol di atas data (header halaman → filter bar sticky → toolbar grid → baris QBE), dua sumber state filter, dan dua jalur reset.

Rencana ini menjadikan **grid sebagai satu-satunya permukaan filter** dengan satu model state, satu strip chip, dan satu "Clear all".

### Temuan (semua `[Verified]` dari kode/git, bukan dari eksekusi runtime)

| # | Temuan | Bukti |
|---|---|---|
| F1 | Dua permukaan kartu bertumpuk (filter bar `sticky` + kartu grid) di atas data | `purchasing/po/index.blade.php` L33–84 & L87–116 |
| F2 | **Dua sistem state independen.** Filter bar → `state.search` + `state.extraParams`; QBE → `state.filters`. Backend menggabungkannya dengan AND, jadi "Overdue" (dropdown) + "Completed" (QBE) menghasilkan set kosong tanpa penjelasan | `adasi-ag-columns.js` `readExternalFilterBarState`; `PurchaseOrderController::gridData` L79–112 (`validated()` + `applyPoStatusCriterion`) |
| F3 | Saved views hanya menyimpan QBE/sort/kolom/MMT — **filter dropdown tidak ikut tersimpan**, sehingga view "PO Overdue" tidak bisa dibuat | `adasi-ag-personalize-state.js` L505; `TableViewRegistry::sanitizeStateForRead` |
| F4 | Filter tanggal PO hanya berupa dua `<input hidden>` tanpa UI; `created_at` tidak `filterable` | `po/index.blade.php` L41–42; `gridColumnMap()` L394–399 |
| F5 | Deep-link dashboard `arrival=this_week` **diabaikan diam-diam** (tidak ada handler di controller/Grid/`PurchaseOrderExportFilters`) | `purchasing/dashboard.blade.php` L160 + grep |
| F6 | Export membaca `#filter_*` dari DOM. Menghapus dropdown tanpa menyambung ulang = export kehilangan filter tanpa error. Filter QBE-only (Period, PR, Remark, Total, ETA) **sudah hari ini tidak ikut export** (export ≠ isi grid) | `po/index.blade.php` L19–25; `advanced-export.js` `currentFilters()` L252–281 |
| F7 | Pola ganda ini sistemik: **30 view** memakai `<x-ui.filter-bar>` + `<x-ui.ag-grid>`; 58 `table_key` terdaftar | inventaris statik (lampiran A) |
| F8 | Konflik dokumen: `DESIGN.md` baris 210/215 masih mewajibkan filter-bar + chip; rencana 20 Nov (`filter_panel_audit…md`) mendahului AG Grid (7 Des) | dibaca langsung; **akan diamandemen, bukan diabaikan** |
| F9 | Pane master sempit: sel QBE **Status terpotong** ("STATU") di belakang kolom Action yang di-pin; kolom ETA tersembunyi di antaranya | screenshot + `gridColumnDefinitions()` `[Inferred]` |
| F10 | Dua bar sticky bertumpuk (filter bar + header grid) | `:sticky="true"`; panduan *content-first noise reduction*: jangan menumpuk bar sticky |
| F11 | Working tree **273 berkas berubah/untracked** (236 modified, 26 untracked) pada branch `infor-ln-table-standardization`, termasuk `resources/js/grid/*` | `git status` |

> [!WARNING]
> **Prasyarat F11:** baseline harus dikunci (commit/branch/stash atas keputusan Anda) sebelum PR-0 dimulai. Saya tidak akan melakukan operasi git tanpa instruksi (AGENTS.md).

> [!NOTE]
> Koreksi angka: pertanyaan ke-3 menyebut "~35 halaman". Hasil inventaris yang benar: **30 view** dengan filter-bar+grid, 11 view sudah *grid-first* (tanpa filter bar), dan 5 menu invoice berbagi satu partial.

## 2. Desain Target

### 2.1 Klasifikasi kontrol (aturan kontrak)

| Kelas | Definisi | Nasib |
|---|---|---|
| **S** Search | Pencarian lintas-kolom (`search`/`q`) | Satu input di **header grid**, `<search>` landmark, chip `Search: …` |
| **M** Mirrored | Kontrol punya padanan kolom yang `filterable` di `TableViewRegistry` | **Dihapus.** Filter lewat QBE; akses cepat via *Quick views*; deep-link dihidrasi ke QBE |
| **X** Scope | Tidak punya padanan kolom (ID eksak dari konteks, toggle, relasi lintas entitas) | Dipertahankan **di dalam kartu grid** (slot `filters`), maks. 2 per halaman, tampil sebagai chip yang sama |
| **T** Tab/Context | `x-ui.tab-list` / server-tabs | Tidak berubah |

Satu `Clear all` membersihkan S + X + QBE. Tombol Reset terpisah dihapus.

### 2.2 Wireframe Purchase Orders (target)

```
Purchasing
Purchase Orders                         [Advanced Export][Quick Export][Consolidate Selected Items]
Track supplier orders…
┌──────────────────────────────────────────────────────────────────────────────────┐
│ 🔍 Search PO, supplier, PR…        [Views: Overdue ▾][Columns][Column Filters][↻][⌨] │
│ Active filters: Status: Overdue ×  Supplier contains "Sumi" ×  Search "001" ×  Clear all │ ← hanya saat aktif
├──────────────────────────────────────────────────────────────────────────────────┤
│ PURCHASE ORDER │ SUPPLIER │ STATUS │ PERIOD │ PR │ TOTAL IDR │ ETA │ REMARK │ ACTION │
│ [Filter… ][A]  │ [Filter…]│ [All ▾]│  …                                              │
└──────────────────────────────────────────────────────────────────────────────────┘
```

### 2.3 Alur state (satu sumber kebenaran)

```mermaid
flowchart LR
  subgraph Sebelum
    FB["Filter bar: search/status/supplier"] -->|"state.search + extraParams"| REQ1["grid-data"]
    QBE1["QBE row"] -->|"state.filters"| REQ1
    REQ1 -->|"AND (bisa kosong)"| ROWS1["Rows"]
  end
  subgraph Sesudah
    SRCH["Header search"] --> ST["Satu state grid: search + filters + scope"]
    QBE2["QBE row"] --> ST
    QV["Quick views"] --> ST
    DL["Deep-link URL (divalidasi allowlist)"] --> ST
    ST --> CH["Satu strip chip + Clear all"]
    ST --> REQ2["grid-data"]
    ST --> EXP["Export prefill (peringatan filter yang tak terpetakan)"]
  end
```

### 2.4 Keputusan desain dan alternatif yang ditolak

| Opsi | Keputusan | Alasan |
|---|---|---|
| Hapus dropdown, QBE + Quick views + chip (A1) | **Dipilih** | Menghilangkan F1–F3, F10; memakai infrastruktur yang sudah ada (QBE, saved views, chips) |
| Sinkron dua arah dropdown ⇄ QBE | Ditolak | Dua kontrol untuk satu filter tetap membebani layar dan menambah kode sinkronisasi di 30 halaman |
| Pertahankan apa adanya | Ditolak | F2 (hasil kosong membingungkan) tetap ada |
| QBE row tertutup default | Tidak dipilih (default tetap **terbuka**) | Konvensi Infor LN dan `DESIGN.md`; chip sudah menjawab "kenapa hanya 14 baris?" |
| Roving-tabindex/`focusgroup` toolbar | **Ditunda** | `focusgroup` masih Limited availability (di luar kebijakan Baseline Widely available proyek) |

## 3. User Review Required

> [!IMPORTANT]
> **Perubahan perilaku yang terlihat pengguna** (perlu persetujuan eksplisit): dropdown Status/Supplier dan tombol Reset **hilang** di ±22 halaman; status cepat pindah ke menu *Views → Quick views*. Pengguna yang terbiasa dropdown akan perlu satu klik tambahan.

> [!IMPORTANT]
> **Semantik Supplier berubah di PO.** Dropdown memfilter ID eksak; QBE `supplier_name` memakai *contains* (teks). Deep-link `supplier_id=<hash>` tetap eksak lewat **scope chip** (X). Nama supplier yang mirip dapat ikut terfilter saat dipilih lewat QBE.

> [!WARNING]
> **Export:** filter QBE tanpa padanan di skema export (Period, PR, Remark, Total, ETA) tetap tidak ikut export (perilaku saat ini), tetapi kini **diperingatkan** di modal. WYSIWYG penuh (opsi B2) tidak dipilih karena perubahan kontrak backend lebih besar.

## 4. Open Questions

1. **Baseline git (F11):** commit/branch/stash apa yang Anda inginkan sebelum PR-0?
2. **Opsional, default OFF — rapikan header halaman:** (a) ganti label "Consolidate Selected Items" (tautan ke halaman lain, tanpa pilihan di halaman ini) menjadi "Consolidate Awards"; (b) gabung *Advanced Export* + *Quick Export* menjadi satu split-button. Ingin dimasukkan ke Wave E?
3. **Urutan kolom default PO** (Status setelah Supplier, Remark paling kanan) untuk mengatasi F9 — hanya memengaruhi pengguna tanpa layout tersimpan. Setuju?

## 5. Proposed Changes

### 5.1 Fondasi (PR-0)

#### [MODIFY] `resources/views/components/ui/ag-grid.blade.php`
- Props baru: `searchable` (bool, default `false`), `searchPlaceholder`, `searchLabel`, `initialFilters` (map `col → criterion`), `scopeLabels`, `quickViews`.
- Header: `<search aria-label>` + `<input type="search" data-adasi-grid-search>` (label `tw:sr-only`, `enterkeyhint="search"`, `autocomplete="off"`, `maxlength="200"`), diikuti kontrol yang sudah ada. Slot `filters` (kelas X) tetap di dalam `<header>`.
- `filter-bar-selector` **tetap didukung selama rollout** (kompatibilitas), dihapus di Wave E.
- Semua JSON memakai `JSON_HEX_*` (sudah ada); tidak ada `<script>` inline baru.

#### [NEW] `resources/js/grid/adasi-ag-search.js`
Binding input header → `state.search` (debounce 300 ms via `scheduleDebouncedReload`, Enter = langsung, Esc = hapus). Hanya `textContent`/`value`; tanpa `innerHTML` (dijaga `GridSingleSearchContractTest`). Pintasan `/` diarahkan ke `[data-adasi-grid-search]`.

#### [NEW] `resources/js/grid/adasi-ag-quick-views.js`
Render bagian *Quick views* di menu Views (pola `AdasiDropdown`), terapkan lewat `mapGridFiltersToAgModel` + `setFilterModel`. Label tombol Views menampilkan quick view aktif bila filter ternormalisasi sama persis.

#### [MODIFY] `adasi-ag-qbe.js` (`syncQbeFilterChips`), `adasi-ag-interactions.js`, `adasi-ag-grid.js`
- Chip terpadu: `Search: …`, chip scope, chip QBE; satu `clearAllGridFilters()` (menyentuh `state.search`, `state.extraParams`, `state.filters`).
- Setelah chip dihapus, fokus pindah ke chip berikutnya atau input search (WCAG 2.4.3).
- `getExportState()` → `{ search, filters, extraParams, labels }`.
- Hidrasi `initialFilters` **sebelum** request pertama (tepat satu request awal; ada tes).
- Presedensi: **URL deep-link > default saved view > kosong**.
- Setiap berkas tetap < 800 baris (diuji arsitektur).

#### [NEW] `app/Support/Grid/GridDeepLinkFilters.php` (~120 baris)
```php
final class GridDeepLinkFilters
{
    /** @return array{filters: array<string,array>, scope: array<string,string>, ignored: list<string>} */
    public static function fromRequest(Request $request, string $tableKey, array $map): array;
}
```
- Allowlist dari `TableViewRegistry::definition($tableKey)['filter_specs']`; enum divalidasi terhadap `allowed_values`; operator hanya dari `GridFilterCriterion::OPERATORS`; panjang dibatasi; parameter tak dikenal **diabaikan dan tidak pernah dipantulkan**.
- Dipakai di `index()` tiap controller; `gridData()` tetap menerima parameter lama (kompat export/deep-link).

#### [MODIFY] `app/Support/Grid/TableViewRegistry.php`
Kunci opsional `quick_views` (`[['key','label_key','filters'=>[col=>criterion]]]`), divalidasi terhadap `filter_specs` saat `ssrPayload`. Default untuk tabel ber-enum `status`: "All" + ≤6 nilai. **Tanpa migrasi DB.** Perubahan filterable PO: tambah `created_at` (date, between).

#### [MODIFY] `resources/js/advanced-export.js` + `resources/views/components/export/advanced-modal.blade.php`
Props `grid-source` dan `grid-map`. `currentFilters()` menggabungkan: URL < `initialFilters` < selector DOM (lama) < state grid. Filter QBE tak terpetakan → elemen `[data-export-grid-warning]` (`role="status"`, `textContent`). Pemetaan supplier hanya bila label cocok persis; selain itu diperingatkan. **Server tidak berubah**: `PurchaseOrderExportFilters::validated()` tetap memvalidasi ulang semuanya.

#### [MODIFY] `lang/{en,id}/table.php` (+ `purchasing.php` bila perlu)
Kunci berpasangan: placeholder/label search, `quick_views`, chip search/scope, `clear_all`, peringatan export. Dijaga `TranslationParityTest`.

---

### 5.2 Pilot — Purchase Orders (PR-1)

#### [MODIFY] `resources/views/purchasing/po/index.blade.php`
- Hapus `<x-ui.filter-bar>`, dropdown, hidden date, dan blok `@push('scripts')` inline (membuang satu inline script ke arah CSP ketat).
- `<x-ui.ag-grid searchable … :initial-filters="$deepLink['filters']" :scope-labels="$deepLink['scope_labels']" …>`.
- `x-export.advanced-modal`: `grid-source="#poGrid"` + `grid-map` (`status`→QBE `status eq`, `search`→`@search`, `start_date`/`end_date`→`created_at between`, `supplier_id`→cocokkan label supplier).

#### [MODIFY] `app/Http/Controllers/Purchasing/PurchaseOrderController.php`
- `index()`: `GridDeepLinkFilters::fromRequest()`; `status` → QBE; `supplier_id` (hash) → scope chip. Lookup label supplier **hanya setelah** `PurchaseOrderExportFilters::validated()` (404 untuk integer mentah dipertahankan, role harus `supplier`).
- `gridColumnMap()`: `created_at` → `filterable: true`; `gridColumnDefinitions()`: kolom `created_at` (tipe date, default tersembunyi); urutan default Status setelah Supplier **(bila Q3 disetujui)**.
- `parameter arrival=this_week` (F5): diputuskan terpisah — usulan: hapus dari dashboard (no-op saat ini) atau implementasikan sebagai filter ETA `between`. **Tidak diubah diam-diam.**

#### [MODIFY] `tests/Feature/Architecture/GridSingleSearchContractTest.php`
Kontrak berganti: tepat satu `type="search"` per halaman grid; PO dikeluarkan dari daftar `filter-bar-selector`.

---

### 5.3 Rollout per Gelombang (satu rangkaian PR, urut)

Legenda: **S** search → header grid · **M ✔** dihapus, kolom terverifikasi `filterable` di `TableViewRegistry` · **⚠** belum ada padanan kolom → tambah `filterable` di `GridColumnMap`+registry **atau** pertahankan sebagai **X** (diputuskan saat audit per halaman) · "teks" = padanan hanya pencarian teks (*contains*).

| Wave | View (`table_key`) | S | M ✔ | Residual (⚠ / X) |
|---|---|---|---|---|
| **A** Purchasing | `purchasing/po/index` (purchase_orders) | ✔ | status; supplier (teks); created (baru) | scope `supplier_id` (deep-link) |
| | `purchasing/pr/index` | ✔ | status; period (teks) | — |
| | `purchasing/shipments` | ✔ | status; supplier (teks); shipment_date | — |
| | `purchasing/quotations` | ✔ (pr_number) | status; supplier; currency; submitted_at | — |
| | `purchasing/po/consolidate-awards` | ✔ | supplier | currency ⚠ (X) — halaman alur-pilih |
| | `purchasing/reference-prices/_content` (3 grid) | ✔ | po_status; shape; status | source, currency ⚠ |
| | `purchasing/supplier-audits/_queue_content` | + (baru) | period_label; supplier | — |
| | `purchasing/local-vendors` | ✔ | vendor_category; is_pkp | — |
| | `qc/inspections` | — | status (tab History) | — |
| **B** Supplier | `supplier/po`, `supplier/shipments`, `supplier/quotations/period` | ✔ | status; shipment_date | — |
| | `local-supplier/purchase-orders` | ✔ | status; po_date | — |
| | `supplier-registrations/_attempts_content` | ✔ | — | status nav (T) tetap |
| **C** Finance/GA/Local | `local-invoices/filters` + `table` (5 menu, server-tabs) | ✔ | *belum diaudit* | wajib audit khusus server-tabs |
| | `finance/local-procurement` (index + `_gr_table`) | ✔ | status; supplier; po_date | — |
| | `finance/overpayments` | ✔ | status; supplier; recorded_at | — |
| | `finance/vendors` | ✔ | vendor_category; is_pkp | — |
| | `finance/ga-claims` | ✔ | status; employee_name | — |
| | `finance/ga-claims/advances/_content` | ✔ | advance_category; disbursed_on | department ⚠, overdue (X toggle) |
| | `finance/drp/supplier` | — | due_date; verification_date | supplier_id ⚠ (kolom = payee_account) → X |
| | `finance/drp/ga` | ✔ | claim_type | — |
| | `payment-vouchers/_content` (2 tab) | ✔ | status; claim_type; tanggal | department (claims) ⚠, payee_type ⚠, payee_department ⚠ |
| | `ga/approvals`, `employee/claims` | ✔ | claim_type; status | — |
| | `dept-head/approvals/_content` | ✔ | claim_type | department ⚠, category ⚠ |
| | `ga/employees` | ✔ | department; status | — |
| **D** Admin | `admin/users` | ✔ | role; status | — |
| | `admin/auth-audit-logs` | ✔ | event; user_name; created_at | — |
| | `admin/material-hs-code` (2 grid) | ✔ | status; kategori; density; manufacturer; shape | — |
| **E** Penutup | hapus `filter-bar-selector` untuk grid; amandemen dokumen; (opsional Q2) | | | |

11 view tanpa filter bar (claims, periods, drp Purchasing×3, vs_best, outstanding, supplier claims, price-history) sudah *grid-first* dan **tidak diubah**.

### 5.4 Penutup & dokumentasi (Wave E)

#### [MODIFY] `AGENTS.md`, `DESIGN.md` (§6.2, baris 210/215), `CLAUDE.md`
Tambah *Grid-First Filter Contract*; nyatakan rencana 20 Nov **digantikan untuk halaman grid**; `filter-bar` tetap untuk non-grid (Tier 2 `x-ui.data-table`, query bar analitik). Salinan rencana ini ditaruh di `docs/plans/GRID-FIRST-FILTER-CONTRACT-PLAN.md` (bukan root).

#### [NEW] `tests/Feature/Architecture/GridFirstFilterContractTest.php`
Memindai seluruh view `x-ui.ag-grid`: maks. satu input search; `<x-ui.filter-bar>` hanya pada allowlist eksplisit; tidak ada `<select>` di header grid yang namanya terdaftar sebagai kolom `filterable` (kecuali kelas X terdaftar).

## 6. Analisis Keamanan, Aksesibilitas, dan Risiko

### Keamanan (`frontend-security-coder`, `backend-security-coder`)
- **Tanpa endpoint/route baru.** Auth, role, scope, `Gate` tidak berubah; `gridData` tetap memvalidasi seluruh kriteria QBE terhadap `GridColumnMap` (allowlist) pada tiap request.
- **Input URL tidak dipercaya:** allowlist + validasi enum + batas panjang; parameter tak dikenal dibuang; tidak ada refleksi ke DOM/atribut/JSON tanpa `JSON_HEX_*`.
- **IDOR:** `supplier_id` tetap hashid; integer mentah → 404 (tes ada di `PurchaseOrderGridEndpointTest` L133–138, dipertahankan); label supplier hanya dari pemilik yang sudah tervalidasi.
- **XSS:** chip/menu/peringatan hanya `textContent`; kontrak "nol `innerHTML`" di `resources/js/grid` tetap diuji.
- **CSP:** satu inline `<script>` PO dihapus; tidak ada inline baru.
- **Export:** nilai prefill dari klien selalu divalidasi ulang oleh `PurchaseOrderExportFilters`; batas baris/preview tetap.
- **DoS/cache:** search ≤ 200 (klien) / 255 (server), `in` ≤ 50, debounce 300 ms; kunci cache total 60 dtk di-hash dari filter tervalidasi.
- **Log:** nilai filter tidak dicatat.

### Aksesibilitas WCAG 2.2 AA (`accessibility`)
- Search: `<search>` landmark + label `sr-only`; `/` memfokus input; chip dalam `role="group"` + live region sopan (`data-adasi-grid-live`) yang menyebut jumlah filter & hasil.
- Target ≥ 24×24 px (2.5.8); fokus pindah terkelola setelah hapus chip (2.4.3); tombol Column Filters tetap `aria-pressed` berlabel stabil.
- **Menghapus bar sticky ganda memperbaiki risiko 2.4.11** (fokus tertutup bar sticky).
- 3.3.7 *Redundant Entry*: Quick views, hidrasi deep-link, dan export prefill mencegah pengisian ulang.
- Reflow (1.4.10): header membungkus; search penuh lebar < 640 px. Tabel 2-D boleh scroll horizontal, namun F9 diatasi lewat urutan kolom/Quick views.

### Heuristik UX (`design-ux`) — prediksi, **bukan** audit
Tingkat 1 (status sistem) ↑ chip selalu terlihat; 4 (konsistensi) ↑ satu pola di 30 halaman; 6 (recognition) ↔ status cepat pindah ke menu (risiko discoverability → label tombol Views menampilkan view aktif); 8 (minimalis) ↑ satu kartu, tanpa bar sticky ganda. Skill mewajibkan penilai terpisah (lihat verifikasi).

### Risiko
| Risiko | Dampak | Mitigasi |
|---|---|---|
| Export kehilangan filter diam-diam | Data salah di Excel | `grid-map` + peringatan + tes per halaman ber-export |
| Deep-link rusak (≈20 tautan, lampiran B) | Dashboard menunjuk daftar tak terfilter | `GridDeepLinkFilters` + tes paritas per tautan |
| Default saved view bentrok dengan deep-link | Filter tak terduga | presedensi URL > default view, chip selalu tampil |
| Request ganda saat hidrasi | Beban + kedip | tes "tepat satu request awal" |
| Blast radius 30 view | Regresi massal | pilot PO dulu; per-wave PR terpisah; `filter-bar-selector` kompat sampai Wave E; rollback = revert PR wave |
| Audit kolom ⚠ salah klasifikasi | Filter hilang | audit per halaman sebelum menghapus kontrol; bila ragu → kelas X |

## 7. Verification Plan

### Otomatis (dijalankan serial; satu suite pada satu waktu — DB `adasi_portal_test`)
```powershell
php artisan test --filter=GridSingleSearchContractTest
php artisan test --filter=GridFirstFilterContractTest
php artisan test --filter=PurchaseOrderGridEndpointTest
php artisan test --filter=AdvancedPurchaseOrderExportTest
php artisan test --filter=AdvancedExportUiTest
php artisan test --filter=TableCoreUiContractTest
php artisan test --filter=MmtWorkspaceTest
php artisan test --filter=TranslationParityTest
php artisan test --filter=Wave1AImportGridEndpointsTest
php artisan test --filter=Wave2ALocalCoreGridEndpointsTest
php artisan test --filter=UserTableViewPolicyTest
node --test tests/js/adasi-ag-grid.test.mjs tests/js/adasi-ag-personalize.test.mjs tests/js/filter-bar.test.mjs tests/js/density-contract.test.mjs tests/js/text-contrast.test.mjs tests/js/tailwind-build.test.mjs
npm.cmd run build
vendor/bin/pint --test <berkas PHP yang diubah>
```
Tes baru: `PurchaseOrderGridFirstIndexTest` (tanpa select Status/Supplier, header search ada, deep-link `?status=` → filter awal, status tak valid diabaikan, `supplier_id` mentah 404), `DeepLinkParityTest` (lampiran B), `TableViewRegistryQuickViewsTest`, `tests/js/adasi-ag-search.test.mjs`, `tests/js/advanced-export-grid-state.test.mjs`.

### Peninjauan independen (aturan proyek + `design-ux` Rule 0)
`code-reviewer`, `security-reviewer`, `typescript-reviewer` (JS), `a11y-architect`, dan satu penilai UX **terpisah dari pembuat** pada render default PO (1440 px, 1024 px split MMT, 390 px; light/dark; 5 accent preset).

### Manual (oleh Anda)
Keyboard-only (Tab, `/`, Esc, Enter); satu pembaca layar (NVDA/VoiceOver); klik tiap tautan dashboard (lampiran B); Quick/Advanced Export dengan filter QBE aktif.

> [!NOTE]
> **Belum diverifikasi saat ini:** tidak ada tes/aplikasi yang dijalankan; keberadaan kolom per halaman diverifikasi pada daftar `filterable_columns` registry, bukan pada definisi kolom visibel tiap view; perilaku visual (F9) dari screenshot saja; audit `local-invoices/filters` belum dilakukan.

---

## Lampiran A — Inventaris kontrol per view (ekstraksi statis)
Dihasilkan dari `resources/views/**` (41 view `x-ui.ag-grid`): lihat `scratch/inventory.txt` dan `scratch/registry.txt` di folder artefak ini.

## Lampiran B — Paritas deep-link yang wajib lulus
| Sumber | Tujuan | Parameter |
|---|---|---|
| `purchasing/dashboard` L136/144 | PR | `status=submitted`, `status=bidding` |
| `purchasing/dashboard` L152 | PO | `status=active` |
| `purchasing/dashboard` L160 | PO | `status=active&arrival=this_week` (`arrival` no-op, F5) |
| `PurchasingController` L114/130 | PR, PO | `status=completed`, `status=waiting_qc` |
| `finance/dashboard` L37–65, `accounting/dashboard` L56, `local-supplier/dashboard` L57/71 | Invoice (server-tabs) | `status=WAITING_PHYSICAL_DOCUMENT/UNDER_VERIFICATION/NEED_REVISION/READY_TO_PAY/PAID/COMPLETED` |
| `ga/dashboard` L39 | Employees | `status=active` |
| `finance/drp/show` L145, `finance/vouchers/show` L14 | DRP Paid | `q=<batch_number>` |
| `finance/drp/show` L295/302/344 | Overpayments | `q=<invoice/item reference>` |
| `supplier-registrations/_status_nav` L13 | Registrations | `status`, `search` |

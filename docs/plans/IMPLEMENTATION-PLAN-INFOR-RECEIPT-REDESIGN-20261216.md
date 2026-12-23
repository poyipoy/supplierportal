# Implementation Plan: Redesign Halaman Print Receipt Menyerupai Infor LN

- **Tanggal:** 2026-12-16
- **Status:** READY FOR AGENT EXECUTION
- **Companion Prompt:** `docs/plans/PROMPT-INFOR-RECEIPT-REDESIGN-20261216.md`
- **Target Halaman:**
  - `resources/views/local-supplier/invoices/receipt.blade.php` (`lspinv4200m000`, `fininv4200m000`, `accinv4200m000`)
  - `resources/views/ga/claims/receipt.blade.php` (`gaclms4200m000`)
- **Referensi Desain Utama (`INFOR REFERENCE/`):**
  - `INFOR REFERENCE/Screenshot 2026-12-12 105719.png` (`tdpur2502m000` - toolbar + compact context strip + underline tabs + `General` left fields | `Picture` right visual)
  - `INFOR REFERENCE/Screenshot 2026-12-11 132701.png` (`tccom4100s000` - toolbar + underline tabs + `General | Picture | Text` group pattern)
  - `INFOR REFERENCE/Screenshot 2026-12-11 132750.png` (`tdpur2600m000` - right-aligned colon-delimited label rows, hairline dividers, zero nested rounded cards)

---

## 0. Dokumen Wajib & Urutan Precedence

Sebelum menyentuh file apa pun, agent pelaksana **wajib** membaca dokumen proyek berikut sesuai urutan prioritas:
1. `AGENTS.md` (aturan proyek, two-core separation, hashids, `BusinessTime`, `UI_FLUSH_LAYOUT_ENABLED`, UI Language Policy, daftar perintah verifikasi).
2. `CLAUDE.md` (termasuk aturan `graphify query` sebelum grep dan `graphify update .` setelah selesai edit kode).
3. `claudes-cognitive-framework-for-laravel-development.md` (metodologi verifikasi request lifecycle, authorization, concurrency, blast radius).
4. `DESIGN.md` (aturan `--md-*` / `--ui-*`, prefix `tw:`, larangan di `resources/css/flush/*.css`, Ghost Allow-List, button governance, WCAG 2.2 AA).
5. `resources/views/components/ui/CLAUDE.md` (kontrak `<x-ui.*>`, Lucide icon via `<x-ui.icon>`, aturan Flush branching).

---

## 1. Audit Visual & Akar Masalah

### 1.1 Gap Visual pada Halaman Saat Ini

Halaman HTML Receipt (`local-supplier/invoices/receipt.blade.php` dan kembarannya `ga/claims/receipt.blade.php`) sebelumnya dikecualikan secara eksplisit pada wave Flush Workspace (`docs/plans/IMPLEMENTATION-PLAN-INFOR-FLUSH-WORKSPACE-20261209.md:201` dan `tests/js/flush-surface-css.test.mjs:129`), sehingga tetap memakai markup card legacy di dalam Workspace Shell:

| Elemen | Kondisi Saat Ini (`media_1797403258443_9611244e.png`) | Target Infor LN (`tdpur2502m000` / `tccom4100s000`) |
|---|---|---|
| Container Root | `<div class="local-invoice-receipt tw:max-w-2xl tw:mx-auto tw:my-6">` menyisakan ruang kosong besar kiri-kanan | `<x-ui.record-workspace variant="single" class="local-invoice-receipt">` penuh edge-to-edge selaras shell |
| Header & Aksi | `<x-ui.page-header>` mode band di dalam kotak sempit `max-w-2xl` | `<x-ui.page-header variant="toolbar">` menyatu penuh di atas dengan bar perintah Infor (`Save/Delete` disabled, `Refresh`, `Navigate`, `References v`, dan flat process actions) |
| Duplikasi Aksi | `local-supplier/invoices/receipt.blade.php:120-140` mengulang 3 tombol yang sama persis di bawah card | Dihapus total; cukup 1 command bar konsisten di toolbar atas (persis `finance/vouchers/show.blade.php` & `qc/inspections/show.blade.php`) |
| Identitas Entitas | Judul `<x-ui.card :title="...">` menjadi kotak card ber-border & berbayang | Strip konteks ringkas `.ui-record-line-context` tepat di bawah toolbar (Receipt No., Document Ref, Entity ADASI) + single underline tab `Receipt` |
| Tabel Metadata | `<dl class="tw:grid tw:grid-cols-12 ...">` label rata kiri, font kecil `tw:text-ui-xs`, `tw:text-primary` pada nomor receipt | `<x-ui.record-columns :count="2">` + `<x-ui.record-fields>` -> `.ui-record-field` dengan label rata kanan berakhiran `:` (`.ui-record-field__label::after`), `ui-tabular-nums`, dan `tw:text-primary-text` |
| Area QR Code | Kotak abu-abu membulat `tw:bg-surface-container tw:rounded-lg tw:border` | Group kanan `Picture` (`.ui-record-group` + `.ui-receipt-qr`) flat, radius tajam `var(--md-shape-xs)`, dengan quiet-zone `.ui-receipt-qr__frame` aman di Light & Dark Mode |
| Catatan Penting | Box abu-abu `tw:bg-surface-container tw:rounded-sm` di dalam card | Full-width group bawah `Important Notes` (ala group `Text` pada `tccom4100s000`) via `<x-ui.record-columns :count="1">` + `.ui-receipt-notes` |
| Flash Success (`session('success')`) | `<div class="tw:rounded-ui-md tw:border tw:border-success/40 ...">` tulisan tangan | `<x-ui.alert tone="success" :band="true" class="ui-receipt-status-alert" ...>` (full-width band di Flush, bordered box di Card, hidden saat print) |

### 1.2 Mengapa Kedua File Receipt Harus Diselaraskan Bersama

Pencarian `resources/views/**/*receipt*.blade.php` hanya menemukan 4 view:
1. `resources/views/local-supplier/invoices/receipt.blade.php` (HTML screen receipt invoice)
2. `resources/views/ga/claims/receipt.blade.php` (HTML screen receipt klaim GA)
3. `resources/views/pdf/local-invoice-receipt.blade.php` (Dompdf PDF)
4. `resources/views/pdf/ga-claim-receipt.blade.php` (Dompdf PDF)

Keduanya (`local-supplier/invoices/receipt.blade.php` dan `ga/claims/receipt.blade.php`) sama-sama memakai wrapper `.local-invoice-receipt`, aturan `@media print` yang sama di `resources/css/app.css:7106-7120`, dan pengecualian regex tunggal `/receipt\.blade\.php$/` di `tests/js/flush-surface-css.test.mjs:129`. Mengerjakan keduanya dalam 1 pass memungkinkan penghapusan total pengecualian `/receipt\.blade\.php$/` secara bersih.

---

## 2. Direction, Dials, Evidence Contract & Anti-Slop Hard Gate

### 2.1 Design Read & Dials
- **Design Read:**
  1. **Pengguna & Momen:** Supplier lokal maupun staf internal Finance/Accounting/Purchasing/GA meninjau bukti tanda terima digital tepat setelah pengajuan atau sebelum menyerahkan dokumen fisik ke kasir.
  2. **Estetika Referensi:** Infor LN 10x single-record session (`tdpur2502m000` + `tccom4100s000`), Material 3 Flush tonal surface datar, divider hairline 1px, kepadatan tinggi yang tenang tanpa card bertumpuk.
  3. **Hierarki Fokus:** Command toolbar atas (aksi navigasi & cetak PDF) -> strip konteks identitas dokumen -> 2 kolom seimbang (`General` metadata terstruktur rata-kanan di kiri, `Verification QR` ala `Picture` di kanan) -> `Important Notes` full-width di bawah (`Text` group).
  4. **Edge Teknis Paling Kritis:** Menghilangkan card membulat & batas lebar sempit **tanpa** merusak kontrak tes regional invariance, regex `<dl>` pertama pada GA receipt, route navigation lintas 4 portal, kontras `tw:text-primary-text` di 10 tema, scanability QR pada Dark Mode, serta tata letak cetak `@media print`.
- **Dials:** `ENERGY 2` | `RHYTHM 2` | `MOTION 1` (enterprise ERP ledger precision; transisi CSS minimal hanya pada state hover/focus yang tunduk pada `prefers-reduced-motion: reduce`).

### 2.2 Purpose-Gate Decisions

| Elemen Desain | Keputusan | Alasan Fungsional |
|---|---|---|
| `<x-ui.record-workspace variant="single">` | Workspace single-pane tanpa horizontal splitter & tanpa bottom pane | Halaman receipt adalah dokumen ringkas 1 record tanpa grid baris anak; menghindari area scroll kosong di bawah (`RecordWorkspaceComponentTest::test_single_variant_has_no_bottom_pane`). |
| `<x-ui.page-header variant="toolbar">` | Toolbar penuh dengan `:breadcrumbs` + `<x-slot:references>` + `<x-slot:actions>` | Flush mode mengabaikan `:breadcrumbs` dan hanya merender `<x-slot:references>`, sementara Card mode (`UI_FLUSH_LAYOUT_ENABLED=false`) mengabaikan `<x-slot:references>` dan merender `:breadcrumbs`. Mengisi keduanya menjaga tautan `index` dan `show` tetap hadir di kedua mode tanpa duplikasi markup `@if(Surface::flush())`. |
| `<aside class="ui-record-line-context">` | Strip konteks 3 item (`Receipt No.`, `Document Ref`, `Entity`) tepat di bawah toolbar | Memberi konteks perusahaan (`company_title`) dan ID dokumen utama secara permanen tanpa judul card tambahan (`tdpur2502m000` context band). |
| Single tab `Receipt` (`:top-tabs`) | Tab underline tunggal + `<x-ui.record-pane id="..." :active="true">` | Menjaga konsistensi ritme visual dengan halaman single-record Infor LN lain (`tccom4100s000`, `transfer-show.blade.php`, `finance/vouchers/show.blade.php`). |
| `<x-ui.record-columns :count="2">` | Kolom kiri: 8 field receipt di 1 `<x-ui.record-fields>`; kolom kanan: group QR (`Picture`) | Menjaga seluruh field inti tetap berada dalam `<dl>` PERTAMA (`RegionalGaClaimDisplayTest` mengekstrak `<dl>` #1 via `preg_match`) dan menyejajarkan QR di kanan atas seperti layout `Picture` Infor LN dan slip PDF resmi. |
| `--ui-qr-paper` frame pada QR | Bingkai putih `background-color: var(--ui-qr-paper)` (`#FFFFFF` di `app.css :root`) mengelilingi `<img width="112" height="112">` saja | `chillerlan/php-qrcode` SVG/PNG memakai modul gelap. Dalam `[data-theme="dark"]`, `--md-surface` (`#151D28`), `--md-surface-container` (`#212C3C`), dan `--md-on-primary` (`#0B192C`) semuanya gelap. Quiet-zone putih menjamin QR selalu terbaca kamera, sedangkan caption & status diletakkan di **luar** mat putih memakai `tw:text-on-surface-variant` agar tetap kontras di Dark Mode. |
| `<x-ui.record-columns :count="1">` untuk `Important Notes` | Group `Important Notes` dengan `<div class="ui-receipt-notes">` (tanpa `<dl>` tambahan di atasnya) | Menyerupai group `Text` pada `tccom4100s000`: border 1px `var(--md-outline-variant)`, radius tajam `var(--md-shape-xs)`, surface halus `var(--md-surface-container-low)`, lebar baca `max-inline-size: 72ch`. |

### 2.3 Frontend Evidence Contract & Tokens

- **Tokens dari `resources/css/app.css` & `tailwind.config.js` (terverifikasi):**
  - Surface & border: `--md-surface`, `--md-surface-container-low`, `--md-outline-variant`, `--md-outline`.
  - Teks & aksen aman kontras: `--md-on-surface`, `--md-on-surface-variant`, `--ui-primary-text` (`tw:text-primary-text`, BUKAN `tw:text-primary`), `--ui-qr-paper: #FFFFFF` (didefinisikan di `:root` `resources/css/app.css`, BUKAN sebagai hex literal di `resources/css/flush/*.css`).
  - Tipografi: Source Sans Pro (bawaan shell), kelas angka sejajar `ui-tabular-nums` (DILARANG `tw:font-mono`).
  - Radius Infor Flush: `var(--md-shape-xs)` (`2px`), nol shadow dekoratif, nol `font-size` literal `px` di `app.css` maupun CSS terkompilasi (`modern-web-guidance-guardrails.test.mjs:34-56`).
- **Breakpoints (terverifikasi di `resources/css/flush/record.css`):**
  - `>= 60rem` (`960px`): `.ui-record-columns--2` menjadi 2 kolom sejajar. Direkomendasikan proporsi grid kolom `Receipt` memakai `grid-template-columns: minmax(0, 1fr) minmax(14rem, 18rem)` khusus varian `.ui-record-columns--receipt` (atau `repeat(2, minmax(0, 1fr))` standar bila seimbang) agar kolom kanan QR proporsional dan kolom kiri tabel field lapang tanpa wrapping label.
  - `< 60rem`: `.ui-record-columns--2` stack 1 kolom; QR tetap rata awal secara bersih.
  - `< 39.98rem` (`640px`): `.ui-record-field` otomatis stack label di atas nilai rata kiri (`.ui-record-field__label { text-align: start; }`).
  - `@media (pointer: coarse)`: `.ui-record-toolbar :where(.ui-ag-command, .ui-record-toolbar__process .ui-button)` minimal `44px x 44px` (`flush/record.css:404-409`).

### 2.4 Content States Matrix

| State / Kondisi | Perilaku yang Harus Ditampilkan |
|---|---|
| **Default (Normal Render)** | Toolbar 3 aksi (`View Invoice Details` / `Back to Claim Details`, `Download`, `Print Receipt`) + `References v` + context strip 3 item + tab `Receipt` + 2 kolom (8 field & QR 112x112) + `Important Notes`. |
| **Flash `session('success')` ada** | `<x-ui.alert tone="success" :band="true" class="ui-receipt-status-alert" :title="__('local_invoice.receipt.recorded')">{{ session('success') }}</x-ui.alert>` muncul penuh di bawah context strip (disembunyikan otomatis di `@media print`). |
| **Nilai opsional/kosong** | Invoice `po_number` null -> `-`; `revision_number` null -> `0`; GA `$claim->receipt?->receipt_number` null -> aman tanpa error (`?->`); `$claim->resolvedBankDetails()` selalu array ber-key `bank_name`, `account_number`, `account_holder_name`; `<x-ui.record-field>` otomatis merender `<span aria-hidden="true">—</span>` + teks screen-reader bila slot/value kosong. |
| **Standalone View GA (tanpa `$qrCode`, `$detailUrl`, `$indexUrl`)** | Sesuai `RegionalGaClaimDisplayTest.php:248-251`: `$resolvedDetailUrl` fallback ke `route('finance.ga-claims.show', $claim)`, `$resolvedIndexUrl` fallback ke `route('finance.payment-vouchers.index', ['tab' => 'claims'])`, blok QR dibungkus `@if(! empty($qrCode))` agar tidak merender `<img>` rusak. |
| **Invoice tanpa `$pdfUrl`** | Tombol `Download` tidak dirender (`@if(! empty($pdfUrl))`), tombol `Print Receipt` fallback ke `<x-ui.button type="button" variant="primary" size="sm" data-print-receipt>` agar `@include('local-invoices.scripts')` memicu `window.print()`. |
| **Flag Off (`UI_FLUSH_LAYOUT_ENABLED=false`)** | Blade tetap bersih tanpa percabangan `@if(Surface::flush())` untuk layout utama; `<x-ui.record-workspace>` dan `<x-ui.record-columns>` otomatis merender mode Card stacked; CSS base `.ui-record-line-context`, `.ui-receipt-qr`, `.ui-receipt-notes` di `resources/css/app.css` menjaga tampilan Card fallback rapi, serta `:breadcrumbs` aktif pada `<x-ui.page-header>`. |
| **Dark Mode (`[data-theme="dark"]`)** | Teks tetap kontras (`--md-on-surface`, `--ui-primary-text`), border hairline `--md-outline-variant`, mat QR `--ui-qr-paper` tetap putih murni agar kamera/scanner tetap dapat memindai QR. |
| **Print Media (`@media print`)** | Sidebar, top navbar, skip link, `.ui-record-toolbar`, `.ui-record-ws__tabs`, `.ui-receipt-status-alert` disembunyikan; `.ui-record-line-context`, `.ui-record-columns--2`, `.ui-record-field`, `.ui-receipt-qr`, dan `.ui-receipt-notes` tercetak terstruktur 2 kolom (metadata kiri, QR kanan) + catatan penuh di bawah tanpa terpotong (`break-inside: avoid`). |

### 2.5 Anti-Slop Hard Gate

Agent pelaksana DILARANG melakukan hal berikut:
- **R-02:** Jangan gunakan em dash (`—`, `U+2014`) pada string UI BARU di `lang/en/*`, `lang/id/*`, atau `aria-label`. String lama `company_title` yang sudah ada tidak perlu diubah.
- **R-03:** Jangan memakai `tw:font-mono` di view receipt (gunakan `ui-tabular-nums` yang diizinkan `typography.test.mjs`).
- **R-04:** Jangan memakai `<x-ui.card>`, border-shadow card bertumpuk, sudut `tw:rounded-lg` pada container QR/Notes, strip aksen tebal berwarna di sisi kiri, atau wrapper `tw:mx-auto tw:max-w-*`.
- **R-05:** Jangan membiarkan tombol aksi duplikat di bagian bawah halaman.
- **R-06 / UI Language Policy:** Pada `lang/id/*.php`, dilarang keras kata `Pemasok`, `Rekanan`, atau tag HTML apa pun di dalam nilai string terjemahan (`TranslationContentTest`).
- **R-07:** Jangan menambahkan class `tw:animate-*` atau transisi dekoratif baru.
- **Button Governance:** Dilarang `variant="ghost"` di `<x-slot:actions>` (`<x-ui.page-header>`); maksimal 3 tombol di `<x-slot:actions>` (`2 outline + 1 primary` sesuai `button-governance.test.mjs`).

---

## 3. Ruang Lingkup & Batas Perubahan

### In-Scope (File yang Dimodifikasi / Ditambah)
1. `lang/en/local_invoice.php` & `lang/id/local_invoice.php` (penambahan key minimal di bawah `receipt`)
2. `lang/en/ga.php` & `lang/id/ga.php` (penambahan key minimal di bawah `receipt`)
3. `resources/css/app.css` (token `--ui-qr-paper`, base fallback Card-mode `.ui-record-line-context` / `.ui-receipt-qr*` / `.ui-receipt-notes`, serta perluasan blok `@media print` di sekitar baris `7105-7132`)
4. `resources/css/flush/record.css` (styling Flush Infor untuk `.ui-record-columns--receipt`, `.ui-receipt-qr*`, `.ui-receipt-notes` di dalam `@media screen { html[data-surface="flush"] ... }`)
5. `resources/views/local-supplier/invoices/receipt.blade.php` (redesign total ke `<x-ui.record-workspace variant="single">` + `<x-ui.page-header variant="toolbar">`)
6. `resources/views/ga/claims/receipt.blade.php` (redesign total ke pola identik)
7. `tests/js/flush-surface-css.test.mjs` (hapus pengecualian `/receipt\.blade\.php$/` pada baris `129` sehingga Rule F aktif penuh)
8. Test regresi baru / tambahan pada test suite Receipt (Blade/Feature & CSS contrast/build verification)

### Out-of-Scope (JANGAN DIUBAH)
- `app/Http/Controllers/LocalInvoiceReceiptController.php` (sudah mengirim `invoice`, `qrCode`, `signedUrl`, `detailUrl`, `indexUrl`, `indexLabel`, `portal`, `pdfUrl` lengkap)
- `app/Http/Controllers/Ga/GaController.php` (sudah mengirim `claim`, `qrCode`, `signedUrl`, `detailUrl`, `indexUrl` lengkap)
- `app/Http/Controllers/ReceiptVerificationController.php`
- `resources/views/pdf/local-invoice-receipt.blade.php` & `resources/views/pdf/ga-claim-receipt.blade.php` (kontrak form monokrom Dompdf `DocumentFormStyleTest.php`)
- `resources/views/receipts/verify-supplier.blade.php`, `resources/views/receipts/verify-ga.blade.php`, `resources/views/receipts/partials/verified-card.blade.php` (halaman verifikasi publik di luar shell)
- `app/Providers/AppServiceProvider.php` (kontrak composer view)
- `resources/js/app.js` (baris `709-712` & `767` sudah otomatis lazy-load `./record-workspace` begitu marker `[data-record-workspace]` ada)
- `config/portal_sessions.php` (`lspinv4200m000`, `fininv4200m000`, `accinv4200m000`, `gaclms4200m000` sudah terdaftar)

---

## 4. Hard Invariants & Jebakan Tes (Wajib Dipatuhi)

Setiap pelanggaran pada salah satu poin di bawah akan langsung menggagalkan CI / Feature suite:

1. **Class Root `.local-invoice-receipt` Harus Tetap Ada (`RegionalInvoiceDetailCalendarTest.php:297-301`):**
   - Test melakukan XPath query `//*[contains(concat(" ", normalize-space(@class), " "), " local-invoice-receipt ")]` dan menuntut HTML subtree identik saat `date_format` berubah (`system`, `dmy`, `iso`).
   - Solusi: Pasang `class="local-invoice-receipt"` langsung pada `<x-ui.record-workspace ... class="local-invoice-receipt">`.
2. **`local-supplier/invoices/receipt.blade.php` Dilarang Memakai `$regionalFormatter` (`RegionalInvoiceDetailCalendarTest.php:85-89` & `LocalInvoiceViewTimezoneTest.php:164`):**
   - `AppServiceProvider` sengaja TIDAK menyuntikkan `$regionalFormatter` ke view ini, dan test timezone menuntut format tetap `'14 Oct 2026 09:00 WIB'`.
   - Solusi: Pertahankan `@bizdt($invoice->submitted_at ?? $invoice->created_at)` dan `'Rp '.number_format($invoice->invoice_amount, 0, ',', '.')` / `number_format($invoice->tax_amount, 0, ',', '.')`.
3. **GA Claim Receipt Membutuhkan Semua 8 Field dalam `<dl>` PERTAMA (`RegionalGaClaimDisplayTest.php:244-258`):**
   - Test menjalankan `preg_match('/<dl\b[^>]*>.*?<\/dl>/s', ...)` dan memeriksa keberadaan `'28 Sep 2026'` dan `'Rp 1.250.001'` hanya di match `<dl>` ke-0 (`$before[0]`, `$after[0]`)!
   - Solusi: Jangan pernah memisahkan field tanggal/nominal ke `<dl>` kedua, dan jangan menaruh `<dl>` apa pun sebelum `<x-ui.record-fields>` utama! Pertahankan `$regionalFormatter->fixedDate($claim->claim_date, 'd M Y')`, `'Rp '.number_format($claim->amount, 0, ',', '.')`, dan `$regionalFormatter->businessTime($claim->created_at, 'd M Y H:i')`.
4. **Visibilitas Link `index` dan `show` Lintas 4 Role di Flush MAUPUN Card Mode (`LocalInvoiceReceiptNavigationTest.php:67-137` & `GaClaimReceiptNavigationTest.php:61-86`):**
   - Invoice receipt wajib menampilkan URL `route('*.invoices.show', $invoice)` (untuk `finance`, `local-supplier`, `accounting`, `purchasing`) DAN URL `route('*.invoices.index')` / `route('purchasing.local-vendors.index')`.
   - Karena `<x-ui.page-header variant="toolbar">` di Flush mode tidak merender `:breadcrumbs`, **$resolvedIndexUrl WAJIB masuk di `<x-slot:references>`** via `<x-ui.grid-command-item>` (bersama `$resolvedDetailUrl`), dan `:breadcrumbs` tetap diisi untuk Card fallback.
5. **Kontrak PDF Inline Preview & Download (`PdfInlineAndNoBlankTargetTest.php:185-261` & `resources/js/pdf-viewer.js`):**
   - Link Download wajib memakai `data-download-pdf data-no-loader`.
   - Link Print Receipt wajib memakai `data-pdf-preview` tanpa `target="_blank"`.
   - Jika `$pdfUrl` kosong pada invoice receipt, sediakan `<button type="button" data-print-receipt>` dan pertahankan `@include('local-invoices.scripts')`.
6. **Kontrak Text Navigation Test (`LocalInvoiceTest.php:451-455`):**
   - Halaman invoice receipt wajib menampilkan `$invoice->receipt->receipt_number`, `__('local_invoice.actions.print_receipt')`, dan `__('local_invoice.actions.view_detail')`.
7. **Aturan CSS Flush (`tests/js/flush-surface-css.test.mjs` Rules A-G):**
   - Semua selector baru di `resources/css/flush/record.css` wajib berada di dalam `@media screen { html[data-surface="flush"] ... }`, nol `!important`, nol raw hex (`#...`), dan nol `.tw\:` di luar `:where(...)`.
8. **Kontras Warna (`tests/js/text-contrast.test.mjs`):**
   - Nomor Tanda Terima pada kedua view wajib memakai `tw:text-primary-text` (gantikan `tw:text-primary` pada `ga/claims/receipt.blade.php:34` dan `local-supplier/invoices/receipt.blade.php`).
9. **Literal Pixel Font-Size Ban (`tests/js/modern-web-guidance-guardrails.test.mjs:34-56`):**
   - Nol `font-size: ...px` di `app.css`, `flush/*.css`, maupun Blade (`rem` atau `var(--ui-font-size-*)` saja).

---

## 5. Spesifikasi Teknis File demi File

### 5.1 Terjemahan (`lang/en/*.php` & `lang/id/*.php`)

Tambahkan key baru berikut di blok `'receipt' => [...]` pada keempat file (pastikan TANPA em dash `—`, TANPA HTML, TANPA kata `Pemasok`/`Rekanan`):

**A. `lang/en/local_invoice.php` (dalam `'receipt' => [...]`):**
```php
'context_label' => 'Receipt context',
'entity_label' => 'Portal',
'details_heading' => 'Receipt Information',
'notes_heading' => 'Important Notes',
```

**B. `lang/id/local_invoice.php` (dalam `'receipt' => [...]`):**
```php
'context_label' => 'Konteks tanda terima',
'entity_label' => 'Portal',
'details_heading' => 'Informasi Tanda Terima',
'notes_heading' => 'Catatan Penting',
```

**C. `lang/en/ga.php` (dalam `'receipt' => [...]`):**
```php
'context_label' => 'GA claim receipt context',
'tab_receipt' => 'Receipt',
'details_heading' => 'Claim Receipt Details',
'back_claims' => 'GA Claim Queue',
```

**D. `lang/id/ga.php` (dalam `'receipt' => [...]`):**
```php
'context_label' => 'Konteks tanda terima klaim GA',
'tab_receipt' => 'Tanda Terima',
'details_heading' => 'Informasi Tanda Terima Klaim',
'back_claims' => 'Antrean Klaim GA',
```

### 5.2 CSS Flush & Base / Print (`resources/css/flush/record.css` & `resources/css/app.css`)

**A. `resources/css/flush/record.css` (tambahkan di dalam blok `@media screen { ... }` bersama rule record workspace):**
- Tambah varian grid 2-kolom proporsional untuk receipt agar kolom kanan `Picture` tidak terlalu lebar di desktop lebar:
  - `html[data-surface="flush"] .ui-record-columns--receipt` (di `@media (min-width: 60rem)`): `grid-template-columns: minmax(0, 1fr) minmax(15rem, 19rem); align-items: start;`
- Tambah styling group `Picture` QR & `Text` box ala Infor LN `tccom4100s000`:
  - `html[data-surface="flush"] .ui-receipt-qr`: `display: flex; flex-direction: column; align-items: flex-start; gap: 0.5rem;`
  - `html[data-surface="flush"] .ui-receipt-qr__frame`: `display: inline-flex; padding: 0.5rem; border: 1px solid var(--md-outline-variant); border-radius: var(--md-shape-xs); background-color: var(--ui-qr-paper, var(--md-surface));`
  - `html[data-surface="flush"] .ui-receipt-qr__img`: `display: block; inline-size: 7rem; block-size: 7rem;`
  - `html[data-surface="flush"] .ui-receipt-qr__caption`: `margin: 0; font-size: var(--ui-font-size-xs); font-weight: 600; color: var(--md-on-surface-variant);`
  - `html[data-surface="flush"] .ui-receipt-qr__meta`: `margin: 0; font-size: var(--ui-font-size-xs); color: var(--md-on-surface-variant);`
  - `html[data-surface="flush"] .ui-receipt-notes`: `max-inline-size: 72ch; padding: 0.75rem 1rem; border: 1px solid var(--md-outline-variant); border-radius: var(--md-shape-xs); background-color: var(--md-surface-container-low);`
  - `html[data-surface="flush"] .ui-receipt-notes__body`: `margin: 0; font-size: var(--ui-font-size-sm); line-height: 1.5; color: var(--md-on-surface-variant);`
  - Di `@media (forced-colors: active)`: beri `border-color: CanvasText;` pada `.ui-receipt-qr__frame` dan `.ui-receipt-notes`.

**B. `resources/css/app.css`:**
1. Di `:root` (dekat `--md-surface`, baris ~141): tambah `--ui-qr-paper: #FFFFFF;` (token resmi untuk background kertas QR yang tetap putih walau Dark Mode menimpa `--md-surface`).
2. Sebelum `@import "./flush/flush-surface.css";` (atau dengan single-class specificity `(0,1,0)` sehingga Flush `(0,3,0)` menang otomatis tanpa `!important`), tambahkan base layout untuk Card-mode (`UI_FLUSH_LAYOUT_ENABLED=false`) pada:
   - `.ui-record-line-context` (flex-wrap, `gap: 0.5rem 1.5rem`, `padding: 0.625rem 0.875rem`, border `1px solid var(--md-outline-variant)`, `border-radius: var(--ui-radius-surface)`, `background-color: var(--md-surface-container-low)`, `font-size: var(--ui-font-size-sm)`) beserta `__item`, `__label`, `__value`.
   - `.ui-receipt-qr`, `.ui-receipt-qr__frame` (`background-color: var(--ui-qr-paper); border: 1px solid var(--md-outline-variant); padding: 0.5rem;`), `.ui-receipt-qr__img` (`width: 7rem; height: 7rem; display: block;`), `.ui-receipt-qr__caption`, `.ui-receipt-qr__meta`.
   - `.ui-receipt-notes` (`padding: 0.75rem 1rem; border: 1px solid var(--md-outline-variant); border-radius: var(--md-shape-sm); background-color: var(--md-surface-container-low);`) & `.ui-receipt-notes__body`.
3. Perluas blok `@media print` sekitar baris `7106-7120` untuk `body:has(.local-invoice-receipt)`:
   - Sembunyikan chrome layar: `.ui-record-toolbar`, `.ui-record-ws__tabs`, `.ui-receipt-status-alert` (`display: none !important;`).
   - Pastikan `.ui-record-ws__pane` selalu tampil (`padding: 0;`) dan `.ui-record-line-context` mencetak ringkasan entitas/nomor dokumen rapi dengan border bawah 1px tanpa background berat.
   - Atur `.ui-record-columns--receipt` saat print sebagai grid `grid-template-columns: minmax(0, 1fr) auto; gap: 1.5rem; align-items: start;`, serta tata letak `.ui-record-field` saat print (`display: grid; grid-template-columns: 11rem minmax(0, 1fr); gap: 0.35rem 0.75rem; font-size: var(--ui-font-size-sm);`), `.ui-record-field__label::after { content: ":"; }`, dan `.ui-receipt-notes` (`margin-top: 1rem; border: 1px solid var(--md-outline); padding: 0.75rem;`).
   - Pastikan SEMUA unit font-size menggunakan `var(--ui-font-size-*)` atau `rem` (DILARANG keras `px`).

### 5.3 Blueprint Blade 1: `resources/views/local-supplier/invoices/receipt.blade.php`

- `@extends('layouts.app')`
- `@section('title', __('local_invoice.receipt.page_title', ['number' => $invoice->receipt->receipt_number]))`
- `@section('page-title', __('local_invoice.labels.invoice_receipt'))`
- Pertahankan `@php` resolver untuk `$resolvedDetailUrl`, `$resolvedIndexUrl`, `$resolvedIndexLabel` persis seperti logika 4-role eksisting (`purchasing.*`, `accounting.*`, `finance.*`, fallback `local-supplier.*`), ditambah `$receiptTabs = [['id' => 'invoice-receipt-general', 'label' => __('local_invoice.labels.receipt')]]`.
- Root workspace:
  ```blade
  <x-ui.record-workspace
      id="invoice-receipt-ws"
      storage-key="local.invoice.receipt"
      variant="single"
      :top-tabs="$receiptTabs"
      top-active="invoice-receipt-general"
      class="local-invoice-receipt"
  >
  ```
- `<x-slot:header>`:
  - `<x-ui.page-header variant="toolbar" menu-id="invoice-receipt-menu" :title="__('local_invoice.labels.submission_receipt')" :description="$invoice->receipt->receipt_number" :breadcrumbs="[['label' => $resolvedIndexLabel, 'url' => $resolvedIndexUrl], ['label' => $invoice->invoice_number, 'url' => $resolvedDetailUrl], ['label' => __('local_invoice.labels.receipt')]]">`
    - `<x-slot:status>`: `<x-ui.status-chip tone="info" size="sm">{{ __('local_invoice.receipt.registered') }}</x-ui.status-chip>`
    - `<x-slot:references>`:
      - `<x-ui.grid-command-item :href="$resolvedDetailUrl" icon="file-text">{{ __('local_invoice.actions.view_detail') }}</x-ui.grid-command-item>`
      - `<x-ui.grid-command-item :href="$resolvedIndexUrl" icon="list">{{ $resolvedIndexLabel }}</x-ui.grid-command-item>`
    - `<x-slot:actions>` (maksimal 3 tombol; tanpa `tw:print:hidden` pun toolbar sudah hidden di `@media print`, namun tambahkan hanya bila diperlukan untuk konsistensi card-mode `@else`):
      1. `<x-ui.button :href="$resolvedDetailUrl" variant="outline" size="sm" class="tw:print:hidden"><x-ui.icon name="arrow-left" size="sm" /><span>{{ __('local_invoice.actions.view_detail') }}</span></x-ui.button>`
      2. `@if(! empty($pdfUrl))` `<x-ui.button :href="$pdfUrl" variant="outline" size="sm" class="tw:print:hidden" data-download-pdf data-no-loader><x-ui.icon name="download" size="sm" /><span>{{ __('local_invoice.actions.download') }}</span></x-ui.button>` `@endif`
      3. `@if(! empty($pdfUrl))` `<x-ui.button :href="$pdfUrl" variant="primary" size="sm" class="tw:print:hidden" data-pdf-preview><x-ui.icon name="printer" size="sm" /><span>{{ __('local_invoice.actions.print_receipt') }}</span></x-ui.button>` `@else` `<x-ui.button type="button" variant="primary" size="sm" class="tw:print:hidden" data-print-receipt><x-ui.icon name="printer" size="sm" /><span>{{ __('local_invoice.actions.print_receipt') }}</span></x-ui.button>` `@endif`
  - Strip konteks tepat di bawah `<x-ui.page-header>` inside `<x-slot:header>`:
    `<aside class="ui-record-line-context" aria-label="{{ __('local_invoice.receipt.context_label') }}">`
      1. `local_invoice.receipt.number` -> `<span class="ui-record-line-context__value tw:text-primary-text tw:font-bold ui-tabular-nums">{{ $invoice->receipt->receipt_number }}</span>`
      2. `local_invoice.receipt.submission_number` -> `<span class="ui-record-line-context__value ui-tabular-nums">{{ $invoice->submission_number }}</span>`
      3. `local_invoice.receipt.entity_label` -> `<span class="ui-record-line-context__value">{{ __('local_invoice.receipt.company_title') }}</span>`
  - Flash alert (bila `session('success')`):
    `@if(session('success'))`
    `<x-ui.alert tone="success" :band="true" class="ui-receipt-status-alert tw:print:hidden" :title="__('local_invoice.receipt.recorded')">{{ session('success') }}</x-ui.alert>`
    `@endif`
- Body `<x-ui.record-pane id="invoice-receipt-general" :active="true">`:
  - `<x-ui.record-columns :count="2" class="ui-record-columns--receipt">`:
    - **Kolom 1:** `<x-ui.record-fields :title="__('local_invoice.receipt.details_heading')">` dengan 8 `<x-ui.record-field>`:
      1. `:label="__('local_invoice.receipt.number')"` `:numeric="true"` -> `<span class="tw:text-primary-text tw:font-bold">{{ $invoice->receipt->receipt_number }}</span>`
      2. `:label="__('local_invoice.receipt.submission_number')"` `:value="$invoice->submission_number"` `:numeric="true"`
      3. `:label="__('local_invoice.receipt.invoice_number')"` `:value="$invoice->invoice_number"` `:numeric="true"`
      4. `:label="__('local_invoice.receipt.po_number')"` `:value="$invoice->po_number ?? '-'"` `:numeric="true"`
      5. `:label="__('local_invoice.receipt.supplier_name')"` `:value="$invoice->supplier->supplier?->company_name ?? $invoice->supplier->name"`
      6. `:label="__('local_invoice.receipt.invoice_ppn')"` `:numeric="true"` -> `<span class="tw:font-semibold">Rp {{ number_format($invoice->invoice_amount, 0, ',', '.') }}</span> <span class="tw:font-normal tw:text-on-surface-variant">(PPN: Rp {{ number_format($invoice->tax_amount, 0, ',', '.') }})</span>`
      7. `:label="__('local_invoice.labels.submitted_time')"` `:numeric="true"` -> `@bizdt($invoice->submitted_at ?? $invoice->created_at)`
      8. `:label="__('local_invoice.labels.revision')"` `:value="$invoice->revision_number ?? 0"` `:numeric="true"`
    - **Kolom 2 (Group `Picture`):**
      ```blade
      @if(isset($qrCode))
          <section class="ui-record-group" aria-labelledby="invoice-receipt-qr-heading">
              <h2 id="invoice-receipt-qr-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.qr_alt') }}</h2>
              <div class="ui-receipt-qr">
                  <div class="ui-receipt-qr__frame">
                      <img src="{{ $qrCode }}" alt="{{ __('local_invoice.receipt.qr_alt') }}" class="ui-receipt-qr__img" width="112" height="112">
                  </div>
                  <p class="ui-receipt-qr__caption">{{ __('local_invoice.receipt.scan_valid') }}</p>
                  <p class="ui-receipt-qr__meta">{{ __('local_invoice.receipt.registered') }}</p>
              </div>
          </section>
      @endif
      ```
  - **Bottom Full-Width Row (Group `Text`):**
    ```blade
    <x-ui.record-columns :count="1">
        <section class="ui-record-group" aria-labelledby="invoice-receipt-notes-heading">
            <h2 id="invoice-receipt-notes-heading" class="ui-record-group__title">{{ __('local_invoice.receipt.notes_heading') }}</h2>
            <div class="ui-receipt-notes">
                <p class="ui-receipt-notes__body">{{ __('local_invoice.receipt.instruction') }}</p>
            </div>
        </section>
    </x-ui.record-columns>
    ```
- Di akhir `@section('content')` (setelah `</x-ui.record-workspace>`): `@include('local-invoices.scripts')`.

### 5.4 Blueprint Blade 2: `resources/views/ga/claims/receipt.blade.php`

Struktur sejajar identik dengan Invoice Receipt, dengan detail spesifik GA Claim:
- Fallback aman untuk render standalone view:
  - `$resolvedDetailUrl = $detailUrl ?? route('finance.ga-claims.show', $claim);`
  - `$resolvedIndexUrl = $indexUrl ?? route('finance.payment-vouchers.index', ['tab' => 'claims']);`
  - `$claimBank = $claim->resolvedBankDetails();`
  - `$receiptTabs = [['id' => 'ga-receipt-general', 'label' => __('ga.receipt.tab_receipt')]];`
- Root: `<x-ui.record-workspace id="ga-receipt-ws" storage-key="ga.claim.receipt" variant="single" :top-tabs="$receiptTabs" top-active="ga-receipt-general" class="local-invoice-receipt">`
- `<x-ui.page-header variant="toolbar" menu-id="ga-receipt-menu" :title="__('ga.receipt.heading')" :description="$claim->receipt?->receipt_number" :breadcrumbs="[['label' => __('ga.receipt.back_claims'), 'url' => $resolvedIndexUrl], ['label' => $claim->claim_number, 'url' => $resolvedDetailUrl], ['label' => __('ga.receipt.tab_receipt')]]">`
  - `<x-slot:status>`: `<x-ui.status-chip tone="info" size="sm">{{ __('ga.receipt.registered') }}</x-ui.status-chip>`
  - `<x-slot:references>`: `$resolvedDetailUrl` (`__('ga.actions.back_detail')`) dan `$resolvedIndexUrl` (`__('ga.receipt.back_claims')`).
  - `<x-slot:actions>`:
    1. `$resolvedDetailUrl` (`variant="outline"`, `__('ga.actions.back_detail')`)
    2. `route('ga.claims.receipt.print', $claim)` (`variant="outline"`, `data-download-pdf data-no-loader`, `__('local_invoice.actions.download')`)
    3. `route('ga.claims.receipt.print', $claim)` (`variant="primary"`, `data-pdf-preview`, `__('local_invoice.actions.print_receipt')`)
- Context strip: Receipt No. (`$claim->receipt?->receipt_number`), GA Claim No. (`$claim->claim_number`), Entity (`__('ga.receipt.company_title')`).
- Kolom 1 (`<x-ui.record-fields :title="__('ga.receipt.details_heading')">` — HARUS menjadi `<dl>` PERTAMA pada view):
  1. `local_invoice.receipt.number`: `<span class="tw:text-primary-text tw:font-bold">{{ $claim->receipt?->receipt_number }}</span>` (`:numeric="true"`)
  2. `ga.receipt.claim_number`: `$claim->claim_number` (`:numeric="true"`)
  3. `ga.labels.employee_name`: `<span class="tw:font-semibold">{{ $claim->employee?->name }}</span> ({{ $claim->employee?->department }})`
  4. `ga.labels.claim_type`: `\App\Models\GaClaim::claimTypeLabel($claim->claim_type)`
  5. `ga.labels.claim_date`: `$regionalFormatter->fixedDate($claim->claim_date, 'd M Y')` (`:numeric="true"`)
  6. `ga.labels.claim_amount`: `'Rp '.number_format($claim->amount, 0, ',', '.')` (`:numeric="true"`)
  7. `ga.receipt.bank_account`: `{{ $claimBank['bank_name'] }} - {{ $claimBank['account_number'] }} {{ __('finance.drp_surface.account_holder') }} {{ $claimBank['account_holder_name'] }}`
  8. `local_invoice.labels.submitted_time`: `$regionalFormatter->businessTime($claim->created_at, 'd M Y H:i')` (`:numeric="true"`)
- Kolom 2 (`Picture`): identik dengan Invoice Receipt (`@if(isset($qrCode)) ... __('ga.receipt.registered')`).
- Bottom 1-kolom (`Text` group): heading `__('local_invoice.receipt.notes_heading')`, isi `<p class="ui-receipt-notes__body">{{ __('ga.receipt.instruction') }}</p>`. **Jangan gunakan `<dl>` di sini** agar `<dl>` #1 tetap milik 8 field utama.

### 5.5 Update Guard Test (`tests/js/flush-surface-css.test.mjs`)

- Hapus baris `/receipt\.blade\.php$/,` pada `tests/js/flush-surface-css.test.mjs:129` sehingga `test('F: active internal Blade views contain no unguarded handwritten card chrome or centered page gutters (P6.1)', ...)` memindai kedua file receipt internal secara aktif.

---

## 6. Checklist Aksesibilitas (WCAG 2.2 AA)

1. **Heading & Landmark:** Tepat satu `<h1>` dari `<x-ui.page-header variant="toolbar">` (`.ui-record-toolbar__title`, `tw:sr-only` di Workspace Shell) diikuti `<h2>` (`.ui-record-group__title`) untuk `Details`, `Verification QR`, dan `Important Notes`. Context strip memakai `<aside class="ui-record-line-context" aria-label="...">`.
2. **Focus Order & Keyboard Navigation:** Urutan fokus mengikuti toolbar commands -> `References v` -> aksi (`View Details`, `Download`, `Print Receipt`) -> tablist `Receipt` -> tabpanel (`tabindex="0"`). Tidak ada elemen non-interaktif yang dapat menerima fokus berlebih.
3. **Kontras Warna (>= 4.5:1 / >= 3:1):** Receipt Number memakai `tw:text-primary-text`; seluruh teks label/nilai memakai `--md-on-surface` / `--md-on-surface-variant`; border hairline & QR frame memakai `--md-outline-variant` / `--md-outline`. Caption QR diletakkan di luar `.ui-receipt-qr__frame` agar tidak bertabrakan warna di Dark Mode.
4. **QR Accessibility & No CLS:** `<img width="112" height="112">` memiliki atribut dimensi eksplisit serta `alt="{{ __('local_invoice.receipt.qr_alt') }}"` dan teks keterangan visible di bawahnya.
5. **Coarse Pointer & Motion:** Toolbar buttons mewarisi aturan `min-block-size: 44px` di `@media (pointer: coarse)`, dan zero decorative animations (`MOTION 1`).

---

## 7. Urutan Eksekusi Step-by-Step

1. **Langkah 1 (Context & Baseline Check):** Baca seluruh file wajib di Section 0 dan jalankan `graphify query` seperlunya. Periksa `git status` sebelum edit (jangan sentuh/stash perubahan working tree pengguna yang lain).
2. **Langkah 2 (i18n Parity):** Tambahkan key `receipt` baru ke `lang/en/local_invoice.php`, `lang/id/local_invoice.php`, `lang/en/ga.php`, dan `lang/id/ga.php`.
3. **Langkah 3 (CSS Architecture):** Update `resources/css/flush/record.css` (rule Flush `@media screen`), lalu `resources/css/app.css` (`--ui-qr-paper`, base Card fallback, dan `@media print` untuk `.local-invoice-receipt`).
4. **Langkah 4 (Invoice Receipt Blade):** Redesign `resources/views/local-supplier/invoices/receipt.blade.php` sesuai Blueprint Section 5.3.
5. **Langkah 5 (GA Claim Receipt Blade):** Redesign `resources/views/ga/claims/receipt.blade.php` sesuai Blueprint Section 5.4.
6. **Langkah 6 (Retire Test Exemption & Add Coverage):** Hapus `/receipt\.blade\.php$/` di `tests/js/flush-surface-css.test.mjs`, lalu tambahkan assertion pada `tests/Feature/LocalInvoice/LocalInvoiceReceiptNavigationTest.php` dan `tests/Feature/Ga/GaClaimReceiptNavigationTest.php` (atau test file terpisah jika lebih bersih) untuk memverifikasi:
   - Kontrak `<x-ui.record-workspace variant="single">` (`data-record-workspace`, `data-record-variant="single"`, `class="... local-invoice-receipt ..."`, `ui-record-toolbar`, `ui-record-line-context`, tidak ada `tw:max-w-2xl` / `<x-ui.card>` / tombol duplikat kedua, terdapat `tw:text-primary-text` dan bukan `tw:text-primary`).
   - Mode rollback `config(['ui.flush_layout.enabled' => false])` merender tanpa error, memunculkan breadcrumbs & `$resolvedIndexUrl` & `$resolvedDetailUrl`.
   - GA receipt standalone `view('ga.claims.receipt', ['claim' => ...])` tanpa `$qrCode` merender bersih tanpa error.
7. **Langkah 7 (Build, Static, PHPUnit, Node, & Browser QA):** Jalankan seluruh gate verifikasi di Section 8. Catatan urutan wajib: jalankan `npm.cmd run build` **sebelum** `node --test`, karena `modern-web-guidance-guardrails.test.mjs` membaca `public/build/manifest.json`!
8. **Langkah 8 (Post-Edit Graph Refresh):** Jalankan `graphify update .` jika `graphify-out/` aktif di workspace (`CLAUDE.md`), lalu `git diff --check`.

---

## 8. Gate Verifikasi Wajib

### 8.1 Build & View Compilation
```powershell
npm.cmd run build
php artisan view:cache
```

### 8.2 Node Static & CSS/Contrast/Governance Tests (setelah `npm.cmd run build`)
```powershell
node --test tests/js/flush-surface-css.test.mjs tests/js/text-contrast.test.mjs tests/js/button-governance.test.mjs tests/js/typography.test.mjs tests/js/record-workspace.test.mjs tests/js/modern-web-guidance-guardrails.test.mjs tests/js/tailwind-build.test.mjs tests/js/pdf-viewer.test.mjs
```

### 8.3 Targeted & Full Feature Tests (Laravel)
Jalankan suite spesifik terlebih dahulu (cepat untuk loop debug), lalu suite terkait secara penuh:
```powershell
php artisan test tests/Feature/LocalInvoice/LocalInvoiceReceiptNavigationTest.php tests/Feature/Ga/GaClaimReceiptNavigationTest.php tests/Feature/RegionalInvoiceDetailCalendarTest.php tests/Feature/RegionalGaClaimDisplayTest.php tests/Feature/Timezone/LocalInvoiceViewTimezoneTest.php tests/Feature/LocalInvoice/LocalInvoiceTest.php tests/Feature/Pdf/PdfInlineAndNoBlankTargetTest.php tests/Feature/Ui/RecordWorkspaceComponentTest.php tests/Feature/RouteContractTest.php
```
Serta verifikasi suite lokalisasi, shell classification, dan komponen UI + formatting hygiene + graph sync:
```powershell
php artisan test tests/Unit/TranslationContentTest.php tests/Feature/WorkspaceShellRouteClassificationTest.php tests/Feature/Ui/FlushSurfaceComponentsTest.php tests/Feature/Ui/FlushSurfaceFlagTest.php tests/Feature/Ui/SessionBandTest.php
vendor/bin/pint --test
git diff --check
```

### 8.4 Browser Visual Verification (Chrome DevTools / Browser Subagent)
Buka halaman invoice receipt dan GA claim receipt di local server (gunakan browser subagent bila server lokal aktif) dan verifikasi visual:
- [ ] **Flush Light (`1440x900`):** Toolbar penuh menyatu di atas, strip konteks rapi, tab underline aktif, 2 kolom seimbang (kiri 8 field rata-kanan colon-delimited, kanan QR mat tajam tanpa kotak abu-abu membulat), `Important Notes` full-width di bawah, zero duplikasi tombol di bawah.
- [ ] **Flush Dark (`[data-theme="dark"]`):** Latar `--md-surface` gelap, teks terbaca jelas, QR tetap berdiri di atas quiet-zone putih `--ui-qr-paper` yang tegas dan dapat dipindai.
- [ ] **Mobile (`390x844`):** Label & nilai stack vertikal rapi, 0 horizontal overflow, touch targets nyaman (`>= 44px`).
- [ ] **Card Rollback (`UI_FLUSH_LAYOUT_ENABLED=false`):** Breadcrumbs muncul, strip konteks & kolom tetap terstruktur, tidak ada elemen CSS pecah.
- [ ] **Print Emulation (`emulateMediaType: 'print'`):** Sidebar, navbar, toolbar, tab bar, dan alert flash hilang total; tercetak 2 kolom bersih + catatan di bawah dalam 1 halaman rapi.

---

## 9. Risiko & Rencana Rollback

- **Risiko 1 - Konflik specificity di Card Mode:** Selector base `.ui-record-line-context` di `resources/css/app.css` berisiko memengaruhi detail view lain (`transfer-show.blade.php`, `gr-history-show.blade.php`, `vendors/bank-account-show.blade.php`, `shipments/line-show.blade.php`) jika terlalu kuat. **Mitigasi:** Gunakan selector 1-kelas `(0,1,0)` di `app.css` sebelum rule Flush, atau pastikan `html[data-surface="flush"]` `(0,3,0)` di `flush/record.css` menimpa seluruh properti tersebut secara eksplisit tanpa `!important`.
- **Risiko 2 - Regresi test Regional / Print:** Perubahan kecil pada formatter invoice/GA dapat menggagalkan `RegionalInvoiceDetailCalendarTest` atau `RegionalGaClaimDisplayTest`. **Mitigasi:** Dilarang menyentuh helper format tanggal/nominal di kedua view receipt, pertahankan kelas `.local-invoice-receipt`, dan pastikan semua field GA tetap berada dalam `<dl>` pertama.
- **Rollback:** Karena desain baru tetap memakai `<x-ui.record-workspace>` dan `<x-ui.page-header>` yang membaca `Surface::flush()` secara native, toggling `UI_FLUSH_LAYOUT_ENABLED=false` langsung mengembalikan tata letak stacked Card-surface tanpa perlu mengubah controller atau DB. Jika perlu revert kode penuh, `git diff` terisolasi hanya pada 2 Blade view, 2 CSS file, 4 lang file, dan test file terkait.

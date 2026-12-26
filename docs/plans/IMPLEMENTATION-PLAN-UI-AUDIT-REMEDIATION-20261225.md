# Blueprint Rencana Perbaikan Audit UI/UX Sembilan Fitur Baru (`T1` sampai `T9`)

- **Tanggal rencana:** 25 Desember 2026
- **Sumber temuan:** [AUDIT.md](file:///c:/laragon/www/adasi_portal_supplier/UI-REDESIGN-RESULT/nine-ideas-infor-ln-20261225/AUDIT.md) (18 temuan: `[F-01]` sampai `[F-18]` + 6 Usulan Perubahan Standar)
- **Salinan kanonis proyek:** [IMPLEMENTATION-PLAN-UI-AUDIT-REMEDIATION-20261225.md](file:///c:/laragon/www/adasi_portal_supplier/docs/plans/IMPLEMENTATION-PLAN-UI-AUDIT-REMEDIATION-20261225.md)
- **Branch & mode eksekusi:** Branch aktif `security/quick-wins-1-10`, **Direct Mode bertahap per Wave** dengan gerbang verifikasi pada setiap Wave (`gh` CLI tidak tersedia dan perubahan `T1` sampai `T9` masih berada di working tree).
- **Status gerbang tinjauan adversarial (Blueprint Fase 4):** **LULUS** (7 temuan Kritis, 6 Tinggi, dan 6 Sedang/Rendah dari tinjauan subagen arsitektur telah diintegrasikan penuh ke dalam dokumen ini).

---

## Keputusan yang Telah Disepakati Bersama

1. **Cakupan penuh:** Seluruh **18 temuan audit** (`[F-01]` sampai `[F-18]`) dan seluruh **6 pembaruan standar** (`DESIGN.md`, `AGENTS.md`, `resources/css/tokens.css`).
2. **T8 Jadwal Kedatangan (`[F-03]`, `[F-09]`, `[F-14b]`):** Ganti `PO Board` & `Shipment Board` sepenuhnya menjadi pola **Infor LN 360** (strip tile KPI/status dapat diklik + Server-mode `<x-ui.ag-grid>` terdaftar di `TableViewRegistry`, berkolom `Due Days`, QBE, sortir, drill `->`, tanpa batas 50 baris); ganti nama tab menjadi `Purchase Orders` / `Shipments` / `Calendar` (ID: `Pesanan Pembelian` / `Pengiriman` / `Kalender`); pertahankan tab `Calendar` beserta agenda mobile `390px`.
3. **T5 Payment Advice & Receipt (`[F-08]`, `[F-18]`):** Seragamkan sebagai tombol utilitas inline di toolbar sebelah `Back` pada ketiga halaman detail invoice (Finance, Purchasing, Supplier Local), mematuhi urutan `DESIGN.md §11` (`Back -> Utilitas -> Destruktif -> Primary paling kanan`).
4. **T2 & T3 Chrome Dialog (`[F-10]`):** Ubah `#extendDeadlineDialog` (dialog form utilitas T2) menjadi `.ui-infor-dialog` (top command bar + `.ui-infor-dialog__statusbar`), pertahankan `#openOffersDialog` (konfirmasi singkat T3) pada `.modal-footer`, dan tukar `Cancel PR` sebelum `Open Offers` pada `purchasing/pr/show.blade.php`.
5. **T7 Linimasa & Smart Panel (`[F-07]`, `[F-16]`):** Konsolidasikan duplikasi ringkasan langkah lama pada 5 halaman detail & tab terpisah `Deadline History` di PR Show menjadi satu sumber kebenaran `<x-ui.timeline>` bergaya baris datar Flush (mempertahankan fakta non-event di `purchasing/po/show.blade.php` sesuai kontrak tes `DocumentTimelinePagesTest`), dan rapatkan padding/font 4 tab Smart Panel agar muat di `576px` tanpa scrollbar horizontal desktop.
6. **T1 Office Holidays (`[F-12]`):** Klik panah drill `->` pada baris langsung membuka modal `Edit Holiday` (`.ui-infor-dialog`) bagi pengguna berizin ubah; hubungkan label tampak `Date *:` ke tombol trigger tanggal; tambahkan `.ui-infor-dialog__statusbar`.

---

## Ringkasan Gelombang, Dependensi & Peta Paralelisme

Seluruh himpunan berkas antar-track paralel di bawah ini telah diverifikasi **100% terpisah (*disjoint file sets*)** tanpa konflik suntingan bersama.

```mermaid
flowchart TD
    W0["Wave 0: Standar DESIGN.md, AGENTS.md & Token Dark Mode (tokens.css)"]
    W1A["Wave 1A: Top Layer Picker, Drag Dialog, Time-Picker Size & Label Sync (F-01, prep 2A/2B)"]
    W1B["Wave 1B: T9 Global Search Dark Contrast, Chip Icons, Spinner & ID Copy (F-04, F-13, F-14a)"]
    W1C["Wave 1C: T6 PDF Reading States, Step 2 Notice, Locale Refresh & Date Prefs (F-05, F-17)"]
    W2A["Wave 2A: T2 & T3 PR Tab 2, Sealed WIB + Lock Chip, Infor Dialog & PR Order (F-02, F-06, F-10, F-15)"]
    W2B["Wave 2B: T1 Office Holidays Label, Statusbar & 1-Click Edit Drill (F-12)"]
    W2C["Wave 2C: T4 Claim Create Flush & T5 Payment Advice Uniformity + PDF Align (F-08, F-11, F-18)"]
    W3["Wave 3: T7 Flush Timeline Consolidation, Heading Hierarchy, Empty State & Smart Panel (F-07, F-16)"]
    W4["Wave 4: T8 Arrival Schedule 360 KPI Tiles + Server-Mode AG Grid + Calendar AJAX (F-03, F-09, F-14b)"]
    W5["Wave 5: Verifikasi Menyeluruh (PHPUnit, Node JS, Vite Build, Contrast, Live Chromium Pixel & WCAG)"]

    W0 --> W1A
    W0 --> W1B
    W0 --> W1C
    W0 --> W4

    W1A --> W2A
    W1A --> W2B
    W0 --> W2C

    W2A --> W3
    W2C --> W3

    W1B --> W5
    W1C --> W5
    W2B --> W5
    W3 --> W5
    W4 --> W5
```

| Wave | Track Paralel | Temuan / Standar | Prasyarat | Model Tier Disarankan |
|---|---|---|---|---|
| **Wave 0** | Serial (Fondasi) | 6 Usulan Standar (`DESIGN.md`, `AGENTS.md`, `tokens.css`) | Tidak ada | Default |
| **Wave 1** | **1A \|\| 1B \|\| 1C** | `1A`: `[F-01]` + kontrak `size`/`compactHint`/`trigger id`/`label sync`; `1B`: `[F-04]`, `[F-13]`, `[F-14a]`; `1C`: `[F-05]`, `[F-17]` | Wave 0 | `1A`: Strongest; `1B`/`1C`: Default |
| **Wave 2** | **2A \|\| 2B \|\| 2C** | `2A`: `[F-02]`, `[F-06]`, `[F-10]`, `[F-15]`; `2B`: `[F-12]`; `2C`: `[F-08]`, `[F-11]`, `[F-18]` | `2A`/`2B`: Wave 1A; `2C`: Wave 0 | `2A`/`2B`: Strongest; `2C`: Default |
| **Wave 3** | Serial (Pasca 2A & 2C) | `[F-07]`, `[F-16]` | Wave 2A, Wave 2C | Strongest |
| **Wave 4** | Independen (Pasca Wave 0) | `[F-03]`, `[F-09]`, `[F-14b]` | Wave 0 | Strongest |
| **Wave 5** | Gerbang Akhir (Serial) | PHPUnit, Node JS, Vite, Contrast, Live Chromium + Visual Pixel | Wave 1–4 | Strongest |

---

## User Review Required

> [!IMPORTANT]
> **Kontrak Kode & Tes Kritis yang Dijaga (Hasil Tinjauan Adversarial):**
> 1. **Wave 1A (`[F-01]`):** Atribut `popover="manual"` pada `.ui-calendar-panel` (`calendar.js`) **tidak boleh** dipasang statis di markup Blade karena pada mobile (`max-width: 991.98px`) kalender memakai bottom sheet dengan `mobileScrim` di luar Top Layer. `popover="manual"` dipasang/dicabut dinamis oleh JS khusus mode desktop (`!this.isMobile()`), dan `hidePopover()` wajib dipanggil sebelum relokasi DOM di `close()`.
> 2. **Wave 2A (`[F-15]`):** `resources/views/components/ui/status-chip.blade.php:1-22` saat ini mendeklarasikan `@props(['icon' => null])` tetapi **tidak merender `$icon`**. Wave 2A menambahkan rendering `<x-ui.icon :name="$icon" size="xs" class="tw:shrink-0" aria-hidden="true" />` (yang juga memperbaiki 15 pemanggil existing yang sudah mengirim `icon="..."` tanpa duplikasi slot).
> 3. **Wave 3 (`[F-07]`, `[F-16]`):**
>    - `tests/Feature/Timeline/DocumentTimelinePagesTest.php:79-93` mensyaratkan fakta non-event (`Estimated Arrival`, `Material Arrival`, `po->documents`) tetap tampil di atas `<x-ui.timeline>` pada `purchasing/po/show.blade.php`, dan `tests/Feature/Timezone/LocalInvoiceViewTimezoneTest.php:188` mensyaratkan `//*[@id='sec-timeline']//time[@datetime='...']`. Keduanya dipertahankan utuh dengan heading `<h2>` eksplisit (`H1 -> H2 -> H3`).
>    - `tests/Feature/Procurement/QuotationDeadlineUiTest.php:59,131` mensyaratkan atribut `datetime="2026-11-09T10:00:00Z"` dan teks `'09 Nov 2026, 17:00 WIB'` pada halaman PR Show. `DocumentTimelineService.php:185-192` dan `ContextSmartPanelController.php:50-58` diperluas untuk memformat payload `deadline` & `previous` dari `PrBiddingEvent` memakai `RegionalDisplayFormatter::zonedTimestamp()` sebelum tab `pr-deadline` dihapus.
>    - `resources/views/components/ui/empty-state.blade.php` ditambahkan prop eksplisit `compact` dan `headingLevel` (default `'h3'` agar kompatibel ke belakang, dipakai dengan `heading-level="h2"` dari `timeline.blade.php`).
> 4. **Wave 4 (`[F-03]`, `[F-09]`):**
>    - Prop resmi `<x-ui.ag-grid>` adalah **`:initial-extra-params`** (bukan `:extra-params`).
>    - 4 `table_key` baru didaftarkan pada allowlist default-deny `app/Support/Grid/TableViewRegistry.php` (`team_eligible: true` hanya Purchasing, `team_eligible: false` + `supplier_scopes: ['import']` untuk Supplier).
>    - PHPUnit berjalan pada MySQL `adasi_portal_test` (`phpunit.xml:180-181`), tetapi `GridColumn.php:96-111` menolak ekspresi SQL pada `dbColumn`: kolom `due_days` wajib memakai closure `sortUsing` & `filterUsing` dengan parameter binding `$today->toDateString()` dan urutan `IS NULL` terakhir.
>    - Tombol navigasi bulan Kalender memakai handler klik khusus `[data-arrival-month-link]` menuju `AdasiServerTabs.navigate(...)` (pola `exchange-rates.js:303`), bukan `data-server-tab` mentah, agar `server-tabs.js:1032-1065` tidak merusak kelas tombol outline.

> [!CAUTION]
> **Invarian Keamanan, CSP, CSS Flush & Anti-Slop (Berlaku di Semua Wave):**
> - **Zero inline `<script>` baru / Zero `style="..."` statis / Zero `innerHTML`:** Gunakan hanya `createElement`, `textContent`, `cloneNode(true)`, atau `createElementNS`; wajib lulus `tests/Feature/Security/CspStaticMarkupComplianceTest.php`.
> - **Kontrak CSS Flush (`tests/js/flush-surface-css.test.mjs`):** Seluruh aturan di `resources/css/flush/*.css` wajib berada di dalam `@media screen`, diawali `html[data-surface="flush"]` atau `:root[data-surface="flush"]`, **tanpa `!important`**, tanpa warna hex mentah, dan `.tw\:` hanya di dalam `:where()`.
> - **Cabang Card (Flag-Off):** Saat `UI_FLUSH_LAYOUT_ENABLED=false`, markup cabang card tetap utuh.
> - **Anti-Slop Hard Gate:** Nol karakter em dash (`U+2014`) pada seluruh copy dan dokumentasi; semua rasio kontras warna diverifikasi via `contrast-check.py`.

---

## Proposed Changes (Cold-Start Context Briefs per Wave)

---

### Wave 0: Standar Portal (`DESIGN.md`, `AGENTS.md`) dan Token Kontras Dark Mode (`tokens.css`)

**Context Brief:** Memformalkan 6 usulan standar dari Tahap 3 `AUDIT.md` dan menyediakan token CSS semantik untuk sorotan opsi aktif di atas dialog serta bingkai `<kbd>` yang lulus WCAG 2.2 AA pada **seluruh 5 preset aksen** Light & Dark Mode.

#### [MODIFY] [tokens.css](file:///c:/laragon/www/adasi_portal_supplier/resources/css/tokens.css)
Tambahkan token semantik pada blok Light (`:root`) dan Dark (`:root[data-theme="dark"]`):
```css
/* :root (Light) */
--ui-option-selected-bg: var(--md-primary-container);
--ui-kbd-border: var(--md-outline-strong);
--ui-kbd-bg: var(--md-surface-container-low);

/* :root[data-theme="dark"] */
--ui-option-selected-bg: var(--md-primary-container);
--ui-kbd-border: var(--md-outline-strong);
--ui-kbd-bg: var(--md-surface-container);
```
**Rasio kontras terverifikasi (`contrast-check.py`):**
- Dark `--ui-option-selected-bg` lintas 5 aksen (`#E6EAF0` primer / `#A5AEBC` sekunder): Brand `#1C2F45` (**11.28:1** / **6.08:1**, focus ring `#7DB2EB` **6.12:1**), Slate `#282F3A` (**11.16:1** / **6.02:1**), Indigo `#252B4D` (**11.36:1** / **6.13:1**), Teal `#153835` (**10.55:1** / **5.69:1**), Violet `#30244D` (**11.71:1** / **6.32:1**) -> **SEMUA LULUS >= 4.5:1**.
- Dark `--ui-kbd-border` (`#838B97` pada `--ui-dialog-bg` `#2F3339`): **3.69:1** -> **LULUS >= 3.0:1 WCAG 1.4.11**.
- Light `--ui-option-selected-bg` (`#EBF3FC`): `#1B1F24` **14.79:1**, `#525B66` **6.16:1** -> **LULUS**.

#### [MODIFY] [DESIGN.md](file:///c:/laragon/www/adasi_portal_supplier/DESIGN.md)
Dokumentasikan 6 pembaruan standar:
1. **Jadwal & Papan Status (§9):** Layar pelacakan operasional di permukaan Flush memakai pola Infor LN 360 (tile KPI/status dapat diklik + `<x-ui.ag-grid>` berkolom `Due Days` & QBE), bukan papan kartu Kanban bersarang; tab Kalender bulanan responsif (`@container`) diizinkan sebagai tampilan pendamping.
2. **Klasifikasi Dialog (§6.6):** (a) Dialog form/utilitas ERP (CRUD master, Extend Deadline, Advanced Export, Print, Search) wajib memakai `.ui-infor-dialog` (top command bar + label rata kanan + `.ui-infor-dialog__statusbar`); (b) konfirmasi singkat destruktif & Command Search portal (T9) boleh memakai `.modal-footer`.
3. **Aturan Top Layer `[popover="manual"]` (§6.6):** Semua floating picker desktop (`x-ui.time-picker`, `x-ui.date-picker`) wajib memakai native Top Layer `[popover="manual"]` agar kebal terhadap `translate` saat `<dialog>` digeser.
4. **Penempatan Utilitas Cetak/Dokumen Keluaran (§11):** Aksi cetak dokumen (`Receipt`, `Payment Advice`) ditempatkan inline di toolbar sebelah `Back` sesuai urutan `Back -> Utilitas -> Destruktif -> Primary paling kanan`.
5. **Varian Flush `<x-ui.timeline>` (§6):** Di dalam `.ui-record-ws` (Flush), entri linimasa tampil sebagai daftar baris datar berpemisah garis tipis, bukan kartu bulat lebar penuh.
6. **Token Sorotan Dialog Dark Mode:** Larangan memakai `--md-surface-container-high` sebagai latar pilihan aktif di atas `--ui-dialog-bg`; wajib memakai `--ui-option-selected-bg`.

#### [MODIFY] [AGENTS.md](file:///c:/laragon/www/adasi_portal_supplier/AGENTS.md)
Ringkas rujukan aturan baru di "Panduan UI" dan tegaskan konsistensi istilah Bahasa Indonesia (`Supplier Impor`, `Supplier Lokal`) pada "UI Language Policy".

**Exit Criteria & Rollback Wave 0:**
- Verifikasi: `npm run build` dan `node --test tests/js/flush-surface-css.test.mjs` lulus.
- Rollback: `git checkout -- DESIGN.md AGENTS.md resources/css/tokens.css`.

---

### Wave 1A (Paralel dengan 1B & 1C): `[F-01]` Top Layer Picker, Integritas Drag `<dialog>`, Kontrak `time-picker` & Label Sync `date-picker`

**Context Brief:** Menyelesaikan `[F-01]` pada akar masalah sekaligus menyiapkan 3 kontrak komponen bersama untuk Wave 2A & 2B agar tidak ada file collision lintas Wave: (1) Top Layer `[popover="manual"]` untuk `.ui-time-panel` dan mode desktop `.ui-calendar-panel`, (2) perbaikan drag `<dialog>` agar sisi kiri modal tidak terpotong, (3) prop `size="sm"` + `compactHint` pada `time-picker.blade.php` (untuk PR Tab 2 Wave 2A), dan (4) `id="{{ $resolvedId }}-trigger"` + retarget otomatis `<label for="{{ $resolvedId }}">` di `calendar.js` (untuk `Date *:` Wave 2B). Mengikuti panduan **Modern Web Guidance** (`dialog` Rule 3, `html §4`).

#### [MODIFY] [time-picker.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/time-picker.blade.php)
- Tambahkan prop `'size' => 'md'` dan `'compactHint' => false`.
- Saat `$size === 'sm'`, terapkan `tw:min-h-[calc(1.5em+0.5rem+2px)] tw:py-1` (sejajar tinggi 32px dengan `date-picker size="sm"`). Saat `$compactHint === true`, sembunyikan `<p id="{{ $hintId }}">` secara visual (`tw:sr-only`) agar tetap terbaca screen reader via `aria-describedby` tanpa memakan tinggi vertikal Tab 2 PR Create.
- Tambahkan atribut `popover="manual"` pada elemen `.ui-time-panel` (baris 85).

#### [MODIFY] [time-picker.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/time-picker.js)
- Feature-detect Popover API: `const supportsPopover = (el) => typeof el?.showPopover === 'function' && typeof el?.hidePopover === 'function';`.
- Di `openPanel()`: tampilkan `panel.hidden = false`, lalu `if (supportsPopover(panel)) { try { panel.showPopover(); } catch {} }`, baru panggil `position()`.
- Di `close()`: jika `supportsPopover(panel) && panel.matches?.(':popover-open')`, panggil `panel.hidePopover()` sebelum `panel.hidden = true`.
- Di `position()`: jika `!supportsPopover(panel)` dan ada ancestor `[data-dialog-moved]`, kompensasi `dialogRect.left` / `dialogRect.top` sebagai fallback browser lama.
- Di `keydown` `Escape` (baris 174 & 201): panggil `event.stopPropagation()` bersama `event.preventDefault()` saat menutup picker sehingga `Escape` pertama hanya menutup picker tanpa menutup `<dialog closedby="any">` induk (verifikasi konsistensi dengan `adasi-modal.js:6,277-282`).
- Tutup panel otomatis jika ancestor `<dialog>` ditutup (`dialog.addEventListener('close', () => close(false))`) atau saat drag dimulai (`adasi:dialog-drag-start` / `pointerdown` pada header).

#### [MODIFY] [date-picker.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/date-picker.blade.php)
- Tambahkan `id="{{ $resolvedId }}-trigger"` pada `<button data-calendar-trigger>` (baris 97) untuk aksesibilitas `<label for>`.
- **Jangan** taruh `popover="manual"` secara statis di markup Blade (lihat alasan mobile bottom sheet + `mobileScrim` di bawah).

#### [MODIFY] [calendar.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/calendar.js)
- Di `initialize()` (baris 144–166): jika `this.trigger?.id` dan `this.native[0]?.id` ada, cari `<label for="${this.native[0].id}">` di dalam `form` / `document` (di luar `[data-calendar-native]`) dan sinkronkan atribut `for` ke `this.trigger.id` sehingga mengklik label eksternal seperti `Date *:` di `#holidayModal` langsung memfokuskan trigger tombol kalender (sementara mode no-JS tetap menunjuk `<input type="date">`).
- Di `open()` / `close()` / `handleViewportChange()` / `movePanelToLayer()` (baris 750–875):
  - **Mode desktop (`!this.isMobile()`):** set `this.panel.setAttribute('popover', 'manual')` jika `supportsPopover(this.panel)` dan panggil `this.panel.showPopover()` agar panel dirender di Top Layer terhadap viewport (kebal `translate` pada `<dialog data-dialog-moved>`).
  - **Mode mobile (`this.isMobile()`):** hapus atribut `popover` (`removeAttribute('popover')`) agar bottom sheet tetap berada pada stacking context yang sama dengan `mobileScrim` (`ensureMobileScrim`).
  - **Di `close()`:** panggil `hidePopover()` segera (sebelum timer `160ms` & sebelum `this.placeholder.after(this.panel)` memindahkan node).
  - Di `onKeydown` `Escape` (baris 696–706): pastikan `event.stopPropagation()` saat menutup kalender.

#### [MODIFY] [adasi-dialog-drag.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/adasi-dialog-drag.js) & [app.css](file:///c:/laragon/www/adasi_portal_supplier/resources/css/app.css)
- Di `app.css:5059-5157`: tambahkan reset popover `.ui-time-panel[popover] { position: fixed; inset: auto; margin: 0; }` dan `.ui-time-panel[popover]:popover-open { display: block; }` (selaras `.ui-calendar-panel[popover]` di baris 5149).
- **Perbaikan root-cause pemotongan tepi kiri dialog (`t2-extend-deadline-real-drag-1366.png`):**
  - Pindahkan penerapan `translate: var(--ui-dialog-drag-x, 0) var(--ui-dialog-drag-y, 0)` pada `app.css:9202-9205` dan `adasi-dialog-drag.js` sehingga tidak terpotong oleh `dialog.ui-native-dialog:has(> .modal-dialog-scrollable) { overflow: hidden; }` (baris 9235): verifikasi batas `clampDialogOffset` + pindahkan `overflow: hidden` ke `.modal-content` (biarkan `<dialog>` tetap `overflow: visible` dan gunakan `translate` pada `dialog` hanya bila box shadow/border tidak terpotong, atau terapkan `translate` pada `.modal-dialog` dengan `clampDialogOffset` memakai `rect` `.modal-dialog`).
  - Dispatch event `adasi:dialog-drag-start` pada `dialog` saat drag mulai (`moved = true`) agar floating picker terbuka (`time-picker` / `calendar`) menutup atau memosisikan ulang dengan rapi.

#### [MODIFY] [time-picker.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/time-picker.test.mjs) & [adasi-dialog-drag.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/adasi-dialog-drag.test.mjs)
- Tambahkan unit test: pemanggilan `showPopover()`/`hidePopover()` saat tersedia, fallback kompensasi koordinat saat `showPopover` absen di dalam `[data-dialog-moved]`, `Escape` memanggil `stopPropagation()`, dan drag `+130, +50` menjaga tepi kiri modal di dalam viewport.

**Exit Criteria & Rollback Wave 1A:**
- `node --test tests/js/time-picker.test.mjs tests/js/adasi-dialog-drag.test.mjs` lulus 100%.
- Uji browser: drag `#extendDeadlineDialog` `+130, +50`, buka time-picker & date-picker: drift `<= 4px`, sisi kiri dialog utuh, `Escape` pertama tutup picker saja.
- Rollback: `git checkout -- resources/views/components/ui/time-picker.blade.php resources/js/time-picker.js resources/views/components/ui/date-picker.blade.php resources/js/calendar.js resources/js/adasi-dialog-drag.js resources/css/app.css tests/js/time-picker.test.mjs tests/js/adasi-dialog-drag.test.mjs`.

---

### Wave 1B (Paralel dengan 1A & 1C): `[F-04]`, `[F-13]`, `[F-14a]` T9 Global Search Dark Contrast, Chip Icons, Spinner & ID Copy

**Context Brief:** Memperbaiki sorotan baris aktif Dark Mode (`1.00:1` -> lulus WCAG di semua 5 aksen), bingkai `<kbd>` (`3.69:1`), ikon non-warna pada chip status (XSS-safe via `<template>` + whitelist tone), indikator loading tanpa menghapus hasil sebelumnya secara tiba-tiba, dan istilah Bahasa Indonesia.

#### [MODIFY] [global-search.css](file:///c:/laragon/www/adasi_portal_supplier/resources/css/global-search.css)
- Baris 69–74: `background: var(--ui-option-selected-bg);`.
- Baris 117–125: `border: 1px solid var(--ui-kbd-border); background: var(--ui-kbd-bg);`.
- Tambahkan gaya `.ui-global-search__results[aria-busy="true"] { opacity: 0.65; transition: opacity var(--ui-motion-fast) var(--ui-easing-standard); }` dan `.ui-global-search__spinner` (indeterminate `<progress>` sesuai MWG `spinner`, menghormati `prefers-reduced-motion: reduce` dan `forced-colors: active`).

#### [MODIFY] [global-search.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/global-search.blade.php) & [global-search.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/global-search.js)
- Tambahkan `<progress class="ui-global-search__spinner" data-global-search-spinner aria-label="{{ __('global_search.searching') }}" hidden></progress>` di dekat input pencarian (di dalam `.ui-global-search__body`).
- Tambahkan `<template data-global-search-tone-icons>` berisi 5 `<x-ui.icon>` dekoratif (`aria-hidden="true"`, `size="xs"`) per tone (`success`: `circle-check`, `warning`: `triangle-alert`, `error`: `circle-alert`, `info`: `info`, `neutral`: `circle-dot`).
- Di `global-search.js:201-206`: whitelist `const TONES = new Set(['success', 'warning', 'error', 'info', 'neutral']); const tone = TONES.has(item.status.tone) ? item.status.tone : 'neutral';`, klon ikon SVG via `toneIcons?.querySelector(\`[data-tone="${tone}"]\`)?.cloneNode(true)` (nol `innerHTML`), dan sisipkan sebelum `<span>` label status.
- Di `global-search.js:250-275`: tampilkan `[data-global-search-spinner]` selama `state.kind === 'pending' || state.kind === 'loading'`; **jangan** panggil `clearResults()` pada cabang `loading` ketika daftar hasil sebelumnya masih terlihat (cukup `select(-1)` + `aria-busy="true"` agar hasil sebelumnya meredup halus tanpa kilatan kosong; panggil `clearResults()` hanya jika `results.hidden` atau saat memasuki `none`/`error`/`short`/`hint`).

#### [MODIFY] [lang/id/global_search.php](file:///c:/laragon/www/adasi_portal_supplier/lang/id/global_search.php)
- Baris 37–38: ubah `Import Supplier` -> `Supplier Impor` dan `Local Vendor` -> `Supplier Lokal` agar konsisten dengan `AGENTS.md` UI Language Policy.

#### [MODIFY] [global-search.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/global-search.test.mjs) & [GlobalSearchTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/GlobalSearch/GlobalSearchTest.php)
- Tambah unit test: klon ikon tone pada chip status, fallback `'neutral'` untuk tone tidak dikenal, spinner tampil saat `pending`/`loading`, dan hasil lama dipertahankan redup saat `loading` dengan seleksi di-reset ke `-1`.

**Exit Criteria & Rollback Wave 1B:**
- `node --test tests/js/global-search.test.mjs` dan `php artisan test tests/Feature/GlobalSearch/GlobalSearchTest.php tests/Unit/TranslationParityTest.php tests/Unit/TranslationContentTest.php` lulus 100%.
- Rollback: `git checkout -- resources/css/global-search.css resources/js/global-search.js resources/views/components/ui/global-search.blade.php lang/id/global_search.php tests/js/global-search.test.mjs tests/Feature/GlobalSearch/GlobalSearchTest.php`.

---

### Wave 1C (Paralel dengan 1A & 1B): `[F-05]`, `[F-17]` T6 Pembacaan PDF Invoice (Loading State, Persistensi Step 2, 0-Match Visual, Locale Sync, CSP & Preferensi Tanggal)

**Context Brief:** Memperbaiki pengalaman baca PDF invoice (`FIN-01`) secara 100% client-side tanpa auto-fill: loading state segera terlihat saat PDF dibaca, pesan gagal baca & 0-kandidat terlihat oleh pengguna awas di Step 1 maupun Step 2 (dengan ikon), pembaruan teks status yang benar saat ganti bahasa EN/ID, penghapusan inline `style="..."`, dan pemakaian `window.AdasiPreferences.displayDate(value, 'human')`.

#### [MODIFY] [lang/en/local_invoice.php](file:///c:/laragon/www/adasi_portal_supplier/lang/en/local_invoice.php) & [lang/id/local_invoice.php](file:///c:/laragon/www/adasi_portal_supplier/lang/id/local_invoice.php)
- Tambah key `pdf_reading.reading` (`en`: `"Reading PDF for suggestions..."`, `id`: `"Membaca PDF untuk saran pengisian..."`), nol em dash dan paritas EN/ID penuh.

#### [MODIFY] [pdf-file-status.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/partials/pdf-file-status.blade.php), [pdf-reading.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/partials/pdf-reading.blade.php) & [form.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/form.blade.php)
- Di `pdf-file-status.blade.php`: bungkus pesan dengan flex berikon `<x-ui.icon name="info" size="xs" class="tw:shrink-0" aria-hidden="true" />` + `<span data-pdf-reading-status-text></span>` dan atribut `data-pdf-reading-status="{{ $source }}" data-pdf-state=""` + `aria-live="polite"`.
- Di `pdf-reading.blade.php`: sertakan key `'reading' => __('local_invoice.pdf_reading.reading')` di JSON `[data-invoice-pdf-messages]`.
- Di `form.blade.php` (bagian atas Step 2, di atas `<x-ui.form-section>` pertama): sisipkan kontainer ringkasan kompak `<div data-pdf-step2-notice hidden class="tw:flex tw:items-start tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container-low tw:px-3 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant" role="status"><x-ui.icon name="info" size="xs" class="tw:mt-0.5 tw:shrink-0" aria-hidden="true" /><span data-pdf-step2-notice-text></span></div>`.

#### [MODIFY] [invoice-pdf-suggestions.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/invoice-pdf-suggestions.js)
- Buat helper `setSlotStatus(slot, state, copy)` yang mengatur `slot.state = state`, `slot.status.dataset.pdfState = state`, `slot.status.setAttribute('aria-busy', String(state === 'reading'))`, mengisi `[data-pdf-reading-status-text]` via `textContent` (fallback `slot.status.textContent` untuk kompatibilitas unit test DOM minimalis), mengatur `slot.status.hidden = !copy`, serta menyinkronkan `[data-pdf-step2-notice]` (menampilkan ringkasan apabila salah satu slot berstatus `reading`, `unreadable`, atau `none` saat tidak ada saran yang ditemukan).
- Di `read(slot)` (baris 186–232):
  - Sebelum `await slot.reader.read(file)`: panggil `setSlotStatus(slot, 'reading', messages.reading)`.
  - Di `catch`: panggil `setSlotStatus(slot, 'unreadable', messages.unreadable)` + `announce(messages.unreadable)`.
  - Jika `found.length === 0`: panggil `setSlotStatus(slot, 'none', messages.none)` + `announce(messages.none)`.
  - Jika `found.length > 0`: panggil `setSlotStatus(slot, 'found', '')`.
- **Perbaikan `adasi:locale-changed` (baris 269–271):** Petakan `slot.state` (`reading` -> `messages.reading`, `unreadable` -> `messages.unreadable`, `none` -> `messages.none`) agar pergantian bahasa tidak pernah menimpa status `reading`/`none` dengan teks `unreadable`, serta perbarui `[data-pdf-step2-notice]`!
- **Preferensi format tanggal (baris 64):** Gunakan `const preferred = view.AdasiPreferences?.displayDate?.(value, 'human'); return (typeof preferred === 'string' && preferred.trim() !== '') ? preferred : dateFormat.format(new Date(\`${value}T00:00:00Z\`));` (mengikuti kontrak terverifikasi di `adasi-ag-calendar-dom.js:75-79`).

#### [MODIFY] [pdf-suggestion.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/partials/pdf-suggestion.blade.php)
- Baris 3 & 8: ganti `style="overflow-wrap: anywhere;"` dengan kelas Tailwind 4 `tw:wrap-anywhere`.

#### [MODIFY] [invoice-pdf-suggestions.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/invoice-pdf-suggestions.test.mjs) & [InvoicePdfReadingFormTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/LocalInvoice/InvoicePdfReadingFormTest.php)
- Tambah test: `reading` segera tampak sebelum promise resolve, `none` tampil visual saat 0 kandidat, `[data-pdf-step2-notice]` diperbarui, `adasi:locale-changed` memelihara `reading`/`none`/`unreadable` dengan tepat, dan `AdasiPreferences.displayDate` dipakai.

**Exit Criteria & Rollback Wave 1C:**
- `node --test tests/js/invoice-pdf-suggestions.test.mjs` dan `php artisan test tests/Feature/LocalInvoice/InvoicePdfReadingFormTest.php tests/Feature/Security/CspStaticMarkupComplianceTest.php tests/Unit/TranslationParityTest.php` lulus 100%.
- Rollback: `git checkout -- resources/js/invoice-pdf-suggestions.js resources/views/local-invoices/partials/ resources/views/local-invoices/form.blade.php lang/en/local_invoice.php lang/id/local_invoice.php tests/js/invoice-pdf-suggestions.test.mjs tests/Feature/LocalInvoice/InvoicePdfReadingFormTest.php`.

---

### Wave 2A (Paralel dengan 2B & 2C, pasca Wave 1A): `[F-02]`, `[F-06]`, `[F-10]`, `[F-15]` T2 & T3 Procurement Requisition, Sealed Bidding & Infor Dialog

**Context Brief:** Menuntaskan seluruh temuan T2 & T3: zona waktu wajib `WIB` di `sealed.blade.php`, rendering `$icon` di `<x-ui.status-chip>` + `icon="lock"` + layout Flush `sealed.blade.php`, Tab 2 PR Create horizontal bergaya Tab 1 (muat di atas lipatan 36% `#prHeaderPane` pada `1366x768`) + `'is_sealed'` di `$tab2Keys` + checkbox target >= `24px`, upgrade `#extendDeadlineDialog` ke `.ui-infor-dialog` (tetap kompatibel dengan `data-async-submit`), dan urutan tombol header PR Show `Cancel PR` sebelum `Open Offers`.

#### [MODIFY] [status-chip.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/status-chip.blade.php)
- Render `<x-ui.icon :name="$icon" size="xs" class="tw:shrink-0" aria-hidden="true" />` di dalam `<span>` sebelum `<span class="tw:truncate">{{ $slot }}</span>` ketika `filled($icon)`. (Terverifikasi 15 pemanggil existing sudah mengirim `icon="..."` tanpa ikon duplikat di dalam slot.)

#### [MODIFY] [sealed.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/quotations/sealed.blade.php)
- Baris 48 (`[F-02]`): ganti `$regionalFormatter->timestamp($quotation->submitted_at, 'datetime_comma')` menjadi **`$regionalFormatter->zonedTimestamp($quotation->submitted_at, 'datetime_comma')`**.
- Baris 26 (`[F-15]`): tambahkan `icon="lock"` pada `<x-ui.status-chip>`.
- Baris 37 (`[F-15]`): saat `\App\Support\Ui\Surface::flush()` aktif, tampilkan blok identitas tersegel menggunakan `<x-ui.record-fields>` datar tanpa pembungkus `<x-ui.card>` (pertahankan `<x-ui.card>` saat flag off).

#### [MODIFY] [_infor_form_header.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_infor_form_header.blade.php), [_logistics_fields.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_logistics_fields.blade.php), [_quotation_deadline_fields.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_quotation_deadline_fields.blade.php) & [_sealed_field.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_sealed_field.blade.php)
- Baris 14 `_infor_form_header.blade.php`: tambahkan `'is_sealed'` ke `$tab2Keys`.
- Baris 492–502 `_infor_form_header.blade.php`: oper `['pr' => $sourcePr, 'inforLayout' => true]` saat me-include `_logistics_fields` (sehingga cabang card di `purchasing/pr/create.blade.php:154` & `edit.blade.php:162` tetap byte-identical!).
- Di `_logistics_fields.blade.php`, `_quotation_deadline_fields.blade.php`, `_sealed_field.blade.php`: saat `$inforLayout ?? false` bernilai true, render tata letak `.ui-infor-form__columns` 2 kolom horizontal (kiri: `Port of Discharge` & `Incoterm` `size="sm"`; kanan: pasangan kompak `Deadline Date` `size="sm"` + `Deadline Time` `size="sm" :compact-hint="true"` + baris `Seal offers`) sehingga seluruh 5 kontrol muat di atas lipatan `#prHeaderPane` (36% tinggi layar `1366x768`) tanpa scrollbar.
- Di `_sealed_field.blade.php`: pastikan wrapper checkbox `#is_sealed` + `<label for="is_sealed">` memiliki `tw:min-h-6` (`>= 24px`, `tw:pointer-coarse:min-h-11`, `tw:cursor-pointer`) serta area klik input/label memenuhi WCAG 2.2 AA 2.5.8.

#### [MODIFY] [_deadline_dialog.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_deadline_dialog.blade.php) & [purchasing/pr/show.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/show.blade.php)
- `_deadline_dialog.blade.php`: ubah menjadi `class="ui-native-dialog ui-infor-dialog ui-density-modal"` dengan:
  - `.ui-infor-dialog__commands` top command bar di dalam `<form data-async-submit ...>` berisi tombol `<button type="submit" class="ui-ag-command ui-motion ui-focus-ring">` (`Save deadline`) dan `<button type="button" ... data-ui-modal-close>` (`Cancel`), memastikan `async-form-submit.js` / `submit-guard.js` tetap menangkap tombol submit dengan benar.
  - `.ui-infor-dialog__fields` (label rata kanan + `date-picker size="sm"`, `time-picker size="sm" :compact-hint="true"`, `textarea` Reason) + mempertahankan `<p id="extendDeadlineHint">` (target `aria-describedby`).
  - `.ui-infor-dialog__statusbar` di dasar dialog menampilkan `{{ $pr->pr_number ?? __('purchasing.copy.draft') }} | {{ $zone }}`.
  - Hapus `.modal-footer` (sedangkan `_open_offers_dialog.blade.php` tetap memakai `.modal-footer` dengan `autofocus` di `Cancel`).
- `purchasing/pr/show.blade.php:105-121`: tukar urutan `@if($canCancelPr)` (`danger-outline`) sebelum `@if($canOpenOffers)` (`primary`) agar sesuai `DESIGN.md §11`.

#### [MODIFY] [QuotationDeadlineUiTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Procurement/QuotationDeadlineUiTest.php) & [SealedBiddingTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Procurement/SealedBiddingTest.php)
- Tambahkan assertions: halaman `purchasing.quotations.sealed` menampilkan `WIB` untuk preferensi `system` & merender SVG ikon `lock`; validasi `is_sealed` invalid memunculkan badge error di Tab 2; tombol `Cancel PR` tampil sebelum `Open Offers` pada PR Show; `#extendDeadlineDialog` memakai `.ui-infor-dialog` & `.ui-infor-dialog__statusbar`.

**Exit Criteria & Rollback Wave 2A:**
- `php artisan test tests/Feature/Procurement/QuotationDeadlineUiTest.php tests/Feature/Procurement/QuotationDeadlineTest.php tests/Feature/Procurement/QuotationDeadlineExtensionTest.php tests/Feature/Procurement/SealedBiddingTest.php tests/Feature/Procurement/SealedOfferLeakTest.php` lulus 100%.
- Rollback: `git checkout -- resources/views/components/ui/status-chip.blade.php resources/views/purchasing/quotations/sealed.blade.php resources/views/purchasing/pr/ tests/Feature/Procurement/QuotationDeadlineUiTest.php tests/Feature/Procurement/SealedBiddingTest.php`.

---

### Wave 2B (Paralel dengan 2A & 2C, pasca Wave 1A): `[F-12]` T1 Office Holidays (Label `Date *:`, Statusbar Dialog, 1-Klik Drill Edit)

**Context Brief:** Memperbaiki 3 catatan kecil pada T1 (`Office Holidays`) dengan memanfaatkan kontrak `id="holiday-date-trigger"` & label-sync otomatis yang telah disiapkan di Wave 1A: mengganti `<span aria-hidden="true">Date *:</span>` menjadi `<label for="holiday-date">`, menambahkan `.ui-infor-dialog__statusbar`, dan mengaktifkan 1-klik panah drill `->` untuk membuka modal Edit Holiday bagi pengguna berizin ubah.

#### [MODIFY] [business-holidays/index.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/business-holidays/index.blade.php) & [BusinessHolidayController.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Controllers/BusinessHolidayController.php)
- Di `BusinessHolidayController::mapGridRow()`: pastikan `edit_holiday` hanya di-emit bila `Gate::allows('update', $holiday)` (dan `delete_holiday` bila `Gate::allows('delete', $holiday)`) untuk pertahanan mendalam (*defense-in-depth*).
- Di `business-holidays/index.blade.php`:
  - Tambahkan `drill-action="edit_holiday"` pada `<x-ui.ag-grid id="businessHolidaysGrid" ...>`.
  - Ganti `<span class="ui-infor-dialog__label ..." aria-hidden="true">Date *:</span>` (baris 84–86) menjadi `<label for="holiday-date" class="ui-infor-dialog__label ui-infor-dialog__label--required">` (yang otomatis diretarget ke `holiday-date-trigger` oleh `calendar.js` Wave 1A saat enhanced, sambil tetap berfungsi di mode no-JS!).
  - Tambahkan `.ui-infor-dialog__statusbar` di bagian bawah `<form id="holidayForm">` menampilkan status aktif (`Add Holiday` / `Edit Holiday`) dan perbarui pada fungsi `fill(mode, holiday)`.

#### [MODIFY] [adasi-ag-drill.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/grid/adasi-ag-drill.js) & [adasi-ag-drill.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/adasi-ag-drill.test.mjs)
- Pertahankan `findDrillAction(rowData, drillKey)` **tetap strictly GET-only** (menjaga kontrak `tests/js/adasi-ag-drill.test.mjs:65` & `adasi-ag-row-commands.js:79` 100% utuh).
- Tambahkan helper `findCommandDrillAction(rowData, drillKey)` untuk aksi non-GET yang aktif (`disabled !== true`, `isSafeGridUrl(action.url)`).
- Di `createDrillCellElement()`: bila `findDrillAction` null namun `findCommandDrillAction` cocok, render `<button type="button" class="ui-ag-drill ui-focus-ring" data-ag-drill="action">` dengan `aria-label` memakai **`action.label`** (mis. `"Edit Holiday: Tahun Baru Masehi"`, bukan `"Open"`) yang saat diklik men-dispatch `CustomEvent('adasi:ag-grid:action', { bubbles: true, cancelable: true, detail: { action, rowData, rowNode, buttonEl: button } })` pada `hostEl`.

#### [MODIFY] [BusinessHolidayManagementTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/BusinessCalendar/BusinessHolidayManagementTest.php)
- Tambahkan assertion bahwa halaman index memuat `drill-action="edit_holiday"`, `<label for="holiday-date"`, dan `.ui-infor-dialog__statusbar`.

**Exit Criteria & Rollback Wave 2B:**
- `node --test tests/js/adasi-ag-drill.test.mjs tests/js/adasi-ag-select-drill.test.mjs` dan `php artisan test tests/Feature/BusinessCalendar/BusinessHolidayManagementTest.php tests/Feature/BusinessCalendar/DeliveryHolidayTest.php` lulus 100%.
- Rollback: `git checkout -- resources/views/business-holidays/index.blade.php app/Http/Controllers/BusinessHolidayController.php resources/js/grid/adasi-ag-drill.js tests/js/adasi-ag-drill.test.mjs tests/Feature/BusinessCalendar/BusinessHolidayManagementTest.php`.

---

### Wave 2C (Paralel dengan 2A & 2B, pasca Wave 0): `[F-08]`, `[F-11]`, `[F-18]` T4 Claim Create Flush & T5 Payment Advice Uniformity + PDF Align

**Context Brief:** Menghapus kartu bersarang & tombol merah pada `purchasing/claims/create.blade.php`, menyeragamkan penempatan tombol utilitas `Receipt` & `Payment Advice` secara inline sebelah `Back` pada ketiga halaman detail invoice sesuai `DESIGN.md §11`, dan menyelaraskan lebar kolom `Bank Fee Share` di PDF Payment Advice.

#### [MODIFY] [purchasing/claims/create.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/claims/create.blade.php)
- Baris 75 (`[F-11]`): ubah tombol submit `Send Claim to Supplier` dari `variant="danger"` menjadi **`variant="primary"`**.
- Baris 25–27 & 86–103 (`[F-11]`): ganti 3 `div` kotak bersarang (`tw:bg-surface-low tw:border tw:rounded-ui-sm`) di sidebar `QC Inspection Reference` menjadi `<x-ui.record-fields :title="__('purchasing.copy.qc_inspection_reference')">` datar; saat `\App\Support\Ui\Surface::flush()` aktif, hilangkan `<x-ui.card>` pembungkus ganda di atas tabel perbandingan NG (pakai section datar Flush).

#### [MODIFY] [local-invoices/detail.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/detail.blade.php), [finance/invoices/show.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/finance/invoices/show.blade.php) & [purchasing/local-vendors/invoice-show.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/local-vendors/invoice-show.blade.php)
Terapkan urutan seragam `DESIGN.md §11`: **`Back (kiri) -> Receipt -> Payment Advice -> [Destruktif Cancel] -> [Primary Approve / Resubmit paling kanan]`**:
- `local-invoices/detail.blade.php:79-118`: pindahkan `Receipt` (verifikasi controller `receipt()` sebelum mengunci `@if($invoice->receipt)` agar paritas aman jika receipt dibuat on-demand) dan `Payment Advice` (`@if(Route::has($portal.'.invoices.payment-advice.print') && $invoice->hasPaymentAdvice())`) ke `<x-slot:actions>` tepat setelah `Back`, sebelum `Cancel` dan `Resubmit`; pertahankan `Document Chain` Smart Panel trigger di `<x-slot:references>`.
- `finance/invoices/show.blade.php:69-94`: pindahkan `Back` ke posisi paling kiri, diikuti `Print Receipt`, lalu `Payment Advice`, dan `Approve` (`variant="primary"`) paling kanan.
- `purchasing/local-vendors/invoice-show.blade.php:45-61`: pindahkan `Back` ke posisi paling kiri, diikuti `View Receipt`, lalu `Payment Advice`; tambahkan `<x-slot:references>` dengan trigger Smart Panel `Document Chain` yang dijaga ketat oleh `app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessSlug(auth()->user(), 'purchasing.local-vendors')` (sesuai kontrak `DocumentChainResolverService.php:598-630`).

#### [MODIFY] [pdf/payment-advice.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/pdf/payment-advice.blade.php)
- Baris 170–173 (`[F-18]`): samakan lebar kolom tabel catatan `Bank Fee Share` dari `34% / 2% / 64%` menjadi **`24% / 2% / 74%`** agar titik dua `:` sejajar vertikal dengan blok identitas atas.

#### [MODIFY] [MaterialClaimDraftTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Qc/MaterialClaimDraftTest.php) & [PaymentAdvicePdfTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/LocalInvoice/PaymentAdvicePdfTest.php)
- Tambah assertion urutan tombol (`Back` sebelum `Payment Advice` di Finance & Purchasing; `Payment Advice` tampil inline di Supplier Local; `claims/create` tidak lagi memakai `variant="danger"` pada tombol submit utama).

**Exit Criteria & Rollback Wave 2C:**
- `php artisan test tests/Feature/Qc/MaterialClaimDraftTest.php tests/Feature/MaterialClaimSecurityAndUiTitleTest.php tests/Feature/LocalInvoice/PaymentAdvicePdfTest.php tests/Feature/FinanceVerificationV2Test.php` lulus 100%.
- Rollback: `git checkout -- resources/views/purchasing/claims/create.blade.php resources/views/local-invoices/detail.blade.php resources/views/finance/invoices/show.blade.php resources/views/purchasing/local-vendors/invoice-show.blade.php resources/views/pdf/payment-advice.blade.php tests/Feature/Qc/MaterialClaimDraftTest.php tests/Feature/LocalInvoice/PaymentAdvicePdfTest.php`.

---

### Wave 3 (Pasca Wave 2A & 2C): `[F-07]`, `[F-16]` T7 Konsolidasi Linimasa Flush, Hierarki Heading, Empty State & Tab Smart Panel

**Context Brief:** Menghilangkan scrollbar horizontal desktop 4 tab Smart Panel (`576px`), menambahkan varian datar Flush untuk `<x-ui.timeline>` di dalam `.ui-record-ws`, mengonsolidasikan duplikasi ringkasan langkah lama pada 5 detail page & tab `pr-deadline` pada PR Show (sambil mempertahankan fakta non-event di `purchasing/po/show.blade.php`, atribut `id="sec-timeline"`, serta payload waktu tenggat `PrBiddingEvent` di `DocumentTimelineService` & `ContextSmartPanelController`), memperbaiki lompatan heading `H1 -> H3`, dan memperbarui `<x-ui.empty-state>` untuk `[F-16]`.

#### [MODIFY] [smart-panel.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/smart-panel.blade.php)
- Baris 55–96: rapatkan padding & font 4 tab dari `tw:px-[0.875rem] tw:text-[0.875rem] tw:gap-2` menjadi `tw:px-2.5 tw:text-ui-xs tw:gap-1.5` dan kontainer `<nav>` menjadi `tw:px-3 tw:sm:px-4` (tetap menjaga `tw:min-h-[2.5rem] tw:pointer-coarse:min-h-[3rem]` untuk WCAG 2.5.8) sehingga semua 4 label lengkap muat di `576px` (`scrollWidth <= clientWidth` pada desktop `1366x768`) sambil tetap dapat digulir pada `390px`.

#### [MODIFY] [empty-state.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/empty-state.blade.php) & [timeline.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/components/ui/timeline.blade.php)
- `empty-state.blade.php`: tambahkan prop `'compact' => false` (`tw:py-4` vs `tw:py-8`, ikon `md` vs `lg`) dan `'headingLevel' => 'h3'` (whitelist `in_array($headingLevel, ['h2', 'h3', 'h4'], true) ? $headingLevel : 'h3'`).
- `timeline.blade.php`:
  - Tambahkan prop `'headingLevel' => 'h2'` (whitelist `h2|h3|h4`) dan gunakan `<{{ $headingTag }}>` pada baris 28.
  - Baris 20–21 (`[F-16]`): ganti `<p>` polos dengan `<x-ui.empty-state icon="history" :title="__('timeline.empty')" :compact="true" :heading-level="$headingTag" />`.
  - Apabila entri membawa `target_at` (`CarbonInterface`, mis. tenggat baru pada `deadline_set` / `deadline_extended`), tampilkan elemen `<time class="ui-tabular-nums" datetime="{{ $entry['target_at']->toIso8601String() }}">{{ $formatter->zonedTimestamp($entry['target_at'], 'datetime_comma') }}</time>` di dalam baris status sehingga kontrak `QuotationDeadlineUiTest:59,131` terpenuhi.

#### [MODIFY] [DocumentTimelineService.php](file:///c:/laragon/www/adasi_portal_supplier/app/Services/Timeline/DocumentTimelineService.php) & [ContextSmartPanelController.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Controllers/ContextSmartPanelController.php)
- `DocumentTimelineService.php:185-192`: baca `$event->payload['deadline']` (parse ke `CarbonImmutable` sebagai `target_at`) dan `$event->payload['previous']` (jika ada) untuk entri `PrBiddingEvent::DEADLINE_SET` / `DEADLINE_EXTENDED`, lalu format informasi perubahan tenggat melalui `RegionalDisplayFormatter::zonedTimestamp(..., 'datetime_comma')` (menjamin `'09 Nov 2026, 17:00 WIB'` dan `datetime="2026-11-09T10:00:00Z"` muncul di `#pr-timeline`).
- `ContextSmartPanelController.php:50-58`: seragamkan serialisasi JSON `target_at` / `status_text` agar tab Timeline di Smart Panel menampilkan detail tenggat yang sama dengan halaman PR Show.

#### [MODIFY] [resources/css/flush/record.css](file:///c:/laragon/www/adasi_portal_supplier/resources/css/flush/record.css)
Di dalam `@media screen`, tambahkan aturan datar khusus Flush (mematuhi seluruh aturan A–D `tests/js/flush-surface-css.test.mjs`, nol `!important`, nol warna hex, tidak menyentuh Smart Panel slide-over):
```css
html[data-surface="flush"] .ui-record-ws .ui-smart-panel-node {
    background: transparent;
    border: 0;
    border-bottom: 1px solid var(--md-outline-variant);
    border-radius: 0;
    padding: 0.5rem 0.25rem;
    box-shadow: none;
}
html[data-surface="flush"] .ui-record-ws .ui-smart-panel-timeline__item:last-child .ui-smart-panel-node {
    border-bottom: 0;
}
```

#### [MODIFY] 7 Halaman Detail Dokumen
- `purchasing/pr/show.blade.php`: hapus tab `'pr-deadline'` & pane `<x-ui.record-pane id="pr-deadline">` (pastikan `<x-ui.timeline type="pr" :document="$pr" heading-level="h2" />` merender semua `pr_bidding_events`; hapus `_deadline_history.blade.php` & dead variable `$biddingEvents` bila tidak lagi direferensikan di view/controller).
- `purchasing/po/show.blade.php`: **pertahankan `id="sec-timeline"` dan blok `<x-ui.record-fields>` fakta non-event** (`DocumentTimelinePagesTest:79-93`, `LocalInvoiceViewTimezoneTest:188`), beri `:title="__('purchasing.copy.order_timeline')"` (merender `<h2>`) di atas fakta, dan tambahkan `<h2 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('timeline.label') }}</h2>` sebelum `<x-ui.timeline type="po" :document="$po" heading-level="h3" />`.
- `supplier/po/show.blade.php`, `purchasing/shipments/show.blade.php`, `supplier/shipments/show.blade.php`, `purchasing/claims/show.blade.php`, `supplier/claims/show.blade.php`: hapus blok duplikat `<x-ui.record-fields>` `@foreach($timeline as $step)` dan gunakan `<x-ui.timeline ... heading-level="h2" />` sebagai sumber tunggal (sebelum menghapus, verifikasi tidak ada test lain yang meng-assert label legacy `$step['label']`).

#### [MODIFY] [DocumentTimelinePagesTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Timeline/DocumentTimelinePagesTest.php), [QuotationDeadlineUiTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Procurement/QuotationDeadlineUiTest.php) & [smart-panel.test.mjs](file:///c:/laragon/www/adasi_portal_supplier/tests/js/smart-panel.test.mjs)
- Tambahkan assertion heading berurutan (nol `H1 -> H3` pada `#pr-timeline` dan `#po-timeline`), empty state kompak memakai `<x-ui.empty-state>`, dan keberadaan detail tenggat di `#pr-timeline`.

**Exit Criteria & Rollback Wave 3:**
- `php artisan test tests/Feature/Timeline/ tests/Feature/Procurement/QuotationDeadlineUiTest.php tests/Feature/Timezone/LocalInvoiceViewTimezoneTest.php` lulus 100%.
- `node --test tests/js/flush-surface-css.test.mjs tests/js/smart-panel.test.mjs tests/js/smart-panel-timeline.test.mjs` lulus 100%.
- Rollback: `git checkout -- resources/views/components/ui/smart-panel.blade.php resources/views/components/ui/empty-state.blade.php resources/views/components/ui/timeline.blade.php resources/css/flush/record.css app/Services/Timeline/DocumentTimelineService.php app/Http/Controllers/ContextSmartPanelController.php resources/views/purchasing/pr/show.blade.php resources/views/purchasing/po/show.blade.php resources/views/supplier/po/show.blade.php resources/views/purchasing/shipments/show.blade.php resources/views/supplier/shipments/show.blade.php resources/views/purchasing/claims/show.blade.php resources/views/supplier/claims/show.blade.php`.

---

### Wave 4 (Independen pasca Wave 0): `[F-03]`, `[F-09]`, `[F-14b]` T8 Redesign Arrival Schedule ke Infor LN 360 KPI Tiles + Server-Mode `<x-ui.ag-grid>` + Kalender AJAX

**Context Brief:** Mengganti papan kartu Kanban bersarang pada tab `PO Board` & `Shipment Board` menjadi arsitektur **Infor LN 360 Workbench** (`tdpur8310m000` + `tdpur8360m000`): strip tile KPI/status dapat diklik + Server-mode `<x-ui.ag-grid>` terdaftar di `TableViewRegistry` (kolom `Due Days` bertanda dengan ikon urgensi non-warna, QBE, sortir, drill `->`, paginasi penuh tanpa batas 50 baris), memperbaiki tombol `Reset` palsu + visibilitas dinamis pasca AJAX filter (`[F-09]`), menghidupkan navigasi bulan Kalender via `AdasiServerTabs.navigate()` tanpa mutasi kelas tab (`[F-09]`), dan menyelaraskan label tab EN/ID (`[F-14b]`).

#### [MODIFY] [routes/web.php](file:///c:/laragon/www/adasi_portal_supplier/routes/web.php)
Tambahkan 4 rute GET JSON pada grup middleware/prefix identik dengan `arrival-schedule.index`:
- `purchasing.arrival-schedule.po-grid-data` (`GET /purchasing/arrival-schedule/po-grid-data`)
- `purchasing.arrival-schedule.shipment-grid-data` (`GET /purchasing/arrival-schedule/shipment-grid-data`)
- `supplier.arrival-schedule.po-grid-data` (`GET /supplier/arrival-schedule/po-grid-data`)
- `supplier.arrival-schedule.shipment-grid-data` (`GET /supplier/arrival-schedule/shipment-grid-data`)

#### [MODIFY] [TableViewRegistry.php](file:///c:/laragon/www/adasi_portal_supplier/app/Support/Grid/TableViewRegistry.php)
Daftarkan 4 `table_key` baru pada allowlist default-deny `DEFINITIONS`:
- `purchasing.arrival_schedule.purchase_orders`: `roles: ['purchasing']`, `supplier_scopes: []`, `team_eligible: true`, kolom `['due_days', 'po_number', 'supplier_name', 'estimated_arrival', 'actual_arrival', 'awards_count', 'status', 'actions']`, `required_columns: ['po_number', 'actions']`, `locked_left: ['due_days', 'po_number']`, `locked_right: ['actions']`.
- `purchasing.arrival_schedule.shipments`: `roles: ['purchasing']`, `supplier_scopes: []`, `team_eligible: true`, kolom `['due_days', 'shipment_number', 'supplier_name', 'estimated_arrival_date', 'actual_arrival_date', 'items_count', 'status', 'actions']`.
- `supplier.arrival_schedule.purchase_orders`: `roles: ['supplier']`, `supplier_scopes: ['import']`, **`team_eligible: false`**, tanpa kolom `supplier_name`.
- `supplier.arrival_schedule.shipments`: `roles: ['supplier']`, `supplier_scopes: ['import']`, **`team_eligible: false`**, tanpa kolom `supplier_name`.

#### [MODIFY] [ArrivalScheduleService.php](file:///c:/laragon/www/adasi_portal_supplier/app/Services/Procurement/ArrivalScheduleService.php), [ShowsArrivalSchedule.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Controllers/Concerns/ShowsArrivalSchedule.php), [Purchasing/ArrivalScheduleController.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Controllers/Purchasing/ArrivalScheduleController.php) & [Supplier/ArrivalScheduleController.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Controllers/Supplier/ArrivalScheduleController.php)
- **Keamanan & Otorisasi pada endpoint JSON:** Setiap endpoint `poGridData` / `shipmentGridData` wajib memanggil gerbang `MenuAccessService` untuk kedua rute (`purchase-orders` & `shipments`), hashid-only `resolveSupplierFilter()` pada Purchasing (menolak ID integer mentah dengan `404`), isolasi `ArrivalScheduleViewer::supplier($user->id)` pada Supplier, header `Cache-Control: private, no-store`, dan `select()` allowlist (nol harga/amount/margin).
- **Ringkasan KPI 360 (`purchaseOrderSummary` & `shipmentSummary`):**
  - PO buckets: `all_open`, `overdue`, `due_7_days`, `active`, `waiting_qc`, `claim_needed`, plus tautan tenang `completed`.
  - Shipment buckets: `all_open`, `drafts` (hanya `$viewer->isSupplier`), `late`, `in_transit`, `arrived` (30 hari terakhir).
- **Query Grid & `GridColumn` `due_days`:**
  - Gunakan `GridColumn` dengan `sortUsing` & `filterUsing` closures (bukan ekspresi SQL di `dbColumn` karena `GridColumn.php:96-111` menolak non-identifier): hitung `DATEDIFF(estimated_arrival, ?)` (parameter binding `$today->toDateString()`) dengan `IS NULL` selalu di akhir; format sel `due_days` menggunakan `GridCells::status` / badge bertanda (`-8d` merah + ikon urgensi, `0d` biru, `+5d` netral) agar tidak mengandalkan warna saja.
  - Default order: paling terlambat / estimasi paling awal dulu, `NULL` paling akhir.
  - `keptQuery` di `ShowsArrivalSchedule.php:59-63`: **jangan** bawa parameter `bucket` lintas tab (buang `bucket` pada tautan pindah tab `_nav.blade.php` sehingga `bucket=waiting_qc` tidak bocor ke Shipments/Calendar).
  - Kirim `hasFilters` di metadata `ServerTabsResponse` agar tombol `Reset` di luar `[data-server-tabs-content]` selalu sinkron saat filter diterapkan/dihapus lewat AJAX.

#### [MODIFY] Views & CSS Arrival Schedule + [DELETE] [_column.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/arrival-schedule/_column.blade.php)
- `arrival-schedule/index.blade.php`:
  - Perbaiki `:has-active-filters="$hasFilters"` (`[F-09]`).
  - Set `cacheTtlMs: 0` pada `AdasiServerTabs.init` agar angka KPI 360 & `:initial-extra-params` grid selalu segar.
  - Di listener `adasi:server-tabs:updated`: perbarui `reset.href` DAN tampil/sembunyikan tombol `Reset` berdasarkan kondisi filter aktif, serta pastikan `window.AdasiAgGrid.boot` aman terhadap pergantian tab cepat (`el.isConnected` guard di `app.js:153-163` jika diperlukan).
- `arrival-schedule/_nav.blade.php` & `lang/{en,id}/arrival_schedule.php` (`[F-14b]`):
  - Label tab EN: `Purchase Orders`, `Shipments`, `Calendar`.
  - Label tab ID: `Pesanan Pembelian`, `Pengiriman`, `Kalender`.
- `arrival-schedule/_po-board.blade.php` & `_shipment-board.blade.php`:
  - Render strip tile KPI/status 360 (`.ui-arrival-kpis`) dengan kelas aktif netral/primary (`.ui-arrival-kpi.is-active` memakai `--md-primary` / `--md-primary-container`, bukan `.ui-workbench360__kpi-tile.is-active` yang hardcoded merah `--md-error`; hanya tile `Overdue`/`Late` memakai `.ui-arrival-kpi--danger.is-active`).
  - Render `<x-ui.ag-grid drill-action="detail" variant="index" :table-key="..." :data-url="..." :views-endpoint="..." :initial-view="..." :saved-views="..." :can-share-team-views="..." :columns="..." :initial-extra-params="..." command-bar searchable ... />`.
  - Hapus `_column.blade.php` setelah nol pemanggil tersisa.
- `arrival-schedule/_calendar.blade.php` (`[F-09]`):
  - Tambahkan atribut `data-arrival-month-link` pada 3 tautan `Previous month` / `Current month` / `Next month` (hubungkan lewat delegated click listener di `index.blade.php` yang memanggil `window.AdasiServerTabs.navigate('#arrivalScheduleContainer', link.href)`, mengikuti pola `exchange-rates.js:303` sehingga `server-tabs.js:1032-1065` tidak memutasi kelas outline button!).
  - Tambahkan `data-server-tabs-form` pada `<form class="ui-arrival-calendar__jump">` agar lompat bulan berjalan mulus via AJAX.
- `resources/css/arrival-schedule.css` & `resources/css/flush/arrival-schedule.css`:
  - Hapus gaya papan kartu Kanban lama (`.ui-arrival-board`, `.ui-arrival-column`, `.ui-arrival-card`), tambahkan gaya strip tile KPI 360 responsif (`.ui-arrival-kpis`, `.ui-arrival-kpi`), pertahankan 100% gaya Kalender responsif `@container ui-arrival`, dan penuhi seluruh kontrak `tests/js/flush-surface-css.test.mjs`.

#### [MODIFY] [ArrivalScheduleTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Procurement/ArrivalScheduleTest.php)
- Perbarui & perluas pengujian: angka KPI 360 akurat, endpoint `po-grid-data` & `shipment-grid-data` memaginasi `> 50` baris tanpa potongan, `due_days` sortir & filter bekerja, 403 lintas supplier / non-import / menu dicabut pada seluruh 4 endpoint JSON, `TableViewRegistry` menolak team view untuk supplier, nol harga/amount dalam payload JSON, `:has-active-filters` false saat tanpa filter, dan navigasi bulan Kalender memakai `data-arrival-month-link` + `data-server-tabs-form`.

**Exit Criteria & Rollback Wave 4:**
- `php artisan test tests/Feature/Procurement/ArrivalScheduleTest.php tests/Unit/TranslationParityTest.php tests/Unit/TranslationContentTest.php` + `node --test tests/js/flush-surface-css.test.mjs` lulus 100%.
- Rollback: `git checkout -- routes/web.php app/Support/Grid/TableViewRegistry.php app/Services/Procurement/ArrivalScheduleService.php app/Http/Controllers/Concerns/ShowsArrivalSchedule.php app/Http/Controllers/Purchasing/ArrivalScheduleController.php app/Http/Controllers/Supplier/ArrivalScheduleController.php resources/views/arrival-schedule/ resources/css/arrival-schedule.css resources/css/flush/arrival-schedule.css lang/en/arrival_schedule.php lang/id/arrival_schedule.php tests/Feature/Procurement/ArrivalScheduleTest.php`.

---

## Verification Plan (Wave 5: Gerbang Verifikasi Akhir)

### Automated Tests

1. **PHPUnit (seluruh fitur `T1`–`T9`, timezone, keamanan CSP, dan terjemahan):**
   ```powershell
   php artisan test tests/Feature/BusinessCalendar/ tests/Feature/GlobalSearch/ tests/Feature/LocalInvoice/InvoicePdfReadingFormTest.php tests/Feature/LocalInvoice/PaymentAdvicePdfTest.php tests/Feature/FinanceVerificationV2Test.php tests/Feature/Procurement/ArrivalScheduleTest.php tests/Feature/Procurement/QuotationDeadlineTest.php tests/Feature/Procurement/QuotationDeadlineUiTest.php tests/Feature/Procurement/QuotationDeadlineExtensionTest.php tests/Feature/Procurement/QuotationDeadlineConcurrencyTest.php tests/Feature/Procurement/SealedBiddingTest.php tests/Feature/Procurement/SealedOfferLeakTest.php tests/Feature/Qc/MaterialClaimDraftTest.php tests/Feature/MaterialClaimSecurityAndUiTitleTest.php tests/Feature/Timeline/ tests/Feature/Timezone/LocalInvoiceViewTimezoneTest.php tests/Feature/Security/CspStaticMarkupComplianceTest.php tests/Unit/TranslationParityTest.php tests/Unit/TranslationContentTest.php
   ```
2. **JavaScript & Kontrak CSS (`node --test`):**
   ```powershell
   node --test tests/js/time-picker.test.mjs tests/js/adasi-dialog-drag.test.mjs tests/js/adasi-ag-drill.test.mjs tests/js/adasi-ag-select-drill.test.mjs tests/js/adasi-ag-renderers.test.mjs tests/js/global-search.test.mjs tests/js/invoice-pdf-suggestions.test.mjs tests/js/smart-panel.test.mjs tests/js/smart-panel-timeline.test.mjs tests/js/flush-surface-css.test.mjs
   ```
3. **Production Asset Build:**
   ```powershell
   npm run build
   ```
4. **WCAG Contrast & Visual Pixel Verification (Headless Chromium):**
   - Jalankan `contrast-check.py` untuk semua token warna baru Light & Dark across 5 accent presets.
   - Jalankan audit headless Chromium lintas 7 peran pada `1366x768`, `768px`, `390px`, zoom `200%`, Light & Dark, EN & ID; simpan screenshot pasca-perbaikan di `UI-REDESIGN-RESULT/nine-ideas-infor-ln-20261225/screenshots-after/` dan periksa visual satu per satu (`antislop-pixel`): **0 console error**, **0 CSP violation**, **0 page horizontal overflow**, **0 scrollbar horizontal pada tab Smart Panel desktop**, dan **0 karakter em dash `U+2014`**.

### Manual Verification

1. **T2 Drag Dialog (`[F-01]`, `[F-10]`):** Login Purchasing, buka detail PR, klik `Set/Extend Deadline`, geser dialog `+130px, +50px`, lalu buka pemilih tanggal dan jam. Pastikan kedua popup menempel tepat pada input, sisi kiri modal tidak terpotong, `Escape` pertama menutup picker saja, dan tombol `Save deadline` / `Cancel` berada di top command bar.
2. **T8 360 + AG Grid (`[F-03]`, `[F-09]`, `[F-14b]`):** Login Purchasing & Supplier Import, buka `Arrival Schedule`. Pastikan `Reset` tersembunyi sebelum filter aktif; klik tile `Overdue` / `Waiting QC` dan verifikasi grid menyaring baris dengan kolom `Due Days`; uji navigasi bulan Kalender (tanpa reload penuh); uji Bahasa Indonesia (`Pesanan Pembelian` / `Pengiriman` / `Kalender`).
3. **T9 Dark Mode (`[F-04]`, `[F-13]`):** Aktifkan Dark Mode, tekan `Ctrl+K`, ketik query, navigasi dengan panah `↑/↓`: pastikan sorotan latar aktif terlihat jelas di semua aksen, bingkai `<kbd>` terlihat, chip status berikon, dan spinner tampil saat pencarian berjalan tanpa menghapus hasil lama mendadak.
4. **T6 PDF Reading (`[F-05]`):** Login Supplier Local, buka Submit Invoice, unggah PDF rusak/besar: pastikan status `Membaca PDF...` segera tampil, dan saat pindah ke Step 2 banner status tetap terlihat.
5. **T7 Timeline & Smart Panel (`[F-07]`):** Buka detail PO & PR serta Smart Panel pada `1366x768`: pastikan 4 tab Smart Panel muat tanpa scrollbar horizontal dan tab `Timeline` tampil sebagai baris datar Flush.
6. **T1 & T5 (`[F-12]`, `[F-08]`):** Di `Office Holidays`, klik `Date *:` (fokus ke trigger tanggal) dan klik panah `->` pada baris (langsung membuka modal Edit Holiday). Di halaman detail invoice Finance, Purchasing, dan Supplier Local, verifikasi tombol `Receipt` & `Payment Advice` sejajar inline setelah `Back`.

---

## Protokol Mutasi Rencana (Blueprint Mutation Protocol)

1. **Stop-on-Red:** Jangan melompat ke Wave berikutnya bila tes otomatis, build Vite, atau kontrak CSP/CSS Flush pada Wave aktif gagal.
2. **Split / Insert:** Jika ditemukan kompleksitas tak terduga (mis. kontrak tes existing tambahan di luar daftar), pecah langkah dan catat pembaruan langsung pada berkas rencana kanonis ini sebelum lanjut.
3. **Scope Guard:** Temuan lama di luar `T1` sampai `T9` (mis. tautan sidebar lama `Negotiation & Chat` atau string lama Incoterms) dicatat terpisah dan tidak dimasukkan ke diff perbaikan ini.

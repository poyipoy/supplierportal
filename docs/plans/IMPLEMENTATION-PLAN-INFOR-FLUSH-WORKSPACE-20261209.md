# Implementation Plan — Infor LN "Flush Session" Workspace + Konversi Grid

> Status: DISETUJUI 9 Desember 2026, implementasi berjalan. Lihat "Progres implementasi" di akhir file.
> Branch kerja: turunan dari `infor-ln-table-standardization`. Working tree berisi perubahan user yang belum di-commit (`resources/css/app.css`, `resources/js/adasi-tooltip.js`, `tests/js/adasi-tooltip.test.mjs`) dan WAJIB dipertahankan.

## 1. Context

**Masalah.** Di Infor LN UI, sesi (tabel maupun form) tampil langsung di *application panel* di bawah tab: tab aktif berwarna putih menyatu dengan toolbar sesi, grid mulai tepat di bawah toolbar dari tepi ke tepi, lalu horizontal scrollbar dan status bar tipis di dasar panel. Tidak ada kanvas, gutter, atau kartu. Portal ADASI menampilkan halaman yang sama sebagai **kartu putih di atas kanvas abu-abu** (`#E5E9F0`): ada celah 12/16px, border, radius 6px, dan bayangan, sehingga terasa ada "lapisan".

**Tujuan.** (1) Semua halaman di workspace (grid, detail, form, settings, dashboard) memakai permukaan *flush* ala sesi LN, tanpa pengecualian. (2) Halaman/tabel yang belum memakai grid dipindah ke AG Grid sesuai keputusan cakupan di §3.

## 2. Bukti dan temuan

### 2.1 Bagaimana Infor menerapkannya (riset)
- **LN UI User Guide** (docs.infor.com, LN 10.6 `lnuisettingsolh`): "When you start an LN session … the session is displayed in the application panel"; "For each open session, a tab is displayed at the top of the LN page"; menu bar sesi (tombol perintah + menu Views/References/Actions) di atas; tombol navigasi rekaman "directly above the grid"; *filter row* di atas grid dengan ikon operator per field; "LN UI shows the current data language in the status bar of each session, next to the company number".
- **Screenshot LN (user):** tab aktif putih + garis biru menyatu ke toolbar putih; kolom checkbox; kolom panah drill-down; header kolom bergaris bawah; baris ber-*stripe*; record-scroller vertikal di kanan; horizontal scrollbar; status bar (`tdpur2501m000`, company `0520`). Tidak ada gutter maupun kartu.
- **Infor Design System (IDS) "Data grid view"**: header → toolbar (judul, search/filter, aksi grid; aksi seleksi muncul saat baris dipilih) → datagrid → pager/virtual scroller; lebar fluid. Markup demo IDS: `section#maincontent.page-container.scrollable[role=main] > div.full-height.full-width > div.toolbar[role=toolbar] + div.datagrid`, `.page-container` tanpa padding. **Namun demo IDS generik masih memberi `margin:20px` dan border 1px pada `.datagrid-container`.** Kesimpulan: tampilan *edge-to-edge* adalah ciri **shell sesi LN UI**, bukan default IDS. Kita meniru shell sesi LN, bukan demo IDS.

### 2.2 Sumber "lapisan" di portal (diverifikasi di kode, contoh `purchasing/quotations/index`)
| # | Lapisan | Lokasi |
|---|---|---|
| 1 | Tab aktif diwarnai kanvas abu-abu (menyambung ke kanvas, bukan ke konten) | `resources/css/workspace-shell.css:623-628, 671-677`; stage/iframe bg `:1329-1339, :1425-1433` |
| 2 | Latar dokumen iframe = kanvas | `app.css:589-596` (`body`), `:2389` (`.main-wrapper`) |
| 3 | Padding kanvas 12/16px (embed) | `app.css:9043-9045`; base `:2815-2824`, density `:8952-8956`, mobile `workspace-shell.css:59-63`, pengecualian `#customizationForm` `app.css:9063` |
| 4 | Celah tumpukan halaman `tw:gap-3` + baris host export-modal setinggi 0 | view halaman, `components/export/advanced-modal.blade.php:19` |
| 5 | Bingkai kartu grid: `tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface` | `components/ui/ag-grid.blade.php:138` |
| 6 | Command bar ber-padding kartu | `app.css:9028-9030, 10397-10401` |
| 7 | Footer bergaya kartu (`bg-surface-low`, border-t) | `ag-grid.blade.php:533-537`, `app.css:12085-12090` |
| 8 | Tinggi grid menyisakan ruang untuk #3–#4 | `resources/js/grid/adasi-ag-records.js:109-138, 383-395` |

Halaman non-grid memakai pola sama: `x-ui.card` (67 file/195), `x-ui.form-section` (20), `x-ui.action-bar` sticky mengambang (21), `x-ui.page-header` besar (99 view), `x-ui.metric-card` (12), `x-ui.alert` (74 file), kartu buatan tangan `rounded-ui-* border bg-surface` (69 file/132), 14 view `mx-auto max-w-*`, Shortcuts home (pane kartu), `x-account.shell`.

### 2.3 Kontrak yang harus diamandemen (bukan dilanggar diam-diam)
- `DESIGN.md` §3.2 L82 "Grammar Surface 3-Tier" (mewajibkan kartu `bg-surface + border-outline + shadow-ui-surface` di atas kanvas), §3.7 L132, §6.1 L201, §6.2 L214-218, §14 drift.
- `AGENTS.md` L694 (allowlist Tier 2: announcements, exchange rates, conversations, export history, departments), L858 baris "Tabel", header changelog.
- `REDESIGN-PHASE2-GLOBAL-CONTRACT.md` sudah sejalan ("flat sections", "cards only when grouping is meaningful", "do not place every field group inside a separate card") — dirujuk, tidak dipindah.
- Tes pengunci: `SurfaceHierarchyTest`, `GridSingleSearchContractTest:47-49`, `tests/js/workspace-shell.test.mjs:724-741, 1381-1396`, `tests/js/adasi-ag-records.test.mjs:204-251`, `tests/js/table-invariants-static.test.mjs` (batas 800 baris; `adasi-ag-grid.js` = 786), `density-contract`, `control-height-parity`, `SupplierAuditServerTabsTest:106`, `PaginationViewTest`, `GridFirst*Test`, `Wave2ALocalCoreGridEndpointsTest:586` (dashboard tetap tanpa AG Grid — tetap berlaku).

### 2.4 Inventaris tabel non-grid
| Kategori | Jumlah | Keputusan |
|---|---|---|
| Halaman daftar berdiri sendiri | 18 | → Tier 1 AG Grid + `*.grid-data` + command bar |
| Sub-tabel detail + panel MMT satellite + daftar settings | ~46 | → `<x-ui.ag-grid variant="detail">` mode lokal baru (tanpa endpoint) |
| Widget dashboard | 20 | Tetap tabel semantik ringan (tes mengunci), bergaya grid flush |
| Matriks input form (Tier 3) | 8 (3 belum ter-wire) | Tetap `AdasiMatrixGrid`; wire 3 sisanya; gaya flush |
| Tabel aksesibel chart, key-value/diff, preview impor, analitik perbandingan | ~17 | Tetap semantik, gaya flush |

## 3. Keputusan yang sudah dikunci user (9 Des 2026)
1. **Dashboard:** tile datar bersekat 1px dalam satu permukaan; tanpa gutter/radius/bayangan.
2. **Konversi:** daftar (18) → Tier 1; sub-tabel detail/MMT/settings → grid `detail` mode lokal; sisanya tetap semantik bergaya grid.
3. **Header detail/form:** band sesi ringkas satu baris (judul ±16px sebagai satu-satunya `<h1>`, status, navigasi rekaman, aksi); action bar form = bar penuh di dasar panel.
4. **Detail LN di grid:** status bar sesi, kolom panah drill-down (menggantikan tombol "Details"), header kolom sortable bergaris bawah.
5. **Rilis:** feature flag `UI_FLUSH_LAYOUT_ENABLED` (default aktif) + PR bertahap. Flag off = tata letak kartu hari ini, tanpa perubahan.
6. **Dikecualikan:** `layouts/auth` (+ `auth.css`), `layouts/guest`, `errors/*`, `maintenance/global`, `receipts/verify-*`, `profile/two-factor-*`, seluruh PDF/print. `profile.security` (top-level, `layouts.app`) ikut flush.
7. **Lebar form:** permukaan selebar panel; grup field 2–3 kolom di layar lebar, 1 kolom di layar sempit; wrapper `mx-auto max-w-*` (14 view) dihapus bila hanya membuat gutter.

## 4. Pendekatan

### 4.1 Temuan teknis yang membentuk desain
| Fakta | Lokasi | Konsekuensi |
|---|---|---|
| Utilitas `tw:` tanpa `@layer` dan diimpor paling akhir | `app.css:13797-13798` | CSS flush kalah dari utilitas `tw:` pada elemen yang sama (contoh: footer grid memakai `tw:bg-surface-low`). Komponen **mencabang di markup**, bukan ditimpa CSS. |
| Aturan density/embed ada di dalam `@media screen` (`app.css:8765`); `.content-area:has(#customizationForm)` ber-specificity (1,1,0) | `app.css:9043-9068` | Override memakai `html[data-surface="flush"] #main-content.content-area:not(.workspace-stage)`. |
| Selektor tab aktif ber-specificity (0,5,0) | `workspace-shell.css:623-628, 671-677` | Override mengulang selektor yang sama persis dengan prefix `html[data-surface="flush"]`. |
| phpunit memaksa `WORKSPACE_SHELL_ENABLED=false` | `phpunit.xml:119` | Mode embed hanya teruji lewat tes node statis dan pemeriksaan browser. |
| `density-contract` dan `control-height-parity` hanya membaca `app.css` + `workspace-shell.css` | tes terkait, baris 5 | CSS flush ditaruh di file baru. Edit `app.css` (berisi perubahan user yang belum di-commit) cukup satu baris `@import`. |
| Host export modal adalah item grid setinggi 0 yang ikut aliran | `components/export/advanced-modal.blade.php:19` | Sumber celah 12px di bawah grid. Cabang flush memberi `tw:contents` bila `$externalTriggers`. |
| Transport grid punya antarmuka 8 method | `adasi-ag-transport.js:549-558` | Mode lokal cukup mengganti transport; QBE, sort, renderer, pager tidak berubah. |
| Aksi GET sudah berupa `<a href>`, klik kiri biasa lewat `AdasiNavigateUrl` | `adasi-ag-actions.js:247-266` | Guard yang sama dipakai kolom panah. |
| 26 builder/controller mengirim `GridAction key:'detail'` | `app/Support/Grid/*`, controller | Sumber data kolom panah; backend tidak berubah. |
| 9 view menulis manual nav server-tab berbentuk pill (`tw:bg-surface-container tw:p-1.5`) | exchange-rates, approvals dept-head/ga, `drp/paid` finance+purchasing, advances, payment-vouchers, reference-prices, supplier-audits | Diekstrak ke satu komponen. `SupplierAuditServerTabsTest:106` mengunci string kelasnya. |
| `errors/*` meng-extend `layouts.auth` | 8 view | Otomatis dikecualikan. |
| `x-ui.page-header` sudah punya slot `recordNav`, `status`, `actions`, `meta` | `page-header.blade.php` | Band sesi = cabang baru di komponen ini; 99 view pemakainya tidak perlu diedit untuk band. |
| `notifications.index` hanya redirect ke dashboard | `NotificationController.php:22-25` | `notifications/index.blade.php` tidak pernah dirender; tidak dikonversi (lihat §8). |

### 4.2 Satu sumber kebenaran: flag `UI_FLUSH_LAYOUT_ENABLED`
- `config/ui.php`: `'flush_layout' => ['enabled' => (bool) env('UI_FLUSH_LAYOUT_ENABLED', true)]`. `.env.example`: `UI_FLUSH_LAYOUT_ENABLED=true`. `phpunit.xml`: `<env name="UI_FLUSH_LAYOUT_ENABLED" value="true" force="true"/>`.
- Helper baru `app/Support/Ui/Surface.php`: `flush(): bool`, `attribute(): 'flush'|'card'`.
- `layouts/app.blade.php:2` menambah `data-surface="{{ \App\Support\Ui\Surface::attribute() }}"` pada `<html>`. Layout ini melayani shell host (`layouts/workspace-shell` meng-extend app), halaman embed, non-embed, dan `profile.security`. `layouts/auth`, `guest`, `public-document` tidak pernah mendapat atribut, jadi pengecualian keputusan 6 berlaku dengan sendirinya.
- Komponen Blade mencabang pada `Surface::flush()`; CSS hanya di bawah `html[data-surface="flush"]`; JS membaca `document.documentElement.dataset.surface`.
- **Kontrak flag off:** setiap komponen mengeluarkan string kelas hari ini byte demi byte, tidak ada CSS flush yang cocok, tidak ada kolom panah dan garis bawah header.

### 4.3 CSS dan aturan anti-jebakan specificity
- File baru `resources/css/flush/flush-surface.css` yang mengimpor `canvas.css`, `grid.css`, `components.css`, `band.css`, `dashboard.css` (file terpisah supaya PR paralel tidak bentrok). Di `app.css` hanya satu baris `@import "./flush/flush-surface.css";` di antara baris 13797 dan 13798.
- Aturan yang dijaga tes statis baru `tests/js/flush-surface-css.test.mjs`:
  - **A.** Semua aturan di dalam `@media screen`, semua selektor diawali `html[data-surface="flush"]`. Print tidak tersentuh.
  - **B.** CSS tidak mencoba mengalahkan utilitas `tw:`. Cabang flush komponen tidak mengeluarkan utilitas chrome (`rounded-ui-md`, `border`, `shadow-ui-surface`, `bg-surface-low`), melainkan hook `ui-*` polos (`ui-surface--flush`, `ui-ag-grid--flush`, `ui-session-band`, `ui-action-bar--flush`, `ui-flush-edge`) yang diberi CSS.
  - **C.** Tanpa `!important`; tanpa selektor `.tw\:` kecuali jaring pengaman §4.5.
  - **D.** Hanya token, tanpa hex. Overlay (dialog, menu, drawer, smart panel, toast) tetap berelevasi; hanya permukaan halaman yang datar.

### 4.4 Aturan visual
| Elemen | Perlakuan flush |
|---|---|
| Body, `.main-wrapper`, stage shell, `iframe.workspace-frame` | `--md-surface` (tidak ada kilatan abu-abu saat frame dimuat) |
| Tab sesi aktif | `--md-surface` sehingga menyatu ke toolbar; border `--md-outline-strong`, garis bawah primary 2px, dan bobot 600 tetap (status tidak bergantung pada warna isi) |
| Band judul seksi ("group box") | `--md-surface-container-low`, judul xs/uppercase/700, garis bawah `--md-outline-variant`, padding panel density |
| Batas antar seksi/tile | 1px `--md-outline`; band judul adalah penanda struktur utama, garis hanya pendukung |
| Garis baris, sambungan toolbar–grid | `--md-outline-variant` |
| Kontrol (input, tombol) | tidak berubah (`--md-outline-strong`, ≥ 3:1) |
| Radius | 0 untuk permukaan level halaman; kontrol tetap `--ui-radius-control` |

### 4.5 Gutter
- Dalam mode flush, padding `.content-area` = 0 di semua breakpoint. Setiap komponen flush membawa padding inline sendiri (`--ui-flush-inline: var(--ui-density-panel-inline, 1rem)`, 0.75rem di bawah 993px) dan kelas penanda `ui-flush-edge`.
- **Jaring pengaman sementara** (dipasang PR 1.1, dicabut PR 6.1) untuk konten lepas yang belum punya padding sendiri:
  ```css
  html[data-surface="flush"] :where(.content-container, .content-container > .tw\:grid, .content-container > form, [data-server-tabs-content])
    > :where(:not(.ui-flush-edge, .tw\:grid, form, script, template, dialog, [hidden])) { margin-inline: var(--ui-flush-inline); }
  ```
  Specificity-nya nol sehingga utilitas pada elemen tetap menang. Allowlist statis view yang masih bergantung padanya wajib menyusut ke kosong selama Fase 5.

### 4.6 Aksesibilitas dan responsif
- **Batas region (WCAG 1.3.1, 1.4.11):** setiap seksi flush adalah `<section aria-labelledby>` dengan band judul yang terlihat, jadi struktur tidak hanya bergantung pada garis. Garis yang membawa struktur memakai `--md-outline-strong` (border atas action bar ±5.5:1 terang / 5.9:1 gelap, border tab aktif, border kontrol). Garis dekoratif memakai outline/outline-variant. Forced colors: border tetap, latar hilang, jadi garis bawah band dipertahankan.
- **Status tidak hanya warna (1.4.1):** tab aktif = garis bawah + bobot + border; sort = garis bawah + ikon + `aria-sort`; metric `active` = garis bawah inset + `aria-current`.
- **Fokus:** `ui-focus-ring` tidak berubah; seksi tepi-ke-tepi tetap punya padding dalam ≥ 4px agar `overflow-clip` tidak memotong ring. `scroll-padding-top/bottom` disamakan dengan band dan action bar yang sticky (2.4.11); sticky dimatikan di bawah tinggi viewport 40rem.
- **Target (2.5.8):** panah baris, link pager, dan tombol navigasi rekaman ≥ 24×24 (44px untuk `pointer: coarse`).
- **Kontras:** token teks tidak berubah; latar band `surface-container-low` vs `on-surface` ±17:1 terang / 13:1 gelap. Dark mode mempertahankan tangga elevasi tonal (`app.css:356-358`).
- **Landmark:** satu `<main>` dan satu `<h1>` per dokumen; navigasi rekaman `<nav aria-label>`; jumlah baris mode lokal lewat live region.
- **< 993px:** band membungkus jadi dua baris, aksi melipat ke menu "Actions ▾" (maks. 2 tombol terlihat), status bar membungkus, form 1 kolom, padding dalam 0.75rem, kartu mobile data-table jadi baris datar bersekat.
- **Zoom 200% / reflow 320px (1.4.10):** form reflow ke satu kolom lewat container query; grid tetap scroll 2 dimensi (dibolehkan pengecualian); tidak ada fill di bawah 288px dan tidak ada bar sticky.

## 5. Fase & langkah (satu langkah = satu PR)

```
P0.1 flag + kontrak ──► P1.1 kanvas/shell ──┬─► P1.2 permukaan grid ──┬─► P4.x sub-tabel (paralel)
                                            ├─► P1.3 komponen ────────┼─► P5.x sapuan modul (paralel)
                                            ├─► P1.4 band/action bar ─┤
                                            └─► P1.5 dashboard ───────┘
P0.2 ruang baris grid ──► P2.1 mode lokal ─┬────────────────────────────► P4.1–P4.5
                       └► P2.2 kolom panah ─┴──► P4.6 adopsi panah di grid existing
P3 W1–W4 daftar → Tier 1: boleh mulai setelah P0.1 (otomatis flush begitu P1.2 masuk)
P6 dokumen final + cabut jaring pengaman + keputusan pensiun flag
```
Setelah P1.1, P1.2–P1.5 bisa paralel. P2 paralel dengan P1. PR di dalam setiap gelombang P3 dan grup P4/P5 saling independen.

### Fase 0 — Persiapan (tanpa perubahan visual)
- **P0.1 Flag dan kontrak (S).** `config/ui.php`, `app/Support/Ui/Surface.php`, `layouts/app.blade.php:2`, `.env.example`, `phpunit.xml`; bagian "Flush Surface (rolling out)" di DESIGN.md §3.2; salin rencana ini ke `docs/plans/IMPLEMENTATION-PLAN-INFOR-FLUSH-WORKSPACE-20261209.md` dengan checklist DoD. Tes baru `tests/Feature/Ui/FlushSurfaceFlagTest.php`: atribut ada pada render shell/embed/non-embed `layouts.app`; tidak ada pada auth, guest, public-document, `errors/*`; flag off → `card`.
- **P0.2 Ruang baris grid (S, perilaku sama).** Pindahkan blok `onSortChanged`/`onFilterChanged` (`adasi-ag-grid.js:479-560`) ke `resources/js/grid/adasi-ag-grid-events.js` (membebaskan ±80 baris dari batas 800). Gerbang: `table-invariants-static.test.mjs`, `adasi-ag-grid.test.mjs` tanpa perubahan dan hijau.

### Fase 1 — Fondasi (di balik flag)
- **P1.1 Kanvas dan shell (M).** `flush/canvas.css`: latar body, `.main-wrapper` (`app.css:2376-2389`), stage, frame; padding `.content-area` 0 (override `app.css:9043`, `:9063`, `:9066-9068`, `workspace-shell.css:59-63`); latar tab aktif (dua set selektor `workspace-shell.css:623`, `:671`); beranda Shortcuts (`workspace-shell.css:1436-1478`) jadi pane datar dengan splitter sebagai sekat, hover hanya warna border; `scroll-padding-top` = tinggi band; jaring pengaman §4.5. Tes: tambah asersi flush di `tests/js/workspace-shell.test.mjs` (asersi base 724-741, 1385-1388 tetap valid karena aturan base tidak diedit); tes baru `flush-surface-css.test.mjs` (aturan A–D).
- **P1.2 Permukaan grid, status bar, garis bawah sort, paritas `.ui-table` (M).**
  - `ag-grid.blade.php:138`: cabang flush `ui-ag-grid ui-ag-grid--flush ui-data-table ui-flush-edge tw:min-w-0 tw:max-w-full tw:overflow-clip tw:bg-surface`; mode kartu tetap string hari ini. `:534` footer flush tanpa `tw:bg-surface-low`, tambah `ui-ag-statusbar`. Template ikon `arrow-right` ke daftar `@once` (`:662-718`).
  - `advanced-modal.blade.php:19`: `tw:contents` di cabang flush bila `$externalTriggers`.
  - `adasi-ag-records.js` `fitToPage` (`:386-395`): set `container.dataset.gridFill` (dua baris).
  - `flush/grid.css`: status bar tipis selebar penuh di atas surface, `min-height: max(2rem, calc(var(--ui-control-height-sm) + 2*var(--ui-statusbar-block)))`, teks xs, `flex-wrap`, `position: sticky; bottom: 0` saat `data-grid-fill="true"`; `.page-link` ≥ 24×24 (kontrak skin `ul.pagination > li.page-item > .page-link` tetap); header sortable bergaris bawah 1px (`.ag-header-cell-sortable .ag-header-cell-text` dan `th[aria-sort]` di `.ui-table`); paritas `.ui-table` dengan tema AG (latar header, 13px/700/uppercase, sekat baris, stripe varian index) sehingga tabel chart, key-value, preview, analitik, dan widget dashboard ikut bergaya tanpa perubahan markup.
  - Tes: `GridSingleSearchContractTest:47-49` dipecah per flag (flag on: `ui-ag-grid--flush`, tanpa `tw:shadow-ui-surface`); kasus flush baru di `adasi-ag-records.test.mjs`; `PaginationViewTest` dan `table-sorting-a11y.test.mjs` tanpa perubahan.
- **P1.3 Komponen permukaan bersama (M–L).** Cabang markup di `card` (varian baru `inset` = kotak tipis bila pengelompokan bersarang memang bermakna), `form-section` (band judul; body `container-type: inline-size`), `data-table` (`:33`, `:103`), `section`, `metric-card` (datar; `active` = garis bawah inset 2px + `aria-current`), `alert` (prop baru `band` untuk pesan level halaman; alert inline tetap berbingkai, jadi `SurfaceHierarchyTest:127-137` tetap valid; `partials/alerts.blade.php` dan slot status `grid-page-title` memakai `band`), `tab-list` (`:22`, strip bergaris bawah), `filter-bar`, `mmt-workspace`, `toolbar`, `mobile-card(-row)`, `purchasing/comparison-tabs`, `account/shell` (navigasi samping jadi kolom datar bersekat). Tata letak form (keputusan 7) di `flush/components.css`: `.ui-field-grid` 1 kolom < 36rem lebar container, 2 kolom ≥ 36rem, 3 kolom ≥ 60rem; `.ui-field--full`, `.ui-field--wide`; textarea selebar penuh dengan `max-inline-size: 80ch`. Tes: asersi kelas komponen `SurfaceHierarchyTest:36-72` dipindah ke data set flag-off, asersi flag-on baru (`ui-flush-edge`, tanpa bayangan/radius root); tambahan `RenderedComponentTest`.
- **P1.3b Komponen nav server-tab (S).** `x-ui.server-tab-nav` baru (flag off = string pill hari ini persis; flag on = strip bergaris bawah) menggantikan markup di 9 view; `SupplierAuditServerTabsTest:106` mengasersi per mode.
- **P1.4 Band sesi dan action bar form (M).**
  - `page-header.blade.php` cabang flush `<header class="ui-session-band ui-flush-edge">`: baris 1 = eyebrow sebagai prefix redup, satu `<h1>` ukuran `--ui-font-size-base`/700, slot status, navigasi rekaman ringkas (icon button; `aria-label` dan `data-workspace-detail-switch` tetap), lalu slot actions. Baris 2 opsional = deskripsi dan `meta` teks xs redup. Breadcrumb hanya disembunyikan di mode embed. Slot opsional baru `menu` merender "Actions ▾" lewat `x-ui.grid-command-menu` + `x-ui.grid-command-item` yang sudah ada. `position: sticky; top: 0` hanya pada `@media (min-height: 40rem)`.
  - `grid-page-title.blade.php`: di luar embed jadi band satu baris; di dalam embed tetap sr-only.
  - `action-bar.blade.php:5-9` cabang flush `ui-action-bar--flush`: selebar penuh, `sticky bottom-0`, latar `--md-surface-container-low`, border atas `--md-outline-strong`, tanpa radius/bayangan (override `workspace-shell.css:48-52` dengan selektor setara yang datang belakangan) + `html:has(.ui-action-bar--flush){scroll-padding-bottom:…}`. Action bar editor `dashboard-layout.blade.php` berhenti mengirim `tw:rounded-ui-sm tw:border` di mode flush.
  - Tes baru `tests/Feature/Ui/SessionBandTest.php` (tepat satu `<h1>`, label nav, slot `menu`, markup flag-off tidak berubah) + `RenderedComponentTest`.
- **P1.5 Tile dashboard datar (M).** `dashboard-layout.blade.php`: root flush `ui-dashboard-layout--flush ui-flush-edge`, gap 0; tile `ui-dashboard-tile` dengan sekat inset 1px kanan/bawah `--md-outline`, container di dalam clip ber-margin −1px sehingga tepi luar hilang (bukan teknik gap-px, karena baris terakhir yang tidak penuh akan memperlihatkan latar). `[data-dashboard-editing]` tetap `gap:1rem` (`app.css:9048`) beserta strip dan ghost-nya. Baris metric jadi `ui-metric-strip`. Aturan smart-span (`DashboardWidgetService::computeEffectiveSpans()` ⇄ `dashboard-layout-core.js`) tidak disentuh. Tes: `dashboard-drag-drop.test.mjs`, `DashboardFlushTilesTest` baru; `Wave2ALocalCoreGridEndpointsTest:586` tetap hijau (dashboard tanpa AG Grid).

### Fase 2 — Kemampuan grid (paralel dengan Fase 1, setelah P0.2)
- **P2.1 Mode lokal (L)** — untuk sub-tabel detail tanpa endpoint.
  - API Blade, opt-in eksplisit saja: `<x-ui.ag-grid id="poItemsGrid" variant="detail" mode="local" :columns="$itemCols" :initial-rows="$itemRows" :aria-label="…" :qbe-open="false" drill-action="detail" />`. `ag-grid.blade.php`: `local` masuk allowlist `$resolvedMode` (`:47`); wajib `dataUrl === ''` dan `initialRows` array (selain itu `InvalidArgumentException` di non-produksi, fallback `paginated` di produksi); `$reserveFooter` true untuk lokal; v1 tanpa `selectable`, `tableKey`, export.
  - Backend: `app/Support/Grid/LocalGridRows.php::make(GridColumnMap $map, iterable $models, callable $rowMapper, int $cap = 500): array{rows,total,truncated}`. Pemanggil query `->limit($cap + 1)`; baris memakai bentuk `GridResponse::row()` + `GridCells::*` (bebas HTML, renderer yang ada langsung jalan); menolak `GridColumn::isSensitiveIdentifier`; cap keras 2000.
  - JS: `resources/js/grid/adasi-ag-local-match.js` (fungsi murni ±250 baris) meniru operator `GridFilterCriterion` (`contains/not_contains/starts/ends` literal, case- dan accent-insensitive via `normalize('NFD')` + strip `\p{M}` + `toLocaleLowerCase` mendekati `utf8mb4_unicode_ci`; `eq/neq` bertipe; `gt/gte/lt/lte` numerik/tanggal ISO; `between` inklusif dengan batas atas tanggal = akhir hari; `in` maks. 50 nilai pada `raw`; `empty/not_empty` termasuk spasi), pencarian global = `contains` atas kolom `searchable`, nilai selalu dari `cell.raw`; sort stabil maks. 3 kunci, null di depan saat ascending (seperti MySQL), teks via `Intl.Collator(locale,{sensitivity:'base',numeric:true})`, seri mempertahankan urutan SSR. `resources/js/grid/adasi-ag-local.js` (±300 baris) `createLocalGridTransport()` mengimplementasikan 8 method: `reload` menyaring dan mengurutkan di memori, `setGridOption('rowData')`, memperbarui status bar lewat `textContent`, lalu `announce()`; method infinite/records no-op.
  - Perubahan file existing: satu ternary pemilih transport di `adasi-ag-grid.js:204` dan pager disembunyikan untuk lokal (±6 baris setelah P0.2); `resolveGridMode` (`records.js:51-62`) hanya menerima `local` bila tanpa URL dan baris array, `canUseRecords` false, tidak ikut fill. Comparator `() => 0` (`columns.js:465-466`) tetap karena transport yang memegang sort.
  - Tinggi: ≤ 15 baris `domLayout:'autoHeight'`, selebihnya `clamp(16rem,45dvh,28rem)`. State: filter tanpa hasil → `table.local.no_match` + tombol hapus filter; server kirim nol baris → `emptyTitle`; terpotong → catatan status bar `table.local.truncated` + tautan opsional ke daftar Tier 1 lengkap; payload invalid → error state. Tanpa `innerHTML`.
  - i18n `lang/{en,id}/table.php`: `local.summary`, `local.filtered`, `local.no_match`, `local.truncated`, `a11y.open_record`, `a11y.drill_column`.
  - Tes: `tests/js/adasi-ag-local-match.test.mjs`, `tests/js/adasi-ag-local.test.mjs`, `tests/Feature/Grid/LocalGridRowsTest.php`, dan `tests/Feature/Grid/GridQbeParityTest.php` yang menjalankan fixture bersama `tests/fixtures/grid/qbe-parity-cases.json` lewat `GridQueryApplier` (tabel MySQL sementara) dan lewat matcher node; daftar perbedaan yang diizinkan harus kosong.
- **P2.2 Kolom panah drill-down (M).**
  - Prop `drill-action="detail"` (validasi `/^[A-Za-z0-9_.-]{1,64}$/`) hanya diteruskan ke config bila `Surface::flush()`; flag off = tombol Details seperti hari ini. Dipasang eksplisit per grid (P4.6), bukan default.
  - Modul baru `resources/js/grid/adasi-ag-drill.js`: `findDrillAction(row, key)` hanya menerima aksi GET yang tidak disabled dan lolos `isSafeGridUrl`. Kolom `__drill` dipin kiri (`lockPinned`, `lockPosition:'left'`, `suppressMovable`), lebar 36 (32 di density compact), tidak resizable/sortable/filterable, `headerName` = `a11y.drill_column` disembunyikan visual. Sel = `<a class="ui-ag-drill ui-focus-ring" href aria-label="Open <konteks baris>">` + ikon `aria-hidden`; klik kiri biasa lewat `AdasiNavigateUrl` dengan guard `adasi-ag-actions.js:258-266` (klik tengah/Ctrl/Shift tetap native, `target:_blank` dihormati); tanpa aksi yang diizinkan = span kosong `aria-hidden`; Enter di sel panah mengklik link; shortcut `open_record` memprioritaskan URL drill.
  - Kolom aksi: `createActionsCellElement({..., skipKeys:[drillKey]})` (`adasi-ag-actions.js:343-379`) membuang aksi drill sebelum memilih primary; aturan satu-aksi-sekunder-jadi-tombol tetap; baris tanpa sisa aksi = sel kosong; bila tidak ada baris yang punya sisa aksi, kolom aksi disembunyikan dan tidak dipersist.
  - Personalisasi: `adasi-ag-personalize-state.js` dan dialog personalize melewati `__drill`, sehingga `TableViewStateValidator` tidak pernah menerimanya.
  - Href berasal dari URL `GridAction` server (`GridUrl::assertSafe`, mungkin terproyeksi); membukanya sama dengan `ui-ag-cell-link` (`renderers.js:149-160`). Tidak ada fetch, jadi `AdasiPortalLinks.toInternal` tidak diperlukan; drill masa depan yang melakukan fetch (preview MMT) wajib memakainya.
  - Tes: `tests/js/adasi-ag-drill.test.mjs`; tes sel aksi untuk `skipKeys`, aturan satu sekunder, sel kosong; tes personalize-state. Tes payload endpoint tidak berubah (aksi `detail` tetap dikirim).

### Fase 3 — 18 halaman daftar → Tier 1 (satu PR per halaman; pasangan kecil boleh satu PR)
**Resep** (contoh acuan `app/Http/Controllers/Admin/AuthAuditLogController.php:26-150`):
1. `index()` mengirim `gridColumns`, `tableViewPayload` (`TableViewRegistry::ssrPayload($user, 'module.key', $request)`), `initialSearch`, `initialFilters`, `scopeChips`, `pageSize`; SSR `initialRows`/`initialPagination` opsional.
2. `gridData(Request): GridResponse`: validasi parameter scope → `authorize('viewAny', …)` → untuk halaman supplier base query selalu `->where('supplier_id', auth()->id())` → parameter hashid di-resolve dengan pola `resolveSupplierFilter()` → `GridRequest::fromHttpRequest` → `GridQueryApplier::apply(query, request, gridColumnMap(), defaultOrder, tieBreaker)` → `GridResponse::fromPage(page, fn => GridResponse::row(id: hashid, cells: GridCells::*, actions: [GridAction::make(key:'detail', primary:true, …), …]))`.
3. `gridColumnMap()` = allowlist bertipe (searchable/sortable, `dbColumn`/`searchUsing`/`sortUsing`); kolom sensitif tidak pernah masuk.
4. Route `Route::get('/x/grid-data', …)->middleware('no-store')->name('x.grid-data')` diletakkan sebelum route wildcard `{id}`.
5. Registri: entri `TableViewRegistry`; `MaintenanceModuleRegistry` (`MaintenanceModuleRegistryTest`); klasifikasi `WorkspaceShell` (`WorkspaceShellRouteClassificationTest`); page registry/`PortalSessionAuthorizer` hanya bila halaman tampil di menu.
6. View: `x-ui.grid-page-title` + `<x-ui.ag-grid command-bar searchable table-key :data-url drill-action="detail">` dengan slot `create`/`export`/`help`; dialog dan `x-export.advanced-modal triggers="external" grid-source` di luar `<section>` grid; halaman server-tab = satu grid per pane, input `tab` di slot `scope` dengan `data-filter-bar-preserve="true"`.
7. i18n di `lang/en` dan `lang/id`.
8. Tes per halaman: render (`data-adasi-ag-grid`, table key, command bar, tanpa `<table>` lama); endpoint (bentuk JSON, tanpa `<` di payload, `Cache-Control: no-store`); matriks izin role/ownership termasuk baris supplier lain tidak terlihat; penolakan kolom di luar allowlist; filter hashid (digit mentah → 404); urutan route; entri `TableCoreUiContractTest`; tes gelombang `GridFirstFlushW1PagesTest` dst.

**Urutan prioritas:**
- **W1 (terbesar / sedang melanggar aturan):** `supplier/requests/index`; `purchasing/conversations/index` + `supplier/conversations/index` (saat ini tanpa search/filter, melanggar AGENTS; tambah sel status unread dan aktivitas terakhir); `exports/index` (polling diganti event `adasi:ag-grid:refresh` tiap 5 detik hanya selama ada baris pending dan `document.visibilityState==='visible'`; scope ke pemilik).
- **W2:** `departments/index`; `admin/maintenance/index`; `admin/announcements/index` (filter klien diganti QBE server); `supplier/announcements/index` dan `local-supplier/information` (daftar kartu → grid dengan status baca, tanggal terbit, judul, kolom panah).
- **W3:** `supplier/goods-locations/index`; `supplier/quotations/index` (`get()` → paginated, ownership); `purchasing/import-suppliers/_queue_content` (satu grid per pane); `local-supplier/supplier-audits/index`.
- **W4 (paling berisiko):** tab kurs efektif `admin/exchange-rates/_content` saja (partial server-tab dan token revisi tidak diubah; perubahan token memicu refresh grid); antrean vendor change-request di `finance/vendors/index` dan `purchasing/local-vendors/index` (masing-masing di pane `x-ui.tab-list` sendiri, karena grid kedua dalam section yang sama membuat `isSoleGridInSection` diam-diam menurunkan grid utama dari `records` ke `paginated`); daftar pending klaim di approval-settings Finance (saat ini tanpa batas → endpoint berhalaman).

### Fase 4 — Sub-tabel, adopsi panah, Tier 3, tabel semantik
- **P4.1 Purchasing:** `po/show` (L378, L513), `pr/show`, `quotations/_items_readonly_table` (17 kolom, pin kolom nama), detail shipment.
- **P4.2 Finance & DRP:** `finance/drp/show`, `purchasing/drp/show`, baris UPD voucher, histori GR invoice, extras klaim GA; rekening bank vendor hanya yang hari ini sudah tampil (cek `SENSITIVE_COLUMNS` dan nilai tersamar).
- **P4.3 Lainnya:** panel snapshot harga referensi, seksi MTC, histori kontak supplier.
- **P4.4 Satelit MMT ×6** (`finance/local-procurement/_mmt_satellite_content`, `purchasing/po/_mmt_satellite_content`): grid lokal di dalam fragmen yang di-fetch; boot saat injeksi dan destroy saat diganti (`instancesById`) dengan tes lifecycle JS.
- **P4.5 Daftar settings:** yang tanpa batas atau berhalaman jadi grid detail Tier 1 berendpoint (mis. anggota `departments/show` → `departments.members.grid-data`), bukan mode lokal.
- **P4.6:** tambah `drill-action` ke grid existing yang barisnya membawa aksi `detail`, per batch modul.
- **P4.7 Tier 3:** wire `ga/claims/partials/entertainment-fields:285`, `admin/material-hs-code/_rule_form:95`, `.qc-dimension-grid` di `qc/inspections/create` ke `data-adasi-matrix` (markup + config saja; `adasi-matrix-grid.js` sudah 720 baris). Baris progress yang bisa diedit di `supplier/po/show` tetap Tier 3.
- **P4.8:** rapikan `<table>` mentah tanpa `.ui-table` di slot tabel chart, tabel key-value/diff, preview impor, review create PO, preview generate-PO, analitik perbandingan, dan widget dashboard (restyle saja).

### Fase 5 — Sapuan halaman per modul (setelah P1.x, paralel per modul)
Checklist per view: (1) ganti chrome kartu tulisan tangan `rounded-ui-* border bg-surface shadow` (69 file / 132 kemunculan) dengan `x-ui.card`/`form-section`/`section`; (2) hapus wrapper `mx-auto max-w-*` yang hanya membuat gutter (14 view, mis. `dashboard.blade.php`, `dept-head/approvals/show`, `employee/claims/show`, `payment-vouchers/create|show`; view receipt/verifikasi dikecualikan); (3) form pindah ke `ui-field-grid`; (4) kartu berisi grid memakai `padding="none"`; (5) menu "Actions ▾" bila aksi > 3; (6) tepat satu `<h1>`; (7) keluarkan view dari allowlist jaring pengaman.
PR per modul: Purchasing; Supplier; Finance/Accounting; Local Supplier + `local-invoices/*` bersama (verifikasi setiap route role); GA/Employee/Dept-head; QC; Admin/Profile/Settings (`profile/customization`, account shell); Exports/Conversations/Notifications.

### Fase 6 — Finalisasi
- **P6.1:** cabut jaring pengaman; tes statis memastikan tidak ada chrome kartu level atas yang tersisa di mode flush.
- **P6.2:** dokumen final (§9) dan keputusan pensiun flag.

## 6. Verifikasi

**Matematika tinggi grid (records/fill).** `measureFillHeight` (`adasi-ag-records.js:109-138`) tidak diubah, hanya inputnya. Di embed, scroller adalah dokumen: `fill = floor(docEl.clientHeight − viewport.top − chrome)`. Sebelum: chrome ≈ footer 54px + border 1px + celah host export 12px + padding bawah 12px ≈ 79px, ditambah padding atas 12px. Sesudah: status bar ±35px, border/celah/padding 0 (host `display:contents` terbaca `isOutOfFlow`, `:98-102`). Hasil bersih ±55px = 1–2 baris tambahan per jendela records; `Math.floor` mencegah overflow 1px sehingga dokumen embed tetap pas 100dvh. Kasus tanpa fill tidak berubah: ada sibling terlihat setelah grid, `[data-mmt-*]`, dialog, `height` dari pemanggil, atau < 288px. Tes fake-DOM baru: padding/border/gap nol, footer 36px → `fill = innerHeight − top − 36`.

**Tes yang sengaja diubah:** `SurfaceHierarchyTest:36-72` (dipecah per flag), `GridSingleSearchContractTest:47-49`, `SupplierAuditServerTabsTest:106`, `workspace-shell.test.mjs` (hanya tambah asersi flush), `adasi-ag-records.test.mjs` (tambah kasus), `GridFirst*Test`/`TableCoreUiContractTest` (halaman baru), `table-invariants-static` (modul baru < 800 baris), tes sel aksi JS (`skipKeys`), `TranslationParityTest` (key baru di kedua bahasa). `UserFacingCopyInventoryTest`: ikuti prosedur baseline-nya, jangan menulis ulang snapshot historis.

**Wajib tetap hijau tanpa diedit:** `preferences.test.mjs:410-441`, `density-contract`, `control-height-parity`, `PaginationViewTest`, `Wave2ALocalCoreGridEndpointsTest:586`, `FrontendAssetLoadingTest`, `MaintenanceModuleRegistryTest`, `WorkspaceShellRouteClassificationTest`, `PageRegistryTest`, `SupplierDataIsolationTest`, `LocalInvoiceScopeIsolationTest`, `HashidUrlSecurityTest`.

**Tes baru:** `FlushSurfaceFlagTest`, `FlushSurfaceComponentsTest` (setiap komponen di kedua mode), `SessionBandTest`, `DashboardFlushTilesTest`, `LocalGridRowsTest`, `GridQbeParityTest`, tes halaman per gelombang; node `flush-surface-css`, `adasi-ag-local(-match)`, `adasi-ag-drill`.

**Penjaga flag off:** halaman representatif dirender dengan `config(['ui.flush_layout.enabled' => false])` harus menghasilkan string kelas hari ini, dan tes scoping CSS harus lulus. Keduanya membuktikan flag off mengembalikan tata letak kartu.

**Ritme:**
- Setiap PR: `php artisan test --filter=<terkait>`, `node --test tests/js/<file>.test.mjs` yang relevan (file eksplisit, bukan direktori), `vendor/bin/pint --test <file PHP berubah>`, `npm.cmd run build`, `php artisan view:cache`, `git diff --check`, lalu skill `/verify` sebelum commit.
- Akhir setiap fase: `composer test` (serial, DB `adasi_portal_test`, tidak pernah dua suite bersamaan) dan `node --test tests/js/*.test.mjs`.

**Pemeriksaan browser** (skill `workspace-surface-audit` + Chrome DevTools; screenshot baseline diambil sebelum P1.1):
- Terang dan gelap × setiap tier density × lebar 1440 / 1280 / 992 / 768 / 390 × zoom 200% × forced colors.
- Jalur keyboard: tab sesi → band → command bar → QBE → grid (termasuk kolom panah) → status bar → action bar.
- Landmark screen reader dan jumlah `<h1>`.
- Di dalam iframe shell dan top-level (`profile.security`); halaman auth/guest/error tetap kartu.
- Lintas role untuk view bersama (`local-invoices/*`, `shared/outstanding-materials`, `payment-vouchers`) dan isolasi supplier pada endpoint baru.

## 7. Risiko & rollback

| Risiko | Mitigasi |
|---|---|
| Utilitas `tw:` mengalahkan CSS flush | Cabang di markup; tes statis melarang selektor `.tw\:` dan `!important` |
| `app.css` berisi perubahan user yang belum di-commit | Hanya satu baris `@import` ke `app.css`; perubahan user di `app.css` dan `adasi-tooltip*` dipertahankan |
| View bersama lintas role (`local-invoices/*`, `shared/outstanding-materials`, `payment-vouchers`) | Uji setiap route role per PR; variabel include tetap kompatibel |
| Server tabs dan token revisi Exchange Rates | Kelas flush di dalam partial; grid refresh saat token berubah; Exchange Rates paling akhir (W4) |
| Grid kedua dalam section mengubah grid utama dari records ke paginated (`isSoleGridInSection`) | Antrean vendor di pane tab sendiri; tes mengasersi `data-grid-mode="records"` pada grid utama |
| Tinggi dvh splitter MMT (`app.css:12652-12655`) dan lifecycle grid satelit | MMT dikecualikan dari fill; tes lifecycle JS; cek manual di rasio split 55/70 |
| Tes PHP tidak melihat mode embed | Kontrak statis node + matriks browser |
| Ukuran payload SSR mode lokal | Cap 500 (maks. keras 2000), catatan terpotong, daftar tanpa batas memakai endpoint Tier 1 |
| `__drill` masuk saved view | Dibuang di personalize-state; tes validator |
| Print/PDF, auth, guest, error, receipt, 2FA, halaman publik ikut berubah | Semua CSS di dalam `@media screen` dan ter-scope atribut; layout tersebut tidak pernah memasang atribut |
| Iframe yang sudah terbuka masih memakai mode lama setelah flag diubah | Catatan rilis: user reload; `config:cache` wajib |

**Rollback.** Lapisan visual dimatikan dengan `UI_FLUSH_LAYOUT_ENABLED=false` lalu `php artisan config:cache`; tidak perlu rebuild karena CSS tidak aktif tanpa atribut, iframe yang terbuka perlu reload. Konversi fungsional (grid P3/P4, endpoint, mode lokal) tidak berada di balik flag; masing-masing PR sendiri dan dibatalkan dengan `git revert`. Endpoint bersifat aditif.

## 8. Keputusan terbuka (rekomendasi; persetujuan rencana = menerima rekomendasi kecuali dikoreksi)
1. **Konversi P3/P4 di balik flag?** Tidak. Dengan flag off, grid baru tampil dalam chrome kartu hari ini; dua implementasi tabel hanya menggandakan kerja.
2. **Umur flag:** 2 rilis stabil, lalu cabang legacy dihapus di PR cleanup (keputusan user saat itu).
3. **Jaring pengaman gutter sementara:** ya selama Fase 5, dicabut P6.1 dengan allowlist yang harus menyusut ke kosong.
4. **Band dan action bar sticky:** ya, hanya pada tinggi viewport ≥ 40rem.
5. **Deskripsi di band:** baris kedua teks xs; breadcrumb hanya disembunyikan di embed.
6. **Cap baris lokal:** default 500, maks. keras 2000, dengan catatan terpotong dan tautan ke daftar lengkap.
7. **Mode lokal dan kolom panah:** keduanya opt-in eksplisit per grid (`mode="local"`, `drill-action`), tanpa promosi otomatis.
8. **Sekat dashboard:** sekat inset per tile, bukan gap-px (baris terakhir tidak penuh).
9. **Pengumuman berbentuk kartu:** grid + kolom panah sekarang; pane preview MMT bisa menyusul.
10. **`notifications/index.blade.php` yang yatim:** tidak dikonversi. Penghapusan view diusulkan di PR cleanup terpisah dan dikonfirmasi ke Anda sebelum dihapus; route `notifications.index` (redirect) tetap karena dipakai `NotificationUrlResolver` dan `WorkspaceShell`.
11. **Sub-tabel tanpa batas (anggota `departments/show`):** grid detail Tier 1 berendpoint, bukan mode lokal.
12. **Alert:** hanya alert level halaman (`band`) yang tepi-ke-tepi; alert inline tetap berbingkai.
13. **`tw:contents` pada host export:** hanya di cabang flush agar output flag off tetap identik.

## 9. Dokumen yang diperbarui bersama PR terkait
- **DESIGN.md:** §3.2 "Grammar Surface 3-Tier" (L82) ditulis ulang sebagai flush session surface (token tetap); §3.7 elevasi hanya untuk overlay dan bar sticky; §6.1 tab aktif warna surface; §6.2 status bar, kolom panah, garis bawah sort, mode lokal, paritas `.ui-table`; §6.3 `ui-field-grid` dan action bar; §6.4 band sesi dan group box; §6.6 tile datar; §9/§10/§13 tes baru; §14 drift termasuk allowlist jaring pengaman.
- **AGENTS.md:** L694 hapus allowlist daftar Tier 2 (daftar = Tier 1; sub-tabel = `mode="local"`); baris "Tabel" L858 = Tier 1, Tier 1-local, Tier 3, tabel semantik hanya untuk chart, key-value/diff, preview, analitik, widget dashboard; header changelog.
- **Lainnya:** `resources/views/components/ui/CLAUDE.md` (prop dan slot baru), penunjuk di quick reference `CLAUDE.md`, rujukan silang di `REDESIGN-PHASE2-GLOBAL-CONTRACT.md` (tidak dipindah).

### File kritis
- `resources/views/layouts/app.blade.php`, `config/ui.php`, `app/Support/Ui/Surface.php` (baru)
- `resources/views/components/ui/{ag-grid,page-header,action-bar,card,form-section,data-table,metric-card,alert,tab-list,dashboard-layout,grid-page-title}.blade.php`
- `resources/js/grid/adasi-ag-grid.js` + modul baru `adasi-ag-grid-events.js`, `adasi-ag-local.js`, `adasi-ag-local-match.js`, `adasi-ag-drill.js`; `adasi-ag-records.js`, `adasi-ag-actions.js`, `adasi-ag-personalize-state.js`
- `resources/css/flush/*.css` (baru, diimpor di `app.css:13797-13798`), override atas `resources/css/workspace-shell.css`
- `app/Support/Grid/LocalGridRows.php` (baru); controller per halaman P3 mengikuti `Admin/AuthAuditLogController.php`

## Sumber riset
- [Infor LN UI User Guide (LN 10.6)](https://docs.infor.com/ln/10.6/en-us/lnolh/docs/ln_10.6_lnuisettingsolh__en-us.pdf)
- [LN UI — Menu bar in sessions](https://docs.infor.com/lnui/latest/en-us/lnuisettingsolh/lnuisettingsolhug/wow1504268190895.html)
- [Infor Ming.le-LN Plug-in User Guide (LN UI)](https://docs.infor.com/ln/10.5.1/en-us/lnolh/docs/ln_10.5.1_uiminglepluginlnuiug__en-us.pdf)
- [IDS Page Layouts — Data grid view](https://design.infor.com/patterns/page-layouts/data-grid-view/)
- [IDS Page Layouts — List and details](https://design.infor.com/patterns/page-layouts/list-and-details/)
- [IDS Page Layouts — Workspace](https://design.infor.com/patterns/page-layouts/workspace/)
- [IDS Enterprise datagrid demo — fixed header](https://latest-enterprise.demo.design.infor.com/components/datagrid/example-fixed-header.html)

## Progres implementasi (9 Desember 2026, working tree, belum di-commit)

| Langkah | Status | Catatan |
|---|---|---|
| P0.1 Flag & kontrak | Selesai | `config/ui.php` `flush_layout`, `App\Support\Ui\Surface`, `layouts/app` `data-surface`, `.env.example`, `phpunit.xml`; `tests/Feature/Ui/FlushSurfaceFlagTest.php` |
| P0.2 Ruang baris grid | Selesai | `adasi-ag-grid-events.js` (sort/filter handler dipindah) |
| P1.1 Kanvas & shell | Selesai | `resources/css/flush/canvas.css`; `tests/js/flush-surface-css.test.mjs` (aturan A-F) |
| P1.2 Permukaan grid | Selesai | `ag-grid` flush + status bar sticky, header sortable bergaris bawah, host export `tw:contents`, `data-grid-fill` |
| P1.3 Komponen | Selesai | card, form-section, data-table, metric-card, alert `band`, tab-list, toolbar, filter-bar flush, mobile-card, mmt-workspace, account shell, comparison-tabs, partials/alerts |
| P1.3b Nav server-tab | Selesai | `x-ui.server-tab-nav` + `ServerTabNav` di 9 view; JS `[data-tab-strip]` |
| P1.4 Band sesi, slot `menu` & action bar | Selesai | `page-header` + `<x-slot:menu>` ("Actions" `AdasiDropdown` di flush, inline saat flag off), `grid-page-title`, `action-bar`; `SessionBandTest` |
| P1.5 Dashboard tile datar | Selesai | `dashboard-layout` + `flush/dashboard.css`; `DashboardFlushTilesTest` |
| P2.1 Mode lokal | Selesai | `App\Support\Grid\LocalGridRows` (cap 500, maks. keras 2000), `adasi-ag-local.js`, `adasi-ag-local-match.js`, prop `mode="local"` & `local-*` di `ag-grid`; `LocalGridRowsTest`, `GridQbeParityTest`, `adasi-ag-local*.test.mjs` |
| P2.2 Kolom panah drill | Selesai | `adasi-ag-drill.js`, `skipActionKeys`, auto-hide kolom aksi kosong, `tests/js/adasi-ag-drill.test.mjs` |
| P3 Gelombang 1-4 (18 halaman daftar Tier 1) | Selesai | 18 halaman daftar berdiri sendiri dikonversi ke `<x-ui.ag-grid>` + `*.grid-data` (`TableViewRegistry`, `MaintenanceModuleRegistry`, `ConversationGridBuilder`, `VendorChangeRequestGridBuilder`, `local-supplier/information-show`); `GridFirstFlushW{1,2,3,4}PagesTest` |
| P4.1-P4.3 Sub-tabel detail lokal | Selesai | `ProcurementDetailLocalGrids` & `FinanceDetailLocalGrids`, 12 detail view ke `variant="detail" mode="local"` (pengecualian domain semantik tetap pada `quotations/_items_readonly_table` rowspan-2, `_reference_snapshot_panel` belum di-commit, `shipments/_mtc_section` form DELETE per baris) |
| P4.4 Satelit MMT (6 grid) | Selesai | `MmtSatelliteLocalGrids`, `finance/local-procurement` & `purchasing/po` satelit MMT lokal + cleanup `destroy()` di `server-tabs.js`; `MmtWorkspaceTest` |
| P4.5 Anggota `departments/show` | Selesai | Grid detail Tier 1 berendpoint `departments.members.grid-data`; `DepartmentAccessTest` |
| P4.6 Adopsi panah drill | Selesai | `drill-action="detail"` diadopsi lintas 22 grid operasional + grid P3 & sub-tabel detail |
| P4.7 Matriks Tier 3 & P4.8 Tabel mentah | Selesai | `data-adasi-matrix` di 3 matriks input (PO consolidate, shipment create, admin annual rates); restyle `.ui-table` di `ga/claims/partials/claim-extras` & `payment-vouchers/show` (mempertahankan edit km UPD user) |
| P5 Sapuan per modul | Selesai | Card chrome tangan kosong ke `<x-ui.card>`/`Surface::flush()`, pencabutan gutter `mx-auto max-w-*` di flush, `.ui-field-grid` di form, overflow `<x-slot:menu>` pada header >3 aksi, strip metrik datar |
| P6.1 Pencabutan jaring pengaman | Selesai | Jaring pengaman sementara dicabut dari `canvas.css`, `.ui-filter-bar` & inline `.ui-alert` ditangani di `components.css`, tes statis E & F di `tests/js/flush-surface-css.test.mjs` (0 pelanggaran di 246 view internal aktif) |
| P6.2 Dokumentasi & graf | Selesai | `DESIGN.md`, `AGENTS.md`, `CLAUDE.md`, `resources/views/components/ui/CLAUDE.md`, rujukan silang `REDESIGN-PHASE2-GLOBAL-CONTRACT.md`, tabel progres rencana, dan `graphify update .` |

Kegagalan tes pra-ada yang tidak terkait permukaan flush/grid (juga gagal dengan flag off): `RegionalDashboardRenderingTest`, `UserDashboardCustomizationTest`/`UserDashboardRenderingTest`, `NotificationPreferencesUiTest`, `UserNotificationPreferencesTest`, `SharedLocalizationRenderingTest`, `AnnualExchangeRateConcurrencyTest`, `PurchasingDrpReadOnlyTest::test_sidebar_organization_for_purchasing`, `AdminMaintenanceManagementTest::test_form_uses_the_custom_time_picker_and_full_row_module_choices`, `SupplierRegistrationLocaleTest::test_guest_registration_uses_safe_autocomplete_and_search_control_identifiers`, `SupplierRegistrationPkpTest::test_shared_upload_dynamic_requirement_preserves_one_file_input_and_static_callers`, `SupplierRegistrationSecurityTest::test_production_registration_accepts_compliant_password_without_breach_lookup`.

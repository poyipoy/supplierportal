# DESIGN.md: ADASI Portal Supplier

> Kontrak desain visual dan interaksi untuk seluruh UI portal (Core Impor dan Core Local Supplier & Payment).
> Disusun dari kode pada working tree **2 November 2026**, diperbarui **17 November 2026**, diselaraskan **25 November 2026** (100% bebas jQuery & Bootstrap 5), dan disempurnakan **7 Desember 2026** (Infor LN Enterprise Table Standardization — AG Grid Community 36.3.0, `App\Support\Grid\*`, `AdasiMatrixGrid`, 100% bebas DataTables/Yajra): `config/ui.php`, `resources/css/app.css`, `resources/css/auth.css`, `resources/css/workspace-shell.css`, `resources/css/auth-splash.css`, `tailwind.config.js`, `resources/views/components/ui/`, `resources/js/{adasi-modal,adasi-dropdown,adasi-tooltip,adasi-tabs,workspace-shell,auth-splash,adasi-loader}.js`, `resources/js/grid/{adasi-ag-*,adasi-matrix-grid}.js`, `app/Support/Grid/*`, `app/View/Components/Ui/Icon.php`, `app/Support/StatusHelper.php`, `resources/js/chart-theme.js`, `config/user_preferences.php`, [AGENTS.md](AGENTS.md), dan [REDESIGN-PHASE2-GLOBAL-CONTRACT.md](ADASI-UI-REDESIGN-PHASE2-MISSIONS/ADASI-UI-REDESIGN-PHASE2-MISSIONS/REDESIGN-PHASE2-GLOBAL-CONTRACT.md).

## 0. Kedudukan dokumen ini

- Ini peta desain, **bukan** sumber nilai token. Nilai final ada di `resources/css/app.css`. Bila file ini dan CSS berbeda, CSS yang menang. Perbaiki file ini, jangan menyalin angka lama ke kode.
- Urutan prioritas: aturan platform → instruksi pengguna → [AGENTS.md](AGENTS.md) → file ini → Global Contract Phase 2 (untuk pekerjaan mission Phase 2) → preferensi estetika. Aturan bisnis, otorisasi, kontrak data, dan selector JS selalu di atas pertimbangan visual.
- Ringkasan per direktori: [resources/views/components/ui/CLAUDE.md](resources/views/components/ui/CLAUDE.md). Skill `.claude/skills/design-expert` memakai aturan yang sama.

---

## 1. Arah desain

**Target:** enterprise ERP yang tajam, padat, dan akrab bagi operator ERP. Platform pengadaan dan kolaborasi supplier yang matang dengan bahasa visual ADASI yang disengaja.

Prinsip:

1. **Operasional dulu.** Setiap layar menjawab "apa yang perlu ditangani sekarang". Antrean kerja di atas, ringkasan di bawah.
2. **Hierarki lewat tipografi**, bukan dekorasi. Border dulu, baru bayangan. Radius kecil.
3. **Warna punya makna.** Biru ADASI hanya untuk aksi utama, navigasi aktif, seleksi, dan fokus. Warna semantik hanya untuk state nyata.
4. **Padat tapi terbaca.** Desktop-first, tetapi tablet dan mobile tetap bisa dipakai penuh. Pengguna mengatur kepadatan sendiri (§3.5).
5. **Perilaku dibekukan, komposisi tidak.** Redesain mempertahankan route, data, alur kerja, dan selector JS. Tata letak visual boleh dibangun ulang.

Referensi kualitas (bukan untuk disalin): SAP Fiori (kejelasan), Odoo (keakraban operasional), GitHub (utilitas yang menahan diri), Linear (presisi).

---

## 2. Arsitektur styling

| Lapisan | Peran | Aturan |
|---|---|---|
| CSS custom properties di `resources/css/app.css` | Sumber kebenaran token (`--md-*` gaya Material 3, `--ui-*` alias komponen) | Token baru ditambahkan di sini, beserta nilai dark-nya |
| `tailwind.config.js` | Memetakan token ke utility (`tw:bg-primary`, `tw:text-on-surface`, `tw:rounded-ui-sm`, …) | Tailwind 4, dimuat via `@config` |
| Tailwind utilities | Layout dan styling komponen | **Wajib prefix `tw:`** di awal seluruh variant (`tw:lg:hover:bg-primary`). Preflight tidak diimpor, jadi class tanpa prefix tidak berefek |
| Minimal ADASI Document Foundation (`resources/css/app.css` & `auth.css`) | Fondasi dokumen murni (sebelum `@import "tailwindcss/utilities.css"`): `box-sizing`, `body`, reset `th { text-align: inherit }`, `[hidden]:not([hidden="until-found"])`, dan border solid default | Menggantikan Bootstrap Reboot & `--bs-*` secara penuh tanpa `@import "tailwindcss/preflight.css"` (plugin PostCSS di `vite.config.js` menjaga `--tw-border-style`) |
| CSS aplikasi (`.ui-toolbar`, `.ui-action-bar`, `.sidebar`, `.ui-table`, `.ui-input`, …) | Fondasi pola yang dipakai lintas halaman | Tetap CSS biasa; pakai token, bukan nilai mentah |

Aturan keras:

- **Tidak ada hex mentah** di Blade, JS, atau CSS komponen baru. Pakai token. Seed `#1F5FA6` (biru) dan `#C0392B` (merah) hanya hidup di blok primitive `--md-ref-*`.
- Class Tailwind harus ditulis **literal lengkap** agar terbaca scanner. Sumber scan: `resources/views`, `resources/js`, `app/` (komponen/presenter PHP seperti `RowAction` & `StatusHelper`), `public/assets/js`. Utility yang benar-benar dinamis memakai `@source inline()`. Jangan memindai compiled views atau laporan historis.
- Palet legacy `emerald`/`amber`/`rose`/`slate`/`teal` di `tailwind.config.js` hanya dipertahankan untuk layar lama. Pekerjaan baru memakai token semantik (`success`, `warning`, `error`, …).
- Varian `hover` dideklarasikan ulang sebagai `&:hover` (perilaku v3 dipertahankan).

---

## 3. Design tokens

### 3.1 Warna: peran semantik (light)

| Peran | Token | Nilai light | Pemakaian |
|---|---|---|---|
| Primary | `--md-primary` / `tw:bg-primary` | `#1F5FA6` | Aksi utama, nav aktif, fokus, seleksi |
| Primary container | `--md-primary-container` | `#EBF3FC` | Latar state info/terpilih yang lembut |
| Secondary | `--md-secondary` | `#475569` | Aksi sekunder, teks pendukung |
| Error | `--md-error` | `#B12B21` | Gagal, tolak, destruktif |
| Success | `--md-success` | `#146C43` | Selesai, OK, disetujui |
| Warning | `--md-warning` | `#8A5708` | Butuh perhatian, mendekati batas |
| Info | `--md-info` | = primary | Informasi netral bertanda |

Setiap peran punya pasangan `on-*`, `*-container`, `on-*-container`, dan varian `*-rgb` untuk alpha. Di Tailwind: `tw:bg-success-container tw:text-success-container-foreground`.

### 3.2 Surface dan teks

| Token | Light | Dark | Peran |
|---|---|---|---|
| `--ui-workspace-bg` / `--md-background` | `#E5E9F0` | `#0B1017` | Kanvas area kerja dingin-netral (Tier 0, terpisah tegas dari card dan tabel) |
| `--md-surface` / `--ui-card-bg` | `#FFFFFF` | `#151D28` | Permukaan primer (Tier 1) untuk seluruh section top-level, card, tabel, form-section, toolbar, dan metric-card |
| `--md-surface-container-low` | `#F6F8FB` | `#1B2432` | Recessed sub-panel / well di dalam card (Tier 2), footer card dan tabel (`tfoot`), kotak spesifikasi |
| `--ui-table-header-bg` | `#EDF1F6` | `#212C3C` | Header kolom tabel (`thead`) terpadu di semua konteks dengan batas bawah `1px solid var(--md-outline)` |
| `--md-surface-container` | `#ECEFF4` | `#212C3C` | Track kontrol segmented/tab (`ui-segmented`, `x-ui.tab-list`), neutral status chip, dropdown menu di dark (`--ui-menu-bg`) |
| `--md-surface-container-high` | `#E1E6EE` | `#293649` | Trough session bar (light), hover header sortable, dialog/drawer/toast di dark (`--ui-dialog-bg`) |
| `--md-surface-container-highest` | `#DAE0E9` | `#324156` | Pressed/recessed state tertinggi |
| `--md-outline` | `#B8C4D4` | `#3E4F68` | Border luar container utama dan overlay (`x-ui.card`, `x-ui.data-table`, `x-ui.dialog`, `x-ui.drawer`, `x-ui.smart-panel`, `.notification-dropdown`, `.adasi-alert-dialog`) serta divider header `x-ui.section` |
| `--md-outline-strong` | `#5F6C7D` | `#8B9BB2` | Border kontrol: `.ui-input`, `.ui-select`, `.ui-check`, `.ui-button` (`outline`) (≥ 3:1 pada surface, workspace, dan surface-container-highest) |
| `--md-outline-variant` | `#D8E0EA` | `#2B384C` | Divider internal (batas bawah header card/section, pemisah baris tabel, border sub-panel Tier 2, dan border `.ui-table-responsive` di dalam card) |
| `--md-on-surface` | `#0F172A` | `#E7EDF6` | Teks utama |
| `--md-on-surface-variant` | `#526071` | `#B4C0D2` | Teks sekunder / meta (≥ 4.5:1 pada semua surface); abu-abu teks yang paling terang |

**Grammar Surface 3-Tier:** (0) Kanvas workspace `--ui-workspace-bg`; (1) Seluruh section/card/tabel top-level wajib memakai `tw:bg-surface tw:border-outline tw:shadow-ui-surface` tanpa override tint semantik pada `x-ui.card` atau `tw:bg-surface-container` pada `<section>` top-level; (2) Sub-panel tertanam di dalam card distandarkan ke `tw:bg-surface-low tw:border-outline-variant` (hindari alias duplikat `tw:bg-surface-container-low` dan `tw:bg-surface-container-lowest`).

**Flush Surface (aktif default, 9 Desember 2026; rencana [docs/plans/IMPLEMENTATION-PLAN-INFOR-FLUSH-WORKSPACE-20261209.md](docs/plans/IMPLEMENTATION-PLAN-INFOR-FLUSH-WORKSPACE-20261209.md)):** dengan `UI_FLUSH_LAYOUT_ENABLED=true` (default; `config('ui.flush_layout.enabled')`, `App\Support\Ui\Surface`) `layouts.app` memasang `<html data-surface="flush">` dan halaman tampil seperti sesi Infor LN: tanpa kanvas abu-abu, gutter, radius, atau bayangan kartu. Grammar 3-Tier di atas tetap berlaku untuk `data-surface="card"` (flag off) dan untuk overlay. Aturan flush:
- Komponen mencabang di markup (`Surface::flush()`); cabang card tetap byte-identik. Hook CSS: `ui-surface--flush` (group box datar + garis bawah `--md-outline`), `ui-surface__band` (judul seksi di `--md-surface-container-low`, xs/700/uppercase), `ui-flush-edge` (komponen membawa padding inline `--ui-flush-inline` sendiri), `ui-session-band` (header ringkas, satu `<h1>`, plus slot `<x-slot:menu>` "Actions" untuk header dengan >3 aksi), `ui-action-bar--flush`, `ui-ag-grid--flush` + `ui-ag-statusbar`, `ui-tab-strip` / `ui-server-tab-nav` (strip bergaris bawah tanpa ikon: tinggi min `2.5rem`, teks `0.875rem`, aktif = garis `2.5px` primary + bold + `aria-current`), `ui-mmt-workspace--flush`, `ui-dashboard-layout--flush` (tile datar bersekat 1px), `ui-field-grid` (1/2/3 kolom via container query 36rem/60rem), dan `.ui-filter-bar:not(.ui-filter-bar--embedded)` datar.
- CSS hanya di `resources/css/flush/*.css` (diimpor sekali dari `app.css`), seluruhnya di dalam `@media screen` dan berawalan `html[data-surface="flush"]` / `:root[...]`, tanpa `!important`, tanpa hex, dan `.tw\:` hanya di dalam `:where()`; dijaga `tests/js/flush-surface-css.test.mjs`. Auth, guest, error, dokumen publik, receipt cetak, 2FA, dan PDF tidak pernah mendapat atribut.
- Nav server-tab memakai `<x-ui.server-tab-nav :label layout="wrap|scroll">` dan kelas tautan dari `App\Support\Ui\ServerTabNav::linkClass()` / `countClass()`; `server-tabs.js` hanya memindahkan `aria-current` di dalam `[data-server-tabs-nav]` atau `[data-tab-strip]`.
- Beranda Shortcuts (`.workspace-shortcuts-panel`) sengaja tetap memakai tampilan aslinya (pane kartu di atas kanvas `--ui-workspace-bg`): ia peluncur, bukan sesi. Token kanvas di-override pada `body`, dan panel Shortcuts memulihkannya dari `--ui-canvas-original` di `:root`.
- Jaring pengaman gutter sementara di `canvas.css` sudah dicabut di P6.1 dan dikunci tes statis `tests/js/flush-surface-css.test.mjs` (aturan E & F: nol card chrome tangan kosong dan nol wrapper `mx-auto max-w-*` tanpa cabang `Surface::flush()` pada view internal aktif).
- Grid: `<x-ui.ag-grid drill-action="detail">` (opt-in, flush saja) menambah kolom panah drill-down LN yang dipin kiri (`resources/js/grid/adasi-ag-drill.js`); aksi `detail` tidak diulang di kolom aksi, dan kolom aksi yang kosong di semua baris disembunyikan otomatis tanpa ikut tersimpan ke saved view. Sub-tabel detail terbatas dan 6 satelit MMT memakai `<x-ui.ag-grid variant="detail" mode="local">` via `App\Support\Grid\LocalGridRows` (cap default 500, maks. keras 2000).

### 3.3 Dark mode

Diaktifkan lewat `:root[data-theme="dark"]` (preferensi user `light | dark | system`). Aturan:

- **Elevasi bersifat tonal 6 tingkat yang monotonik, bukan bayangan:** `--ui-workspace-bg` (`#0B1017`) < card/tabel (`--md-surface` `#151D28`) < zebra stripe (`#1A2330`) < `--md-surface-container-low` (`#1B2432`) < `--md-surface-container` / `--ui-table-header-bg` / `--ui-menu-bg` (`#212C3C`) < `--md-surface-container-high` / `--ui-dialog-bg` (`#293649`) < `--md-surface-container-highest` (`#324156`), sementara trough tab workspace duduk lebih dalam di `--ui-sessionbar-trough-bg` (`#090D14`). `--ui-shadow-surface` bernilai `none` di dark mode. Permukaan kanonis ADASI (`x-ui.card`, `dialog.ui-native-dialog > .modal-dialog > .modal-content`, `x-ui.dialog`, `x-ui.drawer`, `x-ui.smart-panel`, `.adasi-toast`, `[data-ui-dropdown-menu][popover]`, `.notification-dropdown`, `.ui-tooltip[popover]`) memetakan elevasi tersebut melalui token `:root[data-theme="dark"]` pada `resources/css/app.css` tanpa `#fff`/`#000` baru.
- Kontras teks dark diukur terhadap `--md-surface`, `--ui-table-header-bg`, dan `--ui-dialog-bg`, bukan hanya `--md-background`.
- Seri chart dark memakai `--md-chart-primary` / `--md-chart-warning` (≥ 3:1 terhadap surface, WCAG 1.4.11).
- Penjaga: tes "dark overlays form a tonal elevation ladder…" di `tests/js/preferences.test.mjs` dan `tests/js/text-contrast.test.mjs`.

### 3.4 Accent preset & Shell style

Preferensi `accent`: `brand` (ADASI Blue, default), `slate`, `indigo`, `teal`, `violet` (`config/user_preferences.php`). Preset **hanya** mengganti keluarga `--md-primary*`, `--ui-primary-text`, `--ui-primary-hover`, focus, dan link. **Token status dan seri chart tetap di palet brand.** Preset baru wajib punya pasangan light + dark dan nilai `--ui-primary-hover` kontras-aman untuk tombol `x-ui.button` (`primary` / `outline-primary`).

Preferensi `shell_style`: `classic` (default, sidebar & topbar mengikuti surface tema) atau `slate` (Dark Slate: `:root[data-shell="slate"]` memberi topbar `#15191F` dan sidebar `#1E2229` bernada charcoal-graphite ala Infor LN di Light Mode serta `#111419` / `#161A20` di Dark Mode melalui token `--ui-shell-*` yang terisolasi dari menu dropdown `[data-ui-dropdown-menu]` mengambang, memakai teks off-white anti-halation dengan tier muted terpisah, menyelaraskan `.ui-environment-tag` dan `.sidebar-nav-tooltip`, menjaga `.workspace-sessionbar` mengikuti surface tema area kerja, dan diselaraskan dengan kelima accent preset).

### 3.5 Density

Preferensi `density`: `spacious | comfortable (default) | balanced | compact | dense`, diterapkan sebagai `:root[data-density]` di dalam `@media screen` (print tidak terpengaruh). Komponen membaca token `--ui-density-*` dengan fallback:

| Tier | `--ui-density-row-min` | Cell block | Page inline |
|---|---|---|---|
| spacious | 2.75rem | .75rem | 1.75rem |
| comfortable | 2.5rem | .625rem | 1.5rem |
| balanced | 2.25rem | .5rem | 1.25rem |
| compact | 2rem | .375rem | 1rem |
| dense | 1.75rem | .25rem | .75rem |

Token lain: `table-head-block|min`, `table-action-min|block|inline`, `table-chip-min|block`, `page-block`, `stack-sm|md|lg`, `card-padding`, `metric-padding`, `panel-*`, `toolbar-*`, `form-gap`, `list-block`, `sidebar-min|block|heading-min`, `sessionbar-min`, `session-min`, `modal-padding`. Tabel editor matriks terlindungi (`.pr-items-table`, `.quotation-items-table`, `.qc-dimension-grid`, `.ui-export-designer-modal`) mereset token tabel dan aksi/chip ke geometri `comfortable`. Perubahan live preview dan penyimpanan di iframe Workspace Shell disinkronkan ke parent shell serta tab saudara melalui event `adasi:density-change`. Halaman Customization menyajikan 5 tombol stop bertingkat (`[data-density-stop]`) dengan penanda level tersimpan dan badge spesifikasi dimensi tabular (`[data-density-spec]`). Komponen baru yang punya padding/gap berulang memakai `var(--ui-density-…, <default comfortable>)`, bukan angka tetap. Penjaga: `tests/js/density-contract.test.mjs`.

### 3.6 Tipografi

- **Font:** Source Sans Pro (`@fontsource/source-sans-pro` versi eksak, dibundel Vite dari `resources/css/app.css`, tanpa CDN) untuk semua layout web: app, auth, guest, dan dokumen publik. Bobot 400, 600, 700, dan 400 italic; `font-medium` (500) dirender sebagai 400 karena family ini tidak punya bobot 500. Satu token `--ui-font-sans` di `:root` dipakai Minimal ADASI Document Foundation (`body`), `tw:font-sans`, ADASI Alert, dan Chart.js (`AdasiChart`, digambar ulang setelah font termuat). PDF tetap memakai font tertanamnya sendiri (Noto Sans / DejaVu Sans); splash autentikasi memakai aset brand `public/assets/images/logo-adasi.gif` dan fallback statis `logo-adasi-wordmark.png`.
- **Angka dan identifier:** proporsional (Source Sans Pro), dengan `ui-tabular-nums` untuk kolom nominal, nomor dokumen, dan nilai yang perlu rata. Jangan memakai `tw:font-mono` untuk data bisnis. Monospace hanya untuk kode acak yang disalin/diketik pengguna (recovery code dan input kode 2FA, nomor referensi dan access key registrasi) serta metadata JSON audit log; daftar ini dikunci `tests/js/typography.test.mjs`.
- **Skala** (`tw:text-ui-*`): `xs .75rem` · `sm .875rem` · `base 1rem` · `lg 1.125rem` · `xl 1.25rem` · `2xl 1.5rem`. Line-height `tight 1.25` (lg ke atas), `normal 1.5`.
- **Grammar hierarki:**
  - Judul halaman (`x-ui.page-header`): `xl` → `2xl` di breakpoint shell (`1.25rem`–`1.5rem`), bold, tracking-tight.
  - Judul dialog, modal, dan drawer (`x-ui.dialog`, `.modal-title`, `x-ui.drawer`): `lg` (`1.125rem` / 18px) hingga `xl` (`1.25rem` / 20px) untuk modal utama; `base` (`1rem` / 16px) untuk drawer/panel kompak (seperti `chat-drawer`).
  - Judul card, data-table, dan widget dashboard utama (`x-ui.card`, `x-ui.data-table`, `x-ui.smart-panel`, `x-ui.supplier-scorecard`): `base` (`1rem` / 16px), semibold/bold.
  - Judul section dan form-section utama (`x-ui.section`, `x-ui.form-section`, `.form-section-title`): `0.9375rem` (15px), bold, UPPERCASE, letter-spacing `.05em`. Sub-section, grup form, dan panel minor minimal `sm` (`0.875rem` / 14px).
  - Header tabel standar (`<thead> th` pada `.ui-table`, `.ui-data-table`, `.ui-table--sm`, serta header utama matriks PR/Quotation/Comparison): `0.8125rem` (13px), bold, UPPERCASE, letter-spacing `.04em`, memakai `min-height: var(--ui-density-table-head-min)` (bukan `height` tetap) agar aman saat teks wrap/zoom 200%. Subheader baris ke-2 pada matriks perbandingan padat minimal `xs` (`.75rem`).
  - Body tabel: `.8125rem` (`13px`) default atau `sm` (`14px`); sel matriks padat (`.ui-table--sm`, `.pr-items-table`, `.quotation-items-table`, `.comparison-matrix-table`) minimal `xs` (`.75rem`). Deskripsi dan meta: `xs`/`sm` dengan `on-surface-variant`.
  - Heading navigasi/shell (`.sidebar-heading`, `.workspace-session-menu__heading`, `.notification-menu-heading`): `0.8125rem` (13px); `.topbar-page-title` mobile & desktop `sm` (`0.875rem`).
  - Eyebrow: `xs` bold uppercase berwarna primary (opsional).

### 3.7 Spacing, shape, elevation

- **Spacing** (`tw:p-ui-*`): `1 .25rem` · `2 .5rem` · `3 .75rem` · `4 1rem` · `5 1.25rem` · `6 1.5rem` · `8 2rem`. Skala Tailwind standar juga dipakai di komponen.
- **Radius** (`tw:rounded-ui-*`): `xs 2px` · `sm 4px` (kontrol, `--ui-radius-control`) · `md 6px` (surface, `--ui-radius-surface`) · `lg 8px` (maksimum untuk container) · `full` hanya untuk avatar, switch, dot.
- **Elevation:** `--ui-shadow-surface` (`0 1px 2px rgba(15, 23, 42, 0.05)` di Light Mode, `none` di Dark Mode dan `@media print`), `--ui-shadow-1` (hover interaktif / elevasi ringan), dan `--ui-shadow-2` (floating layer). Pada mode `data-surface="card"` (flag off), container statis tingkat atas (`card`, `data-table`, `form-section`, `metric-card`, `toolbar`, `filter-bar`, `mmt-workspace`) memakai border `outline` + `tw:shadow-ui-surface` (`--ui-shadow-surface`) di atas permukaan `--md-surface` tanpa `tw:shadow-ui-1`. Pada mode `data-surface="flush"` (default), seluruh permukaan statis benar-benar datar tanpa bayangan; elevasi `--ui-shadow-1`/`--ui-shadow-2` hanya untuk lapisan mengambang (dropdown, dialog, drawer, toast, kalender) dan bar sticky.
- **Batas & perimeter (No Colored Left Stripes):** seluruh card, section, alert, dan callout memakai border keliling 1px lengkap (perimeter border). Dilarang menambahkan *colored left stripe* (pita warna tebal di sisi kiri seperti `border-s-4`, `border-l-2/4`, atau aksen garis tepi kiri berwarna). Feedback semantik pada alert, card, dan panel operasional memakai border perimeter bertona lembut (misalnya `tw:border tw:border-{tone}/40` atau `color-mix`), bukan garis tebal di satu sisi.

### 3.8 State, motion, layering

- **State layer:** hover .05 · focus .08 · pressed .08 · dragged .12 · disabled .4. Komponen memakai `hover:bg-surface-container` / `brightness-95` dan `disabled:opacity-50`.
- **Focus:** `.ui-focus-ring:focus-visible` = cincin ganda (offset 2px warna surface + 2px `--md-primary`). Jangan menghapus outline tanpa pengganti yang terlihat.
- **Motion:** `fast 150ms` · `standard 200ms` · `slow 300ms`; easing `standard cubic-bezier(.2,0,0,1)`. Transisi masuk konten antar halaman/tab menggunakan `--ui-page-fade-duration: 500ms` (`config/ui.php` → `navigation.page_fade_ms`, `cubic-bezier(0.22, 1, 0.36, 1)`) yang **hanya mengubah `opacity: 0 → 1`** (`CLS = 0`) pada `.ui-page-fade` (`#main-content`, `.auth-card`, dan swap konten `AdasiServerTabs`) serta `.workspace-panel.is-active` (`@keyframes workspace-panel-enter`). Ketika `html[data-auth-splash-wait="1"]` aktif selama auth splash berlangsung, animasi `.ui-page-fade` ditunda agar dimulai tepat setelah splash dilepas. `.ui-motion` hanya mentransisikan warna, border, bayangan, opacity, dan transform. Motion sidebar baru aktif setelah `data-sidebar-motion-ready`. Hormati `prefers-reduced-motion` (menonaktifkan `.ui-page-fade`, `workspace-panel.is-active`, dan fade splash). View transition dokumen MPA berdurasi `0s`, kecuali region toast (`adasi-toast-region`). **Dilarang:** spring, bounce, confetti.
- **z-index & Top-Layer Stacking Contract** (`tw:z-*`): dropdown 1000 · sticky 1020 · drawer 1040 · modal 1060 · calendar 1070 · toast 1080 · full-screen loader `#adasiLoader` & `.auth-splash`/`.adasi-client-splash` `9999`. Jangan menulis z-index angka baru di luar skala ini. Ketika modal natif `<dialog class="ui-native-dialog">.showModal()` berada di browser Top Layer, seluruh lapisan interaktif di atasnya mematuhi Top-Layer Stacking Contract: `AdasiAlert` (`public/assets/js/adasi-alert.js` `resolveAlertTarget`) me-mount ke `<dialog[open]>` teratas, `AdasiToast` (`popover="manual"` + re-promote), `#adasiLoader` full-screen (`popover="manual"`), dan `AdasiCalendar` (`resolveLayerHost`) tetap berada di atas scrim modal serta me-guard `Escape` di `AdasiModal`.

### 3.9 Dimensi shell

`--sidebar-width 256px` · `--sidebar-width-collapsed 64px` (icon rail) · `--sidebar-item-height 40px` · `--topbar-height 44px` (desktop, 52px di bawah 992px) · kontrol `sm 2.125rem` / `md 2.5rem` / `lg 2.875rem` · baris tabel compact `2.5rem`. Breakpoint `tw:shell:` = **993px** (membuat sidebar menjadi drawer di bawahnya).

---

## 4. Ikonografi

- **Hanya** `<x-ui.icon name="…" size="xs|sm|md|lg">` (14/16/18/20px), Lucide via blade-lucide-icons, kelas `App\View\Components\Ui\Icon`.
- Nama `bi-*` lama dipetakan lewat `Icon::ALIASES`; nama yang tidak dikenal jatuh ke `circle-help`. **Jangan** menulis `bi bi-*` atau `<x-lucide-*>`; tambahkan alias (dan fixture) bila perlu.
- Markup yang dibangun di JS: render dengan `Icon::html(new ComponentAttributeBag([...]))` di `@php`, lalu kirim lewat `@json(...)`.
- Ikon bersifat fungsional, berukuran kecil, dan selaras dengan teks. Tanpa lingkaran ikon dekoratif, ikon raksasa, atau **emoji** (termasuk HTML entity) di Blade maupun JS.
- Kontrol icon-only wajib punya `aria-label` (`x-ui.icon-button` mewajibkan prop `label`).
- Output dikunci byte-per-byte oleh `tests/Feature/UiIconComponentTest.php`.

---

## 5. Komponen (`x-ui.*`)

Pakai ulang sebelum membuat markup baru. Mengubah props atau markup di sini mengubah setiap halaman yang memakainya.

| Komponen | Kontrak |
|---|---|
| `button` | `variant`: `primary` (maks. 1 per area aksi) · `secondary` · `outline` (fill `--md-surface`, border `--ui-input-border`) · `outline-primary` (aksi baris tabel / sekunder aksen berbasis `--ui-primary-text`) · `danger-outline` · `ghost` (hanya sesuai *Ghost Allow-List* di §11) · `danger`. `size`: `sm` / `md`. `loading` = spinner + disabled. `href` merender `<a>`. Radius `ui-sm`, font semibold |
| `icon-button` | `icon` + `label` wajib. `variant` `ghost` (default) / `outline` / `outline-primary` / `secondary` / `secondary-outline` / `primary` / `danger` / `warning-outline` / `success-outline` / `danger-outline` berbasis token semantik `--md-*`/`--ui-*` (dilarang palet legacy `bg-white`/`slate-*`/`amber-*`/`emerald-*`/`red-*`). `size` xs 28 / sm 32 / md 36 / lg 44px |
| `status-chip` | `tone`: `neutral · info · success · warning · error` (alias `primary→info`, `danger→error`). Setiap tone punya ikon default sebagai **isyarat non-warna**. Tone dan label diambil dari `StatusHelper` |
| `page-header` | `title`, `description`, `eyebrow`, `breadcrumbs`; slot `status`, `meta`, `actions`. Ringkas, tanpa hero |
| `filter-bar` | Komponen standar filter halaman daftar & antrean tertanam: `mode="submit\|live"`, `variant="default\|embedded"`, `sticky`, `serverTabs`, `advancedId`, `advancedCount`, `advancedOpen`, `hasActiveFilters`, `resetUrl`/`resetId`, `resetAttrs`/`submitAttrs`. Terdiri dari primary row (`search`, `filters`, tombol **Filter Lanjutan** dengan badge hitungan, aksi Terapkan/Reset terdeduplikasi), tray collapse `advanced` + `advancedFooter`, dan slot `chips`. Mode `live` memakai lazy chunk `resources/js/filter-bar.js` (`window.AdasiFilterBar.bindLive`) pada penanda `[data-adasi-filter-bar]` |
| `filter-chips` | Deretan chip filter aktif yang dapat dihapus satu per satu atau lewat *Hapus semua*. Mendukung mode SSR (`items` + `clearUrl`, dengan `removeAttrs`/`clearAttrs` opsional & `:server-tabs`) dan mode live JS (`id`, `aria-live="polite"` tanpa JSX/innerHTML berisiko XSS) |
| `toolbar` | Bar kompatibilitas mundur dan query bar analitik (`search`, `filters`, `actions`, `sticky`) di atas `--md-surface` + border `outline` + `tw:shadow-ui-surface`. Pertahankan agar halaman yang memakai pola khusus tidak putus; panel filter operasional standar memakai `x-ui.filter-bar` |
| `ag-grid` | Komponen tabel enterprise Tier 1 (`<x-ui.ag-grid>`, `data-adasi-ag-grid`, lazy chunk `resources/js/grid/adasi-ag-grid.js` + kontrak backend `App\Support\Grid\*` bebas-HTML pada `*.grid-data`). Pada permukaan Flush mendukung checkbox universal persisten berbasis ID lintas mode (`records`, `paginated`, `local`), panah `drill-action` dengan demosi tautan primer, toolbar Infor LN adaptif (`adasi-ag-row-commands.js`, tanpa kolom `Actions` per baris), tombol Filter Row pojok kanan atas (`adasi-ag-corner-filter.js`), scrollbar `records` 6 tombol dengan tooltip kiri, multi-sort maks. 3 kolom, personalisasi kolom + saved views `UserTableView` (`table-key`), status bar seleksi + aksi massal inline, dan integrasi MMT `<x-ui.splitter>` |
| `workbench-360` | Shell 2-section Infor LN 360 (`<x-ui.workbench-360>`, `resources/js/workbench-360.js`, `resources/css/flush/workbench.css`): panel atas ringkasan filter + KPI BCMath + 2 chart Donut `<x-ui.chart>`, pembagi horizontal `<x-ui.splitter>`, dan panel bawah bertab `<x-ui.ag-grid>`. Dipakai pada Finance Invoice Register (`finance.invoices.index`, `cisli3600m000`) |
| `splitter` | Pembagi panel resizable berbasis pointer & keyboard (`<x-ui.splitter>`, horizontal/vertical, persistensi rasio MMT & lebar sidebar 180–420px) |
| `data-table` | Shell tabel ringan/detail Tier 2 (`<x-ui.data-table>`) di atas `--md-surface` + border `outline` + `tw:shadow-ui-surface`: header bersih (`--md-surface` + divider `outline-variant`) dengan title/toolbar/filters, state `loading` (skeleton), `error` (alert), `empty` (empty-state). `sticky` + `scrollLabel` untuk scroll terbatas dengan header lengket |
| `card` | `variant` default (`--md-surface`, border `outline`, `tw:shadow-ui-surface`)/flat/tonal/elevated, `padding` none/sm/md, dengan header bersih (`--md-surface` + divider `outline-variant`). Tanpa pita tepi kiri berwarna (*colored left stripe* dekoratif). Pakai hanya bila pengelompokan bermakna. `elevated` bukan untuk konten statis |
| `section` / `form-section` | Judul uppercase (`0.9375rem`) + divider hairline `outline-variant` di atas header bersih `--md-surface` (tanpa pita abu-abu, tanpa colored left stripe tebal, atau double-gap). `form-section` adalah blok bersection di dalam form dengan border perimeter `outline` + `tw:shadow-ui-surface` |
| `action-bar` | Sticky bottom bar untuk form (slot `left` / `right`) |
| `metric-card` | Ringkasan angka berwarna tone di atas `--md-surface` + border `outline` + `tw:shadow-ui-surface` (prop `valueClass` default `tw:text-ui-2xl`, dapat diturunkan ke `tw:text-ui-base` untuk metadata teks). Jangan membangun dinding KPI di atas tabel operasional |
| `alert` | `tone` info/success/warning/error, border perimeter 1px bertona semantik halus (`tw:border tw:border-{tone}/40`) + container semantik lembut (`--md-{tone}-container`) + ikon Lucide fungsional bertona sesuai; tanpa colored left stripe (`border-s-4`/`border-l-2`); `dismissible` |
| `dialog` / `drawer` | `name` wajib; `maxWidth` sm–2xl; drawer `side` right default. Fokus dikelola, harus muat di viewport |
| `tabs`, `breadcrumb`, `empty-state`, `skeleton`, `widget-skeleton` | Navigasi dan state standar |
| `tab-list` | Trigger tab ADASI (`data-ui-tab`, `resources/js/adasi-tabs.js`) berbentuk segmented pill, **di luar kartu dan di atas** `x-ui.data-table`; pola yang sama dengan Price Comparison dan DRP Paid. Props: `label`, `tabs` (`id`, `label`, `icon`, `count`, `tone` error/warning yang hanya tampil bila count > 0), `active`; `id` menamai pane (`#id`) dan trigger (`#id-tab`). `AdasiTabs` mengelola `aria-selected`, roving `tabindex` (`0` pada tab aktif, `-1` pada lainnya), navigasi panah dengan IME guard, `active` class, serta atribut `hidden` pada `.tab-pane` non-aktif (`.tab-pane[hidden] { display: none !important; }`). Tab aktif memakai pil solid primary (`tw:aria-selected:bg-primary tw:aria-selected:text-primary-foreground`) dengan counter badge terbalik (`tw:group-aria-selected:bg-primary-foreground tw:group-aria-selected:text-primary`, kontras AA `>= 6.5:1` di Light & `8.65:1` di Dark). Di layar sempit tab membungkus penuh lebar; tinggi 2.125rem (2.5rem pada pointer kasar). Dipakai Purchasing Material Claims dan QC Inspections; penjaga `ClaimAndInspectionListLayoutTest` dan `tests/js/adasi-tabs.test.mjs` |
| pagination | Bukan komponen `x-ui.*` (`x-ui.pagination` hanya pembungkus `<nav>` dan tidak dipakai). Satu view `resources/views/vendor/pagination/tailwind.blade.php` melayani semua `->links()`; `pagination::bootstrap-5` hanya meneruskan ke sana. Markup `ul.pagination > li.page-item > .page-link` identik dengan footer eksternal AG Grid (`.ui-ag-pager` di `resources/js/grid/adasi-ag-pager.js`), sehingga satu skin pure-token di `app.css` menata keduanya (tombol terpisah, halaman aktif terisi primary, focus-visible ring high-contrast-safe, ringkasan kiri dan pager kanan). Jendela nomor: halaman pertama, terakhir, aktif ±1; `onEachSide()` diabaikan. Ringkasan total selalu tampil bila ada data; tombol hanya bila lebih dari 1 halaman (total 0 menyembunyikan footer seluruhnya). Halaman dengan dua pager wajib memberi `['label' => ...]` agar landmark unik. Di bawah 576px hanya Previous, halaman aktif beserta tetangganya, dan Next. Tinggi 2.125rem (2.5rem pada pointer kasar). Penjaga: `PaginationViewTest` dan `tests/js/adasi-ag-grid.test.mjs` |
| `input`, `textarea`, `select`, `multi-select`, `searchable-select`, `switch`, `field-error` | Kontrol form; border `--ui-input-border`, fokus `--ui-input-focus`. Seluruh `<select>` tunggal (`x-ui.select`, select operasional, pemilih jumlah baris AG Grid `.ui-dt-length-select`, modal, dan form auth) ditingkatkan otomatis oleh `AdasiSelect` (`resources/js/adasi-select.js` + `resources/css/adasi-select.css`) berbasis Top-Layer Popover API, CSS Anchor Positioning + fallback viewport, keyboard combobox/listbox + A-Z typeahead, Smart Auto-Search (`> 10` opsi, override via `data-select-search="true\|false"` atau prop `:searchable`), serta opt-out eksplisit `data-native-select="true"`. Komponen `searchable-select` dan `multi-select` diselaraskan pada bahasa visual menu yang sama (`--ui-menu-bg`, border `--md-outline`, radius konsentris, state terpilih `--md-primary-container`) |
| `date-picker` / `date-range-picker` | **Wajib** untuk semua tanggal. Dilarang menulis `<input type="date">` langsung di halaman. Di loop/modal, beri `id` bersuffix unik. `allowedDaysOfWeek` untuk jadwal fisik (Rabu), dengan backend tetap memvalidasi |
| `time-picker` | **Wajib** untuk input jam (`HH:MM`, 24 jam, zona bisnis). Field teks `role="combobox"` yang bisa diketik (`930`, `9.30` dinormalisasi) dan membuka panel saat field diklik atau `ArrowDown`; panel berisi listbox jam dan menit (`step`, default 5) dengan panah/Home/End/PageUp/PageDown, `Enter` memilih, `Esc` menutup. Tombol Sekarang (jam bisnis), Hapus (bila tidak wajib), Selesai. Jangan menulis `<input type="time">`. JS lazy: `resources/js/time-picker.js` (`tests/js/time-picker.test.mjs`) |
| `file-upload` | Menampilkan error dari event `adasi:form-errors`. Form dengan upload wajib `data-async-submit` |
| `toast` / `toast-container` | Feedback transient (AdasiToast), live region |
| `dashboard-layout`, `dashboard-editor-*` | Grid 12 kolom dengan smart span (lihat §6.6) |

Komponen kalender sengaja merender native `type="date"` sebagai dasar progressive enhancement; ini bukan pelanggaran.

---

## 6. Pola halaman

### 6.1 Shell

- Sidebar berlebar adaptif default 256px (dapat di-resize via `x-ui.splitter` dalam rentang 180px-420px dengan clamp indentasi sempit `html[data-sidebar-narrow="true"]` pada 180px-210px; `data-shell="classic"` mengikuti surface tema sebagai default; `data-shell="slate"` memakai palet charcoal-graphite ala Infor LN dengan token `--ui-shell-*`), dan dapat diciutkan menjadi icon rail 64px (`html[data-sidebar-collapsed="true"]`). Item aktif ditandai halus (bar indikator + warna primary/aksen), tanpa blok warna besar.
- **Navigasi Pohon Hierarkis & Cascading Rail Flyout (`x-ui.sidebar-group`, `x-ui.sidebar-item`, `sidebar-tree*.js`, `sidebar-flyout.js`):** modul padat (`purchasing`, `finance`, `supplier` import, `admin`) dikelompokkan dalam pohon 2-3 tingkat (`L1` multi-expand dengan chevron kanan + rollup badge saat tertutup/rail; membuka satu grup tidak pernah menutup grup lain di level mana pun; `L2+` sub-folder multi-expand dengan glif `+`/`-` serta garis panduan vertikal `1px` di bawah ikon induk). Peran ringkas (`qc`, `ga`, `employee`) dan entri tunggal tetap 1-klik langsung di `L1`. Aturan pengelompokan: Dashboard selalu leaf `L1` pertama, antrean persetujuan (`partials/sidebar-approvals.blade.php`: Dept Head, GA) tepat di bawahnya, tidak ada grup berisi satu item, dan fungsi yang sama memakai label/ikon yang sama di semua role. Purchasing (satu-satunya role dua core) dikelompokkan per core: `Pengadaan Impor` (`purchasing-procurement`: Sourcing & Bidding, Orders & Logistics, Chat), `Lokal & Pembayaran` (`purchasing-local`: PO & GR Lokal, DRP & Pembayaran), grup lintas core `Supplier` (`purchasing-suppliers`), lalu Master Data dan Pelaporan; role satu-core (Finance, Admin, Supplier, Accounting) mempertahankan grup payungnya. Trigger `L1` adalah disclosure biasa (`aria-expanded` + `aria-controls`); `aria-haspopup="menu"` hanya dipasang `sidebar-tree.js` saat mode rail, karena hanya flyout yang ber-`role="menu"`. State pohon tersimpan per akun/peran/scope (`adasi.sidebar.tree.<accountId>:<role>:<scope>`), dengan cabang rute aktif terbuka langsung di SSR. Pencarian menu melakukan auto-expand cabang cocok, sorotan `<mark>` berbasis node DOM aman-XSS, lompatan `ArrowDown`, serta pemulihan snapshot tepat saat Clear/`Escape`. Saat sidebar diciutkan, cabang yang sedang terbuka melipat (`grid-template-rows` `1fr → 0fr` + fade) bersamaan dengan lebar yang menyusut lalu disembunyikan dengan `visibility: hidden` (tetap tersimpan terbuka); saat sidebar dibuka kembali, `sidebar-tree.js` memasang `data-sidebar-rail-transition="expanding"` sehingga cabang itu terlipat keluar setelah lebar hampir penuh (`--ui-sidebar-motion-unfold-delay` 140 ms, `--ui-sidebar-motion-unfold-duration` 220 ms; seketika bila `prefers-reduced-motion`). Saat diciutkan menjadi icon rail 64px, hanya klik atau keyboard (`ArrowRight`/`Enter`/`Space`) pada ikon grup `L1` yang membuka cascading horizontal multi-panel flyout (`Panel 1 -> Panel 2 -> Panel N` sejajar edge-to-edge dengan auto-flip kiri di tepi kanan viewport); hover pada ikon rail tidak membuka panel. Di dalam flyout, kursor yang diam ±150 ms di baris cabang membuka panel turunan sebagai pratinjau sementara (koridor aim-triangle 300 ms menjaga gerak diagonal ke panel itu); pratinjau terlipat saat kursor menetap di baris lain atau meninggalkan rail/flyout (300 ms). Klik pada cabang mengunci panelnya (klik kedua melipat); panel terkunci mengabaikan hover cabang lain dan tetap terbuka sampai user mengklik di luar rail/flyout, memilih leaf, menekan `Escape`/`Tab`, membuka modal, fokus ke iframe, atau mengubah ukuran viewport. Tooltip nama menu (`AdasiTooltip`) hanya muncul saat sidebar diciutkan: ikon rail L1 (grup dan leaf) selalu, sedangkan baris flyout hanya bila labelnya terpotong (`data-ui-tooltip-when="overflow"`, di atas baris agar tidak menutupi panel turunan) di dalam satu Top-Layer host `#sidebarRailFlyoutHost[popover="manual"]`. Klik kanan atau `Shift+F10` pada item daun sidebar atau flyout membuka menu aksi terpadu (`Open Item`, `Open Item in new Window`, `Add/Remove Favorite`) melalui `.workspace-session-menu` di Top Layer.
- Topbar setinggi 44px di desktop (52px di bawah 992px). Konten full-width adaptif dengan padding dari token density, memakai kelas `.ui-page-fade` pada `#main-content` (`layouts/app.blade.php`) dan `.auth-card` (`layouts/auth.blade.php`).
- Menu user topbar (`ul.ui-user-menu#topbarUserMenuPopover`, `partials/navbar.blade.php`) memakai gaya ber-scope `.ui-user-menu` di `app.css`, bukan `.dropdown-item` global: baris 40px, padding menu 4px dengan radius item `--md-shape-xs` (concentric dengan radius menu 6px), focus ring inset `--md-focus-ring`, header nama + email, footer logout-all berupa checkbox berlabel dengan teks bantu (`aria-describedby`) di atas Logout yang ber-tint `--md-error-container` saat hover/aktif. Menu tetap tanpa `role="menu"` (dikunci `UserAccountNavigationTest`).
- Panel notifikasi topbar (`#topbarNotificationPopover.notification-dropdown`, `partials/navbar.blade.php` + `partials/notification-panel.blade.php`) berlebar `min(800px, calc(100vw - 2rem))` dengan sidebar kategori `216px` tanpa colored left stripe (tab aktif memakai border perimeter 1px `--md-primary` + `--md-primary-container`, item unread memakai tint latar + ikon `--md-primary` + dot status + judul bold, header kontekstual mengikuti tab aktif, skeleton loading anti-CLS + error retry, timestamp `RegionalDisplayFormatter` untuk grup Sebelumnya, `AdasiTooltip` WCAG 1.4.13, serta strip kategori horizontal scrollable dengan tombol tutup eksplisit pada lebar `<= 480px`).
- Di bawah 993px, sidebar menjadi drawer dengan pencarian menu tetap aktif dan target sentuh minimal 44px.
- Setiap layout yang memuat `resources/js/app.js` wajib `@include('partials.loader-logo')` sebelum `@vite`.
- **Workspace Tab Shell (`WORKSPACE_SHELL_ENABLED=true`, `layouts/workspace-shell.blade.php`, `partials/workspace-tab-bar.blade.php`, `workspace-shell.css`):** route terautentikasi yang memenuhi syarat dibungkus shell multi-tab di atas iframe embed keep-alive. Pada permukaan flush (`data-surface="flush"`), tab sesi aktif memakai latar `--md-surface` sehingga menyatu langsung dengan panel sesi di bawahnya. Navigasi menu/tab memakai mekanisme **render-first**: panel tujuan di-stage tersembunyi (`.workspace-panel.is-staging`: `visibility: hidden; opacity: 0; pointer-events: none`) sementara tab aktif tetap tampil tanpa layar kosong; trigger menu diberi tanda ringan `[data-workspace-pending="true"]` (`opacity: 0.78; cursor: progress`) dan `aria-busy="true"`. Ketika render selesai, panel dipindah menjadi `.workspace-panel.is-active` dengan fade-in 500 ms. `WrapWorkspaceShell` menyuplai hasil embed pertama top-level lewat cache sekali pakai 15 detik (`Cache::pull` + rewrite `CspNonce`) agar tidak terjadi render ganda.

### 6.2 Halaman daftar

- Page header ringkas → `x-ui.filter-bar` + `x-ui.filter-chips` (maksimum 3 kontrol primer frekuensi tinggi di baris atas, filter sekunder di balik tray collapse **Filter Lanjutan**, chip aktif di bawah baris filter, tanpa tombol Reset ganda) → tabel. Panel dalam `x-ui.card` atau header `x-ui.data-table` memakai `variant="embedded"`.
- **Tanpa dinding KPI** di atas tabel operasional.
- Aksi utama baris terlihat; aksi sekunder di overflow/kebab menu.
- Toolbar dan header tabel boleh sticky untuk daftar panjang.
- Arsitektur tabel Infor LN: **Tier 1** daftar operasional berdiri sendiri dan sub-tabel tanpa batas (termasuk 18 halaman daftar P3 W1-W4 dan anggota `departments/show`) memakai **`<x-ui.ag-grid>`** + endpoint **`*.grid-data`** (`App\Support\Grid\*`, zero-HTML JSON, QBE filter, multi-sort maks. 3 kolom, saved views `UserTableView`, MMT `<x-ui.splitter>`, SSR `:initial-rows`/`:initial-pagination`, kolom panah `drill-action="detail"`, garis bawah header sortable, status bar sticky); **Tier 1-local** sub-tabel detail terbatas dan 6 satelit MMT memakai **`<x-ui.ag-grid variant="detail" mode="local">`** (`App\Support\Grid\LocalGridRows`, cap default 500 / maks. keras 2000, QBE & sort klien di `adasi-ag-local.js` + `adasi-ag-local-match.js`, catatan terpotong + tautan daftar lengkap); **Tier 3** matriks input form memakai **`AdasiMatrixGrid`** (`resources/js/grid/adasi-matrix-grid.js`, termasuk PR/Quotation/QC/Annual Exchange Rate/PO Consolidate/Shipment items); sedangkan tabel semantik `.ui-table` / `<x-ui.data-table>` dipertahankan khusus untuk slot tabel data chart, tabel berpasangan/key-value/diff/comparison (mis. `quotations/_items_readonly_table` rowspan 2, `_reference_snapshot_panel`), preview import, form aksi per-baris (`shipments/_mtc_section`), dan widget ringkas dashboard (paritas visual tanpa margin bawah). Kebijakan Stacked Cell (2-values-in-1-row): **Class A** (dua atribut erat: primer + sekunder) menggunakan `STACKED_ROW_HEIGHTS` (`[52, 48, 44, 40, 36]px` per density tier); **Class B** (atribut independen yang perlu sort/filter sendiri, mis. `Vs Best` supplier & harga asal) dipisah ke kolom terpisah; **Class C** (matriks form input interaktif) tetap memakai `AdasiMatrixGrid` (`data-adasi-matrix`).
- **Kontrak satu search bar & halaman bertab:** `<x-ui.ag-grid>` sudah merender shell `.ui-data-table` sendiri (jangan membungkusnya dengan `.ui-table-responsive` atau kartu ganda). Pada halaman bertab (mis. Material Claims, QC Inspections, Master Material/HS Code), letakkan `<x-ui.tab-list>` di atas pane dan satu `<x-ui.ag-grid>` per pane dengan atribut `hidden` pada pane tidak aktif agar permintaan awal ditunda sampai tab dibuka. Saat `x-ui.filter-bar` memiliki `<x-slot:search>`, grid mengikat filter bar via `filter-bar-selector` tanpa memunculkan input search global ganda, dan seluruh teks antarmuka grid diisolasikan per halaman melalui `lang/{en,id}/table.php` (`data-adasi-grid-i18n`), tidak masuk kamus global `JsTranslations`.
- **Command bar grid (Grid-First Workspace Contract, opt-in `command-bar`):** satu baris perintah gaya Infor LN menggantikan blok judul dan toolbar ber-border di header kartu grid. Urutan grup tetap, dipisah garis 1px `--md-outline-variant`: **Record** (slot `create`, `<x-ui.grid-command create>` = `+ New`) → **Data** (Refresh; slot `export` = `<x-export.grid-menu>` berisi Quick export dan Advanced export…; Find yang membuka `<search>` inline (`f`), field tetap terbuka selama berisi nilai; tombol toggle **Filter** `aria-pressed` untuk baris QBE (`-`); Hapus filter `aria-disabled` saat tidak ada kriteria agar posisi dan fokus stabil) → **Navigasi data** (First/Previous/Next/Last set: `Home`/`PgUp`/`PgDn`/`End` di luar sel, `Ctrl+Home`/`PgUp`/`PgDn`/`Ctrl+End` di dalam sel; `aria-disabled` di ujung; tidak ada pada mode `infinite`) → **Personal** (Bookmark `b` dan Favorite, toggle `aria-pressed` ke Shortcuts workspace shell; hanya tampil di dalam shell) → **Menu teks** (Views, lalu References dan Actions dari slot `references` / `commands` berisi `<x-ui.grid-command-item>`, hanya dirender bila terisi) → **Ujung** (Help `?` membuka dialog pintasan + "About this page" dari slot `help`; Settings ⚙ berisi Personalize columns…, hanya bila grid punya `table-key`). Judul kartu menjadi `<h2>` sr-only; deskripsi pindah ke Help. Chip QBE hanya tampil untuk kriteria pada kolom yang tidak terlihat saat baris QBE terbuka; kriteria deep-link tanpa kolom memakai prop `scope-chips`. Menu memakai `AdasiDropdown` (`role="menu"`, `popover="auto"`); item yang membuka dialog berakhiran "…" dan fokus kembali ke pemicu menunya. Export terikat ke grid lewat `<x-export.advanced-modal triggers="external" grid-source="#id" :grid-map="[...]">` yang dirender di luar `<section>` grid: Quick export memakai filter grid aktif + kolom/format preset default, dan kriteria grid yang tidak bisa dipetakan ke filter export ditampilkan sebagai peringatan dan membuka modal, bukan diekspor diam-diam. Grid tanpa `command-bar` tetap memakai toolbar lama sampai halamannya dimigrasi. Halaman grid-first mengganti `x-ui.page-header` dengan `x-ui.grid-page-title` (`<h1>` sr-only di dalam workspace shell, satu baris ringkas di luar) dan tidak memakai `x-ui.filter-bar`; tautan deep-link masuk lewat prop `initial-filters` (kriteria QBE per kolom, diterapkan sesudah saved view dan menggantikan filter kolomnya) atau `scope-chips` untuk kriteria tanpa kolom. Sudah dimigrasi: Purchase Orders (pilot), Quotations dan Shipments Purchasing, PO Supplier, serta QC Inspections (tiap pane tab punya command bar sendiri; export hanya di pane History; tautan berkriteria History membuka tab History dari server), Purchase Requisitions, Shipment Supplier (`+ New`; Manage locations di References), Payment Vouchers (tiap pane tab punya command bar dan `+ New` sendiri; export hanya di pane Vouchers; input `tab` di slot `scope` bertanda `data-filter-bar-preserve` agar tidak ikut terhapus oleh Hapus filter), serta 11 daftar PR-4 (Purchasing Periods `+ New`, Purchasing Claims 2 tab, Supplier Claims, Outstanding Materials Purchasing & Supplier, Supplier Quotations Period dengan Back to Periods di References & external export, Admin Users `+ New`, Admin Auth Audit Logs, Material & HS Code Master 2 tab/2 `+ New`, GA/Finance Employees `+ New` & Back di References, Employee/QC Self-Service Claims `+ New`, Finance Overpayments), serta 10 paket halaman PR-5 (`finance/local-procurement` + `_gr_table` MMT dengan `+ New PO` dan modal di luar `<section>`, `purchasing/reference-prices` 3 tab dengan `+ New` dan dialog via `data-open-ui-dialog`, `local-supplier/purchase-orders` dengan alert blok Supplier Audit di slot `status` dan `+ New` `aria-disabled` + tooltip keyboard, `finance/ga-claims`, `finance/vendors` & `purchasing/local-vendors`, `finance/ga-claims/advances` dengan external export `finance.ga-advances` di menu export, `ga/approvals`, `dept-head/approvals`, `purchasing/supplier-audits` dengan `+ New` & Find di `_queue_content`, serta `supplier-registrations` dengan Find dan nav status `<nav>`), serta PR-6: keluarga DRP (`finance/drp/paid` & `purchasing/drp/paid` tanpa metric-card, tab status server `<nav aria-label>` + `aria-current` + `data-tab-count`, `type` menjadi QBE `batch_type`, kolom Dibuat `created_at`, chip `date_from`/`date_to`/`overpayment_status`, alert lebih bayar `role="status"` di slot `status` hanya bila n > 0, `Export Transfer` tetap di bar seleksi; `finance/drp/supplier` & `ga` dengan QBE dan chip `supplier_id`; `purchasing/drp/*` read-only dengan References dan alert info GA), Workbench `purchasing/po/consolidate-awards` (Find, chip `supplier_id`/`currency`), dan Local Invoices lewat prop opsional `local-invoices/table` (`gridCommandBar`, `gridSearchable`, `gridCreate`, `gridReferences`, `gridExportKey`, `gridHelp`; tanpa prop = keluaran legacy). Invoice supplier memakai Find + QBE + chip penuh; `+ New` yang diblokir Supplier Audit `aria-disabled` dengan `aria-describedby` ke paragraf banner. Accounting/Finance/Master Invoices tetap memakai `x-ui.filter-bar` karena `overdue`/`history` belum punya padanan QBE/chip (kandidat allowlist Wave E), dengan `command-bar` tanpa `searchable`: Find tidak bisa digabung dengan `filter-bar-selector`. Nama aksesibel `+ New` diawali kata yang terlihat ("New requisition", WCAG 2.5.3). Penjaga: `GridCommandBarComponentTest`, `PurchaseOrderGridFirstIndexTest`, `GridFirstExportPagesTest`, `GridFirstCreatePagesTest`, `GridFirstPR4ListPagesTest`, `GridFirstPR5PagesTest`, `GridFirstPR6PagesTest`, `tests/js/adasi-ag-commands.test.mjs`, `tests/js/advanced-export-grid-state.test.mjs`.
- **Jendela data Infor LN (`mode`) & Paritas Toolbar Flush:** prop `mode` bernilai `auto` (default Blade), `paginated`, `infinite`, atau `records`. `auto` diselesaikan di JS (`resolveGridMode`, `resources/js/grid/adasi-ag-records.js`) menjadi `records` untuk satu-satunya grid index di seksinya (`[role=tabpanel]`/`.tab-pane`, selain itu dokumen; grid di dalam `<dialog>` tidak dihitung), termasuk grid dengan checkbox seleksi persisten berbasis ID (`persistAcrossWindows` di `adasi-ag-bulk.js`, tanpa memicu muat satelit MMT dan mempertahankan urutan pinned kiri `[Checkbox, Arrow]` tanpa pin default kolom data). Grid `height="auto"`, `variant="detail"`, atau tanpa `data-url` tetap `paginated`. Scrollbar kustom 6 tombol Infor LN (`First Record`, `Previous Record(s)`, `Previous Record`, `Next Record`, `Next Record(s)`, `Last Record`) dengan `aria-disabled` dan tooltip kiri diterapkan baik pada mode `records` (`.ui-ag-records-scroll`) maupun ke seluruh grid Flush mode `paginated`/`local` (`resources/js/grid/adasi-ag-scrollbar.js`), garis PR, dan dialog Zoom `<x-ui.lookup-modal>`. Pada permukaan Flush (`Surface::flush()`): kolom `Actions` per baris dihilangkan dan digantikan toolbar lengkap Infor LN (`Save & Exit`, `Save`, `Revert`, `New`, `Duplicate`, `Delete`, `Refresh`, `Print/Export CSV`, `Find`, `Document Chain`, navigasi record, `Bookmark`, `Favorite`, `Text/Notes`, `Views`, `References`, `Actions`, `Help ?`, `Settings`) berbasis `row.actions[]` dan `row.meta` (`adasi-ag-row-commands.js`, `adasi-ag-toolbar.js`, dengan fallback double-click/`Enter` pada tabel tanpa panah drill); tombol toggle Filter Row berada di pojok kanan atas di atas scrollbar (`adasi-ag-corner-filter.js`, klik kiri toggle QBE, klik kanan menu filter), `Clear All Filters` di dalam menu `Settings` dan menu klik kanan filter, serta ringkasan seleksi berpindah ke `.ui-ag-statusbar` dengan tombol aksi massal inline di sebelah kanan `Actions`. Field pencarian entitas memakai komponen reusable `<x-ui.browse-field>` + `<x-ui.lookup-modal>` (`GET /ui/lookups/{entity}`). Cabang flag-off (`data-surface="card"`) mempertahankan perilaku legacy. Penjaga: `tests/js/adasi-ag-records.test.mjs`, `tests/js/ag-grid-infor-parity.test.mjs`, `tests/js/adasi-ag-renderers.test.mjs`, `GridCommandBarComponentTest`, `LookupEndpointTest`.
- **Pola shading tabel Hybrid (Index Full-Row vs Detail Per-Kolom `.ui-col-data-name`) dan Header Terpadu**: Seluruh konteks header kolom tabel (`thead` pada `.ui-table`, `.ui-data-table`, `.ui-table-sticky`, `.comparison-matrix-table`, `.local-import-modal`, maupun header AG Grid melalui `adasi-ag-theme.js`) memakai satu token terpadu `--ui-table-header-bg` (`#EDF1F6` Light / `#212C3C` Dark) dengan batas bawah `1px solid var(--md-outline)`, toolbar/pager memakai latar bersih `--md-surface`, dan footer tabel (`tfoot` / AG Grid pinned bottom totals row) memakai `--md-surface-container-low` dengan batas atas `1px solid var(--md-outline)`. Pada tabel tertanam di dalam `x-ui.card`, `.ui-card .ui-table-responsive` menggunakan hairline `var(--md-outline-variant)` (dan flush tanpa border di dalam `padding="none"`) agar tidak menumpuk bingkai ganda. Pada tabel daftar utama **Index / Queue / Dashboard** (`<x-ui.ag-grid variant="index">` dan tabel operasional tanpa `.ui-col-data-name`), baris genap (`tr:nth-of-type(even)` / AG Grid `oddRowBackgroundColor`) memakai zebra striping penuh satu baris (`--ui-table-row-stripe-bg`: `#F6F8FB` Light / `#1A2330` Dark) dan baris ganjil tetap pada `--md-surface`. Pada tabel **Detail (`show`/`detail`/`_items`, `<x-ui.ag-grid variant="detail">`), panel MMT Satellite, dan Matriks Comparison**, striping tidak dibuat selang-seling per baris, melainkan berupa pita vertikal konsisten dari baris atas ke bawah khusus pada kolom **Nama Entitas / Deskripsi / Referensi Utama** yang diberi kelas `.ui-col-data-name` atau flag kolom AG Grid `nameColumn: true` (`--ui-table-col-name-bg`: `#F6F8FB` Light / `#1A2330` Dark), sedangkan kolom kode, angka, tanggal, status, dan aksi tetap pada `--md-surface`. Sel sticky (`.ui-sticky-col`, `.ui-table-sticky-col`, `.ui-sticky-col-right`, kolom pinned AG Grid) mengikuti `var(--ui-table-cell-bg, var(--md-surface))`; hover baris penuh memakai `--ui-table-row-hover-bg` (`#E6F0FC` Light / `#1D2F47` Dark). Highlight harga terbaik memakai token `--ui-best-price-*` (bukan hex mentah). Matriks form input (`.pr-items-table`, `.quotation-items-table`, `.qc-dimension-grid`, `[data-annual-rates-matrix]`, `.ui-export-designer-modal`, `.table-borderless`, `.local-import-modal`) dan mode `@media print` mereset token shading ke `--md-surface`.

### 6.3 Form

- **Single-page bersection + sticky action bar.** Kelompokkan dengan tipografi, spasi, dan divider (`.ui-surface--flush` + `.ui-surface__band` pada mode flush); jangan membungkus tiap grup field dalam card terpisah. Form memakai `.ui-field-grid` (1/2/3 kolom berbasis container query pada `.ui-form-section__body` di 36rem dan 60rem, dengan `.ui-field--wide`/`.ui-field--full` dan `textarea` dibatasi `80ch`) serta `<x-ui.action-bar>` datar penuh (`.ui-action-bar--flush`). Pengecualian khusus sesi form Infor LN `tdpur2600m000` (Create/Edit PR, `purchasing/pr/{create,edit}.blade.php` + `resources/js/pr-infor-form.js`): memakai Form Command Bar (`Save & Exit`, `Save` via `save_mode=stay`, `Revert`, `Refresh`, `Export`, `Text`, `Submit`), 3 tab garis bawah (`Requisition`, `Requisition Details`, `Remarks & Summary`), horizontal `<x-ui.splitter>`, dan panel bawah `Requisition Lines` dengan checkbox, mini toolbar, serta Filter Row sisi klien.
- Spinner pada tombol submit selama proses berjalan.
- Error validasi: ringkasan bertaut ke field + pesan inline. Berkas yang sudah dipilih tidak boleh hilang saat validasi gagal (pola `data-async-submit`, AGENTS.md "Berkas tidak boleh hilang").

### 6.4 Detail

Page header ringkas (`.ui-session-band`, satu `<h1>`, breadcrumb disembunyikan hanya di embed, dan slot `<x-slot:menu>` "Actions" untuk overflow saat aksi header >3) dengan status dan metadata utama → group box datar (`.ui-surface--flush` + `.ui-surface__band`) dengan hierarki operasional jelas. Detail sekunder (riwayat aktivitas, respons supplier, audit ringan, konteks record terkait) boleh di drawer kanan. Workflow kompleks tetap halaman sendiri.

### 6.5 Tab, filter, dan paginasi tanpa reload

Memakai `AdasiServerTabs` (`data-server-tabs-container`, `-content`, `-form`, `data-server-tab`, dengan pemicuan ulang `.ui-page-fade` saat pertukaran konten `applyData()`). Gaya tab aktif ditulis `tw:aria-[current=page]:…` karena JS hanya memindahkan `aria-current`. Pola state terpilih memakai **satu sumber** (varian `aria-*`), jangan mencampur class statis dengan `:class` Alpine.

### 6.6 Dashboard

- Prioritas: **antrean operasional** → ringkasan singkat → 2-3 chart bermakna → aktivitas terbaru bila berguna. Pada permukaan flush, `<x-ui.dashboard-layout>` memakai `.ui-dashboard-layout--flush` dengan tile datar bersekat garis 1px inset per tile (bukan `gap-px`) sambil mempertahankan mode edit dengan gap dan ghost placeholder.
- Registry `config/dashboard_widgets.php` (`span`, `kind`). Smart span dihitung identik di `DashboardWidgetService::computeEffectiveSpans()` dan `resources/js/dashboard-layout-core.js` (fixture bersama).
- Jangan menulis `tw:lg:col-span-N` pada slot dashboard; peta class ditulis literal di komponen layout.
- Mode edit hanya untuk pemilik audience.

### 6.7 Feedback dan state

| Kebutuhan | Pola |
|---|---|
| Sukses/gagal transient | AdasiToast |
| Konfirmasi, prompt, keputusan blocking | AdasiAlert (native `<dialog>`) |
| Pesan inline persisten | `x-ui.alert` (border perimeter 1px bertona semantik halus, tanpa colored left stripe) |
| Memuat | `x-ui.skeleton`; progress/busy bar terintegrasi di `<x-ui.ag-grid>` (`aria-busy="true"`, tanpa overlay penuh); `#adasiLoader` (`resources/js/adasi-loader.js`) memiliki ambang tunda **`SHOW_DELAY = 2500 ms`** (`config/ui.php` → `navigation.slow_loader_threshold_ms`) agar navigasi cepat `< 2,5s` bebas overlay, sedangkan staging workspace tab yang melebihi `2,5s` memanggil `AdasiLoader.showImmediate()` |
| Auth splash | `.auth-splash` / `.adasi-client-splash` (`resources/js/auth-splash.js`, `resources/css/auth-splash.css`) menampilkan `logo-adasi.gif` secara instan setelah validasi login/2FA `X-Auth-Splash-Client` sukses (min. total `600 ms`, fail-open `8000 ms`, fade `500 ms`, fallback `logo-adasi-wordmark.png` pada `prefers-reduced-motion: reduce` atau gagal muat media) |
| Kosong | `x-ui.empty-state` (ikon kecil, judul, deskripsi, satu aksi opsional) |
| Sesi berakhir | Dialog "Sambungkan kembali / Nanti saja", bukan redirect paksa |

### 6.8 Status

- Label dan warna status **hanya** dari `App\Support\StatusHelper`; perluas array atau `match()` di sana.
- Core Lokal: tone design system untuk `x-ui.status-chip` (`localInvoiceTone()`, `localFinanceTone()`, `gaClaimTone()`, `supplierAuditTone()`, …) + label dari `lang/*/status.php`.
- Core Impor: metode lama (`prBadge()`, `poBadge()`, …) masih mempertahankan return string token `'bg-*'` untuk kontrak data dan dirender lewat `StatusHelper::badge()` menjadi `.ui-status-chip`, bersama metode tone chip (`shipmentTone()`, …). Pakai pasangan yang dipakai modul tersebut.
- Status tidak boleh hanya dibedakan oleh warna: chip membawa ikon dan teks. Tanpa perlakuan status pelangi.

---

## 7. Visualisasi data

Kontrak aksesibilitas chart: [CHART-A11Y-BASELINE-20261102.md](docs/audits/CHART-A11Y-BASELINE-20261102.md) (audit), [CHART-A11Y-TASKS-20261102.md](docs/plans/CHART-A11Y-TASKS-20261102.md) (tugas per chart), [CHART-A11Y-RESULT-20261102.md](docs/results/CHART-A11Y-RESULT-20261102.md) (hasil).

- Chart.js dimuat per halaman; tema dan lapisan aksesibilitas dari `resources/js/chart-theme.js` (`window.AdasiChart`). Script chart halaman dijalankan **setelah** modul app siap (`DOMContentLoaded` atau init Alpine); script inline yang langsung berjalan kehilangan token, tooltip, dan skala ADASI.
- **Bingkai wajib:** setiap canvas memakai `<x-ui.chart>`: `<figure>`, canvas `role="img"` + `aria-label` singkat + `tabindex="0"`, `figcaption` berisi ringkasan teks (dihitung dari data chart bila tidak ditulis server) dan petunjuk keyboard, live region `polite`, serta slot `table` (`<details>` "Tampilkan data dalam tabel"). Chart yang dirender lewat fetch meniru markup yang sama.
- **Warna seri:** token `--md-chart-series-1..6` (light dan dark sendiri, tervalidasi ≥ 3:1 terhadap surface dan terpisah untuk protan/deutan/tritan; `tests/js/chart-theme-a11y.test.mjs`). Urutan tetap biru → oranye → aqua → amber → magenta → violet, mengikuti entitas, bukan urutan ranking. Seri ke-7+ memakai hue yang sama dengan hatch (`AdasiChart.hatch`), tidak pernah hue baru. Seri chart tidak ikut accent preset.
- **Status bukan seri:** `--md-chart-ok` / `--md-chart-ng` hanya untuk lolos/gagal, selalu dengan label dan isyarat non-warna (ikon, dash, bentuk titik). Jangan memakai hijau/merah status sebagai warna seri biasa.
- **Tidak hanya warna:** seri garis dibedakan `pointStyle` + `borderDash` (`AdasiChart.getSeriesStyle(i)`); kategori satu seri memakai satu warna (status/nama ada di label). Satu sumbu Y per chart; tidak ada dual-axis.
- **Warna dibaca saat render:** pakai `AdasiChart.color('series-1'|'ok'|'ng'|'surface')` (scriptable) agar ganti tema/forced colors tanpa reload ikut mewarnai ulang dataset. Jangan menyimpan hex hasil `getColors()` ke dataset.
- **Teks:** tick, legend, dan tooltip 12 px dengan warna teks token; angka lewat `AdasiChart.formatNumber` / `AdasiPreferences.displayNumber`. String chart di `lang/*/charts.php`; teks JS chart dikirim sekali per halaman (`script[data-adasi-chart-i18n]`), di luar kamus global 16 KiB.
- **Interaksi:** keyboard (←/→/↑/↓, Home/End, Esc) menelusuri titik dengan tooltip yang sama seperti hover; nilai juga tersedia di ringkasan dan tabel, jadi tooltip tidak pernah satu-satunya jalan. Canvas tetap `role="img"` (bukan `application`) agar tombol panah screen reader tidak direbut.
- **Motion dan mode sistem:** `prefers-reduced-motion` mematikan animasi (termasuk durasi per chart); `forced-colors` menggambar dengan warna sistem dan hatch.
- **Preset & gaya visual:** bangun dataset lewat `AdasiChart.barDataset(...)` dan `AdasiChart.lineDataset(...)` agar konsisten lintas halaman. Bar bergaya Infor: datar bersudut tegas (`borderRadius: 0`, `maxBarThickness` 32–36) dengan peredupan kategori non-aktif saat hover/keyboard (`adasiHoverFocus`); garis memakai `tension: 0` dengan ujung/sambungan membulat dan crosshair vertikal tipis saat hover (`adasiHoverFocus`). Titik garis disembunyikan saat diam hanya pada chart **satu seri** dengan ≥ 3 titik terisi (multi-seri tetap menampilkan titik radius 3, titik terisolasi dan titik *Indicative* selalu tampil).
- **Tooltip, legend, grid, dan tick:** tooltip memakai surface tema (`--ui-menu-bg` + border `--md-outline-variant` + bayangan `--md-chart-tooltip-shadow` lewat `adasiTooltipShadow`, tanpa caret) sehingga terang di light mode dan elevasi tonal di dark mode. Legend gaya Infor berada di bawah plot dan terpusat (`position: 'bottom'`, `align: 'center'`): swatch bar berbentuk kotak (`rect`), swatch garis tetap mengikuti bentuk titik seri sebagai isyarat non-warna. Grid Y memakai garis titik-titik `--md-chart-grid` (`AdasiChart.GRID_DASH` = `[2, 3]` lewat `scale.border.dash`) dengan garis baseline nol lebih tegas (`--md-outline`); judul sumbu (`yTitle`/`xTitle` pada `getScales`) menamai satuan dan dimensi, mis. `IDR / Kg` dan `Periode`/`Material`; tick sumbu Y bernominal besar (≥ 1 juta) diringkas lewat `AdasiChart.compactTicks()` (hanya di sumbu — tooltip, ringkasan, dan tabel tetap angka penuh).
- Bar dan garis solid; fill gradien tidak dipakai (`createBarGradient`/`createAreaGradient` tetap ada untuk kompatibilitas, tetapi tidak efektif pada scriptable context). Pengecualian tunggal: area datar 8% (`area: true` pada `lineDataset`, non-gradien, transparan di forced colors) hanya untuk chart garis satu seri. Jangan bawa gradien ke surface UI.
- Grid titik-titik `--md-chart-grid` (Infor). Simpan instance Chart di luar state reaktif Alpine (Proxy membuat `update()` rekursi tanpa akhir).
- Nilai tanpa kurs dikeluarkan dan dilaporkan, tidak digambar sebagai nol (lihat AGENTS.md §Konversi Kurs).

---

## 8. Konten, bahasa, dan format

- Setiap teks UI adalah key `__('domain.key')` yang ada di **`lang/en` dan `lang/id`**. Teks JS memakai `window.AdasiI18n.t()`. Locale adalah preferensi per user.
- Kebijakan istilah per core ("UI Language Policy" di AGENTS.md): Impor English-first, Lokal Indonesian-first. Istilah kanonik (`DRP`, `NSFP`, `PO`, `Supplier`, `Vendor Master`, …) tetap. Jangan menulis `Pemasok` atau `Rekanan`.
- Data bisnis dan input user (nama supplier, material, nomor dokumen, catatan) dan nilai mesin (`STATUS_*`) tidak diterjemahkan.
- Angka dan tanggal tampilan lewat `$regionalFormatter` (`RegionalDisplayFormatter`) atau `@bizdt` / `BusinessTime`, selalu dengan label zona waktu untuk timestamp. Jangan `number_format()` atau `->format()` langsung.
- Microcopy profesional, ringkas, tanpa hero/marketing copy di halaman internal.
- Pengecualian dokumen tetap: PDF PO Impor mengikuti formulir PNR261178 (English, format angka/tanggal tetap), terlepas dari locale user. Sejak 7 November 2026 QC Inspection Report, Voucher Bayar, Receipt Invoice Lokal, dan Receipt GA Claim memakai chrome formulir yang sama lewat `resources/views/pdf/layout.blade.php` — monokrom (tanpa warna brand, tanpa radius, status NG dibawa teks + garis baris) dan English tetap. Token `--md-*`/`--ui-*` tidak berlaku di dalam PDF; detail kontraknya ada di AGENTS.md.

---

## 9. Aksesibilitas (WCAG 2.2 AA)

- Fokus keyboard selalu terlihat (§3.8). Urutan fokus logis, termasuk di dialog dan drawer (focus trap dan kembali ke pemicu).
- Kontras: teks ≥ 4.5:1, komponen non-teks dan seri chart ≥ 3:1, diukur pada light **dan** dark surface yang relevan.
- Teks abu-abu: `on-surface-variant` adalah batas terang. Jangan mewarnai teks dengan `text-outline*` dan jangan memudarkan warna teks dengan modifier opacity (`/40`, `/70`, dst.). Itu juga berlaku untuk status "belum tercapai", empty state, tanda "-", dan nilai lama yang dicoret, karena semuanya informasi, bukan kontrol nonaktif. Bedakan tingkat penting lewat ukuran, bobot (400/600/700), dan posisi. `text-outline` hanya untuk ikon dekoratif yang didampingi teks. Dijaga `tests/js/text-contrast.test.mjs`.
- Batas field (`.ui-input`, `.ui-select`, `.ui-textarea`, `.ui-check`, `.ui-input-group-text`, `x-ui.input|select|textarea`) memakai `--ui-input-border` (= `outline-strong`), bukan hairline `--md-outline`.
- Tooltip (`AdasiTooltip`, `resources/js/adasi-tooltip.js`) memenuhi WCAG 1.4.13 (dapat ditutup `Esc`, *hoverable*, *persistent*, mempertahankan `aria-describedby` validasi yang sudah ada).
- Isyarat non-warna untuk status, error, dan seleksi.
- `aria-label` untuk kontrol icon-only. Toast di live region. Region scroll tabel sticky punya nama aksesibel.
- Heading berurutan; header tabel terbaca.
- Target sentuh wajar (kontrol md 40px, slider density 44px).
- Kepadatan tidak boleh mengorbankan aksesibilitas.

---

## 10. Responsif

Desktop adalah lingkungan utama; tablet dan mobile wajib bisa dipakai penuh.

- Sidebar menjadi drawer; tabel menggulir horizontal dengan sengaja (`ui-data-table__scroll`).
- Aksi kritis tidak boleh tersembunyi. Area sticky tidak menutupi konten. Dialog dan drawer muat di viewport.
- Form tetap bisa diselesaikan; filter tetap terjangkau.
- Jangan sekadar mengecilkan layout desktop.

---

## 11. Do / Don't (anti-AI-slop, kriteria penerimaan)

**Jangan menambah:** gradient dekoratif, glassmorphism, backdrop blur dekoratif, glow/neon, card beradius besar (16–24px), bayangan tebal berlapis, card bersarang, dinding KPI di atas tabel, pill/badge tanpa makna semantik, lingkaran ikon dekoratif, ikon raksasa, palet pastel atau pelangi, ilustrasi dekoratif, blob abstrak, emoji, confetti, animasi spring/bounce, whitespace berlebihan, hero atau pola landing page, komposisi dashboard SaaS generik, colored left stripe / pita warna tebal di sisi kiri (seperti `border-s-4`, `border-l-2/4`, aksen tepi kiri berwarna) pada card, alert, baris, atau section.

**Utamakan:** hierarki tipografi, spasi ringkas, surface netral, border halus (border perimeter 1px menyeluruh bertona semantik halus `tw:border tw:border-{tone}/40` dengan background container lembut dan isyarat non-warna ikon Lucide), densitas seimbang, ikon Lucide fungsional, warna semantik yang menahan diri, hierarki aksi eksplisit, section operasional datar, card hanya bila pengelompokan bermakna.

> Bila sebuah perlakuan visual tidak memperbaiki pemahaman, hierarki, state, atau kemampuan bertindak, hapus.

Konsistensi lintas modul: radius, card, grammar page header, grammar filter, hierarki tombol, gaya ikon, sistem spasi, dan perlakuan status-chip **sama di semua role**. Yang boleh berbeda hanya prioritas informasi, konten domain, kolom workflow, dashboard per role, dan state semantik.

**Permukaan semantik & larangan pita warna sisi kiri (No Colored Left Stripes):**
- **Dilarang memakai pita warna kiri dekoratif (*colored left stripe*):** jangan menggunakan aksen garis tepi kiri tebal (`border-s-4`, `border-l-2`, `border-l-4`, atau inline style border kiri berwarna) pada `x-ui.card`, `x-ui.alert`, modal callout, Smart Panel SLA card, baris daftar/dropdown, maupun form-section. Pola pita kiri adalah kebiasaan visual template generik / AI-slop yang merusak kesatuan batas perimeter dan menimbulkan inkonsistensi radius serta kontras.
- **Pola pengganti standar (*perimeter semantic border*):** gunakan border keliling penuh 1px bertona semantik halus (`tw:border tw:border-{tone}/40` atau `color-mix` dengan `--md-outline-variant`), container bertona lembut (`--md-{tone}-container`), radius sudut konsisten (`tw:rounded-ui-md`), dan selalu sertakan isyarat non-warna (ikon Lucide bertona senada serta tipografi terstruktur).
- **Penanda vertikal fungsional yang sah:** indikator aktif navigasi sidebar (`.sidebar-link.active::before`) dan garis penghubung pohon/timeline vertikal (seperti alur approval atau workflow) adalah penanda struktural/navigasi fungsional yang sah, bukan pita dekoratif kartu.

**Tata kelola tombol aksi & Ghost Allow-List:**
- **Urutan tombol `<x-ui.page-header>` (`<x-slot:actions>`):** Navigasi (`recordNav` / `← Back`) → Utilitas (`Document Chain`, `Export`, `Print`, `Edit`) → Aksi destruktif (`danger-outline`) → maks. 1 `primary` di paling kanan.
- **Baris tabel (`<td>` / `<x-ui.ag-grid>` `GridAction`):** aksi utama baris memakai `variant="outline-primary"` (`.ui-data-action--primary`), aksi utilitas netral memakai `outline` (`.ui-data-action`). Dilarang `ghost` di `<x-ui.page-header>` actions maupun `<td>` kolom Action.
- **Ghost Allow-List (hanya 5 konteks yang diizinkan):** (1) `Cancel`/`Close`/`Dismiss` di samping `primary` pada Modal/Drawer/Popover/Form Action Bar; (2) `Reset`/`Clear Filters` pada Filter Toolbar/Chips (berikon `rotate-ccw`); (3) `<x-ui.icon-button variant="ghost">` kompak; (4) tautan aksi mikro di dalam card/popover padat (`View all`, `Clear`); (5) kontrol command bar grid (`<x-ui.ag-grid command-bar>`, `.ui-ag-command`): ikon tanpa border (Refresh, Export, Find, Hapus filter `filter-x`, Help, Settings) dan pemicu menu teks (Views, References, Actions). Satu-satunya kontrol berborder di bar itu adalah `+ New` (`.ui-ag-command--create`, border `--ui-input-border`, tanpa isian); `variant="primary"` tidak dipakai di command bar.

---

## 12. Kompatibilitas dan aset frontend

- Seluruh pola interaktif bebas jQuery, bebas Bootstrap, dan bebas DataTables: modal memakai `AdasiModal` (`resources/js/adasi-modal.js`, `<dialog class="ui-native-dialog">`, `data-ui-modal-open`/`data-ui-modal-close`, event `adasi:modal-*`), dropdown memakai `AdasiDropdown` (`resources/js/adasi-dropdown.js`, `[data-ui-dropdown]`, Native Popover API + `--adasi-active-dropdown-anchor` + fallback viewport), custom select memakai `AdasiSelect` (`resources/js/adasi-select.js` + `resources/css/adasi-select.css`, progressive enhancement otomatis untuk seluruh `<select>` tunggal lewat Native Popover API + `--adasi-active-select-anchor` + fallback viewport + Smart Auto-Search), tooltip memakai `AdasiTooltip` (`resources/js/adasi-tooltip.js`, `[data-ui-tooltip]`, `#adasiTooltipPopover`), tablist memakai `AdasiTabs` (`resources/js/adasi-tabs.js`, `[data-ui-tab]`), drawer chat `#chatDrawer` (`aside[role="dialog"]` + `overlay-modality.js`), panel collapse via Alpine `x-show`, tabel enterprise AG Grid Community 36.3.0 (`resources/js/grid/adasi-ag-*.js`, lazy dynamic chunk), serta matriks form input `AdasiMatrixGrid` (`resources/js/grid/adasi-matrix-grid.js`).
- Tiga aset CDN ber-SRI aktif pada layout utama: `Chart.js 4.5.1` (`chart.umd.min.js` per halaman chart) serta `pusher-js@8.4.0` + `laravel-echo@1.19.0` (khusus Pusher aktif). `AdasiAlert` berjalan secara natif via `<dialog>.showModal()` (`public/assets/js/adasi-alert.js` + `public/assets/css/adasi-alert.css`) tanpa ketergantungan SweetAlert2 CDN, dan tidak ada CDN DataTables atau jQuery. Vite membundel `resources/css/app.css` dan `resources/js/app.js`, dengan `ag-grid-community` terisolasi dalam lazy chunk terpisah (`resources/js/grid/`). Layout auth dan `partials/auth-splash-bootstrap.blade.php` menambahkan `<link rel="preload" as="image">` untuk `logo-adasi.gif` dan `logo-adasi-wordmark.png`.
- Modul JS per halaman di-`import()` lazy berdasarkan penanda DOM (`grid/adasi-ag-grid` pada `[data-adasi-ag-grid]`, `adasi-matrix-grid` pada `[data-adasi-matrix-grid]`, `lookup-modal` pada `[data-ui-browse-field], [data-ui-lookup-modal]`, `calendar`, `filter-bar` pada `[data-adasi-filter-bar]`, `advanced-export`, `dashboard-editor`, `customization-form`, `notification-preferences`, `supplier-audit-form`, `regional-sample`, `exchange-rates`, `time-picker`, `po-document-upload`, `workbench-360`, `pr-infor-form`, serta `workspace-shell` saat `data-workspace-shell="true"`); komponen Alpine halaman didaftarkan di `pageComponents` (`tests/js/app-lazy-modules.test.mjs`).
- Rilis yang mengubah komponen Blade wajib `view:cache`, termasuk saat rollback.

---

## 13. Penjaga otomatis dan verifikasi

| Aspek | Penjaga |
|---|---|
| Ikon | `tests/Feature/UiIconComponentTest.php` |
| Komponen & primitif natif | `RenderedComponentTest`, `FilterBarComponentTest`, `CalendarComponentTest`, `tests/js/{adasi-modal,adasi-dropdown,adasi-select,adasi-tooltip,adasi-tabs,calendar,filter-bar}.test.mjs` |
| Hierarki permukaan, flush session & larangan pita kiri | `SurfaceHierarchyTest`, `FlushSurfaceFlagTest`, `FlushSurfaceComponentsTest`, `SessionBandTest`, `DashboardFlushTilesTest`, `tests/js/flush-surface-css.test.mjs` |
| AG Grid Community, mode lokal, panah drill, saved views, hybrid striping & pagination | `PaginationViewTest`, `GridSingleSearchContractTest`, `InforTableNameStripingContractTest`, `TableCoreUiContractTest`, `GridQuerySecurityTest`, `GridResponseContractTest`, `TableSecurityAndQueryBudgetTest`, `LocalGridRowsTest`, `GridQbeParityTest`, `GridFirstFlushW{1,2,3,4}PagesTest`, `tests/js/adasi-ag-*.test.mjs`, `tests/js/adasi-matrix-grid.test.mjs`, `tests/js/table-invariants-static.test.mjs` |
| Tata kelola tombol & kontras WCAG | `tests/js/button-governance.test.mjs`, `tests/js/text-contrast.test.mjs` |
| Aset / loader / splash | `FrontendAssetLoadingTest`, `AuthSplashTest`, `tests/js/adasi-loader.test.mjs`, `tests/js/auth-splash.test.mjs`, `tests/js/tailwind-build.test.mjs`, `tests/js/app-lazy-modules.test.mjs` |
| Workspace Shell | `WorkspaceShellSecurityTest`, `WorkspaceShellRouteClassificationTest`, `tests/js/workspace-shell.test.mjs` |
| Sidebar pohon & cascading rail flyout | `SidebarShellTest`, `SidebarTreeRenderTest`, `tests/js/sidebar-tree.test.mjs`, `tests/js/sidebar-flyout.test.mjs`, `tests/js/sidebar-splitter.test.mjs` |
| Dark mode, accent, preferensi | `tests/js/preferences.test.mjs`, `tests/js/customization-form.test.mjs` |
| Density | `tests/js/density-contract.test.mjs` |
| Dashboard | `DashboardSmartSpanTest`, `tests/js/dashboard-{layout-core,editor,wireframe}.test.mjs` |
| Server tabs | `tests/js/server-tabs.test.mjs`, `ServerTabsResponseTest` |
| Terjemahan | `TranslationParityTest`, `TranslationContentTest` |

Setelah perubahan UI:

```powershell
npm.cmd run build
php artisan view:cache
node --test tests/js/<file>.test.mjs   # file eksplisit; glob direktori gagal di Windows
php artisan test --filter=<TestTerkait>
git diff --check
```

Hasil visual tetap memerlukan QA manual di light/dark, beberapa density, dan lebar desktop/tablet/mobile; tes otomatis tidak membuktikannya.

---

## 14. Drift yang diketahui

Dicatat agar tidak disalin ke pekerjaan baru; perbaikan dilakukan pada task terpisah.

1. **Bahasa UI.** Global Contract Phase 2 §8 menulis "all visible UI copy remains professional English". Ini sudah digantikan oleh lokalisasi per user + UI Language Policy di AGENTS.md.
2. **Realtime.** Global Contract §7 menyebut Reverb. Provider aktif adalah Pusher (AGENTS.md); Reverb tidak dipakai.
3. **Role badge.** `.role-badge-purchasing` memakai warna success dan `.role-badge-qc` warna error. Ini warna semantik untuk identitas role, bukan state. Jangan ditiru untuk badge baru.
4. **Chart.** `createBarGradient`/`createAreaGradient` masih diekspor `chart-theme.js`, tetapi sejak audit 2 November 2026 chart memakai fill solid (helper itu selalu mengembalikan warna solid/transparan pada scriptable context). Tooltip "pill" gelap tetap perlakuan khusus chart. Keduanya bukan izin untuk gradien di surface UI.
5. **Palet legacy Tailwind** (`emerald`, `amber`, …) masih dipakai beberapa layar lama, termasuk adapter dark `tw:bg-emerald-600` / `tw:bg-amber-500`. Gunakan token semantik untuk pekerjaan baru.
6. **Flag transisi `UI_FLUSH_LAYOUT_ENABLED` & `notifications/index.blade.php` yatim:** jaring pengaman gutter sementara di `canvas.css` sudah dicabut pada P6.1 (allowlist kosong). Flag `UI_FLUSH_LAYOUT_ENABLED` dipertahankan selama 2 rilis stabil sebelum penghapusan cabang card legacy, sedangkan `resources/views/notifications/index.blade.php` yang yatim tetap tidak dikonversi sampai konfirmasi penghapusan di PR cleanup terpisah.

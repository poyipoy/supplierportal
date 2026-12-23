# Implementation Plan: ADASI Portal Supplier Dark Theme Overhaul

- **Tanggal**: 2026-12-22
- **Status**: Draft (Menunggu Persetujuan User sebelum Implementasi Fase 1)
- **Cakupan Sesi**: Analisis mendalam dan rencana implementasi saja (0 perubahan pada kode aplikasi, CSS, Blade, JS, test, atau database).
- **Batasan Wajib**:
  - Light theme tidak boleh berubah tampilannya (0 regresi visual).
  - Layout, ukuran, tipografi, alur kerja, route, dan logika bisnis tidak diubah.
  - Identitas merek ADASI (biru `#1F5FA6`, merah `#C0392B`) tetap dikenali lewat varian dark yang dikalibrasi.
  - Dokumen PDF dan tampilan cetak (`@media print`) di luar cakupan (kertas QR `#FFFFFF` tetap dipertahankan).
  - Tidak menambah package baru, gradient dekoratif, glassmorphism, glow, atau animasi dekoratif.
  - Perubahan uncommitted lain pada working tree tidak disentuh dan tidak di-commit.

---

## Ringkasan Keputusan Desain (Terkunci dari Sesi `/grill-me`)

| Dimensi | Keputusan Terkunci | Alasan |
| :--- | :--- | :--- |
| **1. Nada Dasar (Undertone)** | **Cool Graphite** (`OKLCH C = 0.007 - 0.013`, `H ~ 256° - 264°`) | Menghilangkan dominasi biru navy, tetap terasa modern dan presisi (keluarga Atlassian Dark & ADASI Shell Slate). |
| **2. Tingkat Gelap Kanvas** | **Soft Graphite** (Kanvas `#14171B`, Surface `#1B1E23`, Header `#23262B`, Menu `#282B31`, Dialog `#2F3339`, Highest/Tooltip `#373B42`) | Nyaman untuk sesi kerja ERP 8 jam, mencegah halation teks putih di layar hitam pekat. |
| **3. Referensi & Tombol Solid** | **Hybrid GitHub Primer Dimmed + Microsoft Fluent 2 / IBM Carbon** | Memisahkan (decouple) warna teks/link/ikon terang (`--md-primary: #7DB2EB`) dari warna isian tombol solid & badge (`--ui-button-primary-bg: #2A6BB5`, `--ui-button-danger-bg: #C4382F`, teks `#FFFFFF`). |
| **4. Area Prioritas** | **Menyeluruh di semua 5 area** | Urutan dampak: AG Grid/Tabel, Shell/Navigasi/Tab, Status/Chart, Form/Dialog/Tooltip, dan Login/Auth Splash/Kustomisasi. |
| **5. Auth Splash Dark Mode** | Latar gelap `#14171B` + logo transparan `logo-adasi-wordmark.png` di Dark Mode | Menghilangkan kilatan putih 100% saat login di Dark Mode tanpa mengubah animasi `logo-adasi.webp`/`logo-adasi.gif` pada Light Mode. |

---

## 1. Ringkasan Masalah, Verifikasi Hipotesis, dan Akar Penyebab

Audit dilakukan melalui tiga jalur independen: (1) inspeksi statis penuh atas 23 file CSS, 255 token light, 92 token dark, 61 blok `[data-theme="dark"]`, 109 blok `[data-shell="slate"]`, Blade, JS, dan test suite; (2) pengukuran matematis OKLCH, kontras WCAG 2.1, dan simulasi defisiensi warna Machado et al. (2009); serta (3) pengambilan dan inspeksi visual atas **36 tangkapan layar live Light vs Dark** (login, dashboard Purchasing, Finance, Finance Workbench 360, QC, GA, Admin, Supplier Import, Supplier Local, AG Grid PO, dropdown, empty state, detail PO, PR form + validasi, Price Comparison + Historical, Negotiation Workspace, Customization, Smart Panel, Notification Popover, AdasiAlert, dan halaman 404).

### 1.1 Hasil Verifikasi 6 Hipotesis Awal

| Hipotesis | Status | Bukti Kode, Angka, dan Screenshot |
| :--- | :--- | :--- |
| **A. Permukaan navy + primary/info/border biru membuat layar terasa biru, bukan netral** | **TERBUKTI PENUH** | Di `resources/css/app.css:323-336`, seluruh permukaan netral dark terkunci di `H = 256° - 261°` dengan chroma yang **naik seiring elevasi**: `#0B1017 (C=0.0167)` -> `#151D28 (C=0.0245)` -> `#1B2432 (C=0.0295)` -> `#212C3C (C=0.0332)` -> `#293649 (C=0.0381)` -> `#324156 (C=0.0413)`, ditambah `--md-outline #3E4F68 (C=0.0471)`. Terlihat jelas di `04-purchasing-dashboard-dark-classic.png`, `07-grid-po-dark-filter-selected.png`, dan `11-overlays-alert-toast-dark.png`. |
| **B. Kanvas, card, dan stripe tabel terlalu mirip; hierarki bergantung border** | **TERBUKTI PENUH** | `--md-surface #151D28` vs `--ui-table-row-stripe-bg #1A2330` hanya beda `1.07:1` (`ΔL=0.026`); `--md-surface-container-low #1B2432` vs stripe `#1A2330` nyaris identik (`ΔL=0.004`). Di saat bersamaan, `--md-outline-strong #8B9BB2` terlalu terang (`6.00:1` pada surface, menimbulkan efek wireframe di filter bar QBE pada `07-grid-po-dark-filter-selected.png`), sedangkan `--md-outline-variant #2B384C` pada dialog `#293649` hanya `1.03:1` (tak terlihat sama sekali pada `11-overlays-alert-toast-dark.png`). |
| **C. Warna status tidak sekeluarga (error neon vs success/warning kalem)** | **TERBUKTI PENUH** | `--md-error-container #93000A` (`L=0.417, C=0.1702`) hampir **3x lebih jenuh** dan `+0.09` lebih terang dibanding `success #123D2D (L=0.325, C=0.0556)`, `warning #4B340A (L=0.343, C=0.0643)`, dan `info #1B3654 (L=0.327, C=0.0630)`. Sebaliknya teks `--md-error #FFB4AB (L=0.838, C=0.0891)` menjadi salmon pucat, sedangkan `--md-success #5AD094 (C=0.1384)` dan `--md-warning #F5B841 (C=0.1473)` jauh lebih cerah. Terlihat jelas pada donut chart `19b-finance-workbench360-dark-classic.png` (efek "semangka" mint + pink pucat) dan chip status pada `10b-po-detail-dark.png`. |
| **D. Shell `slate` netral berbenturan dengan kanvas navy** | **TERBUKTI PENUH** | `resources/css/app.css:1130-1172` mendefinisikan `slate` dark sebagai charcoal dingin (`#111419 C=0.0112`, `#161A20 C=0.0133`) bersebelahan langsung dengan workspace navy (`#151D28 C=0.0245`) dan trough tab navy (`#090D14`). Selain itu `--ui-shell-brand-tile-bg: #DCE0E6` (`app.css:1153`) menciptakan kotak putih-abu menyolok di sudut kiri atas (`05-purchasing-dashboard-dark-slate.png`, `19c-finance-workbench360-dark-slate.png`). |
| **E. Token dark di `auth.css` berbeda dari `app.css` sehingga warna berubah pasca-login** | **SEBAGIAN TERBUKTI, SEBAGIAN DIBANTAH** | **Dibantah** untuk 66 token inti `brand`: nilai hex di `resources/css/auth.css:164-234` saat ini identik dengan `app.css:293-390` (`0` selisih hex pada token bersama; di light mode hanya `--md-secondary-container` yang beda `#F3F5F8` vs `#ECEFF4`). **Terbukti** sebagai penyebab pergeseran visual & drift karena: (1) `auth.css` tidak punya 26 token dark `app.css`, tidak punya 4 blok `[data-accent="*"]` dark, dan tidak punya `[data-shell="slate"]`; (2) `resources/views/auth/login.blade.php:60,100` memakai `tw:border-outline` (`#3E4F68`) bukan `tw:border-outline-strong` (`--ui-input-border`), sehingga border input login berbeda dari checkbox di bawahnya dan dari form dalam portal; (3) transisi login -> dashboard memicu kilatan putih penuh dari `auth-splash.css:3,54`. |
| **F. Aset, iframe, chart, SweetAlert2, scrollbar, autofill, atau kontrol native masih membawa tampilan light** | **TERBUKTI (KECUALI SWEETALERT2)** | **SweetAlert2 dibantah**: sudah dihapus sepenuhnya dari runtime dan diganti native `<dialog>` `AdasiAlert` (`public/assets/js/adasi-alert.js`). **Terbukti pada item lain**: (1) scrollbar terang pada AG Grid dan pane scroll (`07`, `15b`, `18`, `20`, `22`); (2) `app.css:10900,10910,10920` menimpa `color-scheme: light dark` sehingga kontrol native AG Grid mengikuti tema OS bukan tema ADASI; (3) `auth-splash.css:3,54` (`--splash-bg: #fff`) + `logo-adasi.webp` berlatar putih pekat + urutan bootstrap di `layouts/app.blade.php:85` sebelum theme script `:94`; (4) iframe Workspace Shell di `workspace-shell.js:3604,3869` belum punya background gelap awal dan `<meta name="color-scheme" content="light dark">` di `app.blade.php:10` mengikuti OS sebelum CSS termuat; (5) `0` aturan `:-webkit-autofill`; (6) `.ui-tooltip[popover]` (`tooltip.css:18-19`) memakai `var(--md-on-surface)` sehingga menjadi kotak putih menyilaukan (`11d-tooltip-white-glare-dark.png`); (7) `chart-theme.js` memakai grid navy dan `--md-chart-ng #FFB4AB`. |

### 1.2 Pengelompokan Temuan Berdasarkan Akar Masalah

#### Kategori 1: Nilai Token (`resources/css/app.css:293-531`, `1130-1172`)

| ID | Temuan | Lokasi (`file:baris`) | Bukti | Dampak | Prioritas |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **T-01** | Permukaan netral terlalu jenuh biru navy (`C` meningkat 2.5x dari kanvas ke highest) | `resources/css/app.css:323-336` | `#0B1017 (C=0.0167)` -> `#324156 (C=0.0413)`, `04-purchasing-dashboard-dark-classic.png` | Seluruh UI terasa "biru malam", melelahkan mata dan mengurangi daya baca status biru/info. | **P0** |
| **T-02** | Konflasi satu token untuk teks terang dan latar tombol/badge solid | `resources/css/app.css:233-238,296-312`; `resources/views/components/ui/button.blade.php:14,20` | `--md-primary #8FB9EA` membuat CTA utama menjadi biru bayi pastel; `--md-error #FFB4AB` membuat tombol Danger dan `.topbar-counter`/`.chat-badge` menjadi pink pastel (`04`, `10b`, `11c`). Token `--ui-button-primary-bg`/`--ui-button-danger-bg` sudah ada di `app.css:233-238` tetapi 0 referensi. | Hierarki aksi utama dan notifikasi merah kehilangan wibawa korporat ADASI. | **P0** |
| **T-03** | Ketimpangan keluarga warna status (`#93000A` neon vs `#123D2D`/`#4B340A` redup; `#FFB4AB` pucat) | `resources/css/app.css:309-322` | `error-container C=0.1702, L=0.417` vs `success C=0.0556, L=0.325` (`10b`, `13b`, `19b`). | Badge dan alert error menyala berlebihan dibanding status lain, teks error terlihat pucat. | **P0** |
| **T-04** | Tangga kontras border & elevasi tidak seimbang (`#8B9BB2` wireframe vs `#2B384C` hilang di dialog) | `resources/css/app.css:334-336,374-376` | `--md-outline-strong` `6.00:1` pada surface (`07-grid-po-dark-filter-selected.png`), sedangkan `--md-outline-variant` `1.03:1` pada dialog `#293649` (`11-overlays-alert-toast-dark.png`). | Filter bar terasa penuh garis tajam, sedangkan header/footer dialog kehilangan pemisah. | **P0** |
| **T-05** | Shell `slate` dark netral berbenturan dengan kanvas navy + ubin logo `#DCE0E6` | `resources/css/app.css:1130-1172,2853` | Sidebar `#161A20 (C=0.0133)` di sebelah kanvas `#151D28 (C=0.0245)` + kotak terang `#DCE0E6` (`05-purchasing-dashboard-dark-slate.png`). | Sidebar dan area kerja tampak seperti dua tema berbeda; logo terasa menempel paksa. | **P0** |
| **T-06** | Accent non-brand dark terlalu neon (`teal #5EEAD4`, `violet` container `#4C1D95`) | `resources/css/app.css:479-531` | `17-customization-dark-slate-teal.png`, `17b-customization-dark-classic-violet.png`. | Pilihan tema `teal` dan `violet` terlalu mencolok untuk pemakaian lama. | **P1** |
| **T-07** | Token chart dark: `--md-chart-ng #FFB4AB` (pink pastel), `--md-chart-series-2 #D95926` & `series-5 #D55181` terlalu jenuh, gridline navy | `resources/css/app.css:337,358-370` | `19b-finance-workbench360-dark-classic.png`, `15b-comparison-populated-dark.png`, `20-qc-dashboard-dark.png`. | Grafik donat/bar terasa tidak selaras dengan warna status dan sulit dipindai tenang. | **P1** |

#### Kategori 2: Pemakaian Token yang Salah pada Komponen

| ID | Temuan | Lokasi (`file:baris`) | Bukti | Dampak | Prioritas |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **U-01** | Dropdown menu dan header tabel berbagi token warna yang sama (`--md-surface-container`) | `resources/css/app.css:347,374` | `08-grid-po-dark-dropdown.png` (menu melayang menyatu dengan `thead` AG Grid di belakangnya). | Elevasi menu melayang hilang saat dibuka di atas tabel. | **P0** |
| **U-02** | Input `readonly` / `disabled` memakai `--md-surface-container` yang **lebih terang** daripada input aktif `--md-surface` | `resources/css/app.css:768-773`; `resources/css/adasi-select.css:154` | `13-pr-form-dark.png`, `15c-comparison-historical-dark.png`. | Di dark mode, field terkunci justru tampak lebih menonjol dibanding field yang bisa diedit (terbalik dari mental model). | **P0** |
| **U-03** | Tooltip `.ui-tooltip[popover]` memakai `background: var(--md-on-surface)` sehingga menjadi kotak putih menyilaukan | `resources/css/tooltip.css:18-19` | `11d-tooltip-white-glare-dark.png` (teks gelap di latar `#E7EDF6` sangat menyilaukan di layar gelap). | Gangguan visual setiap kali operator mengarahkan kursor ke ikon toolbar. | **P0** |
| **U-04** | Dialog `AdasiAlert` membalik hierarki permukaan (header/footer lebih gelap dari body, tombol Cancel tenggelam ke `--md-surface`, hover pakai `filter: brightness(0.95)`) | `public/assets/css/adasi-alert.css:4-6,30,144,367` | `11-overlays-alert-toast-dark.png` (divider hilang `1.03:1`, tombol Cancel berlubang gelap). | Dialog konfirmasi terlihat tambal-sulam dibanding modal lain. | **P0** |
| **U-05** | Tab Workspace Session Bar tidak aktif (`--md-surface-container-low #1B2432`) lebih terang dari tab aktif (`--ui-workspace-bg #151D28/#0B1017`) | `resources/css/workspace-shell.css:199-207,628,684` | `04-purchasing-dashboard-dark-classic.png`, `05-purchasing-dashboard-dark-slate.png`. | Pengguna sulit membedakan tab aktif vs tab latar belakang sekilas. | **P1** |
| **U-06** | Kartu di dalam Smart Panel Drawer memakai `--ui-dialog-bg` yang sama dengan latar drawer | `resources/css/app.css:6526-6601` | `11b-smart-panel-drawer-dark.png`. | Kartu SLA dan node timeline kehilangan pemisahan permukaan terhadap drawer. | **P1** |
| **U-07** | Input halaman auth (`login`, `confirm-password`, dll.) memakai `tw:border-outline` bukan `tw:border-outline-strong`, dan tombol submit memakai `tw:bg-primary` | `resources/views/auth/login.blade.php:60,100,144`; `resources/views/auth/*.blade.php`; `resources/views/errors/*.blade.php` | `02-login-dark.png` + `telemetry.json` (input border `#3E4F68` vs checkbox `#8B9BB2`). | Border input login di bawah ambang 3:1 WCAG 1.4.11 dan tidak konsisten dengan form portal. | **P1** |
| **U-08** | Tombol aksi & badge error di Flush Workbench memakai `--md-primary` / `--md-error` langsung | `resources/css/flush/workbench.css:452-454,506` | `13-pr-form-dark.png`, `13b-pr-form-dark-validation.png`. | Command button utama dan badge error tab pada PR Form tetap pastel jika tidak diarahkan ke token tombol/badge baru. | **P1** |

#### Kategori 3: Tambalan per Komponen (`61` Aturan `[data-theme="dark"]`)

| ID | Temuan | Lokasi (`file:baris`) | Bukti | Dampak | Prioritas |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **P-01** | 8 aturan `!important` untuk `.tw:text-*` dan 1 tambalan-di-atas-tambalan untuk `hover:text-error-container-foreground` | `resources/css/app.css:539-555`; `resources/css/auth.css:234-242` | Hasil audit CSS: utility Tailwind sudah mengarah ke `var(--md-*)`, sehingga `!important` justru merusak hover state dan memaksa tambalan baru di baris 550. | Sulit dirawat, menciptakan konflik spesifisitas. | **P1** |
| **P-02** | 3 aturan legacy Tailwind dark dengan **0 pemakaian** di seluruh kode | `resources/css/app.css:573-584` (`bg-emerald-600`, `bg-error.tw:text-white`, `bg-amber-500`) | Skrip audit `check_overrides_usage.mjs`: 0 kecocokan di `resources/views`, `resources/js`, `app/`. | Dead code yang menyesatkan. | **P2** |
| **P-03** | 6+ override dark terpisah hanya untuk hover menu (`--md-surface-container-high`) | `adasi-select.css:540-548`; `app.css:8080-8086,11799-11803,12331-12334`; `workspace-shell.css:1124-1129` | Semuanya menambal ketiadaan satu token semantik `--ui-menu-item-hover-bg`. | Warna hover menu rawan tidak seragam antar dropdown/combobox/AG Grid. | **P1** |
| **P-04** | 5 override active sidebar + 3 override splitter + 5 duplikat filter-bar/chip + 4 swap surface dialog | `app.css:555-573,2547-2551,3525-3549,4097-4102,6395-6399,7368-7372,7546-7550,14298-14301`; `flush/workbench.css:488-492` | Basis aturan tidak langsung memakai `var(--ui-primary-text)` atau `var(--ui-dialog-bg)` (padahal di light mode identik dengan `--md-primary` / `--md-surface`). | Inflasi CSS dark dan potensi drift saat fitur baru ditambahkan. | **P2** |

#### Kategori 4: Aset, Kontrol Native, Anti-White-Flash & Pihak Ketiga

| ID | Temuan | Lokasi (`file:baris`) | Bukti | Dampak | Prioritas |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **N-01** | Kilatan putih penuh saat transisi login / reload akibat Auth Splash & urutan bootstrap | `resources/css/auth-splash.css:3,54`; `resources/views/layouts/app.blade.php:10,85-94`; `resources/views/components/ui/auth-splash.blade.php` | `--splash-bg: #fff`, `logo-adasi.webp` memiliki latar putih solid, `auth-splash-bootstrap` dimuat di baris 85 **sebelum** script `data-theme` di baris 94. | Kilatan layar putih menyilaukan setiap login dan hard reload di Dark Mode. | **P0** |
| **N-02** | Kilatan putih pada iframe Workspace Shell dan `<meta name="color-scheme" content="light dark">` | `resources/views/layouts/app.blade.php:10`; `resources/views/layouts/auth.blade.php`; `resources/js/workspace-shell.js:3604,3869` | Ketika OS memakai Light Mode namun ADASI memakai Dark Mode, iframe baru dan paint awal halaman merender latar putih sebelum stylesheet masuk. | Kilatan putih saat membuka tab baru di Workspace Shell. | **P0** |
| **N-03** | Scrollbar terang dan override `color-scheme: light dark` di blok AG Grid | `resources/css/app.css:10900,10910,10920` | Tampak terang di 10+ screenshot (`07`, `15b`, `18`, `20`, `22`); `color-scheme: light dark` membatalkan `color-scheme: dark` pada root. | Garis scrollbar putih/abu terang memecah kesatuan layar gelap. | **P0** |
| **N-04** | Tidak ada aturan `:-webkit-autofill` di `app.css` maupun `auth.css` | `resources/css/app.css`, `resources/css/auth.css` | 0 deklarasi `autofill` di seluruh `resources/css/`. | Browser Chromium mengecat latar putih/biru pucat saat credential login atau form diisi otomatis. | **P1** |
| **N-05** | Duplikasi token antara `auth.css` dan `app.css` + shadow hardcoded gelap-untuk-light | `resources/css/auth.css:164-234,752`; `resources/css/app.css:7045-7094,8500` | `.ui-number-preview-badge` dan `.lang-pill-btn` punya `rgba(15,23,42,...)` hardcoded; `auth.css` menyalin 66 token manual. | Drift permanen antar auth dan app; shadow gelap-tipis tidak efektif di dark mode. | **P1** |
| **N-06** | Outline hitam 1px pada `logo-adasi.png` / `logo-adasi-sm.png` di latar gelap | `resources/views/partials/sidebar.blade.php`, `loader-logo.blade.php`, `app.css:7436-7440` | `04-purchasing-dashboard-dark-classic.png` (ring orbit redup di classic) vs `05-purchasing-dashboard-dark-slate.png` (kotak putih mencolok di slate). | Presentasi merek ADASI tidak seragam antara classic, slate, loader, dan login. | **P1** |

---

## 2. Prinsip Dark Theme & Benchmark Design System Enterprise

### 2.1 Benchmark Resmi 4+1 Design System Enterprise

Nilai di bawah diambil langsung dari dokumentasi dan paket token resmi (bukan ingatan):

| Sistem | Sumber Resmi | Dasar Permukaan (Kanvas -> Surface -> Overlay) | Chroma Netral | Pola Tombol Solid & Status | Prinsip Utama yang Diadopsi |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **IBM Carbon v11** | `@carbon/themes` (`g100` / `g90`) | `g100`: `#161616` -> `#262626` -> `#393939` -> `#525252`<br>`g90`: `#262626` -> `#393939` -> `#525252` | `C = 0.000` (murni netral) | Tombol solid mid-tone + teks putih (`#0F62FE`, `#DA1E28`); teks/ikon `textPrimary #F4F4F4`, `textSecondary #C6C6C6`; tooltip gelap terang (`#393939`/`#F4F4F4`). | **Layered elevation tanpa bergantung bayangan**; tombol solid mid-tone tegas dengan teks putih; hindari `#FFFFFF` murni untuk body copy. |
| **Microsoft Fluent 2** | `@fluentui/tokens` (`webDarkTheme`) | `#141414` (`bg4`) -> `#1F1F1F` (`bg2`) -> `#292929` (`bg1`) -> `#333333` (`bg6`) | `C = 0.000` (murni netral) | Brand solid `#115EA3` + `#FFFFFF`; container status terikat rapat pada lightness/chroma sama: `redBg1 #3F1011 (L=0.254, C=0.073)`, `greenBg1 #052505 (L=0.232, C=0.068)`, `darkOrangeBg1 #411200 (L=0.258, C=0.079)`. | **Keluarga container status satu pita OKLCH** (gelap, rendah-menengah chroma, tidak ada satu status yang "berteriak" sendiri). |
| **Atlassian Design System** | `@atlaskit/tokens` (Dark) | `sunken #161A1D` -> `surface #1D2125` -> `raised #22272B` -> `overlay #282E33` | `C = 0.0085 - 0.0124` (Cool Graphite) | Permukaan netral dingin lembut yang tidak pernah berubah menjadi biru navy; pemisahan tegas antara permukaan sunken, default, raised, dan overlay. | **Cool Graphite chroma rendah konstan (`C ~ 0.008 - 0.012`)** untuk seluruh tangga elevasi agar tenang namun tidak dingin-mati. |
| **GitHub Primer** | `@primer/primitives` (`dark` & `dark_dimmed`) | `dark_dimmed`: `inset #151B23` -> `muted #1C2128` -> `default #22272E` (`fg #D1D7E0`, `mutedFg #9198A1`) | `C = 0.015 - 0.018` | Tombol primer memakai fill mid-tone saturasi terkontrol (`#238636`/`#347D39`) + teks putih; status tint seragam ~10% alpha; teks link terang terpisah dari tombol solid. | **Kenyamanan baca 8 jam (Dimmed soft contrast)**, anti-halation (`13:1 - 15:1`, bukan `21:1`), dan decoupling teks aksen vs tombol solid. |
| **Infor Design System (IDS)** | Portal `design.infor.com` *(nilai hex mentah berada di balik autentikasi, tidak diakses publik)* | Arsitektur dua lapis: Primitive tokens -> Semantic tokens + high-density tabular workbench | *(raw hex tidak terverifikasi publik)* | Prinsip ERP high-density: permukaan flush tenang, aksen korporat hemat, kontrol data grid hemat garis. | **Konfirmasi arsitektur token dua lapis** & disiplin kepadatan ERP (Flush surface tanpa dekorasi). |

### 2.2 Tujuh Prinsip Dark Theme ADASI Portal Supplier

1. **Netral Cool Graphite Konstan**: Seluruh 9 tingkat permukaan dan border dikunci pada chroma rendah `C = 0.007 - 0.013` (`H ~ 256° - 264°`). Chroma **dilarang meningkat** pada elevasi tinggi agar menu dan dialog tidak berubah menjadi biru navy.
2. **Hierarki Elevasi Tonal Monotonik (Tanpa Bergantung Shadow)**: Semakin dekat elemen ke pengguna, semakin terang permukaannya (`trough #101215` < `canvas #14171B` < `disabled input #16191D` < `surface #1B1E23` < `stripe #1F2329` < `table header #23262B` < `floating menu #282B31` < `dialog/drawer #2F3339` < `tooltip/highest #373B42`). Setiap lapisan melayang tetap diberi border 1px yang terbaca (`--md-outline` atau `--ui-tooltip-border`).
3. **Anti-Halation & Kontras AA Universal**: Teks utama `#E6EAF0` memberikan `13.84:1` di atas surface (di bawah batas halation `18:1`, melampaui `4.5:1` hingga `9.32:1` di atas highest). Teks sekunder `#A5AEBC` selalu `>= 5.03:1` bahkan di permukaan paling terang (`#373B42`).
4. **Decoupling Tombol/Badge Solid vs Teks/Link Aksen**: Memanfaatkan jendela luminansi matematis `Y ∈ [0.140, 0.182]` sehingga semua tombol solid (5 accent + Danger) secara bersamaan mencapai `>= 5.21:1` dengan `#FFFFFF` (hover `>= 4.57:1`) DAN `>= 3.08:1` terhadap permukaan `#1B1E23` (WCAG 1.4.11). Sementara itu `--md-primary` (`#7DB2EB`) dan `--md-error` (`#F79087`) melayani teks, link, fokus, ikon, dan border outline (`>= 4.98:1` di seluruh permukaan).
5. **Keluarga Status Seragam dalam OKLCH**: Keempat container status (`error`, `success`, `warning`, `info`) dikunci dalam pita sempit `L = 0.300 - 0.317` dan `C = 0.045 - 0.063`, dengan teks container `>= 10.29:1`. Warna tidak pernah menjadi satu-satunya penanda (tetap berpasangan dengan label/ikon/pola).
6. **Zero White Flash & Imunitas Tema OS**: `color-scheme` mengikuti pilihan ADASI (bukan OS), `<meta name="color-scheme">` dan style kanvas kritis dijalankan sebelum paint pertama dan sebelum Auth Splash, serta iframe Workspace Shell menerima latar gelap sejak dibuat.
7. **Grafik Ramah Buta Warna (Machado CVD Verified)**: Semua 6 seri chart dan pasangan `OK`/`NG` memenuhi kontras `>= 3:1` pada `#1B1E23`, `ΔE >= 15` (penglihatan penuh), dan `ΔE >= 6` pada ketiga simulasi Protanopia, Deuteranopia, dan Tritanopia.

---

## 3. Tabel Spesifikasi Token Dark Theme Lengkap

Seluruh angka OKLCH, kontras WCAG 2.1, dan simulasi Machado CVD di bawah ini **telah diverifikasi secara matematis (0 kegagalan)** melalui skrip verifikasi `verify_proposed_palette.mjs` menggunakan rumus identik dengan `tests/js/text-contrast.test.mjs`, `tests/js/preferences.test.mjs`, dan `tests/js/chart-theme-a11y.test.mjs`.

> **Catatan Light Mode**: Seluruh token di blok `:root` (Light Mode) tetap 100% identik nilainya. Token semantik baru (`--ui-button-primary-bg/hover/fg`, `--ui-button-danger-bg/hover/fg`, `--ui-badge-danger-bg/fg`, `--ui-input-disabled-bg`, `--ui-menu-item-hover-bg`, `--ui-dialog-divider`, `--ui-tooltip-bg/fg/border`) di Light Mode dipetakan persis ke nilai eksisting Light Mode sehingga tampilan Light tidak berubah 1 piksel pun.

### 3.1 Permukaan & Tangga Elevasi (Cool Graphite)

| Token | Nilai Light (Tak Berubah) | Nilai Lama (Dark) | Nilai Baru (Dark) | OKLCH Baru (`L / C / H`) | Peran | Kontras / Rasio Terverifikasi |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `--ui-sessionbar-trough-bg` | `var(--md-surface-container-high)` | `#090D14` | `#101215` | `0.181 / 0.0069 / 258.4°` | Trough latar tab Workspace Shell | Tier -1 (paling tenggelam) |
| `--md-background` / `--ui-workspace-bg` | `#E5E9F0` | `#0B1017` | `#14171B` | `0.203 / 0.0093 / 255.6°` | Kanvas aplikasi & auth backdrop | `1.08:1` di bawah surface; `on-surface 14.89:1` |
| `--ui-input-disabled-bg` *(BARU)* | `var(--md-surface-container)` (`#ECEFF4`) | *(pakai `surface-container` `#212C3C`)* | `#16191D` | `0.212 / 0.0092 / 255.6°` | Input `readonly` / `disabled` (tenggelam di bawah input aktif) | Lebih gelap dari `--md-surface` (`#1B1E23`); `muted 7.80:1` |
| `--md-surface` / `--ui-input-bg` | `#FFFFFF` | `#151D28` | `#1B1E23` | `0.234 / 0.0106 / 260.7°` | Card, Flush page surface, AG Grid body, input aktif | `on-surface 13.84:1`, `muted 7.47:1` |
| `--ui-table-row-stripe-bg` | `#F6F8FB` | `#1A2330` | `#1F2329` | `0.255 / 0.0128 / 258.4°` | Baris genap zebra table & AG Grid | `1.06:1` di atas surface; `on-surface 13.07:1`, `muted 7.05:1` |
| `--ui-table-col-name-bg` | `#F6F8FB` | `#1A2330` | `#20242A` | `0.259 / 0.0119 / 260.7°` | Kolom Infor LN data-name | `on-surface 12.91:1`, `muted 6.96:1` |
| `--ui-table-row-hover-bg` | `#E6F0FC` | `#1D2F47` | `#1E2735` | `0.270 / 0.0294 / 256.8°` | Hover baris tabel/grid (tint biru lembut, `B > G > R`) | `on-surface 12.45:1`, `muted 6.72:1`, semua status `>= 6.65:1` |
| `--md-surface-container-low` | `#F6F8FB` | `#1B2432` | `#23262B` | `0.268 / 0.0103 / 260.7°` | Header tabel (`thead`), filter tray, sub-panel, pinned row | `1.10:1` di atas surface; `on-surface 12.57:1`, `muted 6.78:1` |
| `--ui-table-header-bg` | `#EDF1F6` | `var(--md-surface-container)` | `var(--md-surface-container-low)` (`#23262B`) | `0.268 / 0.0103 / 260.7°` | Header tabel & AG Grid (terpisah di bawah menu `#282B31`) | `on-surface 12.57:1`, `muted 6.78:1`, `strong 4.41:1` |
| `--md-surface-container` | `#ECEFF4` | `#212C3C` | `#282B31` | `0.289 / 0.0118 / 264.4°` | Floating menu, dropdown, popover, pill track | `1.07:1` di atas thead; `on-surface 11.75:1`, `muted 6.34:1` |
| `--ui-menu-bg` | `var(--md-surface)` | `var(--md-surface-container)` | `var(--md-surface-container)` (`#282B31`) | `0.289 / 0.0118 / 264.4°` | Menu melayang, notification popover, combobox list | Jelas terangkat di atas tabel (`#1B1E23`) dan `thead` (`#23262B`) |
| `--ui-menu-item-hover-bg` *(BARU)* | `var(--md-surface-container)` | *(6 override dark manual)* | `var(--md-surface-container-high)` (`#2F3339`) | `0.320 / 0.0121 / 258.4°` | Hover item pada semua menu/select/popover | `on-surface 10.52:1`, `muted 5.67:1` |
| `--md-surface-container-high` | `#E1E6EE` | `#293649` | `#2F3339` | `0.320 / 0.0121 / 258.4°` | Modal dialog, drawer, toast, card hover di menu | `1.12:1` di atas menu; `on-surface 10.52:1`, `muted 5.67:1` |
| `--ui-dialog-bg` | `var(--md-surface)` | `var(--md-surface-container-high)` | `var(--md-surface-container-high)` (`#2F3339`) | `0.320 / 0.0121 / 258.4°` | Panel modal, `AdasiAlert`, drawer, toast, loader card | `on-surface 10.52:1`, `muted 5.67:1` |
| `--md-surface-container-highest` | `#DAE0E9` | `#324156` | `#373B42` | `0.351 / 0.0133 / 261.7°` | Tooltip, hover di dalam dialog, chip aktif netral | `1.13:1` di atas dialog; `on-surface 9.32:1`, `muted 5.03:1` |
| `--ui-tooltip-bg` *(BARU)* | `var(--md-on-surface)` (`#0F172A`) | *(pakai `on-surface` `#E7EDF6`)* | `var(--md-surface-container-highest)` (`#373B42`) | `0.351 / 0.0133 / 261.7°` | Latar popover `.ui-tooltip` | Bebas glare putih; teks `#ECEFF4` `9.76:1` |
| `--ui-tooltip-fg` *(BARU)* | `var(--md-surface)` (`#FFFFFF`) | *(pakai `surface` `#151D28`)* | `#ECEFF4` | `0.953 / 0.0080 / 264.3°` | Teks popover `.ui-tooltip` | `9.76:1` pada `#373B42` |
| `--ui-tooltip-border` *(BARU)* | `transparent` | *(tidak ada)* | `#555D69` | `0.478 / 0.0185 / 260.4°` | Border 1px popover `.ui-tooltip` di dark mode | `2.51:1` pada `#1B1E23`, memisahkan tooltip dari dialog/menu |
| `--md-scrim` / `--md-scrim-opacity` | `#0F172A` / `0.4` | `#000000` / `0.62` | `#000000` / `0.65` | `0.000 / 0.0000 / 0°` | Backdrop modal dan drawer | Fokus kuat pada dialog `#2F3339` |
| `--ui-shadow-1` / `--ui-shadow-2` | `rgba(15,23,42,...)` | `0 1px 2px rgba(0,0,0,.4)` / `0 6px 16px rgba(0,0,0,.5)` | Dipertahankan (diperkuat ringan di shadow-2: `0 8px 24px -4px rgba(0,0,0,.58), 0 2px 6px -2px rgba(0,0,0,.42)`) | - | Kedalaman sekunder menu/dialog (pendamping border & elevasi tonal) | Tidak jadi penopang tunggal |

### 3.2 Border, Divider & Fokus

| Token | Nilai Light | Nilai Lama (Dark) | Nilai Baru (Dark) | OKLCH Baru (`L / C / H`) | Peran | Kontras Terverifikasi |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `--md-outline-variant` | `#D8E0EA` | `#2B384C` | `#2D3138` | `0.312 / 0.0108 / 258.4°` | Hairline grid cell, divider di atas `--md-surface` & kanvas | `1.28:1` pada `#1B1E23`, `1.38:1` pada `#14171B` |
| `--md-outline` | `#B8C4D4` | `#3E4F68` | `#464C56` | `0.415 / 0.0160 / 261.3°` | Border card, outer border menu/dialog, divider di atas `container-low`/`container` | `1.93:1` pada `#1B1E23`, `1.64:1` pada menu `#282B31`, `1.47:1` pada dialog `#2F3339` |
| `--ui-dialog-divider` *(BARU)* | `var(--md-outline-variant)` | *(pakai `outline-variant` `1.03:1`)* | `#444A54` | `0.408 / 0.0159 / 261.3°` | Divider header/footer di dalam dialog & drawer (`#2F3339`) | `1.42:1` pada `#2F3339` (jernih tanpa terasa berat) |
| `--md-outline-strong` / `--ui-input-border` | `#5F6C7D` | `#8B9BB2` | `#838B97` | `0.638 / 0.0178 / 261.7°` | Batas input, checkbox, tombol outline, kontrol interaktif | `4.86:1` pada `#1B1E23` (turun dari `6.00:1` yg terlalu tajam), `3.69:1` pada dialog, `3.27:1` pada `highest` (semua `>= 3.0:1`) |
| `--ui-input-focus` | `var(--md-primary)` | `#8FB9EA` | `#7DB2EB` | `0.749 / 0.1008 / 251.1°` | Focus ring 2px (`outline` & input focus border) | `7.51:1` pada `#1B1E23`, `5.06:1` pada `#373B42` |

### 3.3 Tipografi & Netral Sekunder

| Token | Nilai Light | Nilai Lama (Dark) | Nilai Baru (Dark) | OKLCH Baru (`L / C / H`) | Peran | Kontras Terverifikasi |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `--md-on-surface` | `#0F172A` | `#E7EDF6` | `#E6EAF0` | `0.937 / 0.0085 / 260.7°` | Teks utama, nilai tabel, judul | `13.84:1` surface, `14.89:1` canvas, `10.52:1` dialog, `9.32:1` highest (anti-halation `< 18:1`) |
| `--md-on-surface-variant` | `#526071` | `#B4C0D2` | `#A5AEBC` | `0.751 / 0.0195 / 261.0°` | Label, metadata, placeholder, teks sekunder | `7.47:1` surface, `6.78:1` thead, `5.67:1` dialog, `5.03:1` highest (semua `>= 4.5:1`) |
| `--md-secondary` | `#475569` | `#AEBBD0` | `#9EA7B6` | `0.728 / 0.0209 / 262.1°` | Teks/border netral sekunder | `6.87:1` surface |
| `--md-on-secondary` | `#FFFFFF` | `#101725` | `#13161B` | `0.197 / 0.0086 / 258.4°` | Teks di atas `--md-secondary` | `7.30:1` pada `#9EA7B6` |
| `--md-secondary-container` | `#ECEFF4` | `#293649` | `#292E36` | `0.301 / 0.0145 / 261.7°` | Tombol secondary, chip netral | `on-secondary-container 10.40:1` |
| `--md-on-secondary-container` | `#1E293B` | `#E0E7F1` | `#DCE1EA` | `0.909 / 0.0124 / 262.1°` | Teks tombol secondary & chip netral | `10.40:1` pada `#292E36` |

### 3.4 Warna Status Semantik (Keluarga Satu Pita OKLCH)

Perhatikan seluruh 4 container status berada pada `L = 0.300 - 0.317` dan `C = 0.045 - 0.063` (selisih chroma `<= 0.017`, dibanding lama `0.115`!).

| Peran | Token | Nilai Lama (Dark) | Nilai Baru (Dark) | OKLCH Baru (`L / C / H`) | Kontras Terverifikasi |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Error** | `--md-error` | `#FFB4AB` | `#F79087` | `0.760 / 0.1262 / 25.7°` | `7.40:1` surface, `6.65:1` hover, `4.98:1` highest |
| | `--md-on-error` | `#690005` | `#2C0A08` | `0.193 / 0.0628 / 25.4°` | `8.05:1` pada `--md-error` |
| | `--md-error-container` | `#93000A` *(neon!)* | `#492022` | `0.303 / 0.0625 / 18.5°` | `on-error-container 10.74:1` |
| | `--md-on-error-container` | `#FFDAD6` | `#FFDAD6` | `0.918 / 0.0418 / 25.2°` | `10.74:1` container, `12.93:1` surface, `11.75:1` thead |
| | `--ui-button-danger-bg` *(AKTIFKAN)* | `var(--md-error)` (`#FFB4AB`) | `#C4382F` | `0.550 / 0.1783 / 28.2°` | `#FFFFFF` **`5.31:1`**, vs surface **`3.15:1`** (ADASI Crimson!) |
| | `--ui-button-danger-hover` *(BARU)* | `brightness(0.95)` | `#D14239` | `0.583 / 0.1769 / 27.6°` | `#FFFFFF` **`4.62:1`** |
| | `--ui-button-danger-fg` *(AKTIFKAN)* | `var(--md-on-error)` | `#FFFFFF` | `1.000 / 0.0000 / 0°` | Teks tombol Danger solid & `.topbar-counter`/`.chat-badge` |
| **Success** | `--md-success` | `#5AD094` | `#5CC990` | `0.757 / 0.1311 / 158.1°` | `8.13:1` surface, `7.31:1` hover, `5.47:1` highest |
| | `--md-on-success` | `#042818` | `#082417` | `0.237 / 0.0446 / 160.2°` | `8.01:1` pada `--md-success` |
| | `--md-success-container` | `#123D2D` | `#17382B` | `0.311 / 0.0458 / 165.5°` | `on-success-container 10.43:1` |
| | `--md-on-success-container` | `#B9F2D2` | `#C5F2D9` | `0.922 / 0.0566 / 160.4°` | `10.43:1` container, `13.59:1` surface, `12.34:1` thead |
| | `--ui-success-border` | `#2BA86B` | `#409E72` | `0.624 / 0.1045 / 161.3°` | `4.95:1` pada surface |
| **Warning** | `--md-warning` | `#F5B841` | `#E8B44C` | `0.799 / 0.1336 / 81.9°` | `8.80:1` surface, `7.92:1` hover, `5.93:1` highest |
| | `--md-on-warning` | `#261600` | `#261A04` | `0.227 / 0.0412 / 79.2°` | `8.98:1` pada `--md-warning` |
| | `--md-warning-container` | `#4B340A` | `#3F2F12` | `0.317 / 0.0493 / 80.2°` | `on-warning-container 10.29:1` |
| | `--md-on-warning-container` | `#FFE0A6` | `#FCE3AF` | `0.922 / 0.0725 / 83.2°` | `10.29:1` container, `13.33:1` surface, `12.10:1` thead |
| **Info** | `--md-info` | `#7CB3EE` | `#7CB2EB` | `0.748 / 0.1005 / 250.6°` | `7.50:1` surface, `6.75:1` hover, `5.05:1` highest |
| | `--md-on-info` | `#081A30` | `#0B192B` | `0.214 / 0.0398 / 255.0°` | `7.93:1` pada `--md-info` |
| | `--md-info-container` | `var(--md-primary-container)` | `#1C2F45` *(explicit, decoupled)* | `0.300 / 0.0473 / 252.9°` | `on-info-container 10.90:1` (tetap biru di semua 5 accent!) |
| | `--md-on-info-container` | `var(--md-on-primary-container)` | `#D6E8FC` *(explicit, decoupled)* | `0.924 / 0.0338 / 253.8°` | `10.90:1` container, `13.38:1` surface, `12.15:1` thead |
| **Best Price** | `--ui-best-price-bg` / `-fg` | `var(--md-success-container)` / `on-` | `#17362A` / `#9EE5BE` *(atau inherit success)* | `0.306 / 0.045 / 165°` | `9.02:1` cell, `7.25:1` hover (`#1E4637`), `10.59:1` row (`#162822`) |

### 3.5 Semua 5 Accent Presets di Dark Mode (Decoupled Foreground vs Solid Button)

> **Catatan**: Token swatch `[data-accent-swatch="*"]` tetap memakai hex merek resmi (`#1F5FA6`, `#475569`, `#4338CA`, `#0D6B63`, `#6D28D9`) sesuai `preferences.test.mjs:643-656`. Tidak ada preset accent yang boleh mendefinisikan ulang `--md-error`, `--md-success`, `--md-warning`, atau `--md-chart-*`.

| Accent | Token Foreground (`--md-primary` / `--ui-primary-text`) | `--md-on-primary` & `--ui-primary-hover` | `--md-primary-container` & `--md-on-primary-container` | Solid Button (`--ui-button-primary-bg` / `-hover` / `-fg`) | Kontras Terverifikasi |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`brand`** (default) | `#7DB2EB` *(lama `#8FB9EA`)* | `#0B192B` / `#96C3F2` *(lama `#A6C8F0`)* | `#1C2F45` *(L=0.300)* / `#D6E8FC` | `#2A6BB5` / `#3376C2` / `#FFFFFF` | Fg: `7.51:1` surf, `5.06:1` hi; Cont: `10.90:1`; Btn: **`5.43:1`**, hover **`4.66:1`**, vs surf **`3.08:1`** |
| **`slate`** | `#AEB7C7` *(lama `#AEBBD0`)* | `#13161D` / `#C2CAD7` *(lama `#C1CDDF`)* | `#282F3A` *(L=0.303)* / `#E2E6EE` | `#5C6B7F` / `#67778D` / `#FFFFFF` | Fg: `8.27:1` surf, `5.57:1` hi; Cont: `10.78:1`; Btn: **`5.43:1`**, hover **`4.57:1`**, vs surf **`3.08:1`** |
| **`indigo`** | `#A5B4FC` *(tetap)* | `#15193B` / `#BAC5FD` *(lama `#C7D2FE`)* | `#252B4D` *(L=0.301, lama `#312E81`)* / `#E0E7FF` | `#565CD8` / `#6268E0` / `#FFFFFF` | Fg: `8.38:1` surf, `5.64:1` hi; Cont: `11.13:1`; Btn: **`5.36:1`**, hover **`4.59:1`**, vs surf **`3.12:1`** |
| **`teal`** | `#67CFC0` *(lama `#5EEAD4` neon)* | `#062420` / `#83DDD0` *(lama `#99F6E4`)* | `#153835` *(L=0.314, lama `#115E59`)* / `#C8F4EC` | `#19796F` / `#1E8379` / `#FFFFFF` | Fg: `8.96:1` surf, `6.03:1` hi; Cont: `10.68:1`; Btn: **`5.24:1`**, hover **`4.59:1`**, vs surf **`3.19:1`** |
| **`violet`** | `#C2A8FA` *(lama `#C4B5FD`)* | `#201040` / `#D1BDFC` *(lama `#DDD6FE`)* | `#30244D` *(L=0.296, lama `#4C1D95` neon)* / `#EAE0FF` | `#7B54D1` / `#845ED8` / `#FFFFFF` | Fg: `8.18:1` surf, `5.50:1` hi; Cont: `11.18:1`; Btn: **`5.21:1`**, hover **`4.59:1`**, vs surf **`3.21:1`** |

*(Semua pasangan `--md-*-rgb` diperbarui persis mengikuti hex masing-masing.)*

### 3.6 Chart & Visualisasi Data (Terverifikasi Machado CVD di atas `#1B1E23`)

| Token | Nilai Lama (Dark) | Nilai Baru (Dark) | OKLCH Baru (`L / C / H`) | Kontras vs `#1B1E23` | Pasangan Berdekatan (`ΔE Full / Protan / Deutan / Tritan`) |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `--md-chart-series-1` | `#5B93D1` | `#6DA8E8` | `0.717 / 0.1125 / 251.5°` | `6.70:1` | 1/2: `24.0 / 21.0 / 22.5 / 26.7` |
| `--md-chart-series-2` | `#D95926` *(terlalu panas)* | `#E38D4F` | `0.721 / 0.1303 / 54.7°` | `6.52:1` | 2/3: `21.5 / 11.6 / 7.1 / 28.0` |
| `--md-chart-series-3` | `#199E70` | `#4CC78A` | `0.745 / 0.1416 / 158.3°` | `7.83:1` | 3/4: `25.8 / 21.1 / 17.7 / 12.1` |
| `--md-chart-series-4` | `#C98500` | `#A594F5` | `0.721 / 0.1390 / 290.5°` | `6.49:1` | 4/5: `17.2 / 14.5 / 15.3 / 19.9` |
| `--md-chart-series-5` | `#D55181` *(terlalu jenuh)* | `#E87494` | `0.701 / 0.1465 / 4.1°` | `5.85:1` | 5/6: `24.6 / 14.0 / 7.7 / 30.5` |
| `--md-chart-series-6` | `#9085E9` | `#4FBDC9` | `0.740 / 0.1005 / 205.2°` | `7.52:1` | Semua `>= 15` (full) & `>= 6` (semua 3 CVD) |
| `--md-chart-ok` | `#2BA86B` | `#4CC78A` | `0.745 / 0.1416 / 158.3°` | `7.83:1` | OK vs NG: `28.3 / 19.2 / 7.8 / 33.8` (juga aman buta warna merah-hijau!) |
| `--md-chart-ng` | `#FFB4AB` *(pink pastel!)* | `#E4685E` | `0.666 / 0.1565 / 26.8°` | `5.13:1` | Coral-red tegas, serasi dengan `--md-error` |
| `--md-chart-primary` | `#5B93D1` | `#7DB2EB` | `0.749 / 0.1008 / 251.1°` | `7.51:1` | Selaras dengan `--md-primary` |
| `--md-chart-warning` | `#D9A441` | `#E8B44C` | `0.799 / 0.1336 / 81.9°` | `8.80:1` | Selaras dengan `--md-warning` |
| `--md-chart-grid` | `rgba(76, 91, 112, 0.45)` *(navy)* | `rgba(131, 139, 151, 0.22)` | Netral Cool Graphite | Halus, tidak menyaingi seri data | Menggantikan grid navy |

### 3.7 Kedua Shell Style di Dark Mode (`classic` & `slate`)

- **Shell `classic` (Dark)**: Otomatis mewarisi Cool Graphite (`--md-surface #1B1E23` untuk sidebar/topbar, `--md-outline-variant #2D3138` untuk border, `--ui-primary-text` untuk active item) sehingga langsung serasi dengan area kerja dan memiliki logo tanpa kotak terang.
- **Shell `slate` (Dark)** (`:root[data-theme="dark"][data-shell="slate"]`): Dikalibrasi ke Cool Graphite yang persis sekeluarga dengan kanvas `#14171B` dan menghapus ubin putih `#DCE0E6`:

| Token Shell Slate Dark | Nilai Lama | Nilai Baru | Kontras Terverifikasi (`preferences.test.mjs`) |
| :--- | :--- | :--- | :--- |
| `--ui-shell-topbar-bg` / `-border` | `#111419` / `#252B34` | `#111418` / `#262B33` | `L=0.190, C=0.0094` (satu keluarga dengan kanvas `#14171B`) |
| `--ui-shell-topbar-fg` / `-fg-muted` | `#F0F3F7` / `#B4BCC8` | `#E8ECF2` / `#A6AFBE` | Primary `15.58:1` (`9-18:1`), Muted `8.35:1` (`>= 4.5:1`) |
| `--ui-shell-topbar-hover-bg` / `-control-bg` | `#1B2028` / `#181C24` | `#1B1F27` / `#181C22` | Muted on ctrl `>= 4.5:1` |
| `--ui-shell-topbar-control-border` | `#6E7887` | `#6C7585` | `>= 3.0:1` pada topbar & active pill (`#252A33`) |
| `--ui-shell-topbar-pill-active-bg` / `-fg` | `#252B35` / `#FFFFFF` | `#252A33` / `#FFFFFF` | `14.2:1` (`>= 4.5:1`) |
| `--ui-shell-topbar-avatar-bg` / `-fg` | `#222832` / `#F3F5F8` | `#232831` / `#ECF0F5` | `12.9:1` (`>= 4.5:1`) |
| `--ui-shell-sidebar-bg` / `-border` / `-divider` | `#161A20` / `#282E38` / `#303743` | `#16191F` / `#282D36` / `#313742` | `L=0.213, C=0.0127` (transisi halus ke surface `#1B1E23`) |
| `--ui-shell-sidebar-fg` / `-fg-muted` | `#EFF2F6` / `#B2BAC6` | `#E6EAF0` / `#A4ADBC` | Primary `14.58:1` (`9-18:1`), Muted `7.78:1` (`>= 4.5:1`) |
| `--ui-shell-sidebar-hover-bg` / `-active-bg` / `-active-fg` | `#1F242C` / `#252B35` / `#FFFFFF` | `#1F232B` / `#252A33` / `#F2F5F9` | Active `13.17:1` (`9-18:1`, bebas halation) |
| `--ui-shell-sidebar-control-bg` / `-border` | `#1C2129` / `#6D7685` | `#1C2027` / `#6B7484` | Border `>= 3.0:1` pada sidebar & ctrl |
| `--ui-shell-brand-tile-bg` | `#DCE0E6` *(glare!)* | `#1F242C` *(atau transparan dengan wordmark)* | Hilangkan kotak terang menyolok di sudut sidebar |
| `--ui-shell-role-*-bg` / `-fg` / `-border` | `#1B2028` / `#F0F3F7` / `#5B6472` | `#1B1F27` / `#E8ECF2` / `#5B6472` | Semua 3 role (`default`, `purchasing`, `qc`) lulus `>= 4.5:1` & `>= 3.0:1` |
| `--ui-shell-env-neutral` / `info` / `warning` | `#1D222B` / `#172332` / `#2A2114` | `#1D2129` / `#182534` / `#2B2214` | Semua 3 env tag lulus `>= 4.5:1` & `>= 3.0:1`; 5 accent lulus `>= 4.5:1` |

*(Blok `:root[data-shell="slate"]` untuk Light Mode tidak diubah satu pun agar Light Mode + Slate Shell tetap 100% identik.)*

### 3.8 Inventaris Token Tidak Terpakai vs Runtime-JS

Dari 17 token dark yang menunjukkan `0` referensi statis CSS/Blade pada audit:
- **5 token WAJIB DIPERTAHANKAN (dibaca dinamis lewat `getComputedStyle` di `resources/js/chart-theme.js` dan diuji di `chart-theme-a11y.test.mjs`)**: `--md-chart-grid`, `--md-chart-tooltip-shadow`, `--md-chart-primary`, `--md-chart-ok`, `--md-chart-ng`.
- **12 token benar-benar belum dipakai** (`--md-chart-primary-container`, `--md-secondary-rgb`, `--md-on-success-rgb`, `--md-on-warning-rgb`, `--md-on-info-rgb`, `--md-surface-container-low-rgb`, `--md-surface-container-rgb`, `--md-background-rgb`, `--md-on-surface-variant-rgb`, `--md-scrim`, `--ui-success-hover`, `--ui-error-hover`): diperbarui nilainya agar tetap sinkron bila dipakai di masa depan (terutama keluarga `*-rgb` dan `--md-scrim`), atau dibersihkan hanya untuk alias legacy mati (`--adasi-blue`, `--adasi-red`, `--bg-light`, `--md-chart-primary-container`) pada Fase 7 setelah memastikan 0 test merujuknya.

---

## 4. Audit 61 Tambalan `[data-theme="dark"]` (Hapus vs Pertahankan)

Klasifikasi penuh seluruh **61 blok selector `[data-theme="dark"]`** hasil audit across 5 file CSS:

### 4.1 Ringkasan Keputusan

| Keputusan | Jumlah | Keterangan |
| :--- | :---: | :--- |
| **Definisi Token Inti (Pertahankan & Pindah ke `tokens.css`)** | **6** | `:root[data-theme="dark"]`, 4 blok `[data-accent="*"]`, 1 blok `[data-shell="slate"]` (`auth.css:164-234` dihapus karena digantikan `@import "./tokens.css"`). |
| **HAPUS (Redundan / Dead Code / Patch-on-Patch)** | **37** | Digantikan langsung oleh token semantik (`--ui-primary-text`, `--ui-dialog-bg`, `--ui-menu-item-hover-bg`, `--ui-input-disabled-bg`) pada aturan basis. |
| **REFACTOR / SEDERHANAKAN (Tetap Ada Tapi Bersih)** | **9** | Aturan yang butuh perlakuan berbeda secara struktural di dark mode (shadow/mix/gradient/print/logo/tab trough). |
| **PERTAHANKAN APA ADANYA (Legitimate Dark-Only)** | **9** | Aturan dengan alasan domain/visual sah yang tidak bisa diwakilkan token tunggal. |

### 4.2 Rincian Lengkap Semua 61 Aturan

| # | Lokasi (`file:baris`) | Selector | Keputusan | Alasan / Pengganti |
| :---: | :--- | :--- | :--- | :--- |
| 1-2 | `adasi-select.css:540-548` | `.ui-custom-select__option:is(:hover,...)`, `.ui-custom-select__search-clear:hover` | **HAPUS** | Pindahkan basis rule ke `background-color: var(--ui-menu-item-hover-bg)`. |
| 3-7 | `app.css:293-390,409-426,444-461,479-496,514-531` | `:root[data-theme="dark"]` + 4 `[data-accent="*"]` | **PINDAH KE `tokens.css`** | Sumber token tunggal bersama untuk `app.css` dan `auth.css`. |
| 8-12 | `app.css:539-555` | `.tw:text-primary/success/error/warning` `!important` + `hover:text-error-container-foreground` `!important` | **HAPUS** | Utility Tailwind sudah mengikat `var(--md-*)` (dan `tw:text-primary` tetap terbaca karena `--md-primary === --ui-primary-text`). Menghapus ini sekaligus menghilangkan patch-on-patch baris 550. |
| 13-17 | `app.css:555-573` | 5 aturan `.sidebar-link.active`, `.sidebar-tree__trigger--l1.has-active-child`, dll. | **HAPUS** | Ubah aturan basis sidebar untuk memakai `var(--ui-primary-text)` (identik dengan `--md-primary` di Light Mode). |
| 18-20 | `app.css:573-584` | `.tw:bg-emerald-600.tw:text-white`, `.tw:bg-error.tw:text-white`, `.tw:bg-amber-500.tw:text-white` | **HAPUS** | Dead code: `0` pemakaian di seluruh repo (`check_overrides_usage.mjs`). |
| 21 | `app.css:1130-1172` | `:root[data-theme="dark"][data-shell="slate"]` | **PERTAHANKAN (UPDATE NILAI)** | Definisi token Cool Graphite untuk Slate Shell Dark (Tabel §3.7). |
| 22 | `app.css:2547-2551` | `.ui-splitter` | **HAPUS** | Arahkan basis `.ui-splitter` ke `var(--ui-primary-text)` dan `var(--ui-primary-text-rgb)`. |
| 23-28 | `app.css:3525-3549` | `.ui-filter-bar__tray-inner`, `.ui-filter-chip`, `__remove`, `__clear`, `__reset--active` (`!important`) | **HAPUS (5) / REFACTOR (1)** | Baris 3525-3544 adalah duplikat persis dari aturan basis. Baris 3544-3549 (`__reset--active`) dipindahkan ke token tanpa `!important`. |
| 29 | `app.css:3848-3852` | `.ui-audit-yn__input:checked + .ui-audit-yn__option--no` | **PERTAHANKAN** | Membedakan pilihan "No" pada audit checklist di dark mode dengan `surface-container-highest` + `--md-secondary`. |
| 30 | `app.css:4097-4102` | `.ui-action-bar--sticky` | **HAPUS** | Basis rule memakai `background-color: var(--ui-dialog-bg)`, `border-color: var(--md-outline)` (atau `--ui-surface-border`), dan `box-shadow: var(--ui-shadow-surface)` (yang otomatis `none` di dark). |
| 31 | `app.css:6395-6399` | `.ui-inline-loading__pill` | **HAPUS** | Basis rule memakai `var(--ui-dialog-bg)` (di light = `--md-surface`). |
| 32-39 | `app.css:6512-6631` | 8 aturan `.ui-smart-panel-*` | **REFACTOR (3) / HAPUS (5)** | Perbaiki bug U-06: kartu `.ui-smart-panel-node` dan `.ui-smart-panel-sla-card` memakai `var(--md-surface-container)` agar kontras di atas drawer `var(--ui-dialog-bg)` (`#2F3339`). Aturan `color-mix` untuk `is-current`, `--warning`, `--error` disederhanakan dan dipertahankan (3 rule). |
| 40 | `app.css:7368-7372` | `.adasi-loader-card` | **HAPUS** | Basis rule langsung pakai `background: var(--ui-dialog-bg)` dan `border-color: var(--md-outline)`. |
| 41 | `app.css:7436-7440` | `.adasi-loader-medallion` | **REFACTOR** | Ganti latar terang `rgba(var(--md-on-surface-rgb), 0.92)` menjadi medallion gelap terkendali `#1F242C` dengan border `var(--md-outline)` agar tidak menyilaukan saat loading. |
| 42 | `app.css:7546-7550` | `.ui-dt-loading-pill` | **HAPUS** | Basis rule langsung pakai `var(--ui-dialog-bg)`. |
| 43 | `app.css:8080-8086` | `.notification-item:hover`, `.notification-filter:hover`, dll. | **HAPUS** | Basis rule langsung pakai `var(--ui-menu-item-hover-bg)`. |
| 44-45 | `app.css:8086-8092` | `.notification-item[data-notification-unread="1"]` (+ `:hover`) | **PERTAHANKAN** | Tint `color-mix` 10%/16% spesifik dark untuk menandai notifikasi belum dibaca tanpa terlalu terang. |
| 46 | `app.css:8324-8332` | `.notification-skeleton .ui-skeleton` | **PERTAHANKAN** | Shimmer skeleton di dalam popover menu (`#282B31`) harus naik ke `high`/`highest`, bukan `container`/`high`. |
| 47 | `app.css:8950-8953` | `#customizationForm .ui-action-bar` (`box-shadow: none`) | **HAPUS** | Gunakan `box-shadow: var(--ui-shadow-surface)` pada basis (otomatis `none` di dark). |
| 48 | `app.css:9386-9393` | `@media print` `:root, :root[data-theme="dark"]` | **PERTAHANKAN** | Kontrak wajib agar print tidak mencetak latar zebra gelap (dikunci `text-contrast.test.mjs:215`). |
| 49, 51 | `app.css:11799-11803,12331-12334` | `.ui-ag-status-filter__*:hover`, `.ui-ag-operator-menu__option:hover` | **HAPUS** | Basis rule langsung pakai `var(--ui-menu-item-hover-bg)`. |
| 50 | `app.css:11992-11995` | `.ui-ag-calendar-panel` | **HAPUS** | Basis `--ui-calendar-panel-bg` di `:root` ubah ke `var(--ui-dialog-bg)` (di light = `--md-surface`, di dark = `#2F3339`). |
| 52, 58 | `app.css:14298-14301`, `flush/workbench.css:488-492` | `.ui-mmt-splitter`, `.ui-workbench360__splitter` | **HAPUS** | Basis rule langsung pakai `var(--ui-primary-text)`. |
| 53-57 | `auth.css:164-242` | `:root[data-theme="dark"]` + 4 `.tw:text-* !important` | **HAPUS (GANTI `@import`)** | Digantikan `@import "./tokens.css";` (1 sumber kebenaran dengan `app.css`). |
| 59 | `workspace-shell.css:199-207` | `.workspace-sessionbar` | **REFACTOR** | Perbaiki bug U-05: `--ui-sessionbar-bg: var(--ui-sessionbar-trough-bg)` (`#101215`), `--ui-session-inactive-bg: #16191D`, `--ui-session-active-bg: var(--md-surface)` (`#1B1E23`). |
| 60 | `workspace-shell.css:896-900` | `.workspace-sessionbar` (`--workspace-session-status-warning`) | **HAPUS** | Kini `--md-warning` (`#E8B44C`) identik dengan `--md-chart-warning`, tidak perlu override terpisah. |
| 61 | `workspace-shell.css:1124-1129` | `.workspace-session-menu` | **HAPUS** | Basis rule pakai `var(--ui-menu-item-hover-bg)` dan `var(--md-surface-container-high)`. |

**Hasil Bersih**: Dari **61** blok `[data-theme="dark"]`, turun menjadi sekitar **18** blok yang benar-benar bermakna (6 blok definisi token + 12 blok adaptasi dark spesifik).

---

## 5. Rencana Implementasi Bertahap (7 Fase Independen)

Setiap fase dirancang kecil, dapat di-review terpisah, memiliki langkah verifikasi eksplisit, dan dapat di-rollback secara terisolasi tanpa mematahkan fase lain.

### Fase 1: Fondasi Token Bersama (`tokens.css` & Tailwind Semantic Buttons)

- **Tujuan**: Menetapkan sumber kebenaran tunggal untuk token warna Light/Dark (Cool Graphite, tangga 9-tier, status harmonis, 5 accent dengan tombol solid decoupled) tanpa menyentuh komponen Blade dulu.
- **File yang Disentuh**:
  1. *(Baru)* `resources/css/tokens.css` (memuat `:root`, `:root[data-theme="dark"]`, 4 blok `[data-accent="*"]` light & dark, `[data-accent-swatch="*"]`; di `:root` Light Mode definisikan `--ui-button-primary-bg: var(--md-primary)`, `--ui-button-primary-hover: var(--ui-primary-hover)`, `--ui-button-primary-fg: var(--md-on-primary)`, `--ui-button-danger-bg: var(--md-error)`, `--ui-button-danger-hover: var(--ui-error-hover)`, `--ui-button-danger-fg: var(--md-on-error)`, `--ui-badge-danger-bg: var(--ui-button-danger-bg)`, `--ui-badge-danger-fg: var(--ui-button-danger-fg)`, `--ui-input-disabled-bg: var(--md-surface-container)`, `--ui-menu-item-hover-bg: var(--md-surface-container)`, `--ui-dialog-divider: var(--md-outline-variant)`, `--ui-tooltip-bg: var(--md-on-surface)`, `--ui-tooltip-fg: var(--md-surface)`, `--ui-tooltip-border: transparent` sehingga Light Mode 0 perubahan visual).
  2. `resources/css/app.css` (ganti blok token warna dengan `@import "./tokens.css";` tepat setelah `@import "tailwindcss/theme.css" prefix(tw);`, tetap pertahankan aturan `.ui-button.tw\:bg-primary:hover` untuk kompatibilitas `preferences.test.mjs:480` serta `@import "tailwindcss/utilities.css" prefix(tw) source(none);` di baris terakhir).
  3. `tailwind.config.js` (tambahkan warna semantik `button-primary` -> `--ui-button-primary-bg/fg/hover`, `button-danger` -> `--ui-button-danger-bg/fg/hover`, `badge-danger` -> `--ui-badge-danger-bg/fg`; **jangan ubah** `primary` dan `error`).
  4. `tests/js/preferences.test.mjs`, `tests/js/text-contrast.test.mjs`, `tests/js/chart-theme-a11y.test.mjs` (tambahkan helper kecil `readCssWithImports()` agar pembacaan CSS mentah mendukung `@import "./tokens.css";`, serta perbarui hex ter-lock sesuai Bagian 6).
- **Risiko & Mitigasi**:
  - *Risiko*: Urutan `@import` CSS memengaruhi cascade Tailwind 4 atau melanggar `tailwind-build.test.mjs:96`.
  - *Mitigasi*: Letakkan `@import "./tokens.css";` di baris paling atas (setelah `theme.css`), biarkan `utilities.css` tetap terakhir, dan jalankan `tests/js/tailwind-build.test.mjs` langsung setelah perubahan.
- **Rollback**: Revert commit Fase 1; seluruh CSS kembali ke `app.css` monoltih tanpa dampak ke JS/Blade.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/tailwind-build.test.mjs tests/js/preferences.test.mjs tests/js/text-contrast.test.mjs tests/js/chart-theme-a11y.test.mjs tests/js/flush-surface-css.test.mjs
  ```

### Fase 2: Shell, Navigasi, Logo & Workspace Session Bar

- **Tujuan**: Menyatukan visual shell `classic` dan `slate` dalam Cool Graphite, memperbaiki tab Workspace Session Bar yang terbalik (U-05), memperbaiki badge counter merah `.topbar-counter`/`.chat-badge` agar tidak pink pastel (T-02), dan menghilangkan ubin putih `#DCE0E6` pada logo (T-05, N-06).
- **File yang Disentuh**:
  1. `resources/css/app.css` (update blok `:root[data-theme="dark"][data-shell="slate"]` baris 1130-1172; ubah `.topbar-counter` baris 2747 & `.chat-badge` memakai `--ui-badge-danger-bg`/`--ui-badge-danger-fg`; ubah basis sidebar active & splitter ke `--ui-primary-text`; perbaiki `.adasi-loader-medallion` baris 7436; perbaiki `.lang-pill-btn` shadow baris 8500).
  2. `resources/css/workspace-shell.css` (update baris 199-207 agar trough `#101215` < tab inaktif `#16191D` < tab aktif `--md-surface #1B1E23`; arahkan menu hover ke `--ui-menu-item-hover-bg`; hapus override redundant baris 896-900).
  3. `resources/views/partials/sidebar.blade.php` & `resources/views/partials/_sidebar_node.blade.php` (pastikan badge unread chat memakai `tw:bg-badge-danger tw:text-badge-danger-foreground`; adaptasi tampilan logo dark agar tidak butuh tile terang `#DCE0E6`).
  4. `resources/views/partials/navbar.blade.php` (pastikan counter badge memakai token badge-danger baru).
- **Risiko & Mitigasi**:
  - *Risiko*: Regresi kontras pada salah satu dari 2 shell x 5 accent (10 kombinasi) atau Light + Slate.
  - *Mitigasi*: Jangan menyentuh blok `:root[data-shell="slate"]` Light; verifikasi dengan `preferences.test.mjs` (yang menguji semua 5 accent + 3 role + 3 env tag pada Light+Slate dan Dark+Slate).
- **Rollback**: Revert commit Fase 2; token Fase 1 tetap valid.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/preferences.test.mjs tests/js/workspace-shell.test.mjs tests/js/text-contrast.test.mjs
  ```
  Cek visual Light & Dark pada `classic` dan `slate` (sidebar, topbar, tab aktif vs inaktif, logo, badge notif/chat).

### Fase 3: Tabel, AG Grid, Scrollbar & QBE

- **Tujuan**: Memperbaiki kontras hierarki tabel (`surface #1B1E23` -> `stripe #1F2329` -> `thead #23262B`), menghilangkan scrollbar terang dan pembajakan `color-scheme: light dark` pada AG Grid (N-03), dan merapikan wireframe filter bar QBE.
- **File yang Disentuh**:
  1. `resources/css/app.css` (hapus 3 baris `color-scheme: light dark;` pada baris 10900, 10910, 10920 agar `:root[data-theme="dark"] { color-scheme: dark; }` berkuasa penuh; tambahkan styling scrollbar dark berbasis token `scrollbar-color` + `::-webkit-scrollbar` pada `:root[data-theme="dark"]`, `.ag-body-horizontal-scroll-viewport`, `.ag-body-vertical-scroll-viewport`, `.workspace-frame`, dan container scroll; hapus dark hover AG Grid redundant baris 11799, 12331 setelah basis pakai `--ui-menu-item-hover-bg`).
  2. `resources/js/grid/adasi-ag-theme.js` (verifikasi `headerBackgroundColor: 'var(--ui-table-header-bg)'` otomatis turun ke `#23262B`, `oddRowBackgroundColor: 'var(--ui-table-row-stripe-bg)'` ke `#1F2329`, `rowHoverColor: 'var(--ui-table-row-hover-bg)'` ke `#1E2735`, dan `browserColorScheme: mode` sinkron penuh; tidak perlu ubah kontrak API).
  3. `resources/css/flush/workbench.css` (ubah `.ui-infor-form__cmd-btn--primary` baris 452 ke `--ui-button-primary-bg/fg`, `.ui-infor-form__tab-errors` baris 506 ke `--ui-badge-danger-bg/fg`, dan `.ui-workbench360__splitter` baris 488 ke basis `--ui-primary-text` sesuai aturan `flush-surface-css.test.mjs`: dalam `@media screen`, prefix `html[data-surface="flush"]`, nol raw hex, nol `!important`).
  4. `resources/css/flush/comparison.css` (audit cepat bahwa KPI tile, splitter, dan matrix highlight bekerja mulus dengan token baru).
- **Risiko & Mitigasi**:
  - *Risiko*: `flush-surface-css.test.mjs` gagal bila ada selector tanpa prefix `html[data-surface="flush"]` atau ada `!important`.
  - *Mitigasi*: Semua edit di `resources/css/flush/*` mengikuti header aturan file dan langsung diuji `flush-surface-css.test.mjs`.
- **Rollback**: Revert commit Fase 3.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/adasi-ag-theme.test.mjs tests/js/flush-surface-css.test.mjs tests/js/text-contrast.test.mjs tests/js/table-invariants-static.test.mjs tests/js/comparison-flush.test.mjs
  ```
  Cek visual AG Grid PO (`index`), baris terpilih, hover, dropdown di atas `thead`, horizontal scrollbar, dan Price Comparison (Inter-Supplier & Historical).

### Fase 4: Form, Tombol Solid, Overlay, Smart Panel & Tooltip

- **Tujuan**: Mengaktifkan tombol solid korporat (`#2A6BB5` & `#C4382F` + `#FFFFFF`) di seluruh portal (T-02), memperbaiki input `readonly`/`disabled` agar tenggelam (U-02), menambah `:-webkit-autofill` (N-04), menghilangkan glare putih tooltip (U-03), memperbaiki hierarki `AdasiAlert` (U-04), memisahkan kartu Smart Panel dari drawer (U-06), dan mengganti shadow light hardcoded (N-05).
- **File yang Disentuh**:
  1. `resources/views/components/ui/button.blade.php` & `resources/views/components/ui/icon-button.blade.php` (arahkan variant `'primary'` ke `tw:bg-button-primary tw:text-button-primary-foreground tw:hover:bg-button-primary-hover`, dan `'danger'` di `button.blade.php` ke `tw:bg-button-danger tw:text-button-danger-foreground tw:hover:bg-button-danger-hover`).
  2. `resources/css/app.css` (ubah input `:read-only`/`:disabled` baris 768-773 ke `var(--ui-input-disabled-bg)`; tambahkan aturan `:-webkit-autofill` berbasis `var(--ui-input-bg)` & `var(--ui-input-fg)`; ubah `.ui-smart-panel-node` & `.ui-smart-panel-sla-card` ke `var(--md-surface-container)` agar terpisah dari drawer `var(--ui-dialog-bg)`; ganti shadow hardcoded `.ui-number-preview-badge` baris 7045-7094 dengan `var(--ui-shadow-2)`).
  3. `resources/css/adasi-select.css` (ubah disabled state baris 154 ke `var(--ui-input-disabled-bg)`; ubah option hover ke `var(--ui-menu-item-hover-bg)` dan hapus dark override baris 540-548).
  4. `resources/css/tooltip.css` (ubah `.ui-tooltip[popover]` baris 18-19 memakai `background: var(--ui-tooltip-bg); color: var(--ui-tooltip-fg); border: 1px solid var(--ui-tooltip-border);`).
  5. `public/assets/css/adasi-alert.css` (perbaiki hierarki permukaan: header & footer serasi dengan `--ui-dialog-bg` atau subtly tinted `--md-surface-container-highest`/`--md-surface-container`, divider pakai `var(--ui-dialog-divider)`, tombol Cancel pakai `var(--md-secondary-container)`/`var(--md-on-secondary-container)` + `var(--md-outline)` bukan `--md-surface`, tombol Primary/Danger pakai `--ui-button-primary-bg/hover/fg` & `--ui-button-danger-bg/hover/fg`, hapus `filter: brightness(0.95)`, hapus raw fallback light).
  6. `resources/views/components/ui/dialog.blade.php` & `resources/views/components/ui/drawer.blade.php` (ganti divider internal `tw:border-outline-variant` pada header/footer modal/drawer dengan border token `--ui-dialog-divider` atau kelas `.ui-dialog-divider` agar garis pemisah tetap terlihat `1.42:1` pada `#2F3339` tanpa mengubah Light Mode!).
- **Risiko & Mitigasi**:
  - *Risiko*: `button-governance.test.mjs` dan `preferences.test.mjs:438` memeriksa string kelas tertentu pada `button.blade.php` dan `tooltip.css`.
  - *Mitigasi*: `button-governance.test.mjs` hanya mengunci `outline`, `outline-primary`, `danger-outline` (bukan `primary`/`danger`), sehingga aman; update assertion `tooltip.css` di `preferences.test.mjs:438` didokumentasikan di Bagian 6.
- **Rollback**: Revert commit Fase 4.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/button-governance.test.mjs tests/js/adasi-alert.test.mjs tests/js/adasi-tooltip.test.mjs tests/js/adasi-select.test.mjs tests/js/adasi-dropdown.test.mjs tests/js/preferences.test.mjs tests/js/text-contrast.test.mjs
  ```
  Cek visual PR form (`readonly` vs editable + validasi error), tombol Primary/Danger/Outline, `AdasiAlert` confirmDanger & prompt, Smart Panel drawer, Notification Popover, dan hover Tooltip di toolbar.

### Fase 5: Chart & Visualisasi Data

- **Tujuan**: Menerapkan palet chart baru yang ramah buta warna dan sekeluarga dengan tema gelap (`OK #4CC78A` vs `NG #E4685E`, 6 seri terkalibrasi, grid netral Cool Graphite), serta memperbaiki border tooltip chart agar terlihat pada permukaan dialog/menu.
- **File yang Disentuh**:
  1. `resources/css/tokens.css` (token `--md-chart-*` sudah dipasang pada Fase 1; Fase 5 memverifikasi konsumsi runtime-nya).
  2. `resources/js/chart-theme.js` (perbaiki `tooltip.borderColor` agar memakai `--md-outline` alih-alih `--md-outline-variant` yang tenggelam `1.03:1` di atas tooltip background; pastikan fallback hex dark selaras dengan Cool Graphite baru; pastikan `refreshChartTheme` merender ulang grid, border, dan point ring `#1B1E23` saat user toggle tema live tanpa reload).
- **Risiko & Mitigasi**:
  - *Risiko*: Pelonggaran standar CVD atau kegagalan mode `forced-colors`.
  - *Mitigasi*: Ambang `chart-theme-a11y.test.mjs` (`>= 3:1`, `ΔE >= 15`, CVD `>= 6`, `forced-colors`, `prefers-reduced-motion`) tidak boleh dilonggarkan sama sekali; justru tambahkan assertion CVD untuk pasangan `OK`/`NG`!
- **Rollback**: Revert commit Fase 5.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/chart-theme-a11y.test.mjs tests/js/chart-dialog.test.mjs tests/js/chart-presets.test.mjs tests/js/preferences.test.mjs
  ```
  Cek visual live pada Finance Workbench 360 (2 donut chart), Purchasing Dashboard, QC Dashboard, dan Historical Price Comparison Chart (termasuk toggle Light <-> Dark live).

### Fase 6: Halaman Auth, Error & Penghilangan Kilatan Putih (Anti-White-Flash)

- **Tujuan**: Menghilangkan 100% kilatan putih saat memuat halaman, login, dan membuka tab Workspace Shell (N-01, N-02); menyatukan `auth.css` ke `tokens.css` sehingga accent & dark mode konsisten sejak login (Hipotesis E); serta menyamakan border input & CTA tombol solid pada halaman auth & error (U-07).
- **File yang Disentuh**:
  1. `resources/css/auth.css` (ganti blok duplikat `:root` & `:root[data-theme="dark"]` dengan `@import "./tokens.css";`, pertahankan hanya token khusus auth seperti `--auth-media-on-dark: #FFFFFF;` dan layout auth; tambahkan aturan `:-webkit-autofill`; ganti shadow hardcoded baris 752 dengan `var(--ui-shadow-1)`; hapus 4 aturan `.tw:text-* !important` baris 234-242).
  2. `resources/css/auth-splash.css` (ubah `--splash-bg: var(--ui-workspace-bg, #FFFFFF);`, dan tambahkan aturan `:root[data-theme="dark"] .auth-splash { --splash-bg: var(--ui-workspace-bg, #14171B); }`; tambahkan swap visibility antara media light `logo-adasi.webp`/`.gif` dan media dark transparan `logo-adasi-wordmark.png`).
  3. `resources/views/components/ui/auth-splash.blade.php` & `resources/js/auth-splash.js` (render varian logo dark transparan `logo-adasi-wordmark.png` saat `html[data-theme="dark"]` tanpa memutus kontrak `data-auth-splash-media`, `prefers-reduced-motion`, dan timeout pada `auth-splash.test.mjs`).
  4. `resources/views/layouts/app.blade.php`, `resources/views/layouts/auth.blade.php`, dan `resources/views/layouts/guest.blade.php` (pindahkan script inisialisasi tema `data-theme`/`data-accent`/`data-shell` **sebelum** `@include('partials.auth-splash-bootstrap')`; sinkronkan `<meta name="color-scheme">` secara dinamis ke `'dark'`/`'light'` di `<head>`; sisipkan `<style>` kritis inline minimal `html[data-theme="dark"], html[data-theme="dark"] body { background-color: #14171B; color-scheme: dark; }` dengan `nonce` CSP yang sudah dipakai layout agar 0 frame putih sebelum CSS Vite masuk).
  5. `resources/js/workspace-shell.js` (pada pembuat iframe sekitar baris 3604 & 3869, pastikan atribut/style background iframe mewarisi kanvas gelap saat `documentElement.dataset.theme === 'dark'` dan sinkron saat tema diganti live).
  6. `resources/views/auth/*.blade.php` (login, confirm-password, two-factor-challenge, supplier-register, dll.) dan `resources/views/errors/*.blade.php` (ganti `tw:border-outline` pada input menjadi `tw:border-outline-strong`, dan tombol submit utama dari `tw:bg-primary tw:text-primary-foreground` menjadi `tw:bg-button-primary tw:text-button-primary-foreground tw:hover:bg-button-primary-hover`).
- **Risiko & Mitigasi**:
  - *Risiko*: Inline `<style>` terblokir CSP bila lupa `nonce`, atau `auth-splash.test.mjs` gagal jika struktur DOM `data-auth-splash-media` berubah.
  - *Mitigasi*: Gunakan atribut CSP nonce persis seperti `<style data-auth-splash-styles nonce="...">` yang sudah ada di layout; jalankan seluruh `tests/js/auth-splash.test.mjs` + `tests/Support/auth-splash-browser-check.mjs` (jika tersedia).
- **Rollback**: Revert commit Fase 6.
- **Verifikasi**:
  ```powershell
  npm run build
  node --test tests/js/auth-splash.test.mjs tests/js/auth-alert-bridge.test.mjs tests/js/preferences.test.mjs tests/js/text-contrast.test.mjs tests/js/tailwind-build.test.mjs
  ```
  Cek visual dengan OS Light + ADASI Dark: buka `/login` (hard reload), submit login menuju dashboard (amati transisi splash tanpa kilatan putih), buka tab baru di Workspace Shell, dan buka halaman 404.

### Fase 7: Pembersihan Tambalan Redundan & Sinkronisasi `DESIGN.md`

- **Tujuan**: Menghapus sisa tambalan `[data-theme="dark"]` yang sudah redundan sesuai Bagian 4 (menurunkan dari 61 blok ke ~18 blok bersih), menghapus 3 dead legacy override & alias mati, memperbarui dokumentasi `DESIGN.md`, serta menjalankan verifikasi regresi penuh Light & Dark.
- **File yang Disentuh**:
  1. `resources/css/app.css` (hapus seluruh blok bertanda **HAPUS** pada Bagian 4: baris 539-584, 2547-2551, 3525-3549, 4097-4102, 6395-6399, 7368-7372, 7546-7550, 8080-8086, 8950-8953, 11799-11803, 11992-11995, 12331-12334, 14298-14301; pastikan basis aturan memakai token semantik penggantinya).
  2. `resources/css/flush/workbench.css` (hapus baris 488-492 setelah basis splitter memakai `--ui-primary-text`).
  3. `DESIGN.md` (sinkronisasi §3.3, §3.4, §7, dan §9 sesuai rincian Bagian 6.2).
  4. `tests/js/text-contrast.test.mjs` (tambahkan regression guard agar `!important` pada `.tw:text-*` tidak pernah muncul kembali, dan pastikan seluruh tombol solid baru + `--ui-input-disabled-bg` terverifikasi otomatis).
- **Risiko & Mitigasi**:
  - *Risiko*: Menghapus override tanpa memindahkan basisnya membuat satu komponen kehilangan warna dark.
  - *Mitigasi*: Hapus per kelompok kecil sambil langsung menjalankan full JS test suite + inspeksi ulang screenshot Light & Dark berdampingan.
- **Rollback**: Revert commit Fase 7 (seluruh fungsionalitas Fase 1-6 tetap utuh).
- **Verifikasi Akhir Menyeluruh**:
  ```powershell
  npm run build
  node --test tests/js/preferences.test.mjs tests/js/text-contrast.test.mjs tests/js/chart-theme-a11y.test.mjs tests/js/flush-surface-css.test.mjs tests/js/tailwind-build.test.mjs tests/js/button-governance.test.mjs tests/js/adasi-ag-theme.test.mjs tests/js/adasi-alert.test.mjs tests/js/auth-splash.test.mjs
  ```
  Ditambah smoke check browser Light vs Dark (memastikan Light = 0 perubahan visual, Dark = seluruh kriteria selesai terpenuhi).

---

## 6. Perubahan Test Suite & Dokumentasi `DESIGN.md`

### 6.1 Rincian Perubahan pada `tests/js/*.test.mjs`

Semua ambang aksesibilitas (WCAG AA `4.5:1`, batas kontrol `3.0:1`, halation `< 18:1`, chart `3.0:1`, OKLab `ΔE >= 15`, Machado CVD `>= 6`, `B > G > R` table hover) **dipertahankan penuh atau diperketat, tidak pernah dilonggarkan**. Yang diperbarui hanyalah nilai hex lama yang ter-hardcode dan assertion atas patch lama yang dihapus:

| File Test | Baris Saat Ini | Apa yang Terkunci Sekarang | Perubahan yang Direncanakan |
| :--- | :--- | :--- | :--- |
| `tests/js/preferences.test.mjs` | `350-445, 480-490, 505-535, 680-797` | (1) Membaca `app.css` mentah tanpa resolve `@import`; (2) mengunci hex dark lama `#8FB9EA`, `#0B192C`, `#1B3654`, `#D9E9FF`, dan hover `#A6C8F0`, `#C1CDDF`, `#C7D2FE`, `#99F6E4`, `#DDD6FE`; (3) baris `438` mengunci `.ui-tooltip[popover]` memakai `var(--md-on-surface)`; (4) baris `405-420` menguji tangga 6-tier & stripe. | (1) Tambah helper `readCssWithImports()` untuk `tokens.css`; (2) update hex ter-lock ke nilai Cool Graphite baru (`#7DB2EB`, `#0B192B`, `#1C2F45`, `#D6E8FC`, hover `#96C3F2`, `#C2CAD7`, `#BAC5FD`, `#83DDD0`, `#D1BDFC`); (3) update assertion `tooltip.css` agar mengunci `var(--ui-tooltip-bg)` & `var(--ui-tooltip-fg)` + kontras `>= 4.5:1` di Light & Dark; (4) tambah assertion bahwa `--ui-button-primary-bg` & `-hover` untuk semua 5 accent lulus `>= 4.5:1` dengan `#FFFFFF` dan `>= 3.0:1` terhadap `--md-surface`; (5) seluruh assertion Slate Shell Dark (`720-797`) tetap utuh dan lulus otomatis. |
| `tests/js/text-contrast.test.mjs` | `11-15, 143, 280-335` | (1) Membaca `app.css` & `auth.css` mentah; (2) baris `143` mengunci patch `!important` `:root[data-theme="dark"] :is(.ui-button,.ui-icon-button).tw:hover:text-error-container-foreground:hover`; (3) baris `328-334` mengecek kesamaan `--md-background` / `--ui-workspace-bg` antara `auth.css` dan `app.css`. | (1) Gunakan helper `readCssWithImports()` sehingga `app.css` dan `auth.css` sama-sama terverifikasi mewarisi `tokens.css`; (2) ganti assertion baris `143` menjadi `assert.doesNotMatch` terhadap `:root[data-theme="dark"] .tw\:text-(?:primary|error|success|warning)\s*\{[^}]*!important` (mencegah tambalan `!important` kembali); (3) tambah pengujian kontras untuk `--ui-button-primary-bg/hover/fg`, `--ui-button-danger-bg/hover/fg`, `--ui-dialog-divider` pada `--ui-dialog-bg` (`>= 1.30:1`), `--ui-tooltip-fg` pada `--ui-tooltip-bg` (`>= 4.5:1`), dan invarian `luminance(--ui-input-disabled-bg) < luminance(--md-surface)` di Dark Mode; (4) tambah assertion OKLCH chroma `C <= 0.015` untuk seluruh 6 tier permukaan dark agar warna navy tidak pernah kembali! |
| `tests/js/chart-theme-a11y.test.mjs` | `9-13, 38-55` | (1) Membaca `app.css` mentah; (2) mengecek 6 seri `>= 3:1`, `ΔE >= 15`, CVD `>= 6`, dan `OK`/`NG` `>= 3:1`. | (1) Gunakan `readCssWithImports()`; (2) **perketat** test dengan menambahkan assertion Machado CVD (`protan`, `deutan`, `tritan >= 6`) dan `full ΔE >= 15` untuk pasangan `--md-chart-ok` vs `--md-chart-ng`! |
| `tests/js/flush-surface-css.test.mjs` | Seluruh file | Mengecek `@media screen`, prefix `html[data-surface="flush"]`, nol raw hex, nol `!important`, QR `#FFFFFF` tetap ada. | **Tidak perlu ubah aturan**; dijalankan apa adanya sebagai pagar pengaman pada Fase 1, 3, dan 7. |
| `tests/js/tailwind-build.test.mjs` | `62, 96` | Mengunci `tw:bg-primary -> var(--md-primary)` dan `utilities.css` di akhir `app.css`. | **Tidak perlu dilonggarkan**; tambah cek bahwa `tw:bg-button-primary` -> `var(--ui-button-primary-bg)` dan `tw:bg-button-danger` -> `var(--ui-button-danger-bg)` terkompilasi di real Vite build. |
| `tests/js/adasi-ag-theme.test.mjs`, `adasi-alert.test.mjs`, `auth-splash.test.mjs`, `button-governance.test.mjs` | Seluruh file | Kontrak runtime & governance. | Dijalankan penuh; pada `auth-splash.test.mjs` tambah 1 test case bahwa mode dark memilih asset transparan `logo-adasi-wordmark.png` tanpa memutus timer/inert/reduced-motion. |

### 6.2 Perubahan Dokumentasi pada `DESIGN.md`

| Bagian `DESIGN.md` | Pembaruan yang Diperlukan |
| :--- | :--- |
| **§3.3 Color System & Dark Mode** | Ganti tabel hex Dark Mode lama (navy) dengan tabel Cool Graphite baru (`#14171B` -> `#373B42`), dokumentasikan aturan batas chroma `C <= 0.014` untuk permukaan netral, dan jelaskan pemisahan peran **Foreground Accent** (`--md-primary`, `--md-error`) vs **Solid Fill** (`--ui-button-primary-bg`, `--ui-button-danger-bg`, `--ui-badge-danger-bg`). |
| **§3.4 Accents & Shell Styles** | Perbarui palet dark 5 accent (`brand`, `slate`, `indigo`, `teal`, `violet`) termasuk warna solid button masing-masing, serta dokumentasikan penyatuan `slate` dark ke Cool Graphite tanpa ubin logo terang `#DCE0E6`. |
| **§7 Surfaces, Overlays, Forms & Data Viz** | Dokumentasikan tangga elevasi 9 tingkat (termasuk pemisahan `--ui-table-header-bg` `#23262B` < `--ui-menu-bg` `#282B31` < `--ui-dialog-bg` `#2F3339` < `--ui-tooltip-bg` `#373B42`), perilaku input `readonly`/`disabled` recessed (`--ui-input-disabled-bg`), `--ui-dialog-divider`, `--ui-menu-item-hover-bg`, kontrak anti-white-flash (splash dark & iframe), serta palet chart CVD-safe baru. |
| **§9 Accessibility & Contrast Invariants** | Catat pagar matematis baru: batas anti-halation `< 18:1`, batas `Y ∈ [0.140, 0.182]` untuk tombol solid putih di dark mode, keseragaman keluarga container status (`L ~ 0.30-0.32, C ~ 0.045-0.063`), dan separasi Machado CVD pada pasangan chart `OK`/`NG`. |

---

## 7. Hal yang Belum Pasti, Belum Diverifikasi Visual, & Delivery Gate

### 7.1 Status Verifikasi Jujur (Terverifikasi vs Belum Diverifikasi)

| Aspek | Status | Catatan |
| :--- | :--- | :--- |
| Token CSS, selector dark/slate, Blade, JS, dan test suite | **TERVERIFIKASI (KODE)** | Diinspeksi langsung dari repositori; 0 asumsi tanpa bukti baris kode. |
| Matematika OKLCH, kontras WCAG 2.1, dan Machado CVD untuk seluruh palet baru | **TERVERIFIKASI (MATEMATIS)** | 0 kegagalan pada `verify_proposed_palette.mjs` untuk 9 tier permukaan, 5 accent, 4 status, 2 shell, dan 6 seri chart + OK/NG. |
| Tampilan live Light vs Dark pada 36 skenario (login, 8 role dashboard, AG Grid, dropdown, detail, PR form, comparison, chat, customization, Smart Panel, AdasiAlert, 404) | **TERVERIFIKASI (VISUAL LIVE)** | Tersimpan di folder scratch sesi (`01` s/d `24b` + 3 file telemetri). |
| Visual runtime hover `AdasiTooltip` | **TERVERIFIKASI DI KODE & SIMULASI; VISUAL RUNTIME HOVER BELUM DIVERIFIKASI** | Sumber masalah diverifikasi di `tooltip.css:18-19` dan simulasi visual di `11d-tooltip-white-glare-dark.png`; hover popover runtime di headless Chrome mengembalikan `null`, perlu dicek manual di browser nyata saat Fase 4. |
| Visual browser credential `:-webkit-autofill` | **TERVERIFIKASI DI KODE (`0` RULE); VISUAL RUNTIME BELUM DIVERIFIKASI** | Memerlukan pengujian browser Chrome interaktif dengan saved credentials pada Fase 4 & 6. |
| Frame animasi tepat saat transisi `auth-splash` pasca-submit login | **TERVERIFIKASI DI KODE; TANGKAPAN FRAME LIVE BELUM DIVERIFIKASI** | Redirect headless terlalu cepat untuk sleep statis; wajib dicek dengan throttling/rekaman frame saat Fase 6. |
| Nilai hex mentah Infor Design System (IDS) | **TIDAK TERVERIFIKASI PUBLIK** | Portal `design.infor.com` berada di balik login; benchmark angka diambil penuh dari 4 sumber publik resmi (Carbon, Fluent 2, Atlassian, Primer). |
| Mode legacy Card Layout (`UI_FLUSH_LAYOUT_ENABLED=false`) & Windows High Contrast (`forced-colors: active`) | **BELUM DIVERIFIKASI VISUAL** | Perlu 1 pass smoke test visual pada Fase 7 agar pengguna non-flush dan pengguna `forced-colors` tidak mengalami regresi. |
| Kontras aktual `logo-adasi.png` / `logo-adasi-sm.png` pada latar `#1F242C` vs `#1B1E23` | **PERLU CEK VISUAL FASE 2** | Karena PNG memiliki garis luar hitam 1px di sekeliling cincin abu dan bintang merah, Fase 2 harus menguji langsung apakah latar `#1F242C` + outline halus sudah cukup tajam atau lebih rapi memakai `logo-adasi-wordmark.png` pada sidebar expanded. |

### 7.2 Delivery Gate (`antislop` + Laravel Cognitive Framework)

| Gate | Status Sesi Ini | Keterangan |
| :--- | :---: | :--- |
| Evidence-First Audit (semua temuan berdasar `file:baris` / angka / screenshot) | **PASS** | 6 hipotesis dibuktikan/dibantah secara objektif; 92 token & 61 selector terinventarisasi penuh. |
| Mathematical Contrast, OKLCH Chroma & CVD Verification | **PASS** | 0 kegagalan di seluruh matriks `verify_proposed_palette.mjs`. |
| Light Mode Zero-Regression & No-Slop Constraints | **PASS** | 0 gradient dekoratif, 0 glassmorphism, 0 glow, 0 package baru, Light Mode tidak disentuh. |
| Prose & Formatting Hygiene (tanpa em dash, tautan jelas, jujur soal celah) | **PASS** | Seluruh ketidakpastian ditandai eksplisit di Bagian 7.1. |
| Build (`npm run build`), Test Suite (`node --test`), & Post-Edit Visual Click-Through | **DEFERRED (FASE IMPLEMENTASI)** | Sesi ini hanya analisis dan plan; eksekusi build, test, dan tangkapan layar pasca-perubahan akan dilakukan per fase setelah user menyetujui rencana ini. |

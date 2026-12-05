# Audit Penerapan Modern Web Guidance — ADASI Portal Supplier

**Tanggal:** 2 Desember 2026
**Cakupan:** frontend portal (Blade, CSS, JavaScript klien) serta header HTTP yang memengaruhi perilaku browser.
**Jenis:** audit saja. Tidak ada kode, konfigurasi, atau database yang diubah.
**Rujukan standar:** korpus `modern-web-guidance` (skill version `2026_11_10-47b4c80e`, 213 panduan) dan WCAG 2.2 AA. Status dukungan browser yang dikutip berasal dari data Baseline di panduan tersebut.
**Dokumen terkait:** [rencana audit sebelumnya](../plans/modern-web-guidance-audit-plan.md) (commit `dd5858c7`, 24 November 2026) dan [PERF-07](PERF-07-FRONTEND-CORE-WEB-VITALS.md). Laporan ini mengaudit kondisi working tree saat ini, termasuk status rencana tersebut (§4).

Label keyakinan:

- **[Terverifikasi]**: dilihat langsung di kode, konfigurasi, build, header HTTP, atau hasil alat.
- **[Inferensi]**: disimpulkan kuat dari bukti terverifikasi, tetapi perilaku runtime-nya belum diamati.
- **[Belum diverifikasi]**: perlu uji browser, perangkat, atau pembaca layar.

---

## 1. Ringkasan

Secara umum frontend portal ini **sudah jauh di atas rata-rata** dalam penerapan platform web modern. Sebagian besar hasil itu datang dari tiga gelombang rencana audit 24 November yang sudah dikerjakan. Pemindaian deterministik `legacy-scan` atas 444 berkas di `resources/` hanya menemukan **4 pola lama**, dan 3 berkas di `public/assets/js` bersih. Hampir semua primitif interaktif sudah berbasis platform: `<dialog>` + `showModal()` + `closedby` dengan fallback, Popover API, CSS Anchor Positioning dengan deteksi fitur, `:user-invalid` yang disinkronkan ke `aria-invalid`, `scheduler.yield()`, `setHTML()` dengan fallback, validasi origin yang menolak `"null"`, `fetch` berprioritas rendah, SRI pada semua aset CDN, `color-scheme`, `forced-colors`, dan `prefers-reduced-motion`. Lighthouse pada halaman login: Accessibility 100, Best Practices 100.

Kekurangan yang tersisa terkumpul di enam area:

1. **Penjaga regresi sedang merah:** `tests/js/modern-web-guidance-guardrails.test.mjs` gagal 2 dari 13 tes, akibat berkas view baru yang belum di-commit. Ada juga dua temuan `legacy-scan` baru yang masuk setelah audit sebelumnya (F-14).
2. **Aksesibilitas navigasi:** judul tab browser selalu `ADASI Supplier Portal` (sejak 20 November 2026), dan drawer sidebar mobile tidak membuat latar belakang `inert`.
3. **Pengerasan CSP:** masih ada `'unsafe-eval'`, `script-src-attr 'unsafe-inline'`, dan `style-src 'unsafe-inline'`, Trusted Types belum dipakai, dan masih ada host font yang sudah tidak digunakan.
4. **Biaya per dokumen:** stylesheet CDN pihak ketiga memblokir render, ±70 KB skrip inline ada di layout utama, script sinkron, dan `app.css` 417 KB. Biaya ini dikalikan dengan setiap iframe tab workspace.
5. **Sistem overlay ganda:** `x-ui.dialog`, smart panel, chat drawer, dan lightbox masih memakai overlay kustom dengan `role="dialog"`. Ini keputusan sadar (Q2) di rencana sebelumnya; laporan ini menyarankan meninjaunya ulang.
6. **Detail konten dan formulir:** sekitar 140 atribut `title=` dipakai sebagai tooltip, sekitar 156 tabel tidak punya nama aksesibel, font input 14 px di mobile, dan belum ada kebijakan dukungan browser yang tertulis.

| Area | Status | Temuan utama |
|---|---|---|
| HTML semantik & landmark | Baik | `<search>` belum dipakai (F-12), heading dialog tidak konsisten (F-18) |
| Aksesibilitas (WCAG 2.2) | Baik, ada celah | F-01, F-02, F-05, F-09, F-22 |
| Overlay (dialog/popover/menu/tooltip) | Sebagian besar modern | F-04 (overlay kustom tersisa), F-23 |
| Formulir | Baik | F-08 (zoom iOS) |
| CSS modern | Sangat baik | F-17 (`until-found`), F-21 (breakpoint px), F-24 (`100vh`) |
| JavaScript modern | Sangat baik | F-14 (dua regresi baru), F-20 (tanggal lokal perangkat), F-27 |
| Performa | Cukup | F-06, F-07, F-15, F-16, F-19 |
| Keamanan sisi klien | Cukup | F-03, F-11 |
| Tata kelola & penjaga | Perlu tindakan | F-00 (guardrail merah), F-10 (kebijakan browser), F-28 (drift dokumen) |

---

## 2. Metodologi dan batas bukti

Yang dijalankan:

1. `modern-web-guidance list` untuk katalog 213 panduan.
2. `modern-web-guidance legacy-scan resources --json` (444 berkas, 38 panduan, 52 aturan deterministik) dan `legacy-scan public/assets/js --json` (3 berkas). Pemindai ini hanya mencakup sekitar 20% korpus, jadi sisanya diaudit manual.
3. `retrieve` 41 panduan yang relevan dengan portal ini, antara lain `html`, `accessibility`, `dialog`, `forms`, `security`, `performance`, `navigation-drawer`, `tabs`, `menu`, `interest-triggered-tooltips`, `single-line-overflow`, `sortable-table`, `switch`, `trusted-types`, `respect-os-text-scale`, `visually-stable-font-fallbacks`, `capture-location-agnostic-data`, `js`, dan `css`. Setiap komponen inti lalu dicocokkan dengan aturan DO/DON'T panduan itu.
4. Pencacahan pola dengan `grep` atas `resources/views`, `resources/js`, `resources/css`, dan `public/assets/js`. Angka di laporan ini adalah hitungan kemunculan pada working tree 2 Desember 2026, **termasuk perubahan yang belum di-commit**.
5. `node --test tests/js/modern-web-guidance-guardrails.test.mjs`, penjaga yang dibuat oleh rencana sebelumnya.
6. Inspeksi header HTTP lokal (`curl -I` ke `http://adasi_portal_supplier.test/login`).
7. Lighthouse (Chrome DevTools MCP, mode *snapshot*, perangkat mobile) pada halaman login publik.
8. Riset eksternal terarah untuk tiga klaim yang menentukan rekomendasi: bfcache untuk halaman `no-store`, build CSP Alpine.js, dan dukungan Anchor Positioning di Firefox (lihat §9).

Yang **tidak** dijalankan:

- Halaman terautentikasi tidak diaudit di browser. Semua temuan untuk halaman-halaman itu berasal dari kode.
- Tidak ada trace performa, pengukuran LCP/INP/CLS, uji pembaca layar (NVDA/VoiceOver/TalkBack), atau uji perangkat iOS/Android nyata.
- Test suite PHP tidak dijalankan karena tidak ada perubahan kode.

---

## 3. Yang sudah sesuai panduan (pertahankan)

Bagian ini dicatat agar perbaikan berikutnya tidak meregresinya.

| Praktik | Bukti | Panduan |
|---|---|---|
| Modal native `<dialog>.showModal()` dengan `closedby` dan fallback klik-luar untuk Safari | `resources/js/adasi-modal.js:167`, `:233-300`; `closedby` di 36 berkas Blade | `dialog` |
| Kunci scroll modal lewat `overscroll-behavior: contain` dan `::backdrop { overflow: hidden }`, tanpa `overflow: hidden` pada `body` | `resources/css/app.css:8862-8865`, `:4037-4042` | `dialog`, `prevent-page-scroll-under-modal-dialog` |
| Dropdown, select, tooltip, dan toast di Top Layer lewat Popover API; deteksi Anchor Positioning via `CSS.supports('position-area', …)` dengan fallback JS | `adasi-dropdown.js:93-94`, `app.css:9093-9184`, `toast-center.js:48-81` | `menu`, `viewport-aware-dropdowns` |
| `:user-invalid` disinkronkan ke `aria-invalid` + `aria-describedby` | `resources/js/form-a11y.js`, `app.css:4092` | `accessible-error-announcement` |
| `autocomplete` yang benar di form auth dan registrasi (`username`, `current-password`, `new-password`, `one-time-code`, `organization`, `street-address`, `tel`) | `auth/login.blade.php:68,110`, `auth/supplier-register.blade.php` | `forms`, `autofill-sign-*` |
| Enter aman untuk IME (`isComposing` / `keyCode === 229`) di 14 berkas | `adasi-select.js:932`, `chat-drawer.blade.php:1043` | `ime-safe-enter-submit` |
| `scheduler.yield()` dengan fallback; `fetch` latar dengan `priority: 'low'` (11 tempat); `scrollend` | `resources/js/task-yield.js` | `break-up-long-tasks`, `deprioritize-background-fetches` |
| Sanitasi HTML via `setHTML()` dengan fallback `DOMParser`; validasi origin yang menolak `"null"` | `resources/js/dom-sanitize.js:194-213`, `resources/js/origin-validator.js` | `sanitize-untrusted-html`, `validate-origins` |
| SRI + `crossorigin` pada semua script/style CDN | `layouts/app.blade.php:354,476,672,1243-1244` | `secure-external-subresources` |
| `<meta name="color-scheme">` + `color-scheme` per tema; `<meta name="text-scale">`; tanpa ukuran font px dan tanpa override `font-size` root | `layouts/app.blade.php:10-11`, `app.css:17,291` | `dark-mode`, `respect-os-text-scale`, `typography` |
| Fokus `:focus-visible` (159 aturan), `forced-colors` (20), `prefers-reduced-motion` (29), target sentuh 44 px pada `pointer: coarse` | `app.css:8667-8700` | `accessibility`, `form-factor-adaptation` |
| Skip link di layout app/auth/guest (layout `public-document` belum punya, tetapi hanya halaman verifikasi publik yang pendek), satu `<main>`, `lang` dinamis, judul iframe workspace | `layouts/app.blade.php:385,425`, `layouts/auth.blade.php:48-50`, `workspace-shell.js:3531` | `accessibility` |
| `th[scope]` pada 972 dari 1.026 `<th>`; wrapper scroll tabel ber-`role="region"` + nama | `components/ui/data-table.blade.php:72-80` | `accessibility`, `responsive-table` |
| Native `<progress>` (8 tempat) | mis. `components/ui/supplier-scorecard.blade.php` | `progress` |
| Wizard registrasi dengan `aria-current="step"` dan langkah nonaktif disembunyikan | `auth/supplier-register.blade.php:94,545-1310` | `forms` (multi-page) |
| Toast di live region dengan jeda timer + `ariaNotify()` dengan fallback | `toast-center.js:261-313` | `persistent-toast-notifications` |
| Fitur CSS modern: `@container` (17), `:has()` (74), `@starting-style`, `text-wrap: balance/pretty` (60), properti logis (176), `color-mix()` | `resources/css/app.css` | `css`, `css-layout` |

---

## 4. Status rencana audit sebelumnya (24 November 2026)

| Butir rencana | Status saat ini | Bukti |
|---|---|---|
| W1: font px → rem, `text-scale`, fokus `forced-colors`, skip link auth/guest, sanitasi `innerHTML`, validator origin, IME, autofill | **Selesai** | 0 `font-size:*px` di `app.css`; `<meta name="text-scale">` di 3 layout; `dom-sanitize.js`, `origin-validator.js`, `form-a11y.js` ada dan teruji |
| W2: `overlay-modality.js`, toast `popover="manual"` + `ariaNotify`, `<progress>` native | **Selesai**. Dua `role="progressbar"` tersisa dan wajar: cincin hitung mundur toast (`toast-container.blade.php:92`) dan indikator muat shortcut (`workspace-shortcuts-panel.blade.php:4`), keduanya bukan bilah linear | grep |
| W3: `:user-invalid`, `color-scheme`, `scrollbar-gutter`, `aria-sort`, `scrollend`, `priority: 'low'`, `AbortSignal.timeout`, `toSorted`/`withResolvers` | **Selesai** | grep; `storage/logs/mwg-legacy-scan-post.json` = 2 temuan (`switch`, sengaja) |
| Keputusan "Drop (Intentional Fallback)" untuk `switch` | **Dipertahankan.** Laporan ini tidak membuka ulang keputusan itu | §4 rencana; `legacy-scan` masih melaporkan 2 temuan ini |
| Keputusan Q2: pertahankan overlay Alpine + `overlay-modality.js` | **Dipertahankan**, tetapi ditinjau ulang di F-04 | `components/ui/dialog.blade.php` |
| Penjaga `tests/js/modern-web-guidance-guardrails.test.mjs` | **Merah: 11 lulus, 2 gagal** (lihat F-00) | dijalankan 2 Desember 2026 |
| Delta `legacy-scan` pasca-implementasi | **Regresi 2 temuan baru** sejak commit `3e6315c6` (27 November 2026), lihat F-14 | `legacy-scan resources` |

---

## 5. Temuan

### 5.1 Daftar ringkas

| ID | Prioritas | Area | Temuan | Upaya |
|---|---|---|---|---|
| F-00 | **P1** | Penjaga | Guardrail MWG gagal 2/13 akibat view baru yang belum di-commit → ditangani di REMEDIATION-RESULT | Kecil |
| F-01 | **P1** | A11y | Judul dokumen selalu statis, termasuk saat tab workspace berganti (`c99d9c1f`) → ditangani di REMEDIATION-RESULT | Kecil |
| F-02 | **P1** | A11y | Drawer sidebar mobile tanpa `role="dialog"` dan latar belakang tidak `inert` → ditangani di REMEDIATION-RESULT | Sedang |
| F-03 | **P1** | Keamanan | CSP masih `'unsafe-eval'`, `script-src-attr 'unsafe-inline'`, `style-src 'unsafe-inline'`; Trusted Types belum dipakai; host font kedaluwarsa → langkah 1 ditangani di REMEDIATION-RESULT | Besar (bertahap) |
| F-04 | P2 | Overlay | Lima overlay kustom (`x-ui.dialog`, smart panel, chat drawer, lightbox, session-expired), sesuai keputusan Q2; layak ditinjau ulang | Sedang–besar |
| F-05 | P2 | A11y | ±140 atribut `title=` di Blade + 30 di JS dipakai sebagai tooltip; 27 dipasangkan dengan `truncate` → ditangani di REMEDIATION-RESULT | Sedang |
| F-06 | P2 | Performa | CSS CDN yang memblokir render, ±70 KB skrip inline di layout, script sinkron; semuanya diulang per iframe tab → langkah 1–2 ditangani di REMEDIATION-RESULT | Sedang |
| F-07 | P2 | Performa | `Cache-Control: no-store` global + `beforeunload` tanpa syarat mempersempit bfcache | Keputusan |
| F-08 | P2 | Formulir | Kontrol `.ui-input/.ui-select/.ui-textarea` 0.875rem; iOS Safari melakukan zoom saat fokus → ditangani di REMEDIATION-RESULT | Kecil |
| F-09 | P2 | A11y | 175 `<table>`, hanya 16 `<caption>` + 3 `aria-label` → ditangani di REMEDIATION-RESULT | Kecil (di komponen) |
| F-10 | P2 | Tata kelola | Belum ada kebijakan dukungan browser (Baseline) tertulis → ditangani di REMEDIATION-RESULT | Kecil |
| F-11 | P2 | Keamanan | Belum ada COOP, CORP, `Reporting-Endpoints`, atau isolasi Fetch Metadata; cookie tanpa prefiks `__Host-` → COOP/CORP/Reporting-Endpoints ditangani di REMEDIATION-RESULT | Sedang |
| F-12 | P3 | HTML | `role="search"` belum diganti elemen `<search>` → ditangani di REMEDIATION-RESULT | Kecil |
| F-14 | P3 | JS | Dua regresi `legacy-scan` baru: `[...arr].reverse()` dan `innerHTML = ''` → ditangani di REMEDIATION-RESULT | Kecil |
| F-15 | P3 | Performa | Thumbnail lampiran tanpa `width`/`height`/`loading="lazy"`; `alt` berisi nama file → ditangani di REMEDIATION-RESULT | Kecil |
| F-16 | P3 | Performa | Fallback font tanpa `font-size-adjust`; `content-visibility` belum dipakai di halaman matriks | Kecil–sedang |
| F-17 | P3 | A11y/UX | Panel tab disembunyikan `hidden` + `display:none !important`, sehingga find-in-page tidak bisa menemukan isinya | Sedang |
| F-18 | P3 | A11y | Level heading judul dialog campuran (`<h2>` ×37, `<h5>` ×15) → ditangani di REMEDIATION-RESULT | Kecil |
| F-19 | P3 | Performa | `app.css` 417 KB raw / 62 KB gzip sebagai satu stylesheet pemblokir render | Investigasi |
| F-20 | P3 | JS/tanggal | Tombol "Hari ini" di kalender memakai tanggal perangkat, bukan zona bisnis | Kecil |
| F-21 | P3 | Responsif | 23 media query berbasis px vs 3 berbasis em, padahal `text-scale` aktif | Sedang |
| F-22 | P3 | A11y | Dropzone `x-ui.file-upload` berupa `div[role=button]`: Space dipicu di `keydown` dan ada `aria-invalid` → ditangani di REMEDIATION-RESULT | Kecil |
| F-23 | P3 | HTML | Pembuka modal lewat `data-ui-modal-open` (JS), belum Invoker Commands (`command`/`commandfor`) | Peluang |
| F-24 | P3 | CSS | Beberapa tinggi viewport masih `100vh` tanpa pasangan `dvh` → ditangani di REMEDIATION-RESULT | Kecil |
| F-25 | P3 | A11y (pihak ketiga) | Header sortir DataTables berupa `div[role=button]`, bukan `<button>` di dalam `<th>` | Upstream |
| F-26 | P3 | Keamanan/UX | Passkey/WebAuthn belum tersedia (saat ini TOTP 2FA) | Peluang |
| F-27 | P3 | JS | Fallback `document.execCommand('copy')` sudah tidak diperlukan | Kecil |
| F-28 | P3 | Dokumen | AGENTS.md/CLAUDE.md menyebut Alpine 3.4.2, padahal yang terpasang 3.15.12 → ditangani di REMEDIATION-RESULT | Kecil |

ID F-13 sengaja tidak dipakai. Temuan `switch` sudah diputuskan di rencana sebelumnya (lihat §4).

### 5.2 Rincian P1

#### F-00 — Guardrail Modern Web Guidance sedang merah [Terverifikasi]

- **Bukti:** `node --test tests/js/modern-web-guidance-guardrails.test.mjs` menghasilkan 13 tes, 11 lulus dan **2 gagal**. Semua pelanggaran berasal dari berkas yang **belum di-commit** (`git status`: `??`):
  - "Phase 4 UI calibration": `grid-cols-12 col-span-* missing tw:min-w-0` di `resources/views/dept-head/approvals/show.blade.php` (×2), `resources/views/employee/claims/create.blade.php` (×2), dan `resources/views/ga/settlements/form.blade.php` (×1).
  - "typography hierarchy": heading terlalu kecil `<h3 class="… tw:text-ui-xs …">` di `resources/views/ga/claims/partials/claim-extras.blade.php` (×2).
- **Dampak:** CI job `node` akan gagal saat berkas-berkas ini di-commit.
- **Rekomendasi:** tambahkan `tw:min-w-0` pada kolom grid dan naikkan heading ke minimal `tw:text-ui-sm` (DESIGN.md §3.6). Jalankan ulang tes tersebut sebelum commit.

#### F-01 — Judul dokumen statis (WCAG 2.4.2 Page Titled) [Terverifikasi]

- **Bukti:** `resources/js/workspace-shell.js:2032-2036` (`syncTopbarTitle`) menimpa `document.title = 'ADASI Supplier Portal'` setiap kali tab aktif berganti. Commit `c99d9c1f` (20 November 2026) mengganti baris sebelumnya, `` if (label) document.title = `${label} - ADASI Portal` ``. Tanpa workspace shell, `resources/views/layouts/app.blade.php:348` juga merender judul statis untuk semua halaman non-embed. Iframe embed punya judul yang benar, tetapi tab browser, riwayat, dan pembaca layar membaca judul dokumen teratas.
- **Panduan (`accessibility` §4 Titles):** "Provide unique page titles", "Front-load the page's `<title>` with unique content", dan "Update single-page application (SPA) titles during page transitions".
- **Dampak:** pengguna dengan beberapa tab portal tidak bisa membedakannya. Pembaca layar juga tidak mengumumkan halaman mana yang aktif setelah berpindah tab workspace.
- **Rekomendasi:** pulihkan judul dinamis dengan konten unik di depan, misalnya `` `${label} – ADASI Supplier Portal` ``, di `syncTopbarTitle`. Lakukan hal yang sama untuk layout non-shell dengan `@yield('title')`. Bila judul statis ini sengaja dibuat untuk meniru Infor, putuskan secara eksplisit, karena konsekuensinya adalah kegagalan WCAG 2.4.2. Tambahkan assertion di `tests/js/workspace-shell.test.mjs`.

#### F-02 — Drawer sidebar mobile tidak modal secara semantik [Terverifikasi di kode; runtime belum diuji]

- **Bukti:** di bawah breakpoint `shell`, `resources/views/partials/sidebar.blade.php:16-17` hanya mengatur `aria-hidden`/`inert` pada sidebar itu sendiri saat tertutup. Saat dibuka, `resources/js/app.js:401-410` memindahkan fokus dan `trapSidebarFocus` (`app.js:556`) menjebak Tab, tetapi tidak ada `role="dialog"`/`aria-modal`, dan `<main>`/topbar tidak dibuat `inert`. `overlay-modality.js` yang sudah ada tidak dipakai untuk drawer ini.
- **Panduan (`navigation-drawer`):** untuk elemen yang kadang menjadi sidebar dan kadang drawer: "use a regular element with `role="dialog"` and `popover="manual"`, and remove the `role` while it acts as a sidebar". Panduan `accessibility` §12: "Use the `inert` attribute for custom overlays".
- **Dampak:** perangkap Tab tidak menghentikan kursor virtual pembaca layar (swipe di VoiceOver/TalkBack). Pengguna bisa membaca konten yang tertutup scrim (WCAG 1.3.2, 2.4.3, 2.4.11).
- **Rekomendasi:** saat `mobileOpen`, beri `role="dialog"` + `aria-modal="true"` + `aria-label` pada `<aside>`, lalu panggil `AdasiOverlayModality.acquire()` agar latar belakang otomatis `inert`. Alternatifnya, pakai `popover="manual"` seperti di panduan. Setelah itu `trapSidebarFocus` bisa dihapus.

#### F-03 — CSP dan Trusted Types [Terverifikasi]

- **Bukti:** `app/Http/Middleware/AddSecurityHeaders.php:74-77`:
  - `script-src 'self' 'unsafe-eval' 'nonce-…'`: `'unsafe-eval'` dibutuhkan oleh build standar Alpine.
  - `script-src-attr 'unsafe-inline'`: ada untuk 29 handler inline di 22 berkas Blade. Contohnya `onsubmit="event.preventDefault(); window.AdasiAlert.confirm(…)"` di `finance/ga-claims/show.blade.php:270`, `onclick="submitForm('draft')"` di `purchasing/pr/create.blade.php:161`, `onkeydown`/`oninput` di `admin/exchange-rates/_annual_matrix.blade.php:168`, dan tombol halaman `errors/*.blade.php:30`.
  - `style-src 'unsafe-inline'` (382 atribut `style=` di 94 berkas).
  - `font-src`/`style-src` masih mengizinkan `fonts.googleapis.com`, `fonts.gstatic.com`, dan `fonts.bunny.net`, padahal font sudah dibundel lewat `@fontsource` (DESIGN.md §3.6).
  - Pelaporan hanya lewat `report-uri` (`:85`), tanpa `Reporting-Endpoints`/`report-to`.
  - Ada 63 penugasan `innerHTML` di 19 berkas tanpa `require-trusted-types-for 'script'`. Sebagian besar sudah aman lewat `escapeHtml`/`dom-sanitize.js`, tetapi browser belum memaksakannya.
- **Panduan (`security` §3.3):** "Enforce Trusted Types in your `Content-Security-Policy` header by including the `require-trusted-types-for 'script'` directive". Panduan `forms`: "DON'T use inline JavaScript (e.g., `onclick="..."`) directly within form markup to satisfy strict Content Security Policies (CSP)". Trusted Types sudah **Baseline Newly available sejak 24 Februari 2026** (Chrome 83, Firefox 148, Safari 26) menurut panduan `trusted-types`.
- **Fakta pendukung:** Alpine yang terpasang adalah **3.15.12** (`node_modules/alpinejs/package.json`). Sejak 3.15 build CSP (`@alpinejs/csp`) punya parser ekspresi sendiri yang mendukung ekspresi inline sederhana, tetapi tidak mendukung statement, deklarasi, atau arrow function di atribut ([Alpine CSP docs](https://alpinejs.dev/advanced/csp); [diskusi migrasi 3.15+](https://github.com/clownware/go-performance-starter/issues/177)). Ada 35 `x-data="{…}"` inline (misalnya `components/ui/dialog.blade.php:23-99`) yang memuat logika kompleks dan harus dipindahkan ke `Alpine.data()`.
- **Rekomendasi bertahap** (setiap tahap bisa dirilis sendiri):
  1. Hapus host font yang tidak terpakai dari `font-src`/`style-src`.
  2. Ganti 29 handler inline dengan `addEventListener` atau atribut data, lalu hapus `script-src-attr 'unsafe-inline'`. Pola konfirmasi `onsubmit` berulang di 8 form bisa disatukan menjadi satu atribut `data-confirm` yang ditangani satu modul.
  3. Tambahkan `Reporting-Endpoints` + `report-to`, lalu jalankan `require-trusted-types-for 'script'` dalam **Report-Only** untuk menginventarisasi sink. Rutekan sink HTML lewat `dom-sanitize.js` atau satu policy bernama (bukan policy pass-through).
  4. Evaluasi migrasi ke `@alpinejs/csp` untuk menghapus `'unsafe-eval'`.

### 5.3 Rincian P2

#### F-04 — Overlay kustom tersisa (tinjau ulang keputusan Q2) [Terverifikasi]

- **Bukti:** `components/ui/dialog.blade.php` (15 pemakaian di 11 berkas) adalah `<div>` Alpine dengan `role="dialog"` (`:115`), focus trap manual (`:87`, `:114`), `x-on:keydown.escape.window` (`:104`), dan `AdasiOverlayModality` untuk `inert` (`:100`). `components/ui/smart-panel.blade.php:5-6`, `components/ui/image-lightbox.blade.php:5-6`, dan `partials/chat-drawer.blade.php:4` memakai pola `role="dialog" aria-modal="true"` yang sama. Sementara itu 37 berkas lain sudah memakai `<dialog class="ui-native-dialog">` lewat `AdasiModal`. `components/ui/drawer.blade.php` tidak dipakai di mana pun (0 pemakaian).
- **Konteks:** rencana 24 November (butir 10, "Approved Decision (Q2)") sengaja mempertahankan overlay Alpine `x-show` dan menambahkan `overlay-modality.js`. Implementasinya rapi dan teruji, dan panduan `accessibility` §12 menerima overlay kustom ber-`inert`, jadi pola ini **tidak salah**.
- **Panduan (`dialog` Rule 1):** pilihan yang diutamakan tetap native, yaitu "DON'T add `role="dialog"`, `aria-modal`, a focus trap, `inert` toggling or an `Esc` handler".
- **Alasan meninjau ulang:** sejak de-Bootstrap (25 November 2026) `AdasiModal` sudah menjadi jalur utama. Dua sistem overlay berarti dua kontrak fokus, Esc, dan stacking yang harus dipelihara (lihat kompleksitas Top-Layer Stacking Contract di DESIGN.md §3.8).
- **Rekomendasi:** migrasikan `x-ui.dialog` ke `<dialog>` + `AdasiModal` dengan event `close-ui-dialog` tetap sebagai adaptor agar pemanggil tidak berubah. Lightbox dan session-expired cocok sebagai modal native. Chat drawer dan smart panel cocok sebagai `<dialog>` modal (Rule 1) atau `<dialog popover="manual">` bila pengguna harus tetap bisa bekerja di halaman (Rule 2). Hapus `drawer.blade.php` yang tidak terpakai.

#### F-05 — `title=` sebagai tooltip [Terverifikasi]

- **Bukti:** ada 146 atribut `title="` di 57 berkas Blade (140 di luar `<iframe>`/komponen/section), 30 penugasan `.title =` di JS (21 di `workspace-shell.js`), dan 27 kombinasi `truncate` + `title` untuk teks yang terpotong. Contohnya `local-invoices/detail.blade.php:404` (nama file), `purchasing/po/show.blade.php:477` (remark PO), dan `finance/drp/_paid_table_content.blade.php:58,99`. Hanya 12 pemakaian `data-ui-tooltip`.
- **Panduan (`html` §5):** "DON'T use the `title` attribute to create tooltip effects, as these cannot be accessed using a keyboard". Panduan `accessibility` §3: "Don't use `title` as a naming mechanism".
- **Dampak:** teks lengkap (nama file, catatan, nama pembuat) tidak terjangkau lewat keyboard maupun layar sentuh.
- **Rekomendasi:** pakai `AdasiTooltip` yang sudah ada dengan `data-ui-tooltip-when="overflow"` (sudah dipakai di flyout sidebar, DESIGN.md §6.1), atau izinkan teks dibungkus pada lebar sempit. Pola `single-line-overflow` menjelaskan alternatif lainnya. Di workspace shell, tombol yang sudah punya `aria-label` tidak memerlukan `title` tambahan.

#### F-06 — Biaya per dokumen dan per iframe [Terverifikasi]

- **Bukti** (`resources/views/layouts/app.blade.php`):
  - `:354`: stylesheet SweetAlert2 dari `cdn.jsdelivr.net` di `<head>`, memblokir render semua dokumen, tanpa `preconnect`.
  - `:476`, `:672-673`, `:1043`, `:1243-1244`: script DataTables, SweetAlert2, `adasi-alert.js`, `async-export.js`, Pusher, dan Echo dimuat **sinkron** (tanpa `defer`).
  - Layout memuat 21 blok `<script>` dengan ±1.453 baris (±70 KB templat) skrip inline. Skrip ini tidak bisa di-cache, dan karena workspace shell merender setiap tab sebagai iframe yang memakai layout yang sama, biayanya berulang di setiap tab. PERF-07 sudah mencatatnya sebagai `OPTIMIZATION OPPORTUNITY`.
- **Panduan (`performance`):** "DO use `async` or `defer` for all non-critical scripts", "DO self-host critical third-party dependencies", dan "DO utilize resource hints".
- **Rekomendasi:**
  1. Bundel SweetAlert2 lewat Vite (paket npm dengan versi eksak), atau minimal tambahkan `preconnect`.
  2. Tambahkan `defer` pada script yang tidak dibutuhkan skrip inline sinkron. Ketergantungan inline → `window.AdasiAlert` perlu dipetakan dulu.
  3. Pindahkan blok inline yang stabil ke modul Vite dan kirim nilai dinamis lewat `data-*`/`<script type="application/json">`. Ini juga mendukung F-03.

#### F-07 — bfcache dan `Cache-Control: no-store` global [Terverifikasi header; dampak Inferensi]

- **Bukti:** `AddSecurityHeaders.php:29-31` menulis `Cache-Control: no-store, private` pada semua respons yang tidak ditandai `public` (terkonfirmasi lewat `curl -I` lokal). `resources/js/session-sync.js:941` juga mendaftarkan `beforeunload` di setiap halaman tanpa syarat.
- **Fakta eksternal:** sejak Maret–April 2025 Chrome mengizinkan halaman `no-store` masuk bfcache dengan batas 3 menit, dan halaman dikeluarkan bila cookie berubah. Browser lain masih bisa menolaknya ([RUMvision](https://www.rumvision.com/blog/chrome-now-ignores-cache-control-no-store-why-you-should-care/), [ignis.au](https://ignis.au/blog/bfcache-and-no-store)).
- **Panduan (`performance`):** "DON'T use `Cache-Control: no-store` for non-sensitive resources".
- **Penilaian:** untuk portal keuangan, `no-store` adalah **keputusan keamanan yang sah**, sehingga ini bukan defect. Dampaknya juga lebih kecil karena navigasi utama berlangsung di dalam iframe workspace.
- **Rekomendasi:** pertahankan `no-store` untuk halaman sensitif. Pertimbangkan `no-cache, private` untuk halaman daftar/dashboard yang tidak sensitif, ditambah handler `pageshow` (`event.persisted`) yang memvalidasi ulang sesi. Daftarkan `beforeunload` hanya saat sesi berakhir atau ada perubahan belum tersimpan.

#### F-08 — Zoom otomatis iOS pada input [Terverifikasi CSS; perilaku iOS belum diuji]

- **Bukti:** `resources/css/app.css:723-729` menetapkan `.ui-input, .ui-select, .ui-textarea { font-size: var(--ui-font-size-sm) }` (0.875rem = 14 px), dan blok mobile `app.css:8667-8700` hanya menaikkan tinggi target. Form auth sudah benar memakai `--ui-font-size-base` (`auth.css`).
- **Panduan (`forms`):** "set `font: inherit` and `font-size: max(1rem, 1em)` on form controls to scale with larger containers while staying at least `1rem`(16px) to prevent iOS zoom".
- **Rekomendasi:** di dalam `@media (pointer: coarse)`, naikkan font kontrol ke `max(1rem, 1em)`. Desktop yang padat tidak berubah.

#### F-09 — Tabel tanpa nama aksesibel [Terverifikasi]

- **Bukti:** ada 175 `<table>`, tetapi hanya 16 `<caption>` dan 3 `aria-label`/`aria-labelledby`. `components/ui/data-table.blade.php:72-80` sudah memberi nama pada wrapper scroll (`role="region"`), tetapi belum pada tabelnya.
- **Panduan (`accessibility` §1 Tables):** "use … the `<caption>` element to provide a title and accessible name".
- **Rekomendasi:** di `x-ui.data-table`, hubungkan `<table>` ke judul header kartu (`aria-labelledby`), atau render `<caption class="tw:sr-only">`. Satu perubahan di komponen menutup 93 pemakaian sekaligus.

#### F-10 — Belum ada kebijakan dukungan browser [Terverifikasi]

- **Bukti:** tidak ada `browserslist`, `build.target` Vite, maupun kebijakan di AGENTS.md atau DESIGN.md. Padahal portal bergantung pada fitur yang statusnya berbeda-beda: Popover (Baseline Newly, 27 Januari 2025), Anchor Positioning (Baseline Newly sejak Firefox 147, 13 Januari 2026 ([MDN Firefox 147](https://developer.mozilla.org/en-US/docs/Mozilla/Firefox/Releases/147))), `closedby` (Safari belum), Invoker Commands (Baseline Newly, 12 Desember 2025), `setHTML()` dan Origin API (*limited*), serta `appearance: base-select` (Firefox belum). Fallback saat ini ditulis kasus per kasus.
- **Rekomendasi:** tulis satu baris kebijakan di AGENTS.md, misalnya: *"Browser Support: Baseline Widely available; fitur Newly available/limited boleh dipakai dengan deteksi fitur + fallback ≤ 20 baris tanpa dependensi baru"*. Kebijakan ini meresmikan praktik yang sudah dipakai rencana 24 November. Selaraskan dengan `build.target` Vite.

#### F-11 — Header keamanan pelengkap [Terverifikasi]

- **Bukti:** `AddSecurityHeaders.php` belum mengirim `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`, atau `Reporting-Endpoints`, dan belum ada pemeriksaan `Sec-Fetch-*` untuk endpoint JSON. Cookie sesi (`config/session.php:132-212`) sudah `Secure`/`HttpOnly`/`SameSite=Lax` di produksi, tetapi belum memakai prefiks `__Host-`.
- **Panduan (`security` §3.4-3.7, §1.3):** "Use `Cross-Origin-Opener-Policy: same-origin-allow-popups`", "Default to `Cross-Origin-Resource-Policy: same-origin`", dan "Name first-party session cookies with the `__Host-` prefix".
- **Rekomendasi:** tambahkan COOP `same-origin-allow-popups` (aman untuk alur OAuth/SSO yang dibuka aplikasi sendiri) dan CORP `same-origin` untuk respons non-aset. Pertimbangkan `__Host-` bersamaan dengan rotasi nama cookie pada rilis terencana, karena semua sesi aktif akan logout.

### 5.4 Rincian P3

| ID | Bukti | Panduan | Rekomendasi |
|---|---|---|---|
| F-12 | `components/ui/filter-bar.blade.php:45,56` dan `partials/sidebar.blade.php:80` memakai `role="search"`; elemen `<search>` hanya dipakai 1 kali | `html`: "DO use `<search>` to enclose search and filtering mechanisms (eliminates the need for `role="search"`)" | Ganti wrapper dengan `<search>`. Elemen ini didukung Chrome/Firefox 118 dan Safari 17 sejak 2023 [Inferensi status Widely] |
| F-14 | Regresi `legacy-scan` dari commit `3e6315c6` (27 November 2026): `purchasing/comparison/_scripts.blade.php:3406` `[...dataRows].reverse()`; `resources/js/searchable-select.js:153` `selectEl.innerHTML = ''` (total 3 `innerHTML = ''` di repo) | `js`: "use `array.toReversed()`" dan "call `container.replaceChildren()` … (which invokes the HTML parser and fails under Trusted Types)" | Ganti dengan `toReversed()` dan `replaceChildren()`. Pertimbangkan menjalankan `legacy-scan` delta di CI agar regresi seperti ini tertangkap |
| F-15 | `purchasing/claims/show.blade.php:74`, `purchasing/claims/create.blade.php:125`, `purchasing/po/show.blade.php:654`, `supplier/claims/show.blade.php:70`, `components/ui/avatar.blade.php:10`: `<img>` tanpa `width`/`height`/`loading="lazy"`; `alt` diisi nama file | `html` §3: "DO specify `width` and `height` on all `<img>` tags"; `accessibility` §6: deskripsikan tujuan gambar | Tambahkan dimensi + `loading="lazy"` + `decoding="async"` pada thumbnail. `alt` menyebut fungsi, misalnya "Bukti NG: {nama file}". Template PDF (dompdf) dikecualikan |
| F-16 | Build: 28 `@font-face` `font-display: swap` tanpa `font-size-adjust`/`size-adjust`. `content-visibility` tidak dipakai, padahal `_scripts.blade.php` perbandingan harga memuat 4.072 baris dan matriks besar | `visually-stable-font-fallbacks` (`font-size-adjust` Baseline Newly sejak 25 Juli 2024); `performance`: "DO use `content-visibility: auto` on off-screen sections on large, complex pages" | Tambahkan `font-size-adjust: from-font` pada `body`. Uji `content-visibility: auto` + `contain-intrinsic-size: auto …` pada panel matriks di bawah lipatan |
| F-17 | `app.css:9562` `.tab-pane[hidden] { display: none !important; }` (`AdasiTabs`) | `tabs`: "Use `hidden="until-found"` to hide tab panels … still keeping them searchable" + event `beforematch` | Opsional, tidak didukung Safari (*limited*). Bisa dipakai sebagai peningkatan progresif setelah aturan `display:none !important` disesuaikan |
| F-18 | Judul modal native: `<h2>` ×37, `<h5>` ×15 | `dialog`: "DO use one consistent heading level for dialog titles" / "use a level-1 heading" | Seragamkan, misalnya semua `<h2>` sesuai mayoritas atau `<h1>` sesuai panduan, lewat satu partial judul modal |
| F-19 | `public/build/assets/app-*.css` 416.773 B raw / 61.822 B gzip (build 1 Desember 2026). Rencana 24 November mencatat 327,6 KB, jadi ada pertumbuhan ±27% dalam satu minggu. Sebagian adalah pengganti Bootstrap CSS yang dihapus 25 November, sehingga perubahan bersihnya **belum diukur** | `performance`: "DON'T load invisible or unreachable CSS/JS" | Ukur cakupan CSS (DevTools Coverage) pada 3–5 halaman representatif sebelum memutuskan pemecahan, misalnya CSS editor/kalender dimuat lazy |
| F-20 | `resources/js/calendar-core.js:24` `localToday()` memakai tanggal perangkat; dipakai tombol "Hari ini" (`calendar.js:364-377`) | `capture-location-agnostic-data`: tanggal kalender adalah nilai *plain*, jangan diturunkan dari zona perangkat. Temporal belum didukung Safari | Hitung "hari ini" dengan `Intl.DateTimeFormat('en-CA', { timeZone: <business tz> })`. Server tetap memvalidasi (`DeliveryScheduleValidator`), jadi risikonya hanya UX di sekitar tengah malam untuk supplier Impor di zona lain [Inferensi] |
| F-21 | `app.css`: 23 `@media` berbasis px (mis. `max-width: 991.98px`), 3 berbasis em; Tailwind `screens.shell: '993px'` | `respect-os-text-scale`: "prefer content-driven layouts, container queries, or `em`-based media queries rather than fixed pixel thresholds" | Untuk breakpoint baru, pakai container query (sudah dipakai di 17 tempat) atau `em`. Migrasi breakpoint lama tidak mendesak |
| F-22 | `components/ui/file-upload.blade.php:146-155,258-267`: `div[role=button]` dengan `@keydown.space.prevent` + `aria-invalid` | `accessibility`: "Enter should be a `keydown` handler and Space should be a `keyup` handler"; utamakan elemen native | Jadikan pemicu sebagai `<button type="button">` (atau `<label for>`) di dalam area drop, dan pindahkan `aria-invalid` ke `<input type="file">` |
| F-23 | Modal dibuka lewat `data-ui-modal-open` + JS; `commandfor` hanya 2 pemakaian | `dialog`/`declarative-dialog-popover-control`: `command="show-modal"` + `commandfor`, Baseline Newly sejak 12 Desember 2025 | Peluang. Tambahkan dukungan `command`/`commandfor` di `AdasiModal` sebagai jalur deklaratif, dan biarkan atribut data tetap kompatibel |
| F-24 | `app.css:2312` (`.main-wrapper min-height: 100vh`), `:2747`, `:7765` (chat), `:7802/:7879/:7910` (panel notifikasi) tanpa pasangan `dvh`; tempat lain sudah berpasangan | `responsive-design` (unit viewport dinamis) | Tambahkan deklarasi `dvh` setelah `vh`, seperti pola di `app.css:1356-1357` |
| F-25 | DataTables 3.1.5 merender `div.dt-column-order[role="button"]`; dimitigasi dengan dukungan Space di `layouts/app.blade.php:632-640` | `sortable-table`: "MANDATORY: Put a `<button type="button">` inside each sortable `<th scope="col">`" | Batasan upstream. Pertahankan mitigasi dan pantau rilis DataTables |
| F-26 | Hanya TOTP 2FA (`two-factor-challenge.blade.php:20`) | `passkeys`, `passkey-conditional-create` | Peluang jangka panjang untuk login tahan phishing. Perlu keputusan produk dan backend WebAuthn |
| F-27 | `resources/js/password-assistance.js:21`, `local-invoices/scripts.blade.php:44` `execCommand('copy')` sebagai fallback | `copy-button` (Clipboard API) | Hapus fallback setelah F-10 menetapkan kebijakan browser |
| F-28 | AGENTS.md (Tech Stack) dan CLAUDE.md menulis "Alpine.js 3.4.2"; `package.json` `^3.4.2`, terpasang **3.15.12** | — | Perbarui AGENTS.md terlebih dahulu, lalu CLAUDE.md. Relevan untuk F-03 karena build CSP butuh ≥ 3.15 |

---

## 6. Roadmap yang disarankan

Prompt eksekusi untuk agent pelaksana Gelombang 0–2: [MODERN-WEB-GUIDANCE-REMEDIATION-PROMPT-20261202.md](../plans/MODERN-WEB-GUIDANCE-REMEDIATION-PROMPT-20261202.md).

**Gelombang 0 — sebelum commit berikutnya:**
F-00 (hijaukan guardrail pada view baru) dan F-14 (dua regresi `legacy-scan`).

**Gelombang 1 — perbaikan cepat (≤ 1–2 hari, risiko rendah):**
F-01 (judul dinamis + test), F-09 (caption di `x-ui.data-table`), F-08 (font kontrol di `pointer: coarse`), F-12, F-18, F-24, F-28, dan F-03 langkah 1 (hapus host font yang tidak terpakai dari CSP).

**Gelombang 2 — aksesibilitas inti dan performa (± 1 sprint):**
F-02 (drawer mobile modal), F-05 (migrasi `title` → `AdasiTooltip`), F-06 langkah 1–2 (SweetAlert lewat Vite atau `preconnect`, `defer`), F-10 (kebijakan browser), F-11 (COOP/CORP/Reporting-Endpoints), F-15, F-22.

**Gelombang 3 — arsitektur (bertahap, perlu regresi browser):**
F-03 langkah 2–4 (hapus handler inline → Trusted Types Report-Only → Alpine CSP build), F-04 (keputusan ulang Q2, lalu satukan overlay ke `<dialog>`), F-06 langkah 3 (keluarkan skrip inline layout ke modul Vite), F-19 (cakupan CSS), F-16, F-07 (keputusan cache), F-17, F-20, F-21, F-23.

Setiap gelombang yang menyentuh UI wajib mengikuti verifikasi di DESIGN.md §13 (`npm.cmd run build`, `php artisan view:cache`, tes JS dan Feature terkait, QA manual light/dark, beberapa density, desktop/tablet/mobile). Selain itu, jalankan `node --test tests/js/modern-web-guidance-guardrails.test.mjs` dan `npx.cmd -y modern-web-guidance@latest legacy-scan <berkas-yang-diubah> --json`.

---

## 7. Verifikasi yang benar-benar dijalankan

| Pemeriksaan | Hasil |
|---|---|
| `npx modern-web-guidance list` | Berhasil, 213 panduan. Ada peringatan bahwa versi skill lebih baru tersedia (`2026_11_26-0b45137d`) |
| `legacy-scan resources --json` | 444 berkas, 4 temuan: `switch` ×2 (keputusan rencana) dan `js` ×2 (F-14) |
| `legacy-scan public/assets/js --json` | 3 berkas, 0 temuan |
| `retrieve` 41 panduan | Berhasil; aturan DO/DON'T dicocokkan dengan kode |
| `node --test tests/js/modern-web-guidance-guardrails.test.mjs` | **Gagal**: 13 tes, 11 lulus, 2 gagal (F-00) |
| `curl -I http://adasi_portal_supplier.test/login` | 302 ke `/oauth/authorize`; `Cache-Control: no-store, private`, `X-Frame-Options: DENY`, CSP enforce terkonfirmasi |
| Lighthouse snapshot mobile, halaman login (`/oauth/authorize`) | Accessibility **100**, Best Practices **100**, SEO 83. Satu-satunya kegagalan adalah `meta-description`, yang tidak relevan untuk portal `noindex` |
| Ukuran build `public/build/assets` (gzip lokal) | `app.css` 416.773/61.822 B; `app.js` 199.545/59.717 B; `workspace-shell.js` 125.937/36.759 B |
| `git log -S` / `git blame` | Judul statis: `c99d9c1f` (20 November 2026). Regresi F-14: `3e6315c6` (27 November 2026) |

Tidak dijalankan: test suite PHP (tidak ada perubahan kode), trace performa/CWV, audit halaman terautentikasi di browser, pembaca layar, dan perangkat nyata. Skrip `tests/Support/modern-web-guidance-browser-check.mjs` dari rencana sebelumnya juga tidak dijalankan karena butuh DB test yang sudah di-seed dan server lokal.

---

## 8. Validasi manual yang masih diperlukan

- Lighthouse dan axe pada 5 halaman terautentikasi representatif: dashboard Purchasing, daftar PR (DataTables), perbandingan harga (matriks), form quotation, dan detail invoice lokal. Gunakan workspace shell aktif dan nonaktif. `tests/Support/modern-web-guidance-browser-check.mjs` bisa dipakai sebagai titik awal.
- Uji VoiceOver iOS / TalkBack untuk F-02 (drawer mobile) dan F-04 (overlay kustom).
- Uji iOS Safari untuk F-08 (zoom input).
- Trace performa (LCP/INP) untuk mengukur dampak F-06 dan F-19 sebelum dan sesudah perbaikan.
- CSP Report-Only selama beberapa hari trafik nyata sebelum Trusted Types dipaksakan (F-03).

---

## 9. Sumber

Panduan `modern-web-guidance` (diambil 2 Desember 2026 via `npx modern-web-guidance retrieve <id>`): `html`, `accessibility`, `dialog`, `forms`, `security`, `performance`, `navigation-drawer`, `tabs`, `menu`, `interest-triggered-tooltips`, `single-line-overflow`, `sortable-table`, `responsive-table`, `search-hidden-content`, `switch`, `typography`, `color`, `dark-mode`, `motion`, `respect-os-text-scale`, `visually-stable-font-fallbacks`, `branded-select-styling`, `optimize-script-priority`, `break-up-long-tasks`, `defer-rendering-heavy-content`, `improve-next-page-load-performance`, `cross-document-transitions`, `trusted-types`, `secure-external-subresources`, `validate-origins`, `copy-button`, `capture-location-agnostic-data`, `persistent-toast-notifications`, `spinner`, `validate-input-after-interaction`, `accessible-error-announcement`, `ime-safe-enter-submit`, `form-fields-automatically-fit-contents`, `passkeys`, `css`, `js`.

Sumber eksternal:

1. [Alpine.js — CSP](https://alpinejs.dev/advanced/csp): build CSP menghapus kebutuhan `unsafe-eval` dan mendukung sebagian besar ekspresi inline sederhana.
2. [clownware/go-performance-starter #177](https://github.com/clownware/go-performance-starter/issues/177): sejak 3.15.0 build CSP punya parser ekspresi sendiri. Sumber sekunder.
3. [MDN — Firefox 147 release notes](https://developer.mozilla.org/en-US/docs/Mozilla/Firefox/Releases/147): CSS Anchor Positioning aktif default pada 13 Januari 2026.
4. [web.dev — New to the web platform in January 2026](https://web.dev/blog/web-platform-01-2026): Anchor Positioning menjadi Baseline Newly available.
5. [RUMvision — Chrome now ignores Cache-Control: no-store](https://www.rumvision.com/blog/chrome-now-ignores-cache-control-no-store-why-you-should-care/) dan [ignis.au — bfcache and no-store](https://ignis.au/blog/bfcache-and-no-store): Chrome mengizinkan bfcache untuk halaman `no-store` sejak rollout Maret–April 2025, dengan batas 3 menit dan dikeluarkan saat cookie berubah. Keduanya sumber sekunder yang mengutip pengumuman Chrome for Developers; artikel resminya tidak terambil langsung.

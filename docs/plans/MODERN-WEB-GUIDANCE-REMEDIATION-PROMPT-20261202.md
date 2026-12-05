# Prompt Eksekusi — Remediasi Modern Web Guidance (Gelombang 0–2)

> Salin seluruh isi di bawah garis ke agent pelaksana. Sumber temuan: [MODERN-WEB-GUIDANCE-AUDIT-20261202.md](../results/MODERN-WEB-GUIDANCE-AUDIT-20261202.md).

---

## Peran dan konteks

Anda adalah engineer frontend/Laravel di repo **ADASI Portal Supplier** (`c:\laragon\www\adasi_portal_supplier`, Windows, Git Bash). Tugas Anda adalah menerapkan perbaikan hasil audit Modern Web Guidance tanggal 2 Desember 2026, **Gelombang 0, 1, dan 2**. Gelombang 3 (Alpine CSP build, Trusted Types enforce, migrasi overlay ke `<dialog>`, ekstraksi skrip inline layout) **di luar cakupan** dan tidak boleh dikerjakan.

Sebelum menulis kode:

1. Baca `AGENTS.md` (sumber fakta proyek), `DESIGN.md` (kontrak UI), `claudes-cognitive-framework-for-laravel-development.md`, dan laporan audit `docs/results/MODERN-WEB-GUIDANCE-AUDIT-20261202.md` secara penuh. ID temuan (F-xx) di bawah merujuk ke laporan itu.
2. Bila `graphify-out/graph.json` ada, jalankan `graphify query "<pertanyaan>"` sebelum grep/read pertama.
3. Untuk setiap perubahan HTML/CSS/JS, jalankan dulu `npx.cmd -y modern-web-guidance@latest search "<topik>"` lalu `retrieve "<id>"`, dan ikuti panduannya beserta fallback-nya.
4. Jalankan `git status`. Working tree berisi banyak perubahan pengguna yang belum di-commit. **Jangan** revert, reset, stash, atau menimpa perubahan yang bukan milik tugas ini. Jangan commit atau push kecuali diminta.

## Aturan keras

- Perubahan terkecil yang memenuhi temuan. Tanpa refactor oportunistik, tanpa package npm baru, tanpa migrasi DB.
- Pertahankan route, selector JS, atribut `data-*`, event (`close-ui-dialog`, `adasi:*`), dan kontrak komponen `x-ui.*`.
- Tailwind wajib berprefix `tw:`, tanpa hex mentah (pakai token `--md-*`/`--ui-*`), ikon hanya lewat `<x-ui.icon>`.
- Setiap teks UI baru wajib punya key di `lang/en` **dan** `lang/id` (`TranslationParityTest`). Teks JS lewat `AdasiI18n`; kamus JS global harus tetap < 16 KiB.
- Jangan menjalankan `migrate`, `db:wipe`, atau suite test paralel di DB yang sama. Tes memakai MySQL `adasi_portal_test`.
- Jangan membuka ulang keputusan yang sudah diambil: `switch` tanpa polyfill dipertahankan, overlay Alpine (keputusan Q2) dipertahankan, `Cache-Control: no-store` global dipertahankan.

## Pekerjaan

### Gelombang 0 — wajib selesai dulu

| ID | Tugas | Kriteria selesai |
|---|---|---|
| F-00 | Perbaiki pelanggaran guardrail pada view baru: tambahkan `tw:min-w-0` pada kolom `col-span-*` dalam grid 12 kolom di `resources/views/dept-head/approvals/show.blade.php`, `resources/views/employee/claims/create.blade.php`, dan `resources/views/ga/settlements/form.blade.php`. Naikkan dua `<h3 … tw:text-ui-xs …>` di `resources/views/ga/claims/partials/claim-extras.blade.php` ke minimal `tw:text-ui-sm` (DESIGN.md §3.6). Berkas-berkas ini adalah pekerjaan pengguna yang belum di-commit, jadi ubah hanya kelas yang relevan | `node --test tests/js/modern-web-guidance-guardrails.test.mjs` 13/13 lulus |
| F-14 | `resources/views/purchasing/comparison/_scripts.blade.php:3406`: `[...dataRows].reverse()` → `dataRows.toReversed()` (pastikan `dataRows` memang Array; kalau NodeList, konversi tetap diperlukan). `resources/js/searchable-select.js:153`: `selectEl.innerHTML = ''` → `selectEl.replaceChildren()`. Cari `innerHTML = ''` lain dan ganti bila penerimanya elemen DOM biasa | `npx.cmd -y modern-web-guidance@latest legacy-scan resources --json` hanya menyisakan 2 temuan `switch` |

### Gelombang 1 — perbaikan cepat

| ID | Tugas | Kriteria selesai |
|---|---|---|
| F-01 | `resources/js/workspace-shell.js` `syncTopbarTitle`: pulihkan judul dinamis, misalnya `` document.title = label ? `${label} – ADASI Supplier Portal` : 'ADASI Supplier Portal' ``. Di `layouts/app.blade.php:348`, cabang non-embed memakai `@yield('title')` dengan fallback `ADASI Supplier Portal`. Cek `tests/js/workspace-shell.test.mjs` dan tes Feature yang mungkin mengunci judul lama | Tes baru/ubahan meng-assert bahwa judul berubah saat tab berganti; tes shell lulus |
| F-09 | `resources/views/components/ui/data-table.blade.php`: beri `<table>` nama aksesibel (kaitkan `aria-labelledby` ke id judul header, atau tambahkan `<caption class="tw:sr-only">` bila ada `title`). Jangan mengubah markup DataTables | `RenderedComponentTest` / `PaginationViewTest` / `DataTablesSingleSearchContractTest` lulus; tambahkan assertion nama tabel |
| F-08 | `resources/css/app.css`: di dalam blok `@media (pointer: coarse)`, set `font-size: max(1rem, 1em)` untuk `.ui-input`, `.ui-select`, `.ui-textarea`, dan input pencarian DataTables. Desktop tidak berubah | `tests/js/density-contract.test.mjs`, `typography.test.mjs`, dan guardrail lulus |
| F-12 | Ganti wrapper `role="search"` di `components/ui/filter-bar.blade.php:45,56` dan `partials/sidebar.blade.php:80` dengan elemen `<search>`. Bila wrapper adalah `<form>`, bungkus form itu dengan `<search>` dan hapus `role` | `FilterBarComponentTest`, `SidebarShellTest` lulus |
| F-18 | Seragamkan heading judul modal native ke `<h2>` (mayoritas saat ini; ada 15 `<h5 class="modal-title">`). Pertahankan kelas dan id `aria-labelledby` | grep `<h5[^>]*modal-title` = 0 |
| F-24 | Tambahkan pasangan `dvh` setelah deklarasi `100vh` di `app.css:2312, 2747, 7765, 7802, 7879, 7910`, mengikuti pola `app.css:1356-1357` | Build sukses |
| F-28 | Perbarui versi Alpine di `AGENTS.md` (Tech Stack) lalu `CLAUDE.md` menjadi versi terpasang (cek `node_modules/alpinejs/package.json`). Jangan ubah `package.json` | Teks konsisten |
| F-03 langkah 1 | `app/Http/Middleware/AddSecurityHeaders.php`: hapus `https://fonts.googleapis.com`, `https://fonts.gstatic.com`, dan `https://fonts.bunny.net` dari `font-src`/`style-src` **setelah** grep membuktikan tidak ada pemakaian (termasuk PDF, halaman error, dan `public/`) | Tes header keamanan (cari dengan `grep -rl "Content-Security-Policy" tests`) lulus |

### Gelombang 2 — aksesibilitas inti dan pengerasan

| ID | Tugas | Kriteria selesai |
|---|---|---|
| F-02 | Drawer sidebar mobile (`partials/sidebar.blade.php`, `resources/js/app.js` `toggleSidebar`/`closeMobileSidebar`/`trapSidebarFocus`). Saat `mobileOpen && !viewportIsDesktop`: `role="dialog"`, `aria-modal="true"`, dan `aria-label` (key terjemahan yang ada atau baru) pada `<aside>`, lalu `window.AdasiOverlayModality.acquire(sidebarEl)`. Saat ditutup: `release` dan hapus role. Di desktop tidak ada role dialog. Setelah `inert` bekerja, `trapSidebarFocus` boleh dihapus. Esc dan pengembalian fokus tetap berfungsi | Tes JS baru (pola `tests/js/sidebar-*.test.mjs` / overlay-modality di guardrail) membuktikan latar `inert` saat terbuka dan dilepas saat tertutup; `SidebarShellTest` lulus |
| F-05 | Migrasikan pola `tw:truncate` + `title="…"` (27 kemunculan; `grep -rnE 'truncate[^>]*title="\|title="[^>]*truncate' resources/views`) ke `data-ui-tooltip="…" data-ui-tooltip-when="overflow"` milik `AdasiTooltip`, dan jadikan elemennya fokus-able hanya bila memang terpotong (ikuti kontrak `resources/js/adasi-tooltip.js`). Hapus `title` redundan pada tombol yang sudah ber-`aria-label` di `workspace-shell.js`. Jangan sentuh `title` pada `<iframe>` | `tests/js/adasi-tooltip.test.mjs` lulus; jumlah `title="` di Blade turun dan dicatat di laporan |
| F-06 langkah 1–2 | `layouts/app.blade.php`: tambahkan `<link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>` sebelum stylesheet SweetAlert2. Petakan dependensi skrip inline terhadap `Swal`/`AdasiAlert`/`DataTable`/`Echo`; tambahkan `defer` **hanya** pada script yang tidak dipakai sinkron oleh skrip inline sesudahnya. Jangan memindahkan SweetAlert ke npm pada tugas ini | `FrontendAssetLoadingTest` lulus; smoke manual: konfirmasi AdasiAlert, DataTables, dan notifikasi Pusher tetap jalan |
| F-10 | Tambahkan subbagian **Browser Support** di `AGENTS.md` (bagian Panduan UI): "Baseline Widely available; fitur Newly available/limited boleh dipakai dengan deteksi fitur + fallback ≤ 20 baris tanpa dependensi baru". Ringkas ke `CLAUDE.md` sebagai penunjuk | Teks ada; tanpa angka baru di CLAUDE.md |
| F-11 | `AddSecurityHeaders.php`: tambahkan `Cross-Origin-Opener-Policy: same-origin-allow-popups` (respons HTML) dan `Cross-Origin-Resource-Policy: same-origin` (respons non-aset). Tambahkan header `Reporting-Endpoints` + `report-to` **hanya** bila `csp_report_uri` terkonfigurasi, dan pertahankan `report-uri`. Pastikan alur SSO/OAuth (`passport.*`, `sso.*`), iframe workspace, dan unduhan berkas tetap bekerja. Jangan ganti nama cookie sesi | Tes header + `tests/Feature/Auth/SsoAuthorizationFlowTest.php` + `WorkspaceShellSecurityTest` lulus |
| F-15 | Thumbnail lampiran di `purchasing/claims/show.blade.php:74`, `purchasing/claims/create.blade.php:125`, `purchasing/po/show.blade.php:654`, `supplier/claims/show.blade.php:70`: tambahkan `width`/`height` sesuai ukuran tampil, `loading="lazy"`, dan `decoding="async"`. Isi `alt` dengan fungsi gambar + nama file lewat key terjemahan baru (en/id). Jangan ubah template `resources/views/pdf/*` | `TranslationParityTest` lulus |
| F-22 | `components/ui/file-upload.blade.php`: ganti pemicu `div[role=button]` dengan `<button type="button">` (atau `<label for>`) di dalam area drop, pindahkan `aria-invalid` ke `<input type="file">`, dan pertahankan drag-and-drop serta event `adasi:form-errors` | Tes komponen file-upload yang ada lulus (cari di `tests/`) |

## Verifikasi wajib (jalankan berurutan, laporkan hasil nyata)

```bash
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
node --test tests/js/modern-web-guidance-guardrails.test.mjs
node --test tests/js/workspace-shell.test.mjs tests/js/adasi-tooltip.test.mjs tests/js/density-contract.test.mjs tests/js/typography.test.mjs
# plus setiap tests/js/*.test.mjs yang menyentuh file yang diubah (beri nama file eksplisit, bukan direktori)
php artisan test --filter="RenderedComponentTest|FilterBarComponentTest|SidebarShellTest|FrontendAssetLoadingTest|WorkspaceShellSecurityTest|TranslationParityTest|PaginationViewTest|DataTablesSingleSearchContractTest|SsoAuthorizationFlowTest"
npx.cmd -y modern-web-guidance@latest legacy-scan resources --json   # target: hanya 2 temuan switch
npm.cmd run build
php artisan view:cache
vendor/bin/pint --test <file PHP yang diubah>
git diff --check
graphify update .
```

Bila sebuah tes gagal, bedakan apakah kegagalan itu disebabkan perubahan Anda atau sudah ada sebelumnya. Buktikan dengan menjalankan tes yang sama pada berkas sebelum diubah (backup + `cmp`, **jangan** `git stash`). Jangan klaim lulus tanpa eksekusi.

## Laporan akhir

Tulis `docs/results/MODERN-WEB-GUIDANCE-REMEDIATION-RESULT-20261202.md` berisi:

1. Tabel per ID: status (`Selesai` / `Sebagian` / `Ditunda` + alasan), berkas yang diubah, dan bukti.
2. Hasil setiap perintah verifikasi (lulus/gagal/terblokir, dengan output ringkas).
3. Keputusan atau asumsi yang diambil, misalnya skrip mana yang tidak diberi `defer` dan alasannya.
4. Hal yang belum diverifikasi: uji pembaca layar, iOS Safari (F-08), dan browser untuk halaman terautentikasi.

Di `docs/results/MODERN-WEB-GUIDANCE-AUDIT-20261202.md`, cukup tambahkan penanda "→ ditangani di REMEDIATION-RESULT" pada baris temuan yang dikerjakan; jangan menulis ulang isi audit.

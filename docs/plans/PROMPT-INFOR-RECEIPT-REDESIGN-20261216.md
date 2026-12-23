# Execution Prompt: Redesign HTML Receipt Pages Menyerupai Infor LN

Gunakan prompt di bawah ini untuk mendelegasikan eksekusi implementasi ke agent coding lain. Pastikan companion implementation plan di [`IMPLEMENTATION-PLAN-INFOR-RECEIPT-REDESIGN-20261216.md`](./IMPLEMENTATION-PLAN-INFOR-RECEIPT-REDESIGN-20261216.md) ikut tersedia di repository.

```markdown
Tugas Anda adalah mengeksekusi redesign dua halaman HTML Receipt pada ADASI Portal Supplier (`resources/views/local-supplier/invoices/receipt.blade.php` dan `resources/views/ga/claims/receipt.blade.php`) agar menyerupai sesi single-record Infor LN (`INFOR REFERENCE/Screenshot 2026-12-12 105719.png` dan `Screenshot 2026-12-11 132701.png`), mengikuti spesifikasi lengkap di `docs/plans/IMPLEMENTATION-PLAN-INFOR-RECEIPT-REDESIGN-20261216.md`.

## 1. Fase Inisialisasi Wajib (Baca Sebelum Edit)
Sebelum menjalankan perintah implementasi atau memodifikasi file apa pun, baca dan patuhi:
1. `AGENTS.md`, `CLAUDE.md`, `claudes-cognitive-framework-for-laravel-development.md`, `DESIGN.md`, dan `resources/views/components/ui/CLAUDE.md`.
2. `docs/plans/IMPLEMENTATION-PLAN-INFOR-RECEIPT-REDESIGN-20261216.md` secara menyeluruh.
3. Inspeksi kondisi terkini file target dan test kontraknya (`app/Http/Controllers/LocalInvoiceReceiptController.php`, `app/Http/Controllers/Ga/GaController.php`, kedua view receipt, `resources/css/app.css` blok `@media print` sekitar baris 7105-7132, `resources/css/flush/record.css`, serta `tests/js/flush-surface-css.test.mjs`). Gunakan `graphify query` untuk pencarian lintas codebase sesuai aturan `CLAUDE.md`.

Catat bahwa working tree repository sudah berisi perubahan uncommitted dari pekerjaan sebelumnya. Jangan pernah menjalankan `git stash`, `git reset`, `git checkout`, `git commit`, atau `git push`, serta jangan menjalankan perintah destruktif database (`migrate:fresh`, `db:wipe`, atau truncate).

## 2. Batas Ruang Lingkup
- **In-Scope:**
  - `lang/en/local_invoice.php`, `lang/id/local_invoice.php`, `lang/en/ga.php`, `lang/id/ga.php`
  - `resources/css/flush/record.css` dan `resources/css/app.css`
  - `resources/views/local-supplier/invoices/receipt.blade.php`
  - `resources/views/ga/claims/receipt.blade.php`
  - `tests/js/flush-surface-css.test.mjs` (hapus pengecualian `/receipt\.blade\.php$/`) serta penambahan assertion regresi pada test terkait
- **Out-of-Scope (JANGAN DIUBAH):**
  - Controller (`LocalInvoiceReceiptController`, `GaController`, `ReceiptVerificationController`), `AppServiceProvider.php`, `config/portal_sessions.php`, `resources/js/app.js`
  - Template PDF Dompdf (`resources/views/pdf/local-invoice-receipt.blade.php`, `resources/views/pdf/ga-claim-receipt.blade.php`)
  - Halaman verifikasi QR publik (`resources/views/receipts/*`)

## 3. Invarian Teknis yang Wajib Terjaga
1. **Struktur Infor Single-Record (`<x-ui.record-workspace variant="single">`):**
   - Pasang `class="local-invoice-receipt"` langsung pada `<x-ui.record-workspace ...>` agar tes DOM XPath dan rule `@media print` tetap cocok.
   - Gunakan `<x-ui.page-header variant="toolbar">` dengan `:breadcrumbs` DAN `<x-slot:references>` (via `<x-ui.grid-command-item>` untuk `$resolvedDetailUrl` dan `$resolvedIndexUrl`) agar navigasi lintas 4 role tetap lolos di mode Flush maupun Card rollback (`UI_FLUSH_LAYOUT_ENABLED=false`).
   - Tempatkan maksimal 3 tombol di `<x-slot:actions>` (`2 outline + 1 primary`, tanpa `variant="ghost"`): View/Back Details (`outline`), Download (`outline`, `data-download-pdf data-no-loader`), Print Receipt (`primary`, `data-pdf-preview`, plus fallback `data-print-receipt` saat `$pdfUrl` tidak tersedia). Hapus total bar tombol duplikat di bawah card.
   - Gunakan `<aside class="ui-record-line-context">` untuk strip identitas ringkas di bawah toolbar, `<x-ui.alert tone="success" :band="true" ...>` untuk flash `session('success')` (disembunyikan saat print), satu underline tab (`:top-tabs`), `<x-ui.record-columns :count="2">` (kiri: `<x-ui.record-fields>` 8 field utama; kanan: group `Verification QR` ala `Picture`), serta `<x-ui.record-columns :count="1">` di bawah untuk `Important Notes` (group `Text`).
2. **Larangan Mutlak & Anti-Slop:**
   - Hapus seluruh `<x-ui.card>`, `tw:max-w-2xl tw:mx-auto tw:my-6`, `tw:rounded-lg` / `tw:bg-surface-container` pembungkus QR atau Notes, dan border aksen kiri tebal.
   - Ganti `tw:text-primary` pada Receipt Number menjadi `tw:text-primary-text` agar kontras di seluruh tema.
   - Jangan gunakan `tw:font-mono` (pertahankan `ui-tabular-nums`), `tw:animate-*`, em dash (`—`) pada teks UI baru, HTML di file `lang/*.php`, atau kata `Pemasok`/`Rekanan` di `lang/id/*.php`.
   - Jaga aturan `resources/css/flush/record.css`: seluruh rule berada dalam `@media screen`, prefix `html[data-surface="flush"]`, nol `!important`, nol raw hex (`#...`), dan nol `.tw\:` di luar `:where(...)`.
   - Jaga aturan `resources/css/app.css`: nol `font-size` literal `px` (wajib `rem` / `var(--ui-font-size-*)`), definisikan `--ui-qr-paper: #FFFFFF;` pada `:root` untuk menjaga quiet-zone QR tetap terbaca di Dark Mode, berikan fallback rapi Card mode untuk `.ui-record-line-context` / `.ui-receipt-*`, serta perluas `@media print` untuk menyembunyikan toolbar/tab/alert dan menjaga layout cetak 2 kolom + catatan.
3. **Kontrak Tes Regional & Standalone:**
   - Pada `local-supplier/invoices/receipt.blade.php`, DILARANG memperkenalkan `$regionalFormatter`; pertahankan `@bizdt(...)`, `number_format(..., 0, ',', '.')`, serta `@include('local-invoices.scripts')` setelah workspace.
   - Pada `ga/claims/receipt.blade.php`, seluruh 8 field utama wajib berada di dalam `<dl>` PERTAMA pada halaman (jangan membuat `<dl>` tambahan di `Important Notes` atau sebelumnya), pertahankan `$regionalFormatter->fixedDate(...)`, `number_format(..., 0, ',', '.')`, `$regionalFormatter->businessTime(...)`, `$resolvedDetailUrl`/`$resolvedIndexUrl` fallback, dan guard `@if(isset($qrCode))` agar render standalone tanpa controller tetap sukses.

## 4. Urutan Kerja & Gate Verifikasi Wajib
Kerjakan secara berurutan per fase:
1. Update 4 file lokalisasi (`lang/{en,id}/{local_invoice,ga}.php`).
2. Update `resources/css/flush/record.css` dan `resources/css/app.css`.
3. Update `resources/views/local-supplier/invoices/receipt.blade.php` dan `resources/views/ga/claims/receipt.blade.php`.
4. Hapus pengecualian `/receipt\.blade\.php$/` di `tests/js/flush-surface-css.test.mjs`, lalu tambah/perbarui Feature test untuk kontrak Workspace Infor, Card-mode fallback (`UI_FLUSH_LAYOUT_ENABLED=false`), Dark Mode QR frame, serta GA standalone render.
5. Jalankan verifikasi lengkap setelah perubahan final (WAJIB run `npm.cmd run build` sebelum `node --test`):
   - `npm.cmd run build`
   - `php artisan view:cache`
   - `node --test tests/js/flush-surface-css.test.mjs tests/js/text-contrast.test.mjs tests/js/button-governance.test.mjs tests/js/typography.test.mjs tests/js/record-workspace.test.mjs tests/js/modern-web-guidance-guardrails.test.mjs tests/js/tailwind-build.test.mjs tests/js/pdf-viewer.test.mjs`
   - `php artisan test tests/Feature/LocalInvoice/LocalInvoiceReceiptNavigationTest.php tests/Feature/Ga/GaClaimReceiptNavigationTest.php tests/Feature/RegionalInvoiceDetailCalendarTest.php tests/Feature/RegionalGaClaimDisplayTest.php tests/Feature/Timezone/LocalInvoiceViewTimezoneTest.php tests/Feature/LocalInvoice/LocalInvoiceTest.php tests/Feature/Pdf/PdfInlineAndNoBlankTargetTest.php tests/Feature/Ui/RecordWorkspaceComponentTest.php tests/Feature/RouteContractTest.php tests/Unit/TranslationContentTest.php tests/Feature/WorkspaceShellRouteClassificationTest.php tests/Feature/Ui/FlushSurfaceComponentsTest.php tests/Feature/Ui/FlushSurfaceFlagTest.php tests/Feature/Ui/SessionBandTest.php`
   - `vendor/bin/pint --test` pada file PHP yang diubah, `git diff --check`, serta `graphify update .` bila graf proyek aktif.
6. Bila server lokal & browser tersedia, lakukan verifikasi visual lintas state (Flush Light `1440x900`, Flush Dark, Mobile `390x844`, Card Rollback `UI_FLUSH_LAYOUT_ENABLED=false`, dan Print preview).

## 5. Kontrak Laporan Akhir
Jika ada tes atau build yang gagal karena regresi dari perubahan Anda, perbaiki sebelum berhenti. Jangan melaporkan tes yang tidak dijalankan atau kegagalan pre-existing sebagai lulus; laporkan ringkasan file yang diubah, keputusan desain, hasil verbatim setiap perintah verifikasi, dan hal yang tidak diverifikasi (bila ada).
```

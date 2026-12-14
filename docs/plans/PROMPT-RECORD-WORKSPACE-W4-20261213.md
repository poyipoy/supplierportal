# Misi: Redesign halaman detail ADASI ke pola Infor LN, Wave 4 (Master/Admin)

Balas dalam Bahasa Indonesia. Baca dulu `AGENTS.md`, `CLAUDE.md`, `claudes-cognitive-framework-for-laravel-development.md`, `DESIGN.md`, dan `resources/views/components/ui/CLAUDE.md`. Ikuti aturan graphify di `CLAUDE.md`.

W1 (Import), W2 (Local/Finance), dan W3 (GA/Payment) sudah selesai. Halaman detail DRP ditangani agent lain: **jangan sentuh** view `*/drp/*` dan `FinanceDetailLocalGrids::*DrpGroupItems`.

Prinsip: **"INTINYA ADALAH INFOR"**. Cocokkan dengan screenshot di `INFOR REFERENCE/` (mulai dari `Screenshot 2026-12-11 132750.png` dan `132701.png`), dan adaptasikan hanya fungsi bisnis yang sudah ada.

## Cakupan W4

| Halaman | View (di `resources/views/`) |
|---|---|
| Vendor Finance | `finance/vendors/show.blade.php` |
| Vendor Lokal Purchasing | `purchasing/local-vendors/show.blade.php` |
| Departemen | `departments/show.blade.php` |
| Registrasi supplier | `supplier-registrations/show.blade.php` |
| Maintenance | `admin/maintenance/show.blade.php` |
| PR admin | `admin/requisitions/show.blade.php` |
| Pengumuman / Informasi | `supplier/announcements/show.blade.php`, `local-supplier/information-show.blade.php` |

**Jangan dimigrasikan:** `conversations/show` dan `supplier/company-profile/show`.

## Aturan yang tidak boleh dilanggar

- Fungsi bisnis, route, otorisasi, form, selector JavaScript, dan id yang dituntut test tetap sama. Hash `#sec-*` lama (bila ada) tetap membuka tab yang benar.
- Pakai `<x-ui.record-workspace>`, `record-pane`, `record-columns`, `record-fields`, `record-field`, dan `<x-ui.page-header variant="toolbar" menu-id="...">`.
- `menu-id` deterministik. Label tanpa ":" (komponen yang menambahkannya).
- Teks baru ada di `lang/en` dan `lang/id`. Angka dan tanggal lewat `$regionalFormatter`/`BusinessTime`.
- Maksimal 3 tombol aksi; referensi dan aksi lain masuk slot References/menu.
- Jangan menambah cabang markup card-mode baru; cabang card yang ada tetap byte-identik.
- Jangan ubah gaya global record (`record.css`). Perbedaan berikut **belum disetujui**: nilai field berkotak abu-abu, hilangnya tombol Back, ikon toolbar tambahan.

## Pelajaran dari W3 (terapkan sejak awal)

1. Di workspace shell, judul dan chip status toolbar tersembunyi. Setiap record wajib punya field **Status** yang terlihat di grup Control.
2. Tab dokumen memakai `<x-ui.ag-grid variant="detail" mode="local" drill-action="detail">` (contoh builder: `MmtSatelliteLocalGrids::gaClaimDocuments`), bukan daftar kartu.
3. Toolbar harus satu baris: jangan menaruh select atau picker di toolbar.
4. **Hindari dua panel yang merepotkan.** Masukan pengguna: blok "General | Control" kedua di panel bawah plus tiga scrollbar membuat bingung. Panel bawah berisi grid atau daftar, bukan blok field kedua. Tanpa satelit yang berarti, pakai `variant="single"` (contoh: `finance/vouchers/show`).
5. Baris grid yang punya halaman detail memakai panah drill di samping checkbox (`drill-action="detail"`; aksi hanya dari server dan sesuai policy).
6. **URL di payload grid wajib relatif** (`PortalPath::routePath`). `route()` absolut menghasilkan 500 karena host `APP_URL` memakai garis bawah, dan harness di `127.0.0.1` tidak menangkapnya.
7. Navigasi First/Prev/Next/Last: panggil `PurchasingNavigation::rememberRowWindow()` di daftar asal, `recordWindowNavigation()` di `show`, lalu teruskan `:record-nav`. Halaman tanpa daftar tidak perlu.
8. Saat memindahkan markup, bandingkan key terjemahan, route, id, `name`, dan form dengan versi sebelum diubah. Pastikan tidak ada yang hilang.

## Keselamatan kerja

- Working tree berisi banyak perubahan belum di-commit. Jangan `git stash`, `reset`, `checkout`, commit, atau push. Agent lain mungkin mengedit bersamaan: cek `git status` dan jangan menimpa perubahan orang lain.
- Jangan `migrate`, `db:wipe`, atau truncate DB aplikasi.
- Jangan jalankan dua suite test sekaligus (cek proses `php.exe` dulu). Jangan `view:cache` atau `npm run build` saat suite berjalan.
- Hook GateGuard menolak edit pertama per file sampai fakta disebutkan. Sebutkan faktanya lalu ulangi; jangan matikan hook.
- Hentikan hanya proses yang kamu jalankan sendiri.

## Verifikasi

1. Sebelum mengubah, catat test yang membaca setiap view target dan jalankan sebagai baseline.
2. Setelah mengubah: test terkait, `TranslationParityTest`, `TranslationContentTest`, `node --test tests/js/flush-surface-css.test.mjs tests/js/record-workspace*.test.mjs`, `vendor/bin/pint --test` pada file PHP yang berubah, `php artisan view:cache`, `npm.cmd run build`, `git diff --check`.
3. Cek browser pada 1366×768 untuk setiap halaman dan role yang relevan (status terlihat, toolbar satu baris, grid terisi, splitter lewat keyboard, tanpa error console), bandingkan dengan `INFOR REFERENCE/`.
4. `graphify update .`

## Laporan akhir lalu BERHENTI

Empat kelompok: (a) terverifikasi otomatis, (b) terverifikasi di browser, (c) kegagalan yang sudah ada sebelumnya beserta buktinya, (d) belum diverifikasi. Sebutkan juga halaman tanpa navigasi record. Jangan lanjut ke P6 (konsolidasi `bindPaneSplitter()`, `DESIGN.md` §6.4, `AGENTS.md`/`CLAUDE.md`, `DetailPageRecordWorkspaceContractTest`) tanpa persetujuan.

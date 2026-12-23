# Handoff Codex Wave 2 - Ruang Negosiasi

Tanggal 21 Desember 2026. Implementasi Codex NEG-27, NEG-29, NEG-30 dan integrasi lokal NEG-33. Handoff Claude dan Gemini, rencana dua wave, serta hasil QA browser dirujuk dari [progres utama](NEGOTIATION-WORKSPACE-PROGRESS.md).

## Perubahan

- Inbox Purchasing/Supplier memperoleh status efektif, giliran, versi, deadline, nilai, QBE, saved views, serta prioritas giliran sendiri. Query proyeksi menghindari N+1 SLA pada 5 dan 50 percakapan. Drawer menggunakan state/sync/send queue/composer bersama, mempertahankan read receipt, memulihkan draf saat pause, meminta konfirmasi saat membuang draf, dan mengarahkan aksi mengikat ke workspace penuh. Flag off menjalankan jalur legacy.
- Bukti XLSX lima lembar dapat diminta dari workspace atau daftar Admin. `ExportDispatcher` mengaudit dispatch dalam transaksi yang sama, worker dan download memeriksa ulang izin, audit rusak tetap ditandai dalam workbook, semua sel teks disanitasi. Purchasing memilih internal, supplier hanya eksternal, metadata sesi hanya Admin. Lampiran dicatat sebagai nama dan SHA-256.
- Suite keamanan mengambil daftar route dari router, menguji autentikasi/CSRF, role dan scope, peserta yang dicabut, auditor, serta XSS dan field browser yang tidak sah. Otorisasi approval dilakukan sebelum pemeriksaan state. Route percakapan bersama membutuhkan role Purchasing atau Supplier.
- AGENTS.md, CLAUDE.md, DESIGN.md dan panduan operasi melengkapi implementasi Claude/Gemini. Tidak ada perubahan .env, data aplikasi, commit atau package.

## Bukti eksekusi

- Baseline `tests/Feature/Negotiation` dan `tests/Unit/Negotiation` 162 tes / 1.721 asersi. Full integrasi pada MySQL 8.0.30 privat 9338, `NEGOTIATION_CONCURRENCY_ROUNDS=1`, hasil 191 tes / 2.761 asersi lulus. Claude menjalankan 10 ronde pada MySQL dan MariaDB, 8 tes / 2.431 asersi masing-masing.
- RED awal grid (status null dan query 30 menjadi 210), route bukti belum tersedia, pemeriksaan CSRF sebelum kernel diinisialisasi, kesalahan kompilasi Blade, filter tanggal fixture auditor, fixture jalur unduhan di luar namespace `exports/`. Semua diperbaiki sesuai kontrak. Uji terakhir `NegotiationSecurityTest` dan `NegotiationEvidenceExportTest` 8 tes / 642 asersi lulus, termasuk unduh pemilik dan audit rusak seq 1. Uji giliran approval kedaluwarsa ditambahkan saat review; fixture awal gagal karena status/turn dilindungi mass assignment, kemudian final ConversationGridTest lulus 4/39.
- Node 39 tes lulus termasuk composer drawer nyata di DOM tiruan. Build Vite lulus dengan warning ukuran chunk, view:cache dan daftar route negosiasi lulus. Pint file Codex lulus. Git diff --check terarah lulus; global masih melaporkan trailing whitespace yang sudah tercatat pada `resources/css/app.css:15381`.
- Regresi lintas modul 138 tes/82.811 asersi, 137 lulus dan satu gagal pada `MaintenanceModuleRegistryTest` (`grid-record-detail.show`), sama dengan baseline. Tiga deprecation PHPUnit. Graphify update exit 0 dua kali, terakhir 35.324 node. Instance MySQL privat telah dihentikan.

## Gate operasional

Uji browser workspace Gemini memakai demo terisolasi dan lulus alur hingga PO, audit, keyboard/axe, offline serta fallback polling. Browser drawer terintegrasi belum diverifikasi karena peluncuran demo sebelumnya ditolak pemeriksaan otomatis tool. Approval di browser, file unduhan nyata di browser, pembaca layar fisik, Pusher aktif dan target p95 staging belum diverifikasi. Verifikasi staging/hosting dan CI deep dua engine memerlukan operator sesuai [panduan](../guides/NEGOTIATION-WORKSPACE.md). Flag runtime default false sampai gate dipenuhi. Kegagalan copy inventory sudah tercatat sebelum tugas ini; tidak dibenahi di luar cakupan.

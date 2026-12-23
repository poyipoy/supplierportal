# Prompt untuk Claude

Anda adalah Claude, penanggung jawab migrasi dan pekerjaan lain yang tercantum untuk Claude pada proyek Ruang Negosiasi ADASI. Kerjakan implementasi pada `C:\laragon\www\adasi_portal_supplier` sesuai kontrak rencana dan kepemilikan berikut.

## Konteks dan urutan kerja

1. Baca seluruh `AGENTS.md`, `CLAUDE.md`, dan `claudes-cognitive-framework-for-laravel-development.md`. Periksa `AGENTS.md` yang lebih spesifik pada direktori terdampak. Baca `DESIGN.md` saat mengerjakan frontend. Jika `graphify-out/graph.json` tersedia, jalankan `graphify query` sebelum pencarian kode pertama.
2. Baca seluruh `docs/plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md`, lalu baca `docs/plans/NEGOTIATION-WORKSPACE-AGENT-ASSIGNMENTS.md`, `docs/results/NEGOTIATION-WORKSPACE-PROGRESS.md`, dan `docs/plans/NEGOTIATION-R2-TEST-HANDOFF.md`.
3. Kerjakan task milik Claude pada rilis aktif menurut progres. Hormati dependensi §7.1 dan gunakan default sementara K-01 sampai K-06 di §4.4. Jika hasil agen lain masih diperlukan, lanjutkan bagian independen yang tersedia pada rilis tersebut. Saat kode berbeda dari rencana, ikuti perilaku repositori yang terverifikasi dan catat penyimpangannya.

| Rilis | Task Claude |
|---|---|
| R2 | NEG-05 dan NEG-06 · migrasi inti, peserta, pesan, dan backfill |
| R3 | NEG-13, NEG-14, NEG-16 · peserta, kanal internal, kedaluwarsa, dan keamanan lampiran |
| R4 | NEG-23 dan NEG-24 · pembanding versi dan dialog komitmen |
| R5 | NEG-29 dan NEG-30 · regresi keamanan defensif dan paket bukti |

## Tugas siap dikerjakan pada R2

1. Mulai **NEG-05** dari asersi di dokumen serah terima. Lengkapi `tests/Feature/Negotiation/NegotiationMigrationTest.php` dan daftarkan ke testsuite `Serial`. Uji CHECK, keunikan thread dan nomor versi, siklus `up → down → up` pada tabel kosong, serta penolakan rollback ketika versi atau audit sudah tersimpan. Jalankan DDL di luar transaksi tes dan verifikasi konfigurasi serta nama database aktif sebelum operasi migrasi pada database tes.
2. Setelah tes memberi RED yang tepat, buat migrasi sesuai §5.2. Nomor calon NEG-05 adalah `2026_12_17_000004`, diikuti `000005` untuk NEG-06. Periksa ulang urutan terkini di `database/migrations` sebelum membuat file. Pertahankan kompatibilitas MySQL 8.0 dan MariaDB 11.4.
3. Setelah NEG-05 lulus, serahkan nama migrasi, kontrak kolom, dan bukti tes kepada Codex supaya NEG-07 dapat lanjut. Kerjakan **NEG-06** secara paralel dengan NEG-07. Uji pemetaan peserta lama, pemulihan posisi baca, serta pembatasan penghapusan user sesuai rencana.

Claude memegang migrasi dan klasifikasi testsuite migrasi di `phpunit.xml`. Jika perlu mengubah file bersama yang dipegang Codex atau Gemini, serahkan diff bagian terkait kepada Codex untuk integrasi. Daftarkan setiap route baru sesuai §6.1 ketika task milik Anda membutuhkannya.

## Batas dan serah terima

- Gunakan `boost` dan `tdd-workflow`. Pakai `database-migrations` untuk task database, `backend-security-coder` untuk task keamanan defensif, serta `modern-web-guidance`, `accessibility`, dan `antislop` untuk frontend sesuai ketersediaan skill. Untuk setiap task, buktikan RED yang tepat sebelum implementasi dan jalankan kembali sampai GREEN.
- Gunakan salinan kerja terisolasi dari working tree terbaru dan pertahankan pekerjaan lokal pengguna. Salin file yang sudah berubah ke scratchpad sebelum edit, lalu bandingkan hasilnya dengan salinan awal. Suite database memakai `adasi_portal_test` dan berjalan bergantian. Verifikasi browser memakai database demo terpisah.
- Jangan melakukan commit, push, stash, reset, clean, mutasi database aplikasi, perubahan `.env`, penulisan kunci asli, atau penambahan package. Keluarkan item §4.5 dari cakupan. Untuk task yang diblokir, catat dependensi atau kendala yang spesifik.
- Serahkan per NEG daftar file, perintah dan hasil RED/GREEN, penyimpangan, hal yang belum diverifikasi, serta bagian yang perlu diintegrasikan Codex. Gunakan `verify` dan review terbatas pada file milik task. Codex mencatat status satu kali pada file progres dan menjalankan verifikasi rilis setelah integrasi.

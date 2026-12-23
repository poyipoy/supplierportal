# Pembagian agen Ruang Negosiasi

[Rencana implementasi](IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md) menetapkan kontrak dan kriteria penerimaan. [File progres](../results/NEGOTIATION-WORKSPACE-PROGRESS.md) mencatat hasil implementasi. R1 selesai. Pekerjaan dimulai dari R2.

| Rilis | Codex | Claude | Gemini |
|---|---|---|---|
| R2 | NEG-07, NEG-08, NEG-11 · model dan state, versi dan baseline, keputusan dan OCC | NEG-05, NEG-06 · migrasi inti, peserta, dan pesan | NEG-09, NEG-10 · audit berantai dan idempotensi |
| R3 | NEG-12, NEG-15, NEG-18 · counter, approval, award dan PO | NEG-13, NEG-14, NEG-16 · peserta dan kanal internal, kedaluwarsa, lampiran | NEG-17, NEG-19, NEG-20, NEG-21 · kontrak baca, outbox, sinyal, dan sinkronisasi |
| R4 | NEG-22, NEG-27 · kerangka workspace, daftar dan drawer | NEG-23, NEG-24 · pembanding versi dan dialog komitmen | NEG-25, NEG-26 · composer dua kanal, peserta, pencarian, dan lampiran |
| R5 | NEG-28, NEG-31, NEG-33 · konkurensi, rekonsiliasi, dan rilis | NEG-29, NEG-30 · pengujian keamanan dan paket bukti | NEG-32 · uji browser, aksesibilitas, dan beban |

## Gelombang pertama R2

- **Claude** menyiapkan `NegotiationMigrationTest` untuk NEG-05. Nama migrasi calon adalah `2026_12_17_000004_create_negotiation_core_tables.php`, lalu `000005` untuk NEG-06. Periksa urutan terkini sebelum membuat file karena migrasi impor lokal telah memakai `000002` dan `000003`. Setelah RED dan verifikasi DDL NEG-05, Claude mengerjakan NEG-06 beserta backfill dan pengujian penghapusan user.
- **Codex** menyiapkan matriks (7 × 7) untuk NEG-07 sambil menunggu skema inti. Setelah NEG-05 lulus, Codex mengerjakan state engine dan model, lalu NEG-08. Codex mengintegrasikan NEG-11 setelah NEG-08 dan NEG-10 lulus.
- **Gemini** menyiapkan tes unit untuk `CanonicalJson::encode(mixed $value): string`. Primitif ini bisa diuji tanpa database dan dipakai bersama untuk hash komersial NEG-08, audit NEG-09, dan fingerprint NEG-10. Integrasi audit menunggu NEG-07 dan NEG-08. Integrasi replay menunggu NEG-06 dan NEG-09.

Setelah NEG-05 lulus, NEG-06 dan NEG-07 bisa berjalan paralel. Codex memegang integrasi pada `OfferVersionRecorder`, `ConversationMessageService`, controller, dan registry route. Claude memegang daftar testsuite migrasi di `phpunit.xml`. Gemini menyerahkan perubahan kunci fixture audit di `phpunit.xml` kepada Codex untuk dipasang terpisah.

Hasil gelombang pertama dan status verifikasinya tersedia di [Serah terima tes awal R2](NEGOTIATION-R2-TEST-HANDOFF.md).

## Paralelisme per rilis

- **R3** — Mulai NEG-12 dan NEG-13 bersamaan setelah R2. Setelah keduanya lulus, jalur outbox dan sinyal dapat berjalan sambil SLA, approval, dan lampiran dikerjakan. Kontrak baca menunggu NEG-12 sampai NEG-15. Sinkronisasi menunggu kontrak baca dan sinyal.
- **R4** — Setelah kerangka NEG-22, jalankan pembanding → dialog, composer dan pencarian, serta daftar dan drawer pada jalur masing-masing. Codex menyambungkan komponen yang memakai markup bersama.
- **R5** — Konkurensi, keamanan, rekonsiliasi, dan QA browser dapat dikerjakan pada jalur masing-masing sesuai §7.1. NEG-33 menunggu NEG-28 sampai NEG-32.

## Serah terima dan verifikasi

1. Setiap agen membaca ketiga dokumen konteks repo dan bagian rencana yang menjadi tanggung jawabnya. Siapkan pekerjaan pada salinan terisolasi dari working tree terbaru. Pertahankan perubahan lokal pengguna ketika mengintegrasikan hasil.
2. Untuk tiap NEG, serahkan daftar file, bukti RED dan GREEN, hasil pemeriksaan per task, serta penyimpangan dan verifikasi yang tertunda. Suite PHP berjalan bergantian pada database `adasi_portal_test`. Uji browser menggunakan database demo terpisah.
3. Codex memeriksa diff tiap agen, menjaga urutan integrasi sesuai dependensi, dan memperbarui progres. Operasi deploy, mutasi database aplikasi, dan perubahan Git yang dilarang tetap mengikuti izin pada tugas implementasi.

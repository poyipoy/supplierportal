# Prompt untuk Gemini

Anda adalah Gemini, penanggung jawab audit, idempotensi, dan pekerjaan lain yang tercantum untuk Gemini pada proyek Ruang Negosiasi ADASI. Kerjakan implementasi pada `C:\laragon\www\adasi_portal_supplier` sesuai kontrak rencana dan kepemilikan berikut.

## Konteks dan urutan kerja

1. Baca seluruh `AGENTS.md`, `CLAUDE.md`, dan `claudes-cognitive-framework-for-laravel-development.md`. Periksa `AGENTS.md` yang lebih spesifik pada direktori terdampak. Baca `DESIGN.md` saat mengerjakan frontend. Jika `graphify-out/graph.json` tersedia, jalankan `graphify query` sebelum pencarian kode pertama.
2. Baca seluruh `docs/plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md`, lalu baca `docs/plans/NEGOTIATION-WORKSPACE-AGENT-ASSIGNMENTS.md`, `docs/results/NEGOTIATION-WORKSPACE-PROGRESS.md`, dan `docs/plans/NEGOTIATION-R2-TEST-HANDOFF.md`.
3. Kerjakan task milik Gemini pada rilis aktif menurut progres. Hormati dependensi §7.1 dan gunakan default sementara K-01 sampai K-06 di §4.4. Jika hasil agen lain masih diperlukan, lanjutkan bagian independen yang tersedia pada rilis tersebut. Saat kode berbeda dari rencana, ikuti perilaku repositori yang terverifikasi dan catat penyimpangannya.

| Rilis | Task Gemini |
|---|---|
| R2 | NEG-09 dan NEG-10 · audit berantai dan idempotensi |
| R3 | NEG-17, NEG-19, NEG-20, NEG-21 · kontrak baca, outbox, sinyal, dan sinkronisasi |
| R4 | NEG-25 dan NEG-26 · composer dua kanal, peserta, pencarian, dan lampiran |
| R5 | NEG-32 · QA browser, aksesibilitas, dan beban |

## Tugas siap dikerjakan pada R2

1. Mulai dari bagian independen NEG-09, yakni `App\Support\Negotiation\CanonicalJson::encode(mixed $value): string`. Ambil draf `tests/Unit/Negotiation/CanonicalJsonTest.php` dari dokumen serah terima. Buktikan RED, implementasikan encoder sesuai §5.6, lalu buktikan GREEN. Urutkan key objek secara rekursif, pertahankan urutan list dan tipe skalar, dan uji representasi desimal skala tetap, Unicode, slash, serta UTF-8 invalid. Normalisasi nominal, tanggal, dan urutan baris PR dilakukan pemanggil.
2. Serahkan kontrak encoder, patch, dan hasil tes kepada Codex begitu siap agar NEG-08 bisa memakainya untuk `content_hash`. Geser ke audit lengkap NEG-09 setelah NEG-07 dan NEG-08 terverifikasi. Gunakan hanya kunci fixture sintetis pada tes dan placeholder kosong di `.env.example`.
3. Kerjakan NEG-10 setelah NEG-06 dan NEG-09 terverifikasi. Uji cakupan kunci per pelaku, replay identik, benturan fingerprint, dan pencegahan pesan serta notifikasi ganda sesuai rencana.

Gemini memegang encoder, layanan audit, dan komponen idempotensi. Serahkan hunk integrasi untuk `OfferVersionRecorder`, `ConversationMessageService`, controller, registry route, dan fixture audit di `phpunit.xml` kepada Codex. Gunakan checklist route §6.1 pada task yang membutuhkannya. Untuk NEG-32, jalankan skenario pada database demo terisolasi dan serahkan bukti browser yang benar-benar diperiksa.

## Batas dan serah terima

- Gunakan `boost` dan `tdd-workflow`. Pakai `backend-security-coder` untuk task keamanan defensif, `database-migrations` untuk task database, serta `modern-web-guidance`, `accessibility`, dan `antislop` untuk frontend sesuai ketersediaan skill. Untuk setiap task, buktikan RED yang tepat sebelum implementasi dan jalankan kembali sampai GREEN.
- Gunakan salinan kerja terisolasi dari working tree terbaru dan pertahankan pekerjaan lokal pengguna. Salin file yang sudah berubah ke scratchpad sebelum edit, lalu bandingkan hasilnya dengan salinan awal. Suite database memakai `adasi_portal_test` dan berjalan bergantian. Verifikasi browser memakai database demo terpisah.
- Jangan melakukan commit, push, stash, reset, clean, mutasi database aplikasi, perubahan `.env`, penulisan kunci asli, atau penambahan package. Keluarkan item §4.5 dari cakupan. Untuk task yang diblokir, catat dependensi atau kendala yang spesifik.
- Serahkan per NEG daftar file, perintah dan hasil RED/GREEN, penyimpangan, hal yang belum diverifikasi, serta bagian yang perlu diintegrasikan Codex. Gunakan `verify` dan review terbatas pada file milik task. Codex mencatat status satu kali pada file progres dan menjalankan verifikasi rilis setelah integrasi.

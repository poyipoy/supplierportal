# Ruang Negosiasi dalam dua wave

Mulai Wave 1 setelah penutupan R2 tercatat di [file progres](../results/NEGOTIATION-WORKSPACE-PROGRESS.md). [Rencana awal](IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md) menentukan perilaku, skema, izin, nama route, dan kriteria penerimaan. Dua wave menggabungkan NEG-12–33 menjadi enam jalur kerja. Tiga agen mulai bersamaan pada awal setiap wave dan mengintegrasikan hasil saat kontrak lintas jalur siap.

| Wave | Codex | Claude | Gemini |
|---|---|---|---|
| 1 | ACL peserta, lampiran, dan kontrak baca (NEG-13, 16, 17) | Counter, expiry, approval, dan award/PO (NEG-12, 14, 15, 18) | Outbox, Pusher, sinkronisasi, dan kerangka workspace (NEG-19–22) |
| 2 | Grid/drawer, paket bukti, tes keamanan, dan integrasi rilis (NEG-27, 30, 29, 33) | Konkurensi, metrik/rekonsiliasi, dan panduan operasi (NEG-28, 31, bagian deploy NEG-33) | Pembanding, dialog, composer, pencarian/lampiran, dan QA browser (NEG-23–26, 32) |

## Wave 1

- **Codex** memulai ACL peserta dan visibilitas kanal dari §3.4, lalu attachment. Tangani percakapan dan read cursor yang berubah antara backfill R2 dan aktivasi ACL, serta isi peserta dari event pembuatan percakapan baru. Siapkan cursor, comparator, dan presenter NEG-17 paralel dengan pengerjaan status domain. Kaitkan izin final setelah menerima kontrak Claude. Codex memiliki model/policy peserta dan pesan, controller, presenter, wrapper chat, serta semua registrasi route dan scheduler.
- **Claude** mulai NEG-12 dari transaksi keputusan, idempotensi, dan perekam versi R2. Lanjutkan expiry dan SLA. Sambungkan approval setelah Codex menyerahkan API peserta. Selesaikan award/PO termasuk pivot per quotation. Claude memiliki service domain, SLA/setting Admin, migrasi pivot, serta view PO. [Prompt Claude Wave 1](PROMPT-NEGOTIATION-WAVE-1-CLAUDE.md)
- **Gemini** mulai dari relay, event, dan tes job database. Kerjakan sync client dengan fixture §5.3–5.4 sambil menunggu endpoint. Buat view workspace dan asset baru. Gemini memiliki job/event, konfigurasi preferensi terkait, layout/shell JS, dan modul negosiasi. [Prompt Gemini Wave 1](PROMPT-NEGOTIATION-WAVE-1-GEMINI.md)

| Serah terima | Hasil siap pakai |
|---|---|
| Codex → Claude dan Gemini | API anggota aktif dan policy, visibilitas pesan, aturan pencabutan akses, serta penerima internal. Membuka integrasi approval dan pengiriman relay. |
| Gemini → Codex dan Claude | API enqueue, referensi audit/pesan dan uji rollback. Pemilik produsen memasang enqueue di dalam transaksi bisnis dan menghapus pengiriman ganda di file miliknya. |
| Claude → Codex dan Gemini | Kontrak transisi, izin per aksi, versi, tipe pesan/audit, expiry, approval, dan award. Codex memakai kontrak ini untuk state JSON dan presenter SLA. |
| Codex → Gemini | Endpoint, payload state/version/message per peran, cursor, dan header final. Gemini menjalankan test integrasi terhadap endpoint nyata, termasuk render pembeli, supplier, dan percakapan PO. |
| Gemini → Codex untuk Wave 2 | Kontrak mount/teardown sync dan composer per root, URL endpoint, peran, ID percakapan, callback pesan, dan getter versi. Sertakan fixture drawer untuk tes integrasi Wave 2. |

Claude memasang hook relay di submit supplier, recorder, dan aksi domain. Codex memasang hook di jalur kirim chat dan wrapper lama yang menulis pesan sendiri. Satu aksi masuk antrean relay satu kali, termasuk T07 yang menulis dua audit. Handoff dibuat segera setelah kontrak tersedia.

**Gerbang Wave 1.** NEG-12–22 terintegrasi dan kriteria penerimaan rencana awal tercatat. Jalankan tes domain, ACL, attachment, outbox, Pusher signal, baca, render, dan registry serta build. Uji bahwa rollback membersihkan file/job, ACL berlaku di tampilan lama, dan lock memakai urutan PR → PR items → quotation → thread → conversation. Pertahankan flag produksi mengikuti §5.5 dan §8.

## Wave 2

Prompt siap pakai untuk [Claude](PROMPT-NEGOTIATION-WAVE-2-CLAUDE.md) dan [Gemini](PROMPT-NEGOTIATION-WAVE-2-GEMINI.md). Baca status integrasi Wave 1 pada file progres sebelum memulai.

- **Codex** memulai grid/drawer (NEG-27) dan paket bukti (NEG-30). Drawer memakai kontrak mount composer dari Gemini. Evidence memakai asinkron export, batas visibilitas per peran, SHA-256 lampiran, dan verifikasi rantai saat dibuat. K-02 membatasi IP/UA ke Admin. Jalankan NEG-29 setelah route evidence lengkap, dengan daftar harapan yang gagal bila ada route baru belum tercakup. Codex menggabungkan hasil NEG-33 dan memperbarui dokumen root.
- **Claude** menjalankan NEG-28 dengan proses/koneksi nyata untuk enam race, masing-masing 10 kali di MySQL dan MariaDB. Pakai testsuite Serial dan periksa audit serta cursor. NEG-31 menambah metrik periode bisnis, rekonsiliasi read-only, dan log durasi relay serta 409 tanpa isi pesan. Claude menyiapkan panduan operasi NEG-33 untuk worker, rotasi kunci, baseline, DLQ, dan rollback.
- **Gemini** mengerjakan pembanding sebelum dialog (NEG-23→24), composer peserta dan pencarian/lampiran (NEG-25/26), lalu QA NEG-32 bersama Codex setelah grid/drawer siap. Verifikasi dua profil browser, fallback Pusher dan reconnect, keyboard, pembaca layar, zoom 400%, reduced motion, serta 2.000 pesan dan 20 versi. Pisahkan hasil demo lokal, staging p95, dan latensi Pusher.

**Gerbang rilis.** Jalankan tes §7.2 dan CI deep di kedua engine, build, review terfokus, rollback flag di staging, rekonsiliasi, verifikasi audit, dan cek hosting untuk TLS, enkripsi, backup, dan worker. Catat verifikasi eksternal yang belum dapat dijalankan dan langkah yang memerlukan operator. Versi, OCC, audit, dan ACL tetap berlaku saat flag UI dicabut. Untuk kebocoran kanal internal, tutup modul import.chat lewat Maintenance hingga perbaikan terverifikasi.

Flag workspace dan counter tetap mati di produksi sampai NEG-28, NEG-29, dan NEG-32 lulus. Di demo dan staging, verifikasi v1 → counter v2 → supplier menerima sebagai v3 → setuju → award → PO, termasuk fallback Pusher, jaringan putus, dan sesi kedaluwarsa. Ukur target p95 state/latest <300 ms, pesan tampil <2 detik dengan sinyal, dan <7 detik tanpa sinyal.

## Cara kerja bersama

- Gunakan working tree yang ada dan backup file dirty ke scratchpad sebelum edit. Jangan commit, push, stash, reset, clean, mengubah .env, menyentuh database aplikasi, atau menambah package.
- Pakai giliran tes PHP untuk adasi_portal_test, termasuk worker concurrency dan suite migrasi. Verifikasi proses tes dan koneksi DB sebelum mulai. Demo browser memakai database terpisah. Kerjakan unit tanpa DB, edit, dan cek statis saat jalur lain memegang giliran tes.
- Codex memegang satu penulis untuk registry route, console, menu, hashid, domain, maintenance, Workspace Shell, SessionLifecycle, dan limiter. Serahkan manifest berisi method, URI, name, flag, role/policy, hashid, throttle, no-store, serta klasifikasi shell dan polling. Pemilik locale bersama memasang key en/id dari jalur lain. Sepakati range timestamp bila dua jalur perlu migrasi.
- Codex memiliki WorkspaceShell.php dan locale inti negotiation en/id. Gemini memiliki bridge workspace-shell.js dan locale/config notifikasi. Claude memakai ID migrasi pivot Wave 1 dan mengumumkannya sebelum DDL ditulis.
- Tiap agen memberi catatan handoff per ID berisi file, kontrak siap pakai, tes baseline/RED/GREEN, Pint/build/diff/review, penyimpangan, dan hal yang belum diverifikasi. Codex menggabungkan progres.
- Jika bukti kode mengubah pembagian atau kontrak, catat ID NEG, kontrak asal, bukti repo, siapa yang terpengaruh, dan tes yang perlu diulang. Lanjutkan bagian independen. Pertahankan batas dua wave dan nilai K-01–06 §4.4.

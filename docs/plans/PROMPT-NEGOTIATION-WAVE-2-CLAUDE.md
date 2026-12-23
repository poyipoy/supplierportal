# Prompt Claude untuk Wave 2

Salin instruksi berikut ke Claude pada repo C:\laragon\www\adasi_portal_supplier.

---

Implementasikan paket Claude dalam Wave 2 (wave terakhir) Ruang Negosiasi ADASI. Wave 1 sudah terintegrasi lokal. Baca penuh AGENTS.md, CLAUDE.md, framework Laravel di root, rencana asli docs/plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md, pembagian docs/plans/NEGOTIATION-WORKSPACE-TWO-WAVES.md, progres kini, dan handoff Wave 1 seluruh agen. Pertahankan nama, kontrak, guard, keputusan sementara K-01–06, dan acceptance criteria asli.

**Kerjakan NEG-28, NEG-31, dan bagian panduan operasi NEG-33.**

1. **NEG-28.** Implementasikan seluruh enam skenario konkurensi §NEG-28 dengan dua proses/koneksi database nyata dan sinkronisasi deterministik. Ikuti worker fixture repository dan testsuite Serial. Ulangi masing-masing 10 kali pada MySQL dan MariaDB. Tegakkan invariant keamanan, urutan lock PR → PR items → quotation → thread → conversation, keunikan dan urutan versi, state akhir, satu relay per aksi termasuk T07, cursor pesan tanpa kehilangan, riwayat audit yang valid, dan rollback yang atomik. Jalankan tes pada instans privat bernama adasi_portal_test; koordinasikan agar suite tidak memakai instans yang sama secara bersamaan. Catat per-engine dan setiap skenario yang benar-benar diuji.
2. **NEG-31.** Tambahkan metrik hanya-baca dengan periode bisnis, median/p90 siklus, jumlah putaran, lama giliran, selisih nominal hanya untuk mata uang sama, kedaluwarsa, serta rekonsiliasi yang disebut dalam rencana. Keluarkan baseline dari metrik siklus dan pisahkan kasus award tanpa AGREED. Tambahkan log JSON 409 dan durasi relay tanpa isi pesan, serta fixture pengujian metrik, mismatch dan read-only. Jalankan NegotiationMetricsTest dan NegotiationReconcileTest. Laporkan data yang belum dapat diperoleh dan batas pengukuran.
3. **NEG-33 (bagian Claude).** Tulis panduan operasi docs/guides/NEGOTIATION-WORKSPACE.md sesuai §8, meliputi approval, kunci audit dan rotasi, baseline, verifikasi rantai, queue worker dan DLQ, backup, rollback, flag, langkah staging, dan perintah yang harus dilakukan operator. Codex mengintegrasikan AGENTS.md/CLAUDE.md/DESIGN.md dan penutupan rilis setelah seluruh gate lulus.

**Koordinasi.** Anda memiliki suite konkurensi, worker fixture, metrik/rekonsiliasi, dan panduan operasi. Codex memiliki registry route/console/menu, grid/drawer, evidence, dan security route coverage. Gemini memiliki komponen UI dan QA browser. Kirim manifest scheduler/route/log hook yang membutuhkan file milik Codex. Kirim temuan race atau kerusakan kontrak kepada pemilik file segera. Perbaiki temuan domain di file milik Anda dan koordinasikan hunk untuk file bersama. Sambil menunggu giliran database, kerjakan fixture, metrik dan panduan.

**Batas.** TDD per perilaku, backup file dirty sebelum edit, tes serial, Pint, diff, graphify, dan review terfokus. Jangan commit, push, stash, reset, clean, menambah package, mengubah .env atau kunci asli, menjalankan migrasi/seed di DB aplikasi, atau mengaktifkan flag produksi. Jangan melewati skenario race yang gagal demi menyelesaikan status. Pekerjaan staging/hosting dicatat untuk operator bila izin atau lingkungan tidak tersedia.

**Handoff.** Tulis docs/results/NEGOTIATION-WAVE-2-CLAUDE-HANDOFF.md berisi status setiap ID, file, RED/GREEN, perintah dan hasil aktual per engine, penyimpangan, temuan integrasi dan verifikasi yang tertunda. Sertakan hasil tes konkurensi dan cara menjalankannya. Rujuk baseline Wave 1 terbaru pada progres; failure klasifikasi grid-record-detail.show adalah masalah lama yang berada di luar perubahan negosiasi.

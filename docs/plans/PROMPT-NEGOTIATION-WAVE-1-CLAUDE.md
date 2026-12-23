# Prompt Claude untuk Wave 1

Salin seluruh instruksi berikut ke Claude.

---

Implementasikan jalur Claude Wave 1 Ruang Negosiasi pada C:\laragon\www\adasi_portal_supplier. Baca AGENTS.md, CLAUDE.md, framework Laravel di root, DESIGN.md untuk Blade, docs/plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md, docs/plans/NEGOTIATION-WORKSPACE-TWO-WAVES.md, dan docs/results/NEGOTIATION-WORKSPACE-PROGRESS.md. Mulai setelah R2 selesai. Pakai default K-01–06 §4.4, nama persis §0.1 dan §5, kriteria tiap task, serta verifikasi §7.2. Pakai OfferVersionRecorder, NegotiationDecisionService, NegotiationStateEngine, CanonicalOfferPayload, OCC, baseline, dan audit/idempotensi R2.

**Kerjakan NEG-12, NEG-14, NEG-15, dan NEG-18.**

1. **NEG-12.** Buat counter dan respons supplier. Counter menyimpan versi buyer tanpa menimpa quotation aktif. Terapkan guard mata uang/qty/item/deadline, validitas hasil hari ini atau sesudahnya, kurs snapshot, nominal legacy, MTC, penggantian ID item, basis versi dan audit. Hold offer dan form tetap dapat mengikuti T15. Flag counter mati memberi 404, quick action lama tetap dapat mengirim teks. Jalankan CounterOfferTest.
2. **NEG-14.** Tambahkan expiry idempoten dan SLA Watchdog dengan BusinessTime. Penegakan tetap sinkron. Boundary hari ini, lock saat race dengan supplier, satu audit SYSTEM dan pesan system dengan sender teknis, serta pengingat satu kali per tahap. Jangan kirim pengingat untuk thread terkunci atau selesai. Jalankan NegotiationExpiryTest.
3. **NEG-15.** Siapkan gate approval dan setting Admin, lalu integrasikan API peserta dari Codex. Approval default nonaktif. Terapkan threshold IDR, kurs kosong, approver aktif selain pengaju, maker-checker, expiry, return internal, withdraw, dan penyelesaian approval pending walau setting berubah. Supplier tidak menerima nama approver atau threshold. Audit T07 menulis dua event. Jalankan NegotiationApprovalTest.
4. **NEG-18.** Guard award dan PO setelah lock, simpan versi snapshot per quotation pada pivot PO, tambahkan versi pada audit award, dan tampilkan tautan PO. Pertahankan approval-off, jalur quotation legacy tanpa thread, dan nilai PO dari orderedLines(). Uji PO split/konsolidasi, NegotiationAwardGuardTest, ItemLevelAwardTest, PriceComparisonItemAwardTest, dan Purchasing/SplitAwardPoGenerationTest.

**Koordinasi.** Anda memiliki service domain/award/PO, setting approval/SLA, migrasi pivot, Blade PO, dan tes domain. Codex memegang controller/presenter/wrapper chat, peserta/policy, registrasi route, dan scheduler. Kirim manifest §6.1 serta jadwal expiry ke Codex. Berikan kontrak SLA presenter dan izin aksi tanpa mengedit file milik Codex. Gemini menyiapkan relay. Pasang API enqueue dalam transaksi pada file domain milik Anda lalu buktikan rollback. Serahkan kontrak transisi, versi, izin, pesan/audit, dan error ke Codex/Gemini. Kerjakan bagian independen sambil menunggu ACL dan relay.

Pasang hook relay pada submit supplier, recorder, dan aksi domain yang Anda pegang. Satu aksi bisnis menghasilkan satu relay, termasuk T07 dengan dua audit. Kirim kontrak dan manifest saat siap. Codex memasang key locale inti negotiation en/id. Umumkan ID migrasi pivot sebelum implementasi DDL.

**Batas.** Gunakan TDD, database-migrations untuk pivot, backend-security-coder untuk approval, serta modern-web-guidance, accessibility dan antislop untuk UI. Backup file dirty ke scratchpad. Cek proses/DB dan jalankan tes PHP satu per satu pada adasi_portal_test dengan giliran. Browser memakai DB demo terpisah. Jangan commit, push, stash, reset, clean, tambah package, mengubah .env/kunci asli, atau migrasi database aplikasi. §4.5 tetap di luar scope.

**Handoff.** Tulis docs/results/NEGOTIATION-WAVE-1-CLAUDE-HANDOFF.md dengan satu baris per ID yang berisi status, file, hasil baseline/RED/GREEN, Pint/build/diff/review, penyimpangan, dan yang belum diverifikasi. Bila ada konflik desain, catat bukti dan lanjutkan bagian independen. Tunggu penutupan Wave 1 sebelum mulai Wave 2.

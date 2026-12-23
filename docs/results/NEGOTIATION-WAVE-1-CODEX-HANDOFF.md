# Handoff Codex Wave 1

Kontrak NEG-13, NEG-16, NEG-17 untuk integrasi Claude dan Gemini. Implementasi lokal tersedia, pengujian regresi sedang berjalan.

- `Conversation::participants()` adalah relasi semua peserta, termasuk peserta yang dikeluarkan. `activeParticipant(User)` mengembalikan model atau null, mengecek role, akun aktif, scope import dan removed_at. `Conversation::forUser(User|id)` membatasi daftar.
- `ConversationPolicy` menyediakan view, message, viewInternal, noteInternal, decide, join, manageParticipants. Gunakan Gate untuk pemeriksaan ulang setelah lock percakapan. `NegotiationThreadPolicy` menyediakan view, decide, respond, approve.
- Claude: pada jalur domain yang memiliki percakapan, wajib Gate decide untuk binding action pembeli dan policy respond/approve yang sesuai untuk supplier/approver. Untuk legacy quotation tanpa percakapan, pertahankan reviewer purchasing dan buat peserta owner ketika percakapan dibuat. Tambah APPROVER hanya jika role purchasing aktif dan bukan pengaju. Panggil relasi participants di bawah lock percakapan; jangan menimpa peserta OWNER atau AUDITOR tanpa aturan perubahan peran. Pastikan supplier tidak memperoleh metadata approval internal.
- Gemini: resolve penerima dengan participants()->whereNull('removed_at')->with('user') lalu validasi activeParticipant untuk masing-masing user. Untuk pesan internal pilih BUYER saja. `Message::visibleTo(User)` membatasi query terhadap peserta aktif dan kanal. Pesan internal tidak mengubah conversation status atau timestamp aktivitas. Saat relay siap, serahkan metode enqueue atomik kepada pemilik writer.

## Kontrak endpoint

- POST conversations/{id}/participants menerima user_id opsional (absen = self-join), role COLLABORATOR/AUDITOR, can_decide. Self-join selalu collaborator tanpa hak keputusan. Owner mengelola grant/revoke. DELETE memakai hashid participant. Role APPROVER dikelola servis approval.
- POST supplier/quotations/{quotation}/conversation mengembalikan success/conversation_id untuk JSON, redirect halaman percakapan untuk web. Lock PR → item PR → quotation → thread → conversation. Primary conversation dipakai ulang.
- GET negotiations/{negotiation}/state mengembalikan negotiation (kontrak §5.3 beserta status_label), daftar participants hanya untuk buyer, related_conversations yang terotorisasi. Supplier tidak mendapat permissions.approve atau note_internal.
- GET .../versions mengembalikan versions dengan lines, has_more, next_cursor (nomor versi), limit default 50 maks 100.
- GET .../versions/compare?from=&to= mengembalikan from, to, terms, lines. Setiap line punya pr_item_id, material_name, change, fields. Setiap field punya from, to, change, delta, delta_percent. Nilai desimal string, null dipertahankan.
- GET conversations/{id}/messages/search?q=&cursor=&limit= mengembalikan messages, total, has_more, next_cursor (ID pesan). GET .../attachments mengembalikan attachments, has_more, next_cursor (hashid attachment), filter sender hashid, type MIME, from/to tanggal bisnis. Attachment berisi id, name, type, size, sender, created_at, message_id, url relatif, format_checked.
- Endpoint state hanya aktif dengan workspace_enabled. ACL dan visibilitas pesan berlaku juga saat flag mati. Mutation response dan konflik versi sebaiknya memakai NegotiationPresenter::state setelah Claude menyelesaikan guard domain dan approval.

## Integrasi yang diperlukan

- Claude: wrapper keputusan dan Generate PO kini memeriksa can_decide jika primary conversation ada. Codex juga memasang perubahan kecil ACL di NegotiationDecisionService, yaitu Gate decide untuk primary conversation yang terkunci, cek kecocokan room, dan cek ulang sesudah baseline. Pertahankan ketiga guard tersebut saat mengedit service domain. Percakapan kembar tidak memberikan hak menentukan keputusan primary. NEG-12/14/15 perlu memasang guard status dan approval bersama agar permissions presenter tepat.
- Gemini: hook RelayNegotiationEvent sudah dipasang oleh Codex dalam callback writeMessage sebelum commit, serta saat quick action teks dan perubahan peserta. Jalur pengiriman langsung chat dihapus. Untuk quick action teks, Codex memakai enqueueLegacyQuotationAction dengan action negotiation_message, message, quotation, conversation, actor. Pastikan pemetaan relay mempertahankan event legacy quotation.negotiation_message dan key deterministik per message (saat ini cabang message didahulukan). Drawer payload can_message menentukan apakah composer ditampilkan.
- Migrasi catch-up NEG-13 memakai 2026_12_18_000010. Pivot Claude diumumkan memakai 000020. Jalankan migrasi sebelum membuka kode internal.
- Route counter-offers.store dan counter-responses.store sudah diregistrasi setelah NegotiationOfferController tersedia, masing-masing role purchasing dan supplier import, throttle 20,1 dan Idempotency-Key. Respons counter/respons memakai NegotiationPresenter agar supplier tidak menerima key izin internal.

## Bukti lokal

- RED NEG-13: dua tes gagal karena channel internal menjadi external dan model create tidak mengisi peserta. RED NEG-16: supplier masih mendapat akses attachment internal. RED NEG-17: route state belum terdaftar.
- Suite gabungan lokal 23 tes / 359 asersi, tambahan endpoint dan file 5 / 45, lalu regresi luas 130 tes dengan tiga kegagalan. Dua diperbaiki melalui fixture cursor dan klasifikasi eksplisit endpoint JSON. Satu kegagalan registry grid-record-detail.show sudah ada pada baseline R2.
- Run ulang terkait 60 / 1.065, ACL terakhir 24 / 405, relay integration 43 / 474, serta JS 11 lulus. Seluruh tes PHP Codex memakai MySQL fisik terpisah port 9338 dengan database adasi_portal_test.
- Tes read akhir 4 / 50 dan klasifikasi route serta izin counter 8 / 600 lulus setelah route counter/respons dan presenter disambungkan. Progress NEG-17 tetap menunggu integrasi izin expiry/approval.
- Build, view:cache, route:list, Pint dan diff scope lulus. Global diff masih menandai trailing whitespace resources/css/app.css:15381. Build memberi peringatan ukuran chunk. Graphify diperbarui. Review berbasis salinan scratchpad; salinan locale awal direkonstruksi dari isi yang dibaca sebelum edit.
- Belum diuji di browser dan MariaDB. Handoff kontrak final ke Claude/Gemini masih diperlukan untuk penyelarasan izin counter/approval dan tampilan workspace. NEG-17 tetap dikerjakan sampai integrasi tersebut siap.

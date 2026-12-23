# Rencana Implementasi: Ruang Negosiasi pada Menu Negotiation & Chat

Tanggal: 17 Desember 2026. Status: siap dieksekusi, kecuali butir pada §4.4 yang memakai default sampai diputuskan.
Ditujukan untuk agent coding yang tidak mengikuti diskusi requirement.

Ringkasnya: chat tetap ada, tetapi setiap angka yang dinegosiasikan menjadi versi penawaran bernomor yang tidak bisa ditimpa. Setiap persetujuan menyebut nomor versi yang dilihat pengguna, dan setiap keputusan tercatat di jejak audit berantai. Semua itu ditambahkan di atas tabel dan route yang sudah ada.

---

## 0. Sebelum mulai

1. Baca `AGENTS.md`, `DESIGN.md`, dan `claudes-cognitive-framework-for-laravel-development.md`. Bila dokumen ini berbeda dari kode, **kode yang menang**; catat perbedaannya di laporan task.
2. Working tree pengguna berisi sekitar 418 berkas berubah atau belum dilacak per 17 Desember 2026. Jangan `reset`, `clean`, `stash`, atau memformat berkas yang tidak disentuh task. `resources/views/conversations/show.blade.php` dan `resources/views/partials/chat-drawer.blade.php` termasuk yang sedang berubah.
3. Nama migrasi di dokumen ini memakai awalan `2026_12_17_`. Periksa ulang isi `database/migrations` sebelum membuat file; migrasi baru harus berurutan setelah yang terakhir (`2026_12_15_000002_seed_initial_menu_registry.php` saat dokumen ini ditulis).
4. SQL mentah harus valid di MySQL 8.0 (lokal, CI) dan MariaDB 11.4 (produksi, CI). Hapus CHECK dengan `DROP CONSTRAINT`.
5. Jangan menjalankan `migrate` pada database aplikasi untuk verifikasi. Tes memakai `adasi_portal_test`; jangan menjalankan dua suite bersamaan.
6. Nomor baris pada dokumen ini dibaca pada 17 Desember 2026. Cari ulang berdasarkan nama method bila bergeser.
7. Label bukti: **[Dibaca]** dibaca langsung di kode atau halaman sumber, **[Cuplikan]** hanya dari hasil pencarian. Tidak ada perilaku aplikasi yang dijalankan untuk menyusun dokumen ini.

### 0.1 Glosarium penamaan (dipakai tetap dari §3 sampai §8)

| Istilah | Nama di kode | Arti |
|---|---|---|
| Thread | `NegotiationThread`, tabel `negotiation_threads` | Satu negosiasi per `Quotation` |
| Message | `Message`, tabel `messages` (sudah ada) | Satu entri linimasa |
| NegotiationOfferVersion | `NegotiationOfferVersion`, tabel `negotiation_offer_versions` | Satu putaran angka, tidak bisa diubah |
| Baris versi | `NegotiationOfferVersionLine`, tabel `negotiation_offer_version_lines` | Angka per PR item pada satu versi |
| Attachment | `Attachment`, tabel `attachments` (sudah ada) | Berkas pada `Message` |
| AuditEvent | `NegotiationAuditEvent`, tabel `negotiation_audit_events` | Satu kejadian yang di-hash berantai |
| ParticipantACL | `ConversationParticipant`, tabel `conversation_participants` | Siapa boleh melihat dan memutuskan |
| Nomor versi | `offer_version` (kolom), `expected_offer_version` (field request) | Token optimistic concurrency control (OCC) |
| Giliran | `turn`: `BUYER`, `SUPPLIER`, `APPROVER`, `NONE` | Siapa yang harus bertindak |
| Kanal | `visibility`: `external`, `internal` | Siapa yang bisa membaca pesan |

---

## 1. Kondisi sekarang

### 1.1 Alur yang berjalan

- `conversations` polymorphic ke PR atau PO, dengan tepat satu `purchasing_user_id` dan satu `supplier_user_id` (`app/Models/Conversation.php`, migrasi `2026_05_10_120000`).
- `messages` berisi `body`, `sender_id`, `read_at`, dan attachment polymorphic. Tidak ada jenis pesan atau visibilitas.
- Aksi cepat pada chat: `request_price_revision`, `request_validity_extension`, `request_delivery_confirmation`, `accept_quotation`, `reject_quotation` (`app/Http/Requests/StoreConversationMessageRequest.php:58`, dijalankan `app/Services/ConversationMessageService.php:83`).
- `Quotation` adalah sumber kebenaran komersial. Award dan PO membaca `quotation_items`. Komitmen nyata terjadi saat award atau PO dibuat, dan itu boleh terjadi pada quotation yang masih `submitted` (`Quotation::AWARD_ELIGIBLE_STATUSES`).
- Realtime hanya membawa notifikasi lonceng ke channel `App.Models.User.{id}`. Isi chat diambil dengan polling tetap 8 sampai 10 detik.

### 1.2 Cacat yang ditemukan lewat pembacaan kode

Semua baris berstatus [Dibaca]. Kolom terakhir menunjuk task yang menutupnya.

| ID | Cacat | Bukti | Dampak | Task |
|---|---|---|---|---|
| CT-01 | Revisi menghapus `quotation_items` dan menimpa header. Harga, qty, dan termin putaran sebelumnya hilang. | `app/Services/Procurement/QuotationSubmissionService.php`, `save()`, `$quotation->items()->delete()` | Tidak ada riwayat putaran, pembanding, atau bukti angka lama | NEG-05, NEG-08 |
| CT-02 | Accept, reject, dan Generate PO langsung tidak mengirim versi yang dilihat pengguna. Row lock mengurutkan transaksi, tetapi tidak mendeteksi angka yang sudah berganti. | `ConversationMessageService::acceptQuotation`, `QuotationListController::accept`, `QuotationListController::generatePo` | Pembeli bisa menyetujui harga yang belum pernah dilihat | NEG-11 |
| CT-03 | **Draf revisi supplier yang belum dikirim bocor ke Purchasing.** Simpan draf saat `revision_requested` menulis ke quotation yang aktif; Purchasing membacanya di halaman quotation dan konteks chat. | `QuotationSubmissionService::save` (`$nextStatus`), `QuotationListController::show:134`, `ConversationPresenter::context` | Angka supplier terlihat sebelum dikirim | NEG-04 |
| CT-04 | Keputusan komersial hanya tercatat sebagai teks chat dalam bahasa pengirim. Tidak ada sesi, perangkat, atau hash. | `ConversationMessageService` (`__()` saat menulis) | Lemah sebagai bukti, dan penerima bisa membaca bahasa yang salah | NEG-06, NEG-09 |
| CT-05 | Foreign key user pada `conversations` dan `messages` memakai `cascadeOnDelete`, sedangkan Admin dapat menghapus user (`app/Http/Controllers/Admin/UserController.php:726`). | migrasi `2026_05_10_120000` | Menghapus user menghapus bukti negosiasi | NEG-06 |
| CT-06 | Satu percakapan per pasangan pengguna. Purchaser lain membuka percakapan baru untuk PR yang sama, tanpa serah terima. | `conv_unique_pair`, `ConversationPolicy` | Konteks terpecah; supplier menerima pesan dari beberapa utas | NEG-06, NEG-13 |
| CT-07 | Tidak ada catatan internal. | skema `messages` | Diskusi internal berpindah ke aplikasi lain atau salah kirim ke supplier | NEG-13, NEG-25 |
| CT-08 | Tidak ada kunci idempotensi di `app/`, `resources/js/`, `config/`. | pencarian `Idempotency` kosong | Percobaan ulang menggandakan pesan | NEG-10 |
| CT-09 | Halaman penuh tidak memeriksa `res.ok` saat mengirim. | `resources/views/conversations/show.blade.php:328` | Pesan gagal (419, 422, 429, 500) hilang tanpa tanda | NEG-03 |
| CT-10 | `latest()` menimpa `read_at` pada setiap polling, tanpa batas jumlah baris, dan jam baca ditampilkan dalam UTC. | `ConversationMessageController::latest:213` | Waktu baca tidak bisa dipercaya | NEG-02 |
| CT-11 | Status mute diperiksa per percakapan pada daftar drawer. | `ConversationMessageController::formatConversation:281` | Jumlah query naik mengikuti jumlah baris | NEG-02 |
| CT-12 | Dua skrip inline yang hampir sama (557 dan 1.111 baris) dengan interval polling tetap, tanpa backoff. | `conversations/show.blade.php:531`, `partials/chat-drawer.blade.php:758` | Perbaikan harus ditulis dua kali | NEG-21, NEG-27 |
| CT-13 | Perpanjangan masa berlaku dan konfirmasi pengiriman hanya teks. Supplier menjawab dengan mengisi ulang seluruh formulir, dan hanya bila status `revision_requested`. | `ConversationMessageService::sendActionMessage` | Putaran sederhana menjadi panjang | NEG-12 |
| CT-14 | Purchasing tidak bisa mengajukan angka balasan. | tidak ada field angka pada quick action | Negosiasi harga hanya lewat kalimat | NEG-12 |
| CT-15 | `requestRevision` di halaman quotation menulis pesan chat langsung, melewati service, sehingga giliran dan notifikasi chat tidak berubah. | `QuotationListController::requestRevision:480` | Status giliran salah | NEG-11 |
| CT-16 | `startFromPr` menolak `all_unavailable`, sementara halaman quotation menawarkan chat untuk status itu. | `app/Http/Controllers/Purchasing/ConversationController.php:89`, `QuotationListController::show` (`$chatAvailable`) | Tombol yang hanya bisa ditolak | NEG-02 |
| CT-17 | Total dihitung dengan float dan `number_format` tetap; SLA 24 jam ditulis langsung di kode. | `ConversationPresenter::quotationTotal`, `slaMeta` | Pembulatan dan format tidak mengikuti aturan repo | NEG-14, NEG-17 |
| CT-18 | Linimasa tidak memakai `role="log"`, tombol aksi setinggi 28px, tanda terima baca hanya di atribut `title`. | `conversations/show.blade.php` | Sulit dipakai dengan pembaca layar dan layar sentuh | NEG-22, NEG-24 |

Pengaman yang sudah ada dan **harus dipertahankan**: karena item dihapus lalu dibuat ulang pada setiap revisi, `quotation_item_id` dari halaman award yang basi tidak ditemukan lagi, sehingga jalur award terlindungi secara tidak langsung. Jangan mengubah revisi menjadi update di tempat.

---

## 2. Tahap 1: riset Infor dan industri

### 2.1 Mekanisme yang bersumber langsung dari dokumentasi Infor

Nomor [I-x] merujuk ke §9. Kolom terakhir adalah keputusan rencana ini, bukan klaim Infor.

| # | Produk | Mekanisme menurut dokumentasi | Bukti | Yang kita ambil |
|---|---|---|---|---|
| 1 | Infor LN, RFQ Negotiations (`tdpur1606m000`) [I-1], [I-2] | Header menampilkan negosiasi terakhir; tab Negotiations menyimpan putaran sebelumnya. *Response* (bidder) dibedakan dari *Counter Proposal* (pembeli). | [Dibaca] | `party` dan `kind` pada versi; riwayat putaran berdampingan dengan keadaan terkini |
| 2 | sama | Setiap bid atau counter harus di-*acknowledge* sebelum negosiasi dilanjutkan atau diselesaikan. | [Dibaca] | `expected_offer_version` wajib pada setiap aksi mengikat |
| 3 | sama | Respons terakhir bidder disinkronkan ke sesi RFQ Responses; "Counter proposal information is not synchronized". | [Dibaca] | Counter pembeli tidak mengubah `Quotation` sampai supplier menjawab |
| 4 | sama | Negosiasi ditutup dari `Negotiating` ke `Accepted` atau `Rejected`; ada juga `No Bid` dan `No Response`. | [Dibaca] | Pembeli yang menutup; `no_bid` sebagai jenis versi |
| 5 | sama | Tab Notes memisahkan catatan internal dan eksternal; yang eksternal disampaikan ke bidder. | [Dibaca] | `visibility` internal dan eksternal dalam satu konteks |
| 6 | sama | Respons yang diterima dikonversi menjadi kontrak, order, atau price book. | [Dibaca] | Tautan versi ke PO (`po_quotations`) |
| 7 | Infor LN, Purchase Order Change Requests (`tdpur4100m500`) [I-3] | Order asli dan permintaan perubahan tampil berdampingan; nomor revisi naik setiap kali diajukan untuk approval; dokumen dikunci dan dibuka, dengan check-out dan check-in oleh ION Workflow. | [Dibaca] | Pembanding dua versi dan penguncian saat menunggu approval |
| 8 | Infor LN, Purchase Orders (`tdpur4100m000`) [I-4] | Pengaturan "Acceptance Required by Supplier" dan "Negotiations Allowed by Supplier"; status respons Pending, Accepted, Declined, Partially. | [Dibaca] | Kebijakan negosiasi sebagai pengaturan, bukan aturan tetap |
| 9 | Infor Supplier Exchange, Negotiating the Proposed PO [I-5] | Hanya bisa diedit pada status tertentu; field yang berubah disorot; Save dibedakan dari Publish; tab History berisi Date, Action, User, Comments; opsi setuju otomatis bila supplier menerima penuh. | [Dibaca] | Draf terpisah dari pengiriman (CT-03), sorotan perubahan, riwayat aksi |
| 10 | Infor FSM Strategic Sourcing, tanya jawab supplier [I-6] | Jawaban bertanda *Private* hanya ke penanya; bila tidak, tampil ke semua supplier. | [Dibaca] | Penerima harus terlihat sebelum pesan dikirim |
| 11 | Infor Lawson, komentar event [I-7] | Teks komentar bisa diubah setelah disimpan, jenis komentarnya tidak. | [Dibaca] | `visibility` tidak bisa diubah setelah pesan tersimpan |
| 12 | Infor Lawson, negosiasi syarat kontrak [I-8] | Kontrak tidak bisa aktif sebelum penanda "Terms Have Been Negotiated" dipilih, dan "the actual negotiation is not something that is captured in the system". | [Dibaca] | Contoh celah yang ditutup rencana ini: proses negosiasinya harus terekam |
| 13 | Infor Ming.le 2021-x [I-9] | Panel aplikasi konteks di kanan; aplikasi Posts menampilkan post yang terkait dengan halaman yang dibuka, melalui pesan `inforBusinessContext`; drillback ke dokumen. | [Dibaca] | Percakapan terikat ke objek bisnis dan bisa dibuka dari halaman objek itu |
| 14 | ION Workflow [I-10], [I-11] | Data bisnis dikirim sebagai Workflow BOD untuk memicu alert, notifikasi, dan approval workflow. | [Dibaca] | Kejadian domain memicu approval dan notifikasi, bukan teks chat yang dibaca mesin |

### 2.2 Batas bukti Infor

- **Infor Nexus:** tidak ditemukan dokumentasi resmi publik tentang counter-offer atau negosiasi. Yang ada hanya panduan pihak ketiga (CEVA), dan itu tidak dipakai sebagai bukti mekanisme.
- **LN Enterprise Collaboration Portal:** [Cuplikan] menyebut accept, decline, dan conditionally accept; halamannya tidak bisa dibaca.
- **Status produk:** menurut sumber sekunder, Ming.le multi-tenant dihentikan 30 April 2024 dan digantikan Infor OS Portal. Karena itu Ming.le dipakai sebagai referensi pola konteks, bukan target integrasi.
- **Multi-putaran formal (BAFO):** tidak ditemukan pada dokumentasi Infor yang terbaca.

### 2.3 Platform lain dan referensi teknik (bukan Infor)

| Sumber | Mekanisme | Bukti | Yang kita ambil |
|---|---|---|---|
| Oracle Sourcing 12.2 [N-1] | Online Discussions per negosiasi. Penerima bisa supplier atau **hanya anggota internal**. Anggota view-only hanya bisa mengirim ke tim internal. Ada tanda tim bila anggota lain sudah membalas. Seluruh diskusi bisa dicetak. | [Dibaca] | Dua kanal, indikator giliran tim, paket bukti |
| Oracle Fusion 25B [N-2] | Compare Versions dengan kolom perubahan: ditambah, diubah, dihapus. | [Dibaca] | Bentuk pembanding versi |
| Oracle iSupplier [N-3] | Perubahan menampilkan nilai lama dan baru; terima atau tolak dengan alasan; perubahan dalam batas toleransi disetujui otomatis. | [Dibaca] | Alasan wajib; toleransi dicatat sebagai opsi di §4.4 |
| IETF Idempotency-Key, draft-07 [N-4] | Kunci hilang 400; kunci sama dengan isi berbeda 422; percobaan ulang yang sudah selesai mengembalikan hasil tersimpan. Statusnya Internet-Draft, bukan RFC. | [Dibaca] | Kontrak header `Idempotency-Key` |
| Transactional outbox [N-5] | Pesan disimpan dalam transaksi yang sama; relay boleh mengirim lebih dari sekali, jadi konsumen harus idempoten. | [Dibaca] | ADR-06 |
| Pusher Channels [N-6], [N-7] | Data event maksimal 10 KB; kode tutup 4000-4099 tidak boleh langsung disambung ulang, 4100-4199 dengan jeda, 4200-4299 segera. Jaminan pemutaran ulang pesan tidak ditemukan. | [Dibaca] | Sinyal kecil tanpa isi, ditambah pengambilan ulang berbasis cursor |
| WCAG 2.2 SC 3.3.4 dan teknik ARIA23 [N-8], [N-9] | Komitmen hukum atau finansial harus bisa dibatalkan, diperiksa, atau dikonfirmasi. `role="log"` untuk log percakapan. | [Dibaca] | Dialog konfirmasi berisi angka, semantik linimasa |
| UU ITE, sumber sekunder [N-10] | Dokumen elektronik dapat menjadi alat bukti bila dapat diakses, ditampilkan, dijamin keutuhannya, dan dipertanggungjawabkan. | [Dibaca], sekunder | Dasar jejak audit. **Harus dikonfirmasi tim Legal** |

### 2.4 Pola yang membedakan chat biasa dari ruang negosiasi

| Pola | Chat biasa | Ruang negosiasi terstruktur | Asal |
|---|---|---|---|
| P1. Jangkar objek | Judul utas | Terikat ke satu quotation, dibuka dari kedua arah | Infor (13) |
| P2. Angka sebagai data | Angka di dalam kalimat | Versi penawaran dengan baris, termin, dan mata uang | Infor (1, 7) |
| P3. Arah penawaran | Semua pesan setara | Response supplier dibedakan dari counter pembeli | Infor (1) |
| P4. Persetujuan bertoken | "Oke, setuju" | Persetujuan menyebut nomor versi dan ditolak bila basi | Infor (2) untuk acknowledge. OCC dengan `offer_version` adalah rekomendasi industri |
| P5. Giliran | Siapa yang terakhir mengetik | Giliran berasal dari status | Infor (4, 8) untuk status respons. Indikator giliran adalah rekomendasi industri (Oracle Sourcing) |
| P6. Dua kanal | Grup terpisah | Internal dan eksternal dalam satu konteks, jenis tidak bisa diubah | Infor (5, 11) |
| P7. Draf bukan kiriman | Terkirim begitu ditulis | Save dibedakan dari Publish | Infor (9) |
| P8. Penguncian saat approval | Tidak ada | Dokumen terkunci selama workflow berjalan | Infor (7, 14) |
| P9. Jejak audit berantai hash | Riwayat pesan | Kejadian append-only yang di-HMAC | Rekomendasi industri. Infor hanya menunjukkan tab History (9) |
| P10. Idempotensi dan outbox | Kirim ulang manual | Kunci per aksi, kejadian tersimpan dalam transaksi | Rekomendasi industri |
| P11. Realtime sebagai sinyal | Isi lewat socket | Socket memberi tahu, data diambil dari server | Rekomendasi industri |

---

## 3. Tahap 2: analisis enam dimensi

### 3.1 Domain logic

**Versi penawaran.** Setiap pengajuan supplier dan setiap counter pembeli membuat satu baris `negotiation_offer_versions` dengan `offer_version` naik satu per thread, ditambah barisnya. Versi tidak pernah diubah atau dihapus. `Quotation` dan `quotation_items` tetap berisi penawaran supplier yang berlaku.

**Counter-offer.** Pembeli dapat mengajukan harga per kg, qty, termin pembayaran, estimasi pengiriman, dan masa berlaku. Dimensi dan berat per unit tidak bisa di-counter; itu tetap lewat permintaan revisi berupa teks karena mengubah dasar perhitungan `QuotationItem::calculateOfferAmount()`.

**Jawaban supplier** ada tiga:

| Jawaban | `kind` | Efek |
|---|---|---|
| Terima counter | `counter_accepted` | Versi baru dengan angka counter, quotation diperbarui, giliran ke pembeli untuk finalisasi |
| Pertahankan penawaran | `offer_held` | Versi baru dengan angka supplier terakhir |
| Ajukan penawaran lain | `offer` | Lewat formulir quotation yang sudah ada |

Menerima counter **tidak** langsung menghasilkan `AGREED`. Pembeli yang menutup, seperti pada LN (§2.1 nomor 4). Akibatnya approval internal selalu punya tempat, dan ada satu klik tambahan bagi pembeli.

**Penguncian kesepakatan.** `AGREED` menyimpan `agreed_offer_version`, pelaku, dan waktu. Setelah itu tidak ada versi baru, tetapi percakapan teks tetap terbuka. Award dan PO menghasilkan kunci turunan dari `Quotation::isReferencedByAwardOrPurchaseOrder()`, bukan status baru.

**Batas waktu.** Ada dua tanggal kalender, keduanya dibandingkan dengan `BusinessTime::today()`: `validity_period` (masa berlaku penawaran supplier) dan `response_due_date` (batas jawaban atas counter; null berarti tanpa batas).

**Internal dan eksternal.** Satu linimasa, dua kanal, dipisah di query, policy, notifikasi, sinyal realtime, pencarian, lampiran, hitungan belum dibaca, dan ekspor. Bukan hanya disembunyikan di tampilan.

**Pembanding.** Server menghitung selisih per `pr_item_id` dan per field dengan BCMath. Klien hanya menampilkan.

### 3.2 Usability

- **Tata letak:** `<x-ui.record-workspace>`, standar halaman detail yang sudah ada. Panel atas berisi kesepakatan terkini (versi, total, termin, batas waktu, giliran, aksi). Panel bawah berisi tab Percakapan, Perbandingan Versi, Lampiran, dan Peserta. Pemisah horizontal bisa digeser dan rasionya diingat, jadi ringkasan dan linimasa terlihat bersamaan.
- **Giliran:** kalimat, bukan hanya warna: "Menunggu Anda: jawab counter v3 sebelum 22 Des 2026" atau "Menunggu PT X sejak 17 Des 2026 09.12 WIB".
- **Mencegah salah kirim:** composer memakai dua mode dengan **draf teks dan daftar lampiran terpisah**. Berpindah mode tidak memindahkan isi, sehingga catatan internal tidak bisa terkirim karena salah pilih mode. Label tombol menyebut tujuan: "Kirim ke PT X" atau "Simpan catatan internal".
- **Mencegah salah setuju:** dialog menampilkan nomor versi, total beserta mata uang, nilai IDR snapshot, termin, pengiriman, masa berlaku, dan perubahan sejak versi supplier sebelumnya. Fokus awal pada Batal. Tombolnya "Setujui v4, USD 12.400,00".
- **Versi berubah saat dialog terbuka:** server menjawab 409; dialog tetap terbuka, menjelaskan ada v5, dan tombol utama berganti menjadi "Lihat perubahan v4 ke v5".
- **Pencarian dan lampiran:** pencarian dalam utas dengan lompat ke pesan, dan tab Lampiran dengan filter jenis, pengirim, dan rentang tanggal.

### 3.3 Performa

- **Transport:** hibrida. Pusher membawa sinyal, HTTP membawa data. SSE ditolak karena setiap koneksi menahan satu worker PHP-FPM di hosting cPanel; Reverb ditolak karena membutuhkan proses tetap dan `AGENTS.md` menetapkan tidak dipakai. Lihat ADR-05.
- **Riwayat:** cursor `id` yang sudah ada (`messagesBefore`) dipertahankan. Semua tulis ke satu percakapan mengunci baris `conversations`, supaya urutan `id` sama dengan urutan commit. Tanpa itu, pesan 100 yang commit setelah pesan 101 tidak pernah terambil oleh klien dengan `after_id=101`.
- **Render panjang:** `content-visibility: auto` pada kelompok pesan lama, bukan pustaka virtualisasi. Virtualisasi mengeluarkan pesan dari DOM sehingga Cari di Halaman dan pembacaan layar tidak lengkap, dan menambah dependensi. Browser tanpa dukungan `content-visibility` mengabaikannya dan tetap menampilkan semuanya.
- **Caching:** tidak ada cache isi negosiasi. Data basi pada layar persetujuan lebih berbahaya daripada query tambahan. Versi bersifat tetap, jadi respons pembanding dua versi boleh memakai `ETag` dengan `Cache-Control: private, no-cache`.
- **Lampiran:** batas 10 MB per berkas dan 5 berkas per pesan tetap. Unggah memakai progres dan satu kunci idempotensi, sehingga pengulangan tidak menggandakan berkas.
- **Konkurensi tinggi:** lock hanya per quotation dan per percakapan, jadi negosiasi yang berbeda tidak saling menunggu. Daftar drawer dan grid harus memakai jumlah query tetap, tidak bergantung pada jumlah baris.

### 3.4 Keamanan dan audit

**Matriks akses (RBAC ditambah atribut):**

| Aksi | Pembeli peserta | Purchasing bukan peserta | Approver | Auditor (peserta `BUYER` baca saja) | Supplier pemilik | Supplier lain | Admin |
|---|---|---|---|---|---|---|---|
| Baca kanal eksternal | ya | setelah "Gabung" | ya | ya | ya | tidak | lewat paket bukti |
| Baca kanal internal | ya | setelah "Gabung" | ya | ya | **tidak pernah** | tidak | lewat paket bukti |
| Kirim pesan eksternal | ya | tidak | ya | tidak | ya | tidak | tidak |
| Tulis catatan internal | ya | tidak | ya | tidak | tidak | tidak | tidak |
| Counter, minta revisi, setujui, tolak | bila `can_decide` | tidak | bila `can_decide` | tidak | tidak | tidak | tidak |
| Putuskan approval | tidak | tidak | ya, bila bukan pengaju | tidak | tidak | tidak | tidak |
| Jawab counter | tidak | tidak | tidak | tidak | ya | tidak | tidak |
| Unduh paket bukti | ya | tidak | ya | ya | ya, tanpa isi internal | tidak | ya, tercatat |

Atribut yang diperiksa pada setiap permintaan: `supplier_id = auth()->id()` untuk supplier, scope `import`, status akun, keanggotaan aktif (`removed_at IS NULL`), status thread, dan kunci award.

- **Isolasi tenant:** tenant adalah supplier, dan pemiliknya `users.id`. `EnforceSupplierDomain` harus mengenal `negotiations.*`.
- **Transport dan penyimpanan:** HSTS dan CSP sudah diset `AddSecurityHeaders`. Berkas ada di disk `private`. Enkripsi saat tersimpan untuk database dan backup adalah konfigurasi hosting yang harus diverifikasi saat rollout (NEG-33). Kolom pesan tidak dienkripsi per baris karena harus bisa dicari.
- **Berkas:** `FileInspectionService` memeriksa format, ukuran, dan struktur. Ini **bukan antivirus** (`config/native_file_security.php`). Pemindaian malware nyata membutuhkan daemon yang belum tentu tersedia di cPanel, jadi menjadi keputusan terbuka K-04.
- **XSS:** isi pesan adalah teks biasa. Blade memakai `{{ }}`, JavaScript memakai `textContent`. Tidak ada Markdown atau tautan otomatis pada rilis ini.
- **Non-repudiation:** setiap kejadian mencatat siapa, sisi mana, peran, nomor versi, hash isi penawaran, waktu, referensi sesi (HMAC, bukan ID sesi), hash perangkat, IP, dan user agent, lalu dirantai dengan HMAC-SHA256. HMAC dipilih karena hash biasa bisa dihitung ulang oleh siapa pun yang dapat menulis ke database. Ini memperkuat bukti keutuhan, tetapi **bukan tanda tangan elektronik tersertifikasi**.
- **Rate limit:** pesan 60 per menit (sudah ada), aksi mengikat 20 per menit, pencarian memakai anggaran `search`, unggahan memakai anggaran `uploads`.

### 3.5 Ketahanan

- **Idempotensi:** pesan memakai `messages.client_message_id` yang unik per percakapan dan pengirim. Aksi mengikat menyimpan kunci pada `negotiation_audit_events`. Tidak ada tabel idempotensi tersendiri (ADR-04).
- **At-least-once:** job `RelayNegotiationEvent` dimasukkan ke tabel `jobs` di dalam transaksi bisnis. Karena antrean memakai database yang sama, baris `jobs` itu sendiri adalah outbox (ADR-06).
- **Setuju melawan revisi:** `expected_offer_version` ditambah `lockForUpdate` dengan urutan kunci tetap. Yang kalah mendapat 409 beserta keadaan terbaru.
- **Koneksi terputus:** pesan teks masuk antrean lokal dengan status yang terlihat. **Aksi mengikat tidak pernah diantrekan**: persetujuan yang terkirim 20 menit kemudian tanpa pengguna melihat layar adalah risiko, bukan fitur.
- **Degradasi:** Pusher mati berarti polling adaptif. Worker antrean mati berarti notifikasi tertunda, sedangkan counter, jawaban, dan persetujuan tetap berjalan karena semuanya HTTP dan transaksi database.

### 3.6 Integrasi hilir dan observabilitas

- **Award:** `PrItemAwardService` menolak bila thread `PENDING_APPROVAL`, `COUNTERED`, atau butuh approval tetapi belum `AGREED`. Payload `pr_item_award_events` menyertakan `offer_version`.
- **PO:** `po_quotations.negotiation_offer_version_id` menunjuk versi yang menjadi dasar PO. Nilai PO tetap dibaca dari `PurchaseOrder::orderedLines()`. Negosiasi tidak pernah menulis ke PO.
- **RFQ atau kontrak:** pada core Impor, PR dan undangannya berperan sebagai RFQ. Tidak ada modul kontrak, jadi tidak ada yang disinkronkan ke sana.
- **Setelah PO terbit:** perubahan tanggal janji tetap di `PoAcknowledgementService`.
- **Metrik teknis:** selisih waktu kejadian sampai relay, jumlah relay gagal (DLQ), jumlah 409, jumlah pemutaran ulang idempoten.
- **Metrik bisnis:** lama siklus dari versi pertama sampai `AGREED`, jumlah putaran, lama giliran per sisi, selisih nilai versi pertama dan versi akhir, dan jumlah kedaluwarsa.

---

## 4. Tahap 3: keputusan dan prioritas

### 4.1 Architectural Decision Records

| ADR | Keputusan | Alternatif yang ditolak | Trade-off yang diterima |
|---|---|---|---|
| ADR-01 | Perluas `conversations`, `messages`, dan `Quotation`. Tambah `negotiation_threads` sebagai lapisan negosiasi. | Modul baru terpisah; menaruh versi di JSON pada `quotations` | Ada dua status (`QuotationStatus` dan `NegotiationStatus`) yang harus ditulis bersama. Dijaga satu penulis dan rekonsiliasi (NEG-31) |
| ADR-02 | Snapshot penuh per versi, bukan menyimpan selisih. | Event sourcing; menyimpan diff | Data lebih besar, tetapi membaca versi lama tidak perlu memutar ulang riwayat dan hash-nya mandiri |
| ADR-03 | OCC dengan `expected_offer_version`, ditambah row lock PR, PR item, Quotation, Thread, Conversation. | Hanya row lock; hanya `updated_at` | Pengguna bisa mendapat 409 dan harus meninjau ulang. Itu memang tujuannya |
| ADR-04 | Kunci idempotensi disimpan pada baris yang dihasilkan aksi. | Tabel `idempotency_keys` dengan respons tersimpan dan masa kedaluwarsa | Respons pemutaran ulang adalah keadaan terkini, bukan salinan respons pertama |
| ADR-05 | Pusher hanya membawa sinyal, dikirim ke channel user yang sudah ada. Data selalu diambil lewat HTTP. | SSE; Reverb; channel per percakapan; mengirim isi pesan | Satu permintaan HTTP tambahan per sinyal. Sebagai gantinya tidak ada otorisasi channel baru, pencabutan akses langsung berlaku, dan sinyal tidak membawa isi ke pihak ketiga. Notifikasi lonceng yang sudah ada tetap membawa pratinjau 50 karakter untuk pesan eksternal; untuk catatan internal tanpa pratinjau (NEG-19) |
| ADR-06 | Tabel `jobs` pada database yang sama menjadi outbox. | Tabel outbox tersendiri dengan relay terjadwal | Terikat pada antrean database. Pindah ke Redis membutuhkan desain ulang, sama seperti ekspor |
| ADR-07 | Audit append-only dengan rantai HMAC per thread dan perintah verifikasi. | Hash tanpa kunci; trigger database; layanan ledger | Kunci harus dikelola. Trigger ditolak karena haknya belum tentu tersedia di hosting bersama |
| ADR-08 | `turn` disimpan bersama `status`; kedaluwarsa dihitung saat dibaca dan ditulis, scheduler hanya mencatatnya. | Kedaluwarsa hanya lewat scheduler | Ada dua jalur yang harus setara. Dijaga tes paritas |
| ADR-09 | Draf revisi supplier disimpan di `quotation_revision_drafts`. | Menyaring tampilan Purchasing | Formulir supplier perlu membaca dua sumber. Menyaring tampilan akan menyisakan ekspor dan grid yang tetap bocor |
| ADR-10 | Approval menjadi pengaturan, default nonaktif, approver adalah user Purchasing yang didaftarkan Admin dan bukan pengaju. | Role baru; memakai Department Head | Perlu satu tabel pengaturan. Tidak mengubah enum `users.role` |

### 4.2 Prioritas

| Kelompok | Isi | Task |
|---|---|---|
| **Foundation/Critical** | Tes karakterisasi, kebocoran draf, pesan gagal senyap, versi, status, audit, idempotensi, OCC, ACL dan kanal internal, lampiran, outbox, uji konkurensi dan keamanan | NEG-01 s.d. NEG-11, NEG-13, NEG-16, NEG-19, NEG-28, NEG-29 |
| **High-Impact UX & Workflow** | Counter-offer, batas waktu, approval, kontrak baca, tautan award dan PO, klien sinkronisasi, seluruh tampilan ruang negosiasi, paket bukti, rilis | NEG-12, NEG-14, NEG-15, NEG-17, NEG-18, NEG-21 s.d. NEG-27, NEG-30, NEG-32, NEG-33 |
| **Advanced Optimization** | Sinyal realtime, metrik, lalu kandidat berikutnya di §4.5 | NEG-20, NEG-31 |

Titik rilis yang aman: setelah NEG-04 (perbaikan mandiri), NEG-11 (persetujuan terlindungi), NEG-21 (backend dan sinkronisasi lengkap), dan NEG-27 (ruang negosiasi).

### 4.3 Default perencana

Berlaku kecuali pemilik produk mengubahnya.

| ID | Default |
|---|---|
| D-01 | Satu thread per quotation. Percakapan PO tanpa quotation tetap chat biasa, ditambah kanal internal |
| D-02 | Purchasing aktif mana pun boleh "Gabung". Kejadian itu masuk audit dan supplier melihat nama yang bergabung |
| D-03 | Supplier boleh memulai percakapan dari quotation miliknya yang sudah dikirim. Pemilik awal adalah `purchase_requisitions.created_by`, lalu `quotations.reviewed_by`; bila keduanya tidak aktif, ditolak dengan pesan yang jelas |
| D-04 | `response_due_date` counter bawaan tiga hari kalender (`config('negotiation.default_response_days')`), bisa diubah, minimal besok. Permintaan revisi berupa teks tidak punya batas kecuali diisi |
| D-05 | Counter qty antara 1 dan qty PR item |
| D-06 | Penawaran yang sudah dikirim tetap tidak bisa ditarik sepihak oleh supplier, sama seperti sekarang |
| D-07 | Counter yang belum dijawab boleh diganti counter baru oleh pembeli |
| D-08 | Admin tidak masuk ke ruang negosiasi. Kebutuhan auditnya dilayani paket bukti |

### 4.4 Keputusan terbuka

| ID | Pertanyaan | Pemilik | Default sementara | Task yang terpengaruh |
|---|---|---|---|---|
| K-01 | Apakah approval dipakai, berapa batas IDR, siapa approver-nya? | Purchasing dan manajemen | Nonaktif | NEG-15 |
| K-02 | Berapa lama jejak audit, IP, dan user agent disimpan, dan bagaimana pengguna diberi tahu? | Legal | Disimpan tanpa penghapusan otomatis; IP dan user agent hanya terlihat Admin | NEG-09, NEG-30 |
| K-03 | Apakah jejak audit ini cukup sebagai bukti, atau diperlukan tanda tangan elektronik tersertifikasi? | Legal | Tidak memakai tanda tangan elektronik | NEG-30 |
| K-04 | Apakah hosting menyediakan pemindai malware (ClamAV atau sejenis)? | Infra | Inspeksi native saja, tampilan tidak mengklaim "bebas virus" | NEG-16 |
| K-05 | Apakah persetujuan mengikat harus meminta password ulang? | Purchasing dan Legal | Tidak | NEG-24 |
| K-06 | Apakah perubahan dalam toleransi boleh disetujui otomatis (pola Oracle iSupplier)? | Purchasing | Tidak | NEG-15 |

### 4.5 Di luar cakupan

Putaran serentak banyak supplier (BAFO, lelang terbalik), penarikan counter, pengeditan atau penghapusan pesan, terjemahan otomatis isi pesan, panggilan suara atau video, negosiasi pada core Local Supplier, perubahan nilai PO setelah terbit, dan membuka kembali quotation `accepted` atau `rejected` (keduanya terminal di `QuotationStatus`).

---

## 5. Tahap 4.1: spesifikasi sistem dan kontrak data

### 5.1 State machine

```mermaid
stateDiagram-v2
    [*] --> DRAFT
    DRAFT --> SUBMITTED: T01 supplier mengirim
    SUBMITTED --> COUNTERED: T02 pembeli counter atau minta revisi
    COUNTERED --> COUNTERED: T03 pembeli mengganti counter
    COUNTERED --> SUBMITTED: T04 supplier menjawab
    SUBMITTED --> PENDING_APPROVAL: T05 setuju, butuh approval
    PENDING_APPROVAL --> SUBMITTED: T06 dikembalikan atau ditarik
    PENDING_APPROVAL --> AGREED: T07 approver menyetujui
    SUBMITTED --> AGREED: T08 setuju, tanpa approval
    SUBMITTED --> REJECTED: T09 pembeli menolak
    COUNTERED --> REJECTED: T10 pembeli mengakhiri
    SUBMITTED --> EXPIRED: T11 masa berlaku lewat
    COUNTERED --> EXPIRED: T12 batas jawaban lewat
    PENDING_APPROVAL --> EXPIRED: T13 masa berlaku lewat
    EXPIRED --> COUNTERED: T14 pembeli minta perpanjangan
    EXPIRED --> SUBMITTED: T15 supplier menjawab terlambat
    EXPIRED --> REJECTED: T16 pembeli mengakhiri
    AGREED --> [*]
    REJECTED --> [*]
```

`DRAFT` tidak pernah disimpan: baris thread dibuat saat pengiriman pertama. Untuk quotation `draft`, `NegotiationStatus::forQuotation()` mengembalikan `DRAFT`, dan Purchasing tidak bisa melihatnya.

**Pemetaan ke `QuotationStatus` dan giliran:**

| `NegotiationStatus` | `QuotationStatus` | `turn` | Award boleh? |
|---|---|---|---|
| `DRAFT` (turunan) | `draft` | `SUPPLIER` | tidak |
| `SUBMITTED` | `submitted`, atau `all_unavailable` bila versi terakhir `no_bid` | `BUYER` | ya, kecuali `no_bid` atau approval diwajibkan |
| `COUNTERED` | `revision_requested` | `SUPPLIER` | tidak |
| `PENDING_APPROVAL` | `submitted` | `APPROVER` | tidak |
| `AGREED` | `accepted` | `NONE` | ya |
| `REJECTED` | `rejected` | `NONE` | tidak |
| `EXPIRED` | tidak berubah dari sebelum kedaluwarsa | `BUYER` bila dari `SUBMITTED` atau `PENDING_APPROVAL`, `SUPPLIER` bila dari `COUNTERED` | ikuti aturan `isExpired()` yang sudah ada |

**Transisi valid:**

| ID | Dari | Ke | Pelaku | Syarat | Versi baru | `event` audit |
|---|---|---|---|---|---|---|
| T01 | `DRAFT` | `SUBMITTED` | Supplier | Aturan `QuotationSubmissionService` | `offer` atau `no_bid` | `offer_submitted` |
| T02 | `SUBMITTED` | `COUNTERED` | Pembeli `can_decide` | `expected_offer_version` cocok, tidak dikunci award/PO, PR tidak dibatalkan | `counter`, atau tidak ada bila hanya permintaan revisi | `counter_sent` atau `revision_requested` |
| T03 | `COUNTERED` | `COUNTERED` | Pembeli `can_decide` | sama dengan T02 | `counter` | `counter_replaced` |
| T04 | `COUNTERED` | `SUBMITTED` | Supplier pemilik | `expected_offer_version` cocok; `counter_accepted` hanya bila versi terakhir `counter` dan belum lewat batas | `counter_accepted`, `offer_held`, `offer`, atau `no_bid` | `counter_accepted`, `offer_held`, `offer_submitted` |
| T05 | `SUBMITTED` | `PENDING_APPROVAL` | Pembeli `can_decide` | Syarat T08 terpenuhi, nilai mencapai batas, ada approver lain yang aktif | tidak | `approval_requested` |
| T06 | `PENDING_APPROVAL` | `SUBMITTED` | Approver (kembalikan) atau pengaju (tarik) | Alasan wajib | tidak | `approval_returned`, `approval_withdrawn` |
| T07 | `PENDING_APPROVAL` | `AGREED` | Approver, bukan pengaju | Masa berlaku diperiksa ulang | tidak | `approval_granted`, lalu `deal_agreed` |
| T08 | `SUBMITTED` | `AGREED` | Pembeli `can_decide` | `canApproveBy()`, ada item tersedia, belum kedaluwarsa, approval tidak diwajibkan | tidak | `deal_agreed` |
| T09 | `SUBMITTED` | `REJECTED` | Pembeli `can_decide` | Alasan wajib | tidak | `deal_rejected` |
| T10 | `COUNTERED` | `REJECTED` | Pembeli `can_decide` | Alasan wajib | tidak | `deal_rejected` |
| T11 | `SUBMITTED` | `EXPIRED` | Sistem | `validity_until` lebih kecil dari `BusinessTime::today()` | tidak | `offer_expired` |
| T12 | `COUNTERED` | `EXPIRED` | Sistem | `response_due_date` lebih kecil dari `BusinessTime::today()` | tidak | `offer_expired` |
| T13 | `PENDING_APPROVAL` | `EXPIRED` | Sistem | sama dengan T11 | tidak | `offer_expired` |
| T14 | `EXPIRED` | `COUNTERED` | Pembeli `can_decide` | sama dengan T02; award yang belum menjadi PO dilepas seperti `releaseUnorderedAwardsForExpiredRevision()` | `counter` atau tidak ada | `counter_sent` atau `revision_requested` |
| T15 | `EXPIRED` | `SUBMITTED` | Supplier pemilik | Quotation `revision_requested` | `offer_held`, `offer`, atau `no_bid` | sama dengan T04 |
| T16 | `EXPIRED` | `REJECTED` | Pembeli `can_decide` | Alasan wajib | tidak | `deal_rejected` |

**Transisi tidak valid (wajib ditolak dan diuji):**

- Apa pun dari `AGREED` atau `REJECTED`.
- `COUNTERED` ke `AGREED` atau `PENDING_APPROVAL`. Supplier harus menjawab lebih dulu.
- `EXPIRED` ke `AGREED` atau `PENDING_APPROVAL`.
- `PENDING_APPROVAL` ke `COUNTERED` atau `REJECTED`. Tarik approval lebih dulu.
- Approval oleh pengajunya sendiri.
- Semua transisi oleh pengguna saat `lock_reason` terisi: `AWARDED`, `PO_ISSUED`, atau `PR_CANCELLED`. Pengecualian tunggal adalah T14 untuk award yang belum menjadi PO pada penawaran kedaluwarsa, sesuai `canRequestValidityUpdateForExpiredAward()`.

### 5.2 Skema

Semua tabel InnoDB, `utf8mb4`. Uang dan berat disimpan `DECIMAL` dan diperlakukan sebagai string di PHP lewat `App\Support\Money`.

**`negotiation_threads`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `id` | bigint PK | Model memakai `HasHashids` |
| `quotation_id` | FK `quotations`, restrict, **unique** | Satu thread per quotation |
| `pr_id` | FK `purchase_requisitions`, restrict | |
| `supplier_id` | FK `users`, restrict | Selalu `users.id` |
| `conversation_id` | FK `conversations`, restrict, nullable, unique | Percakapan utama; null sampai ada pesan pertama |
| `status` | varchar(24) | CHECK: enam nilai tanpa `DRAFT` |
| `turn` | varchar(12) | CHECK: `NONE` jika dan hanya jika status `AGREED` atau `REJECTED` |
| `turn_started_at` | timestamp | Dasar SLA |
| `current_offer_version` | unsigned int, default 0 | Token OCC |
| `validity_until` | date, nullable | Salinan `validity_period` versi supplier terakhir |
| `response_due_date` | date, nullable | Diisi saat masuk `COUNTERED`, dikosongkan saat supplier menjawab |
| `approval_requested_by`, `approval_requested_at` | nullable | CHECK: keduanya terisi atau keduanya null |
| `agreed_offer_version`, `agreed_by`, `agreed_at` | nullable | CHECK: `agreed_offer_version` terisi jika dan hanya jika `AGREED` |
| `audit_seq`, `audit_head_hash` | unsigned int default 0, char(64) nullable | Kepala rantai audit |
| timestamps | | |

Indeks: `(status, turn, turn_started_at)`, `(supplier_id, status)`, `(status, response_due_date)`, `(status, validity_until)`.

**`negotiation_offer_versions`** (append-only)

| Kolom | Tipe | Catatan |
|---|---|---|
| `id` | bigint PK | |
| `negotiation_thread_id` | FK restrict | unique bersama `offer_version` |
| `offer_version` | unsigned int | Mulai 1 |
| `party` | varchar(10) | CHECK `SUPPLIER`, `BUYER` |
| `kind` | varchar(20) | CHECK `offer`, `no_bid`, `counter`, `counter_accepted`, `offer_held`, `baseline` |
| `basis_offer_version` | unsigned int, nullable | Versi yang dijawab |
| `currency` | char(3) | Counter selalu memakai mata uang supplier |
| `exchange_rate_id`, `rate_to_idr` | nullable, tipe mengikuti `exchange_rates` | Snapshot |
| `payment_terms`, `note` | text, nullable | |
| `estimated_delivery`, `validity_period`, `response_due_date` | date, nullable | |
| `total_amount`, `total_amount_idr` | decimal(20,4), IDR nullable | IDR null bila kurs tidak ada, tidak pernah dianggap 1 |
| `content_hash` | char(64) | SHA-256 atas isi komersial, §5.6 |
| `created_by`, `created_by_name` | FK restrict nullable, varchar nullable | Null hanya untuk `baseline` |
| `created_at` | timestamp | Tanpa `updated_at` |

**`negotiation_offer_version_lines`** (append-only): `negotiation_offer_version_id` FK restrict, `pr_item_id` (unique bersama versi), `material_name`, `shape`, `requested_qty`, `is_available`, `qty`, `price_per_kg` decimal(15,4) nullable, `weight_per_unit` decimal(12,4) nullable, `total_weight_kg` decimal(18,4) nullable, `amount` decimal(20,4), `dimensions` JSON, `notes`. `quotation_item_id` sengaja tidak disimpan karena item dibuat ulang setiap revisi.

**`messages`** (penambahan)

| Kolom | Tipe | Catatan |
|---|---|---|
| `type` | varchar(24), default `text` | `text`, `system`, `offer`, `counter`, `counter_accepted`, `offer_held`, `revision_request`, `decision`, `approval` |
| `visibility` | varchar(10), default `external` | CHECK `external`, `internal`. Tidak bisa diubah |
| `client_message_id` | char(36), nullable | unique `(conversation_id, sender_id, client_message_id)` |
| `payload` | JSON, nullable | `{"key": "negotiation.event.counter_sent", "params": {...}}`, dirender dalam bahasa pembaca |
| `negotiation_offer_version_id` | FK restrict, nullable | Sumber kartu penawaran |

Indeks `(conversation_id, visibility, id)`. FK `conversation_id` dan `sender_id` diubah dari cascade ke restrict. `body` tetap terisi teks cadangan supaya tampilan lama dan pratinjau tetap bekerja.

**`conversation_participants`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `conversation_id`, `user_id` | FK restrict, unique berpasangan | |
| `side` | varchar(10) | `BUYER`, `SUPPLIER`. **Hak membaca kanal internal diturunkan dari kolom ini**, tidak disimpan terpisah |
| `role` | varchar(16) | `OWNER`, `COLLABORATOR`, `APPROVER`, `AUDITOR` (baca saja) |
| `can_decide` | boolean, default false | CHECK: false untuk sisi `SUPPLIER` dan role `AUDITOR` |
| `last_read_message_id` | bigint, nullable | Status baca per orang |
| `added_by`, `joined_at`, `removed_at` | | Dinonaktifkan, tidak dihapus |

**`negotiation_audit_events`** (append-only): `id`, `negotiation_thread_id` FK restrict, `seq` (unique bersama thread), `event`, `offer_version` nullable, `actor_id` **tanpa foreign key**, `actor_name`, `actor_side` (`BUYER`, `SUPPLIER`, `SYSTEM`), `actor_role`, `session_ref`, `device_hash`, `ip_address`, `user_agent` (maks. 255), `idempotency_key` nullable (unique bersama `actor_id`), `request_fingerprint`, `payload` JSON, `prev_hash`, `event_hash`, `hash_key_id`, `occurred_at`.

`actor_id` tidak memakai `nullOnDelete`: mengosongkan kolom saat user dihapus akan merusak hash baris itu.

**Tabel lain:**

- `quotation_revision_drafts`: `quotation_id` unique FK cascade, `payload` JSON, `saved_by`, timestamps.
- `negotiation_settings`: `setting_key` unique, `is_enabled`, `payload` JSON, `updated_by`, timestamps (pola `finance_approval_settings`).
- `po_quotations.negotiation_offer_version_id`: FK restrict, nullable.
- `attachments`: tidak berubah. Visibilitas lampiran mengikuti `Message` pemiliknya; integritas memakai `file_inspections.sha256`.

### 5.3 Kontrak API

Semua route berada di group `auth` pada `routes/web.php`, memakai session dan CSRF. `{negotiation}` adalah hashid `NegotiationThread`; `{id}` adalah hashid `Conversation`.

| Method dan URI | Nama route | Pelaku | Task |
|---|---|---|---|
| `POST /conversations/{id}/messages` | `conversations.messages.store` (sudah ada, diperluas) | Peserta | NEG-10, NEG-13 |
| `GET /conversations/{id}/messages/latest?after_id=&limit=` | `conversations.messages.latest` (sudah ada) | Peserta | NEG-02 |
| `GET /conversations/{id}/messages/older?before_id=` | `conversations.messages.older` (sudah ada) | Peserta | NEG-13 |
| `GET /conversations/{id}/messages/search?q=&cursor=` | `conversations.messages.search` | Peserta | NEG-17 |
| `GET /conversations/{id}/attachments?type=&sender=&from=&to=&cursor=` | `conversations.attachments.index` | Peserta | NEG-17 |
| `POST /conversations/{id}/participants` | `conversations.participants.store` | Purchasing | NEG-13 |
| `DELETE /conversations/{id}/participants/{participant}` | `conversations.participants.destroy` | Pemilik percakapan | NEG-13 |
| `POST /supplier/quotations/{quotation}/conversation` | `supplier.conversations.start` | Supplier pemilik | NEG-13 |
| `GET /negotiations/{negotiation}/state` | `negotiations.state` | Peserta | NEG-17 |
| `GET /negotiations/{negotiation}/versions` | `negotiations.versions.index` | Peserta | NEG-17 |
| `GET /negotiations/{negotiation}/versions/compare?from=&to=` | `negotiations.versions.compare` | Peserta | NEG-17 |
| `POST /negotiations/{negotiation}/counter-offers` | `negotiations.counter-offers.store` | Pembeli `can_decide` | NEG-12 |
| `POST /negotiations/{negotiation}/counter-responses` | `negotiations.counter-responses.store` | Supplier pemilik | NEG-12 |
| `POST /negotiations/{negotiation}/revision-requests` | `negotiations.revision-requests.store` | Pembeli `can_decide` | NEG-11 |
| `POST /negotiations/{negotiation}/decisions` | `negotiations.decisions.store` | Pembeli `can_decide` | NEG-11 |
| `POST /negotiations/{negotiation}/approvals` | `negotiations.approvals.store` | Approver atau pengaju | NEG-15 |
| `POST /negotiations/{negotiation}/evidence` | `negotiations.evidence.store` | Peserta, Admin | NEG-30 |

Route lama tetap ada: `conversations.quick-action` dan `purchasing.quotations.accept|reject|request-revision|generate-po` menjadi pembungkus tipis di atas service yang sama.

**Header:** `Idempotency-Key: <UUID v4>` wajib pada semua `POST /negotiations/*` kecuali `evidence`, dan opsional pada `messages.store` selama masa transisi.

**Contoh permintaan:**

```jsonc
// POST /negotiations/{negotiation}/counter-offers
{
  "expected_offer_version": 3,
  "response_due_date": "2026-12-22",
  "note": "Mohon sesuaikan harga untuk qty penuh.",
  "terms": { "payment_terms": "TT 45 hari", "estimated_delivery": "2027-01-20", "validity_period": "2027-01-10" },
  "lines": [ { "pr_item_id": 8123, "price_per_kg": "1.8500", "qty": 20 } ]
}

// POST /negotiations/{negotiation}/counter-responses
{ "expected_offer_version": 4, "response": "accept_counter", "note": null }   // atau "hold_offer"

// POST /negotiations/{negotiation}/revision-requests
{ "expected_offer_version": 3, "note": "Mohon cek ulang dimensi item 2.", "response_due_date": null }

// POST /negotiations/{negotiation}/decisions
{ "expected_offer_version": 5, "decision": "accept", "note": null }           // atau "reject"

// POST /negotiations/{negotiation}/approvals
{ "expected_offer_version": 5, "decision": "approve", "reason": null }        // atau "return", "withdraw"
```

Field yang tidak dikirim di `terms` berarti tidak diubah. Baris yang tidak dikirim di `lines` memakai angka versi supplier terakhir. Counter yang tidak mengubah apa pun ditolak 422.

**Respons berhasil** (semua `POST /negotiations/*` kecuali `evidence`; nilai hanya contoh):

```jsonc
{
  "success": true,
  "message_id": 9012,
  "negotiation": {
    "id": "<hashid>", "status": "COUNTERED", "turn": "SUPPLIER",
    "offer_version": 4, "agreed_offer_version": null,
    "response_due_date": "2026-12-22", "validity_until": "2027-01-05",
    "lock_reason": null,
    "current": { "party": "BUYER", "kind": "counter", "currency": "USD", "total_amount": "12400.0000", "total_amount_idr": "201500000.0000" },
    "permissions": { "counter": true, "request_revision": true, "respond": false, "accept": false, "reject": true, "approve": false, "note_internal": true }
  }
}
```

`permissions` dihitung server dengan guard yang sama dengan aksinya. Klien tidak menyimpulkan izin dari status. Kunci `note_internal` dan `approve` tidak dikirim ke supplier, dan `PENDING_APPROVAL` dikirim ke supplier dengan label "Sedang ditinjau pembeli".

**Kode kesalahan:**

| HTTP | `code` | Kapan | Yang dilakukan klien |
|---|---|---|---|
| 400 | `idempotency_key_required` | Header tidak ada atau bukan UUID | Bug klien, catat |
| 403 | tidak ada | Policy menolak | Tampilkan pesan, muat ulang state |
| 404 | tidak ada | Hashid salah atau flag mati | Kembali ke daftar |
| 409 | `offer_version_conflict` | `expected_offer_version` berbeda. Menyertakan `negotiation` terbaru | Tawarkan pembanding versi |
| 419 | tidak ada | CSRF atau sesi berakhir | Alur sambung ulang yang sudah ada, simpan draf |
| 422 | `idempotency_key_reused` | Kunci sama dengan isi berbeda | Bug klien, catat |
| 422 | `invalid_transition`, `negotiation_locked`, atau error field | Aturan bisnis atau validasi | Tampilkan `message` |
| 429 | tidak ada | Rate limit | Tunggu `Retry-After` |

### 5.4 Event realtime

Nama event `negotiation.signal` pada channel privat `App.Models.User.{id}` yang sudah ada. Server memilih penerima saat mengirim.

```jsonc
{
  "v": 1,
  "conversation": "<hashid>",
  "negotiation": "<hashid atau null>",
  "last_message_id": 9012,
  "offer_version": 4,
  "status": "COUNTERED",
  "occurred_at": "2026-12-17T02:12:05Z"
}
```

Tidak pernah memuat isi pesan, nama, atau angka penawaran. Untuk catatan internal, penerimanya hanya peserta `BUYER`. Klien memakai sinyal hanya sebagai pemicu `conversations.messages.latest` dan `negotiations.state`.

Job `RelayNegotiationEvent` di sisi server membawa `negotiation_audit_event_id` atau `message_id` saja, tanpa isi.

### 5.5 Konfigurasi

`config/negotiation.php`, dibaca hanya melalui `App\Support\Negotiation\NegotiationFeatures`:

| Kunci | Env | Default | `phpunit.xml` |
|---|---|---|---|
| `workspace_enabled` | `NEGOTIATION_WORKSPACE_ENABLED` | `false` sampai NEG-33 | `false` |
| `counter_offer_enabled` | `NEGOTIATION_COUNTER_OFFER_ENABLED` | `false` sampai NEG-33 | `false` |
| `realtime_signal_enabled` | `NEGOTIATION_REALTIME_SIGNAL_ENABLED` | `true` | `false` |
| `default_response_days` | `NEGOTIATION_DEFAULT_RESPONSE_DAYS` | `3` | |
| `queue` | `NEGOTIATION_QUEUE` | `default` | |
| `audit.key`, `audit.key_id` | `NEGOTIATION_AUDIT_KEY`, `NEGOTIATION_AUDIT_KEY_ID` | kosong | kunci tes |

Pencatatan versi, OCC, kanal internal, dan audit **tidak punya saklar**: mematikannya akan membuat lubang pada riwayat. Suite umum tetap memakai tampilan lama karena dua flag pertama mati; tes ruang negosiasi menyalakannya sendiri.

### 5.6 Bentuk kanonik untuk hash

Satu kelas, `App\Support\Negotiation\CanonicalJson`:

1. Kunci objek diurutkan `ksort` rekursif; urutan array daftar dipertahankan. Baris versi diurutkan menurut `pr_item_id`.
2. Angka desimal selalu string dengan skala tetap (`"1.8500"`). Integer tetap integer. Tidak ada float.
3. Waktu `Y-m-d\TH:i:s\Z` dalam UTC; tanggal `Y-m-d`.
4. `json_encode` dengan `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`.

Verifikasi selalu membentuk ulang JSON kanonik dari kolom. Jangan meng-hash teks JSON mentah dari database: MySQL mengurutkan ulang kunci kolom JSON, sedangkan MariaDB menyimpannya sebagai teks.

```
commercial   = { currency, exchange_rate_id, payment_terms, estimated_delivery, validity_period, lines[] }
lines[]      = { pr_item_id, is_available, qty, price_per_kg, weight_per_unit, amount, dimensions }
content_hash = SHA256( canonical(commercial) )
event_hash   = HMAC_SHA256( key[hash_key_id], canonical({ thread_id, seq, event, offer_version, actor_id, actor_name,
                 actor_side, actor_role, session_ref, device_hash, ip_address, user_agent, idempotency_key,
                 request_fingerprint, payload, occurred_at, prev_hash }) )
```

`content_hash` hanya memuat isi komersial, supaya versi supplier terakhir bisa dibandingkan dengan quotation aktif saat accept. `party`, `kind`, `basis_offer_version`, `response_due_date`, `note`, dan `content_hash` sendiri wajib disalin ke `payload` audit, sehingga semuanya tetap terlindungi rantai HMAC.

### 5.7 Urutan kunci dan isi transaksi

Urutan wajib: `purchase_requisitions`, `pr_items`, `quotations`, `negotiation_threads`, `conversations`. Setiap aksi mengikat melakukan hal berikut dalam satu `DB::transaction(..., 3)`:

1. Kunci baris sesuai urutan. **Jangan membaca tanpa lock sebelum ini.** Pada REPEATABLE READ, pembacaan biasa pertama menetapkan snapshot, sehingga pembacaan berikutnya bisa melihat keadaan lama meskipun lock sudah didapat.
2. Cari `idempotency_key` milik pelaku dengan `lockForUpdate()`. Bila ada: isi sama mengembalikan keadaan terkini dengan header `Idempotency-Replayed: true`; isi berbeda 422.
3. Otorisasi ulang dengan data terkunci.
4. Hitung kedaluwarsa. Bila kedaluwarsa, perlakukan status sebagai `EXPIRED`.
5. Periksa `lock_reason`, transisi, dan `expected_offer_version`.
6. Tulis versi (bila ada), quotation lewat `QuotationStateEngine`, thread, satu pesan linimasa, satu kejadian audit (T07 menulis dua). Bila thread belum punya percakapan: counter dan permintaan revisi membuatnya, sedangkan pengiriman supplier, accept, dan reject tidak menulis pesan. Tab Perbandingan Versi membaca versi langsung, jadi tidak ada putaran yang hilang dari tampilan.
7. Masukkan job `RelayNegotiationEvent` ke antrean database.

---

## 6. Tahap 4.2: paket kerja

Aturan umum untuk setiap task: ikuti `AGENTS.md`; tulis teks di `lang/en` dan `lang/id`; jalankan `vendor/bin/pint --test` pada file PHP yang disentuh; perintah tes pada kriteria penerimaan harus benar-benar dijalankan dan hasilnya dilaporkan. Route baru didaftarkan di semua tempat pada tabel §6.1 **dalam task yang membuatnya**.

### 6.1 Daftar pendaftaran route

| Tempat | Yang ditambahkan | Bila terlewat |
|---|---|---|
| `routes/web.php` | Setelah route statis, sebelum parameter dinamis; `throttle:20,1` untuk aksi mengikat | Route tertangkap parameter |
| `DecodeHashids::HASHED_PARAM_KEYS` | `negotiation`, `participant` | Controller menerima string hash |
| `EnforceSupplierDomain` | `negotiations.*` di kedua pemeriksaan yang memuat `conversations.*` | Operator lokal dan supplier lokal bisa masuk |
| `config/menu_registry.php` | `negotiations.*` dan route `conversations.*` baru pada `purchasing.conversations` dan `supplier-import.conversations`, lalu `php artisan menu:sync` saat rilis | `canAccessRoute` mengizinkan route yang tidak dikenal, jadi mencabut menu Chat tidak menutup endpoint baru |
| `MaintenanceModuleRegistry` | `negotiations.*` pada modul `import.chat` | `MaintenanceModuleRegistryTest` gagal |
| `WorkspaceShell` | Pola non-shell untuk endpoint JSON | JSON dibungkus shell |
| `config/portal_sessions.php` | Hanya halaman HTML baru | `PortalSessionRegistryCompletenessTest` gagal |
| `SessionLifecycle::PASSIVE_POLL_ROUTES` | `negotiations.state` | Polling memperpanjang sesi yang ditinggal |
| `LimitOperationalRequests` | `search` untuk pencarian. `conversations.messages.store` sudah memakai `uploads` bila ada berkas | Tidak ada batas |

### Fase 0: perbaikan yang bisa dirilis sendiri

#### NEG-01: Kunci perilaku sekarang dengan tes karakterisasi
- **Target Layer:** `Backend`
- **Dependencies:** tidak ada
- **Objective & Technical Spec:** Tambah `tests/Feature/Negotiation/ConversationCharacterizationTest.php` memakai `tests/Feature/Procurement/ProcurementFixtures.php`. Kunci: lima quick action dan efeknya pada `quotations.status`; bentuk JSON `drawerShow`, `store`, `latest`, `older`; aturan `isReferencedByAwardOrPurchaseOrder`; pemegang giliran setelah kirim; `quotation_item_id` berubah setelah revisi. Tambah tes yang membuktikan CT-03 dan CT-10, tandai dengan `markTestIncomplete('CT-03, ditutup NEG-04')` agar suite tetap hijau sampai task penutupnya mengaktifkannya.
- **Edge Cases & Guardrails:** Jangan mengubah kode produksi. `UserFactory` memberi scope `import` ke semua supplier; hapus scope bila menguji supplier khusus lokal. Tes yang membutuhkan baris `menus` harus menjalankan `menu:sync` di `setUp`.
- **Acceptance Criteria & Verification:** `php artisan test --filter=ConversationCharacterizationTest` hijau. Suite yang ada (`ChatDrawerDraftIsolationTest`, `ConversationHistoryPaginationTest`, `ConversationUnreadCountTest`, `NotificationConversationMuteTest`, `Procurement/QuotationReviewInvariantTest`) tetap hijau tanpa perubahan.

#### NEG-02: Perbaiki jalur baca dan tulis pesan
- **Target Layer:** `Backend`
- **Dependencies:** NEG-01
- **Objective & Technical Spec:**
  1. `latest()`: tandai baca hanya baris dengan `read_at IS NULL`; batasi `limit` 1 sampai 100 (default 50), urut `id` naik, tambah `has_more`.
  2. `read_at_display` memakai `RegionalDisplayFormatter`, bukan `format('H:i')`.
  3. `drawerIndex()`: ambil id percakapan yang dimute dalam satu query, lalu teruskan ke `formatConversation()`.
  4. `sendMessage()`: kunci baris `conversations` dengan `lockForUpdate()` sebelum `messages()->create()`.
  5. Samakan status yang boleh memulai chat di `startFromPr` dengan `$chatAvailable` (termasuk `all_unavailable`) lewat satu konstanta `Quotation::CHAT_STATUSES`.
- **Edge Cases & Guardrails:** Field respons lama tetap ada. Polling pasif tidak boleh memperpanjang sesi (`SessionLifecycle::PASSIVE_POLL_ROUTES`). Klien lama tanpa `limit` harus tetap menerima semua pesan baru lewat beberapa kali polling.
- **Acceptance Criteria & Verification:** Tes baru `ConversationReadPathTest`: `read_at` tidak berubah pada polling kedua; 130 pesan baru terambil dalam 3 panggilan tanpa hilang atau ganda; jumlah query `drawerIndex` sama untuk 2 dan 20 percakapan; `startFromPr` menerima `all_unavailable`. Aktifkan tes CT-10.

#### NEG-03: Status kirim yang jujur
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-01
- **Objective & Technical Spec:** Di `conversations/show.blade.php` dan `partials/chat-drawer.blade.php`, periksa `res.ok` sebelum `res.json()`. Pesan yang gagal tetap tampil dengan teks "Belum terkirim", alasan dari server bila ada, dan tombol "Kirim ulang". Teks dan lampiran tidak dikosongkan sebelum server menjawab berhasil. Untuk 419, pakai alur sambung ulang yang sudah ada. Setelah quick action, perbarui konteks dan daftar aksi dari respons yang sudah dikirim server.
- **Edge Cases & Guardrails:** Ini perbaikan sementara pada skrip inline; jangan memindahkannya ke modul (itu NEG-21). Respons bukan JSON (halaman error HTML) tidak boleh melempar error yang tidak tertangani. Pertahankan penjagaan IME pada Enter.
- **Acceptance Criteria & Verification:** Tes statis `tests/js/conversation-send-state.test.mjs` memeriksa kedua berkas tidak memanggil `.json()` sebelum memeriksa `ok`. Verifikasi browser manual dengan respons 422, 429, dan jaringan putus. Catat hasilnya.

#### NEG-04: Pisahkan draf revisi supplier dari penawaran aktif
- **Target Layer:** `Backend`
- **Dependencies:** NEG-01
- **Objective & Technical Spec:**
  1. Migrasi `quotation_revision_drafts` (§5.2).
  2. `QuotationSubmissionService::save()`: bila `action` bukan `submitted` dan status `revision_requested`, simpan payload tervalidasi ke tabel draf di bawah lock yang sama, tanpa menyentuh `quotations` dan `quotation_items`. Saat `submitted`, hapus draf dalam transaksi yang sama.
  3. `Supplier/QuotationController::create()`: bila ada draf, isi formulir dari draf dan tampilkan waktu simpannya.
  4. `QuotationListController::show()`: 404 untuk quotation `draft`.
- **Edge Cases & Guardrails:** Pengiriman pertama (status `draft`) tidak berubah. Payload tidak boleh memuat berkas; bila `ProcurementFeatures::shipmentMtcEnabled()` mati, unggahan MTC pada draf revisi masih ada, jadi tolak berkasnya dengan pesan yang jelas atau simpan berkas hanya saat submit. Bila PR item berubah sejak draf disimpan, abaikan baris yang tidak ada dan beri tahu supplier. Draf lama yang sudah menimpa quotation aktif tidak bisa dipulihkan; laporkan jumlah quotation `revision_requested` yang `updated_at`-nya lebih baru dari `submitted_at` sebagai kandidat, jangan mengubahnya.
- **Acceptance Criteria & Verification:** `QuotationRevisionDraftIsolationTest`: setelah supplier menyimpan draf, halaman quotation Purchasing, `purchasing.quotations.grid-data`, `drawerShow`, dan `QuotationDetailExport` masih memuat angka terakhir yang dikirim; formulir supplier memuat angka draf; submit memakai angka draf dan menghapus barisnya; supplier lain tidak bisa membacanya. Aktifkan tes CT-03. Jalankan juga `SupplierDataIsolationTest`.

### Fase 1: skema dan state machine

#### NEG-05: Migrasi inti negosiasi
- **Target Layer:** `Database`
- **Dependencies:** NEG-01
- **Objective & Technical Spec:** Buat `negotiation_threads`, `negotiation_offer_versions`, `negotiation_offer_version_lines`, `negotiation_audit_events`, dan `negotiation_settings` sesuai §5.2, termasuk semua CHECK dan indeks dengan nama eksplisit paling panjang 64 karakter.
- **Edge Cases & Guardrails:** `down()` melempar exception bila versi atau audit sudah berisi baris. `actor_id` pada audit tanpa foreign key. Jangan menambah trigger. Uji urutan `up`, `down`, `up`.
- **Acceptance Criteria & Verification:** `NegotiationMigrationTest` (testsuite `Serial`, dikecualikan dari `Parallel` di `phpunit.xml`): CHECK menolak status tidak dikenal, `turn = NONE` pada `SUBMITTED`, dan `agreed_offer_version` pada status selain `AGREED`; unique menolak dua thread per quotation dan dua `offer_version` yang sama; `down()` menolak bila ada data. Hijau di MySQL 8.0 dan MariaDB 11.4 (job CI `deep`).

#### NEG-06: Migrasi peserta dan kolom pesan
- **Target Layer:** `Database`
- **Dependencies:** NEG-05
- **Objective & Technical Spec:** Buat `conversation_participants`; tambah kolom `messages`; ubah FK cascade menjadi restrict pada `conversations` dan `messages`. Isi awal peserta dari pasangan yang ada: `purchasing_user_id` menjadi `BUYER`, `OWNER`, `can_decide = true`; `supplier_user_id` menjadi `SUPPLIER`, `OWNER`. Isi `last_read_message_id` dari pesan lawan terakhir yang `read_at`-nya terisi. Proses per 500 baris.
- **Edge Cases & Guardrails:** Aman dijalankan ulang (`insertOrIgnore`). `messages` bisa besar: tambahkan kolom dengan default, jangan mengisi `type` dan `visibility` baris per baris. Penghapusan user yang punya percakapan sekarang gagal di `Admin/UserController::destroy`; ganti pesan generiknya dengan pesan yang menyarankan menonaktifkan akun.
- **Acceptance Criteria & Verification:** Diuji dalam `NegotiationMigrationTest`: jumlah peserta sama dengan dua kali jumlah percakapan; hitungan belum dibaca per pengguna sebelum dan sesudah migrasi sama; menghapus user dengan pesan ditolak dan pesannya utuh; CHECK menolak `can_decide` pada `SUPPLIER`.

#### NEG-07: Enum, model, dan state engine
- **Target Layer:** `Backend`
- **Dependencies:** NEG-05
- **Objective & Technical Spec:** `App\Enums\NegotiationStatus` dengan `allowedTransitions()`, `turn()`, `forQuotation()`. `App\Enums\NegotiationTurn`. Model `NegotiationThread` (`HasHashids`), `NegotiationOfferVersion`, `NegotiationOfferVersionLine`, `NegotiationAuditEvent`. Model versi, baris, dan audit menolak `updating` dan `deleting` dengan `LogicException` seperti `PrItemAwardEvent`. `NegotiationThread::effectiveStatus()` menghitung `EXPIRED`; `lockReason()` mengembalikan `AWARDED`, `PO_ISSUED`, `PR_CANCELLED`, atau null. `NegotiationStateEngine::transition()` menjadi satu-satunya penulis `status` dan `turn`. Label dan tone lewat `StatusHelper`.
- **Edge Cases & Guardrails:** `lockReason()` memakai `Quotation::isReferencedByAwardOrPurchaseOrder()`, jangan menulis ulang query-nya. `effectiveStatus()` tidak boleh menulis. Padanan SQL `scopeWhereEffectiveStatus()` diubah bersamaan.
- **Acceptance Criteria & Verification:** `NegotiationStatusTest` (unit) memeriksa seluruh matriks 7 x 7: 16 transisi valid pada §5.1 diterima, sisanya ditolak. `NegotiationEffectiveStatusParityTest`: hasil PHP dan SQL sama untuk semua kombinasi status dengan tanggal kemarin, hari ini, besok, dan null. Model append-only menolak update dan delete.

#### NEG-08: Perekam versi dan baseline
- **Target Layer:** `Backend`
- **Dependencies:** NEG-04, NEG-07
- **Objective & Technical Spec:** `App\Services\Negotiation\OfferVersionRecorder::recordSupplierOffer(Quotation, kind, ?basis, User)` membaca quotation yang baru ditulis, membuat versi, baris, dan `content_hash`, lalu menaikkan `current_offer_version`. Panggil dari `QuotationSubmissionService::save()` tepat sebelum `DB::commit()` saat `action === 'submitted'`. Buat thread bila belum ada. Perintah `negotiations:baseline` (dry-run bawaan, `--execute`) membuat `offer_version = 1` dengan `kind = baseline` untuk quotation non-draft yang belum punya thread, dengan status sesuai pemetaan §5.1 dan `created_by = null`. Untuk quotation `accepted`, isi `agreed_offer_version = 1` serta `agreed_by` dan `agreed_at` dari data review. Perekam dan baseline mengisi `conversation_id` dengan percakapan tertua untuk PR dan supplier itu bila sudah ada.
- **Edge Cases & Guardrails:** Total dihitung dari `resolved_amount` lewat `Money`, bukan float. Baseline tidak boleh mengaku sebagai riwayat asli: tampil sebagai "Posisi awal saat fitur diaktifkan". Quotation yang dikirim di antara migrasi dan baseline membuat thread sendiri; perintah melewatinya. Kegagalan mencatat versi harus menggagalkan pengiriman quotation.
- **Acceptance Criteria & Verification:** `OfferVersionCaptureTest`: kirim, minta revisi, kirim ulang menghasilkan v1 dan v2 dengan angka masing-masing utuh; `content_hash` berubah bila satu harga berubah dan sama bila isi sama; total sama dengan nilai yang ditampilkan halaman quotation; baseline dijalankan dua kali tidak menambah baris; kegagalan yang dipaksakan di perekam membuat quotation tidak berubah.

### Fase 2: backend, keamanan, dan audit

#### NEG-09: Jejak audit berantai
- **Target Layer:** `Security`
- **Dependencies:** NEG-07, NEG-08
- **Objective & Technical Spec:** `CanonicalJson` (§5.6) dan `NegotiationAuditRecorder::record(thread, event, actor, context, payload)`: kunci baris thread, pakai `audit_seq + 1` dan `audit_head_hash` sebagai `prev_hash`, hitung HMAC, simpan, perbarui kepala rantai. `AuditContext::fromRequest()` mengisi `session_ref` (HMAC ID sesi), `device_hash` dari `KnownDeviceService`, IP, dan user agent; `AuditContext::system()` untuk proses latar. Pasang pada `OfferVersionRecorder` (`offer_submitted` untuk pengiriman pertama dan ulang lewat formulir) dan pada `negotiations:baseline` (`baseline_created`, pelaku `SYSTEM`). Perintah `negotiations:verify-audit {--thread=} {--json}` memeriksa urutan `seq`, `prev_hash`, `event_hash`, kepala rantai, dan `content_hash` setiap versi. Jadwalkan harian dengan `withoutOverlapping()`.
- **Edge Cases & Guardrails:** ID sesi mentah, token, dan isi pesan tidak pernah disimpan di audit. Kunci kosong di produksi membuat aksi mengikat gagal, bukan melewati audit; peringatkan saat boot. Rotasi memakai `hash_key_id`, kunci lama tetap bisa memverifikasi. Thread yang lahir di lingkungan pengembangan sebelum task ini punya `audit_seq = 0`; perintah melaporkannya sebagai "belum diaudit", bukan rusak. Baris terakhir yang dihapus terdeteksi karena `audit_seq` pada thread tidak cocok. Batasnya: orang yang memegang akses tulis database **dan** kunci HMAC tetap bisa memalsukan rantai, jadi kunci tidak boleh disimpan di backup database.
- **Acceptance Criteria & Verification:** `NegotiationAuditChainTest`: mengubah `payload` atau `actor_id`, menukar urutan, dan menghapus baris di tengah atau di ujung lewat query langsung masing-masing membuat perintah keluar dengan kode gagal dan menyebut `seq` pertama yang rusak; rantai dengan dua `hash_key_id` lolos; hash dari fixture tetap sama di kedua engine database.

#### NEG-10: Idempotensi
- **Target Layer:** `Backend`
- **Dependencies:** NEG-06, NEG-09
- **Objective & Technical Spec:** Middleware `RequireIdempotencyKey` memvalidasi UUID v4 dan menghitung `request_fingerprint = SHA256(canonical({route, parameter route, body}))`. `NegotiationReplayGuard::find()` mencari kejadian milik pelaku di dalam transaksi (§5.7 langkah 2). `sendMessage()` menyimpan `client_message_id`; bila sudah ada, kembalikan pesan yang sama dengan status 200 tanpa notifikasi kedua.
- **Edge Cases & Guardrails:** Kunci berlaku per pelaku; kunci pelaku lain tidak boleh memunculkan data. Pesan dengan berkas: berkas dari percobaan kedua tidak disimpan. Aksi yang gagal validasi tidak menyimpan kunci, sehingga boleh dicoba lagi dengan kunci yang sama. Tangkap pelanggaran unique sebagai pemutaran ulang, bukan 500.
- **Acceptance Criteria & Verification:** `NegotiationIdempotencyTest`: dua kiriman sama menghasilkan satu pesan dan satu notifikasi; kunci sama dengan isi lain 422; middleware tanpa kunci 400; `NegotiationReplayGuard` mengembalikan kejadian yang sama walaupun status sudah berubah. Pengujian lewat endpoint nyata ditambahkan di NEG-11.

#### NEG-11: Satu jalur keputusan dengan OCC
- **Target Layer:** `Backend`
- **Dependencies:** NEG-08, NEG-10
- **Objective & Technical Spec:** `App\Services\Negotiation\NegotiationDecisionService` dengan `accept()`, `reject()`, dan `requestRevision()` mengikuti §5.7. Pindahkan aturan yang sekarang terduplikasi di `ConversationMessageService` dan `QuotationListController` ke sini; pesan error yang ada dipertahankan. Kedua controller menjadi pembungkus. `expected_offer_version` wajib pada accept, reject, request revision, dan generate PO langsung. Formulir halaman quotation mengirimnya sebagai input tersembunyi. `OfferVersionConflictException` merender 409 JSON, atau redirect kembali dengan flash error untuk web. Saat accept, hitung ulang `content_hash` dari quotation aktif dan tolak bila berbeda dari versi terakhir. `OfferVersionRecorder` mulai menulis pesan `offer` ke percakapan thread. Tambah route `negotiations.decisions.store` dan `negotiations.revision-requests.store`.
- **Edge Cases & Guardrails:** Jangan memakai penanda `BusinessRuleViolation` pada konflik versi, karena itu merender 422. Halaman yang terbuka sebelum deploy tidak mengirim versi: tolak dengan pesan "Muat ulang halaman", jangan menebak versinya. Sebelum NEG-13 selesai, otorisasi memakai keanggotaan dan role yang ada sekarang. Quotation yang belum punya thread dibuatkan baseline di dalam transaksi yang sama. `releaseUnorderedAwardsForExpiredRevision()` tetap berjalan pada T14. `requestRevision` sekarang menulis pesan lewat service sehingga giliran dan notifikasi benar (CT-15).
- **Acceptance Criteria & Verification:** Ubah lebih dulu tes lama agar mengirim versi, lalu implementasi. `NegotiationDecisionTest`: accept dengan versi lama ditolak (409 JSON, flash error untuk web) dan quotation tidak berubah, lewat ketiga pintu masuk accept dan lewat generate PO langsung; accept dengan versi benar menulis status quotation, thread, satu pesan, satu audit; penyuntingan langsung pada `quotation_items` membuat accept ditolak; halaman award dengan `quotation_item_id` lama tetap ditolak. `Procurement/QuotationReviewInvariantTest` dan `QuotationDirectPoGenerationTest` hijau.

#### NEG-12: Counter-offer dan jawaban supplier
- **Target Layer:** `Backend`
- **Dependencies:** NEG-11
- **Objective & Technical Spec:** `NegotiationOfferService::counter()` (T02, T03, T14) membuat versi `BUYER` dari versi supplier terakhir ditambah perubahan pada request; `Quotation` hanya berpindah ke `revision_requested` lewat `QuotationStateEngine`, angkanya tidak disentuh. `respond()` (T04, T15) untuk `accept_counter` dan `hold_offer`: untuk setiap item, `replicate()` baris lama dengan harga, qty, dan `amount` hasil `QuotationItem::calculateOfferAmount()`, pindahkan `attachable_id` lampiran, lalu hapus baris lama, supaya `quotation_item_id` tetap berganti. Perbarui header, ambil `ExchangeRate::latestRate()` seperti pengiriman biasa, transisikan quotation, hapus draf revisi, rekam versi. Bila flag aktif, tombol "Perpanjang masa berlaku" dan "Konfirmasi pengiriman" membuka formulir counter dengan field terkait; endpoint quick action lama tetap mengirim teks.
- **Edge Cases & Guardrails:** Mata uang counter sama dengan versi supplier. Item `is_available = false` tidak bisa di-counter. `accept_counter` ditolak setelah `response_due_date`, sedangkan `hold_offer` dan formulir tetap boleh. Hasil `accept_counter` dan `hold_offer` harus punya `validity_period` hari ini atau sesudahnya; bila tidak, tolak dan arahkan supplier ke formulir, supaya versi baru tidak langsung kedaluwarsa. Counter dengan `validity_period` lebih awal dari `response_due_date` ditolak 422. Kurs kosong menolak `accept_counter` dengan pesan yang sama seperti pengiriman biasa. Baris legacy tanpa berat penawaran memakai jalur `calculateRequestedAmount()` yang sama dengan `resolved_amount`. Award yang sudah menjadi PO menolak semuanya. Counter tidak boleh muncul sebagai harga penawaran di perbandingan harga, Historical, atau `quotation_items`.
- **Acceptance Criteria & Verification:** `CounterOfferTest`: setelah counter, `quotation_items` tidak berubah; `accept_counter` membuat angka quotation sama persis dengan counter, MTC historis tetap terunduh, dan status `SUBMITTED` dengan giliran `BUYER`; `hold_offer` mempertahankan angka; supplier lain ditolak; counter kosong 422; qty di atas qty PR 422; dengan flag mati route menjawab 404.

#### NEG-13: ACL peserta dan kanal internal
- **Target Layer:** `Security`
- **Dependencies:** NEG-02, NEG-06, NEG-09
- **Objective & Technical Spec:** `ConversationPolicy::view` dan `message` memakai peserta aktif; tambah `viewInternal`, `noteInternal`, `join`, `manageParticipants`. `NegotiationThreadPolicy` untuk aksi §3.4. `Message::scopeVisibleTo(User)` dipakai oleh **semua** pembaca: `messagePage`, `latest`, `older`, `latestMessage`, `unreadCountFor`, presenter, grid. `store` menerima `visibility`. Hitungan belum dibaca memakai `last_read_message_id`. `startFromPr` dan halaman quotation memakai percakapan utama thread; purchaser kedua bergabung, tidak membuat percakapan baru. Tambah route peserta dan jalur supplier memulai percakapan (D-03).
- **Edge Cases & Guardrails:** Sisi ditentukan dari `users.role` saat ditambahkan dan diperiksa ulang saat dibaca; user yang rolenya berubah kehilangan akses internal. Peserta `SUPPLIER` hanya boleh `conversations.supplier_user_id`. Pesan internal tidak mengubah `turn`, `conversations.status`, atau urutan daftar supplier. Permintaan supplier dengan `visibility = internal` ditolak 403, bukan diturunkan menjadi eksternal. Respons untuk supplier tidak memuat jumlah pesan internal, nama approver, atau batas approval. Percakapan lama yang kembar tetap bisa dibaca anggotanya dan ditautkan dari percakapan utama. Tes fitur yang membuat `Conversation::create()` langsung harus ikut mendapat peserta: isi lewat event model `created`.
- **Acceptance Criteria & Verification:** `InternalNoteIsolationTest` menyimpan catatan berisi teks penanda unik lalu memastikan teks itu tidak muncul untuk supplier pada: halaman, drawer, `latest`, `older`, grid-data, unread-count, ringkasan notifikasi, dan payload notifikasi. `ParticipantAccessTest` memeriksa setiap sel matriks §3.4 yang sudah punya endpoint. `SupplierDataIsolationTest` dan `HashidUrlSecurityTest` hijau.

#### NEG-14: Batas waktu dan SLA
- **Target Layer:** `Backend`
- **Dependencies:** NEG-12
- **Objective & Technical Spec:** Perintah `negotiations:expire-due` setiap 15 menit di zona bisnis: kunci per thread, periksa ulang, tulis `EXPIRED`, satu audit `SYSTEM`, satu pesan `system`. Aturan `negotiation_turn_overdue` di `config/sla_monitors.php` berdasarkan `turn_started_at`, ditambahkan di dalam `SlaWatchdogService` karena `claimEscalationStage()` bersifat private; pengingat ke pemegang giliran, eskalasi ke pemilik pembeli. Hapus angka 24 jam di `ConversationPresenter::slaMeta` dan baca dari konfigurasi yang sama.
- **Edge Cases & Guardrails:** Penegakan tidak bergantung pada scheduler (§5.7 langkah 4). Tanggal hari ini masih berlaku; kedaluwarsa mulai besok. Perintah aman dijalankan bersamaan dengan jawaban supplier. Jangan mengirim pengingat untuk thread terkunci atau selesai. Thread `baseline` memulai `turn_started_at` saat baseline dibuat, supaya rilis pertama tidak mengirim ribuan pengingat sekaligus. `messages.sender_id` tidak boleh null: pesan `system` memakai pemilik percakapan sebagai pengirim teknis dan ditampilkan sebagai "Sistem".
- **Acceptance Criteria & Verification:** `NegotiationExpiryTest` dengan waktu dibekukan di sekitar tengah malam WIB: sehari sebelum, pada hari, dan sehari sesudah batas; accept ditolak walaupun perintah belum berjalan; perintah dua kali menghasilkan satu audit; pengingat terkirim satu kali per tahap.

#### NEG-15: Gate approval
- **Target Layer:** `Backend`
- **Dependencies:** NEG-11, NEG-13
- **Objective & Technical Spec:** `NegotiationApprovalPolicyService` membaca `negotiation_settings` (`is_enabled`, `threshold_idr`, `approver_user_ids`). `accept()` memilih T05 atau T08 berdasarkan `total_amount_idr`. Route `negotiations.approvals.store` untuk `approve`, `return`, `withdraw`. Halaman pengaturan Admin sederhana dengan `password.confirm`, alasan, dan audit, mengikuti `Finance\ApprovalSettingController`. Approver ditambahkan sebagai peserta `APPROVER` saat permintaan dibuat.
- **Edge Cases & Guardrails:** Tidak ada approver aktif selain pengaju: tolak 422 sebelum status berubah. Kurs snapshot kosong dianggap melewati batas. Approver yang dinonaktifkan saat menunggu: approver lain tetap bisa memutuskan, dan pengaju selalu bisa menarik. Pengaturan yang dimatikan saat ada permintaan menunggu: permintaan itu tetap selesai lewat alurnya. Alasan pengembalian disimpan sebagai pesan internal.
- **Acceptance Criteria & Verification:** `NegotiationApprovalTest`: di bawah, tepat di, dan di atas batas; pengaju tidak bisa menyetujui sendiri, termasuk bila ia juga terdaftar sebagai approver; persetujuan setelah masa berlaku lewat ditolak dan thread menjadi `EXPIRED`; respons supplier tidak memuat nama approver dan batas; pengaturan nonaktif menghasilkan perilaku lama.

#### NEG-16: Pengamanan lampiran
- **Target Layer:** `Security`
- **Dependencies:** NEG-13
- **Objective & Technical Spec:** `AttachmentPolicy` untuk `Message` memakai aturan yang sama dengan `Message::scopeVisibleTo()`: lampiran catatan internal hanya untuk peserta `BUYER`. Tetap memakai `FileInspectionService` profil `chat`, disk `private`, `FileAccessGuard`, dan header `no-store`. Tampilan menyebut "Format berkas sudah diperiksa", bukan "Bebas virus". Siapkan kontrak `MalwareScanner` **hanya bila** K-04 dijawab ya; bila tidak, jangan menambah antarmuka kosong.
- **Edge Cases & Guardrails:** Peserta yang dikeluarkan kehilangan akses unduh seketika. Pembersihan berkas saat transaksi gagal tetap berjalan. Nama berkas yang diunggah tidak dipakai sebagai path. Admin tetap tidak bisa mengunduh lampiran pesan, sama seperti sekarang.
- **Acceptance Criteria & Verification:** `MessageAttachmentVisibilityTest`: supplier pemilik percakapan mendapat 403 untuk lampiran internal dan 200 untuk eksternal; mantan peserta 403; berkas dengan ekstensi `.pdf` berisi HTML ditolak; rollback tidak meninggalkan berkas.

#### NEG-17: Kontrak baca
- **Target Layer:** `Backend`
- **Dependencies:** NEG-12, NEG-13, NEG-14, NEG-15
- **Objective & Technical Spec:** `NegotiationController` (`state`, `versions`, `compare`), `conversations.messages.search`, dan `conversations.attachments.index` dengan cursor. `NegotiationPresenter` menghasilkan JSON §5.3 dari allowlist field per sisi dan menggantikan perhitungan float di `ConversationPresenter::quotationTotal` (CT-17). `OfferVersionComparator` mengembalikan per baris dan per termin: `from`, `to`, `change` (`added`, `updated`, `removed`, `same`), `delta`, dan `delta_percent` sebagai string BCMath. Pencarian memakai `LIKE` terikat parameter dengan `ESCAPE '!'`, minimal 2 karakter, dibatasi `conversation_id`.
- **Edge Cases & Guardrails:** Tidak ada URL absolut di JSON. ID mentah hanya boleh ada di body JSON, tidak di URL. Nilai null tampil sebagai "tidak diisi", bukan nol. Persentase dari nilai asal nol adalah null.
- **Acceptance Criteria & Verification:** `NegotiationReadContractTest` mengunci kunci JSON untuk pembeli dan supplier secara terpisah; pembanding menguji baris ditambah, dihapus, berubah, dan tetap; `MaintenanceModuleRegistryTest`, `WorkspaceShellRouteClassificationTest`, `PortalSessionRegistryCompletenessTest`, `HashidUrlSecurityTest` hijau; mencabut menu Chat membuat `negotiations.state` ditolak.

#### NEG-18: Tautan ke award dan PO
- **Target Layer:** `Backend`
- **Dependencies:** NEG-11, NEG-15
- **Objective & Technical Spec:** `NegotiationAwardGuard::assertAwardable(Quotation)` dipanggil di `PrItemAwardService` setelah quotation dikunci dan di `PurchaseOrderGenerationService::assertOrderable()` sebagai penjaga terakhir. Migrasi kolom `po_quotations.negotiation_offer_version_id`, diisi saat PO dibuat. Payload `pr_item_award_events` menyertakan `offer_version`. Halaman PO menampilkan "Berdasarkan penawaran v5" dengan tautan ke ruang negosiasi.
- **Edge Cases & Guardrails:** Dengan approval nonaktif, award pada quotation `submitted` tetap berjalan seperti sekarang. Quotation tanpa thread (data lama yang belum di-baseline) tidak boleh diblokir. PO konsolidasi dari beberapa quotation mencatat versi masing-masing di baris pivotnya. Nilai PO tetap dari `orderedLines()`.
- **Acceptance Criteria & Verification:** `NegotiationAwardGuardTest`: award ditolak pada `COUNTERED` dan `PENDING_APPROVAL`; ditolak pada `SUBMITTED` di atas batas saat approval aktif; diterima bila approval nonaktif; PO split dan konsolidasi menyimpan versi yang benar. `ItemLevelAwardTest`, `PriceComparisonItemAwardTest`, `Purchasing/SplitAwardPoGenerationTest` hijau.

### Fase 3: realtime dan ketahanan

#### NEG-19: Outbox atomik dan notifikasi
- **Target Layer:** `Realtime/Infra`
- **Dependencies:** NEG-12, NEG-13
- **Objective & Technical Spec:** `RelayNegotiationEvent` (antrean `config('negotiation.queue')`, `RetriesWithBackoff`, `failOnTimeout`, `ClassifyJobFailure`) dimasukkan di dalam transaksi bisnis. Job membaca ulang kejadian, menentukan penerima dari peserta aktif dan `visibility`, lalu memanggil `NotificationService` dengan kunci deterministik `negotiation:{audit_event_id}` atau `conversation.message_created:{message_id}`. Tambah jenis notifikasi `negotiation_counter`, `negotiation_response`, `negotiation_approval`, `negotiation_expired` di `config/notification_preferences.php` beserta teksnya. Pindahkan notifikasi pesan dari `sendMessage()` ke job ini.
- **Edge Cases & Guardrails:** Pastikan antrean memakai driver `database` pada koneksi yang sama dan `after_commit=false`, mengikuti `ExportDispatcher::assertAtomicQueueConfiguration()`. Job yang berjalan dua kali tidak boleh membuat notifikasi ganda. Peserta yang dikeluarkan sebelum job berjalan tidak menerima apa pun. Penerima yang membisukan percakapan tetap dibisukan. Pratinjau catatan internal tidak boleh masuk payload siaran.
- **Acceptance Criteria & Verification:** `NegotiationOutboxTest` dengan driver `database`: rollback transaksi berarti tidak ada baris `jobs`; commit berarti ada tepat satu; menjalankan job dua kali menghasilkan satu notifikasi per penerima; kegagalan sementara dicoba ulang dan kegagalan permanen masuk `failed_jobs`. `NotificationDeliveryTest` dan `NotificationConversationMuteTest` hijau.

#### NEG-20: Sinyal realtime
- **Target Layer:** `Realtime/Infra`
- **Dependencies:** NEG-19
- **Objective & Technical Spec:** Event `NegotiationSignal` (`ShouldBroadcastNow`, `ShouldRescue`) dikirim dari `RelayNegotiationEvent` ke `App.Models.User.{id}` penerima, isi sesuai §5.4. Di `layouts/app.blade.php`, tambahkan pendengar pada channel user yang sudah ada. `workspace-shell.js` meneruskannya ke iframe sebagai `CustomEvent` `adasi:negotiation-signal`, mengikuti `broadcastNotification()`.
- **Edge Cases & Guardrails:** Gagal kirim ke Pusher tidak menggagalkan job. Tanpa Pusher tidak ada error konsol. Jangan menambah channel baru di `routes/channels.php`. Iframe yang sudah ditutup diabaikan. Jangan mengirim sinyal ke pengguna yang bukan peserta.
- **Acceptance Criteria & Verification:** `NegotiationSignalTest`: penerima pesan internal hanya sisi `BUYER`; payload tidak memuat `body`, harga, atau nama, dan ukurannya di bawah 1 KB. `tests/js/workspace-shell.test.mjs` ditambah kasus penerusan. Uji manual dengan Pusher aktif, nonaktif, dan kredensial salah.

#### NEG-21: Klien sinkronisasi
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-03, NEG-10, NEG-17, NEG-20
- **Objective & Technical Spec:** Modul lazy `resources/js/negotiation/` dimuat dari `app.js` bila `[data-negotiation-workspace]` ada, masing-masing di bawah 800 baris:
  - `sync.js`: satu cursor `last_message_id`. Dengan sinyal aktif, polling 60 detik sebagai rekonsiliasi. Tanpa sinyal: 5 detik saat tab terlihat, 30 detik saat tersembunyi, dan mundur eksponensial dengan jitter sampai 60 detik saat gagal. `AbortController` membatalkan permintaan lama. Setelah tersambung lagi, ambil sampai `has_more = false`.
  - `send-queue.js`: pesan teks mendapat UUID, tampil "Mengirim", lalu "Terkirim" atau "Belum terkirim". Antrean disimpan di `localStorage` dengan kunci `adasi_chat_draft_outbox_{userId}_{conversationId}` supaya ikut terhapus pembersihan logout yang sudah ada (`^adasi_chat_draft_`).
  - `state.js`: menyimpan `negotiation` terakhir dan menolak respons dengan `offer_version` lebih kecil.
- **Edge Cases & Guardrails:** Aksi mengikat dan lampiran tidak pernah masuk antrean lokal. Kirim berurutan, satu per satu. Catatan internal tidak disimpan di `localStorage`. Pesan ganda digabung berdasarkan `id`, lalu `client_message_id`. Hentikan timer saat server tab mengganti konten.
- **Acceptance Criteria & Verification:** `tests/js/negotiation-sync.test.mjs` dengan waktu palsu: interval berubah mengikuti visibilitas dan kegagalan; respons terlambat tidak menimpa state baru; pesan 1 sampai 130 tampil berurutan tanpa ganda. `tests/js/negotiation-send-queue.test.mjs`: putus lalu tersambung mengirim dengan UUID yang sama; menolak aksi mengikat. `tests/js/app-lazy-modules.test.mjs` hijau.

### Fase 4: tampilan

Design Read: ruang kerja negosiasi untuk Purchasing dan supplier yang memakainya berulang setiap hari, bahasa visual Infor LN flush yang sudah ada di `DESIGN.md`, dial ENERGY 1 / RHYTHM 1 / MOTION 1. Alasan: layar ini dipakai untuk membandingkan angka dan mengambil keputusan, jadi kepadatan dan keterbacaan lebih penting daripada ekspresi. Titik fokus tunggal adalah baris giliran dan aksinya.

#### NEG-22: Kerangka ruang negosiasi
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-21
- **Objective & Technical Spec:** Saat `workspace_enabled`, `purchasing.conversations.show` dan `supplier.conversations.show` merender `conversations/workspace.blade.php` dengan `<x-ui.record-workspace>`. Panel atas: nomor PR, mitra, status, `offer_version`, total, nilai IDR, termin, pengiriman, masa berlaku, dan baris giliran berisi kalimat serta aksi utama. Panel bawah: tab Percakapan, Perbandingan Versi, Lampiran, Peserta (Peserta hanya untuk pembeli). Linimasa `<ol>` di dalam elemen `role="log"` dengan nama aksesibel, dikelompokkan per tanggal bisnis. Percakapan PO tanpa negosiasi menampilkan data PO dan tab tanpa Perbandingan Versi.
- **Edge Cases & Guardrails:** Satu `<h1>`. Pesan baru tidak menggulir layar bila pengguna sedang membaca ke atas; tampilkan tombol "3 pesan baru". Pesan lama yang dimuat tidak menggeser posisi baca dan tidak diumumkan pembaca layar: tandai `aria-busy` selama penyisipan. `content-visibility: auto` hanya pada kelompok di luar tampilan awal, bersama `contain-intrinsic-size: auto none auto <perkiraan tinggi>`. Keadaan kosong, memuat, gagal, terkunci, dan selesai masing-masing punya teks sendiri.
- **Acceptance Criteria & Verification:** `NegotiationWorkspaceRenderTest` untuk pembeli, supplier, dan percakapan PO, dalam `en` dan `id`; HTML supplier tidak memuat tab Peserta, composer internal, atau teks internal; dengan flag mati tampilan lama tidak berubah. `npm.cmd run build` berhasil dan modul negosiasi berada di chunk terpisah dari entry `app-*.js`.

#### NEG-23: Kartu versi dan pembanding
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-22
- **Objective & Technical Spec:** Pesan dengan `negotiation_offer_version_id` tampil sebagai entri penawaran: judul "Counter v4 dari ADASI", total lama dan baru, jumlah baris yang berubah, batas jawaban, dan tautan "Bandingkan dengan v3". Tab Perbandingan Versi memakai dua pemilih versi dan tabel semantik (`.ui-table`): Material, Qty, Harga per kg, Jumlah, masing-masing nilai lama, nilai baru, dan selisih. Saringan "Hanya yang berubah" aktif secara default.
- **Edge Cases & Guardrails:** Perubahan ditandai teks ("naik 2,5%", "dihapus"), bukan hanya warna. Naik atau turunnya harga berarti berbeda bagi kedua pihak: jangan memakai merah dan hijau untuk arah harga. Kolom angka rata kanan dengan `ui-tabular-nums`. Baris tanpa harga menampilkan "Tidak tersedia". Versi `baseline` diberi keterangan. Tabel lebar menggulir di dalam panelnya, bukan halamannya.
- **Acceptance Criteria & Verification:** `tests/js/negotiation-compare.test.mjs` untuk pemetaan `change` ke teks; tes render untuk versi dengan baris ditambah dan dihapus; periksa manual pada lebar 1366px dan 390px, terang dan gelap.

#### NEG-24: Formulir counter dan dialog aksi mengikat
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-23
- **Objective & Technical Spec:** Dialog native `ui-native-dialog` lewat `AdasiModal` untuk: buat counter, jawab counter, setujui, tolak, dan putuskan approval. Formulir counter menampilkan angka versi supplier di samping input, menghitung total pratinjau, dan memakai `<x-ui.date-picker>`. Dialog setuju mengikuti §3.2, dengan fokus awal pada Batal. Satu `Idempotency-Key` dibuat saat dialog dibuka dan dipakai lagi saat mencoba ulang dengan isi yang sama.
- **Edge Cases & Guardrails:** Total pratinjau diberi label "perkiraan"; angka resmi dari server. Pada 409, dialog tetap terbuka, tombol setuju hilang, dan isi formulir counter tidak hilang. Bila isi berubah setelah percobaan pertama, buat kunci baru. Bila jaringan putus setelah kirim, tampilkan "Belum pasti terkirim" dan ambil `state` sebelum menawarkan ulang. Tombol kirim nonaktif selama permintaan berjalan. Jangan menambah penjaga fokus buatan atau penangan Escape pada `<dialog>` modal. Target sentuh 40px.
- **Acceptance Criteria & Verification:** `tests/js/negotiation-dialogs.test.mjs`: 409 mengganti aksi utama; kunci idempotensi sama pada percobaan ulang, baru bila isi berubah atau dialog dibuka lagi; Escape menutup tanpa aksi. Uji keyboard penuh: buka, isi, kirim, batal, fokus kembali ke pemicu.

#### NEG-25: Composer dua kanal dan peserta
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-16, NEG-22
- **Objective & Technical Spec:** Pembeli melihat pilihan radio "Ke PT X" dan "Catatan internal". Setiap mode punya teks dan lampiran sendiri. Mode internal memakai permukaan `--md-surface-container-low`, label "Hanya tim ADASI yang bisa membaca", dan tombol "Simpan catatan internal". Entri internal di linimasa membawa label teks yang sama. Tab Peserta menampilkan nama, peran, waktu bergabung, tombol "Gabung" untuk purchaser lain, dan "Keluarkan" untuk pemilik. Enter mengirim, Shift+Enter baris baru, dengan pemeriksaan `isComposing` dan `keyCode === 229`.
- **Edge Cases & Guardrails:** Berpindah mode tidak menyalin isi. Membuka percakapan lain selalu mulai dari "Ke PT X" dengan composer kosong atau drafnya sendiri. Supplier tidak menerima markup radio sama sekali. Draf internal hanya di memori halaman dan ikut peringatan perubahan belum disimpan. Pemilik terakhir tidak bisa dikeluarkan.
- **Acceptance Criteria & Verification:** `tests/js/negotiation-composer.test.mjs`: teks di mode internal tidak ikut terkirim setelah pindah mode; `localStorage` tidak memuat teks internal; Enter saat IME aktif tidak mengirim. Tes render memastikan HTML supplier tidak memuat pilihan kanal.

#### NEG-26: Pencarian dan tab Lampiran
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-16, NEG-22
- **Objective & Technical Spec:** Kolom cari pada tab Percakapan dengan debounce 300 ms, jumlah hasil, tombol sebelumnya dan berikutnya, dan lompat ke pesan (muat halaman di sekitarnya bila perlu). Tab Lampiran: nama berkas, jenis, ukuran, pengirim, waktu, pesan asal; filter jenis, pengirim, dan rentang tanggal; tautan unduh dan "Lihat di percakapan".
- **Edge Cases & Guardrails:** Sorotan hasil memakai `<mark>` yang dibuat lewat DOM, bukan `innerHTML`. Respons pencarian lama yang datang terlambat dibuang. Status 429 menunggu `Retry-After`. Filter lampiran boleh disimpan di URL, kata kunci pencarian tidak.
- **Acceptance Criteria & Verification:** `tests/js/negotiation-search.test.mjs` untuk pembatalan dan navigasi hasil; pencarian `<img onerror>` tampil sebagai teks; tes backend memastikan jumlah hasil untuk supplier tidak menghitung pesan internal.

#### NEG-27: Daftar dan drawer
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-14, NEG-22
- **Objective & Technical Spec:** Grid `purchasing.conversations` dan `supplier.conversations` menambah kolom Status, Giliran, Versi, Batas jawaban, dan Nilai, dengan filter QBE dan urutan bawaan "Menunggu saya" lalu batas terdekat. Daftarkan kolom di `TableViewRegistry`. Drawer memakai `sync.js`, `send-queue.js`, dan composer yang sama; aksi mengikat di drawer membuka ruang negosiasi, tidak dijalankan di dalam drawer.
- **Edge Cases & Guardrails:** `team_eligible => false` untuk tabel supplier. Tanpa kartu KPI di atas grid. Jumlah query grid tetap. Dengan `workspace_enabled = false`, drawer dan halaman lama tetap utuh. Skrip inline lama baru dihapus setelah flag dinyatakan permanen.
- **Acceptance Criteria & Verification:** `ConversationGridTest`: filter giliran dan status efektif sesuai, jumlah query sama untuk 5 dan 50 baris, dan supplier tidak menerima kolom internal. `ChatDrawerDraftIsolationTest`, `UiManagedSubmitAndChatDrawerButtonTest`, dan `GridDrillActionContractTest` hijau.

### Fase 5: pengujian, bukti, dan rilis

#### NEG-28: Suite konkurensi dua koneksi
- **Target Layer:** `Backend`
- **Dependencies:** NEG-12, NEG-14, NEG-15, NEG-18
- **Objective & Technical Spec:** `tests/Support/negotiation-concurrency-worker.php` mengikuti `shipment-submit-concurrency-worker.php`, dan `tests/Feature/Negotiation/NegotiationConcurrencyTest.php` di testsuite `Serial`. Skenario: (a) pembeli A setuju v3 bersamaan dengan pembeli B mengirim counter; (b) supplier menerima counter v4 bersamaan dengan pembeli mengganti menjadi v5; (c) dua klik setuju dengan kunci sama; (d) minta revisi bersamaan dengan award; (e) `negotiations:expire-due` bersamaan dengan `hold_offer` dari supplier; (f) 20 pesan paralel sambil dibaca dengan cursor.
- **Edge Cases & Guardrails:** Wajib memakai proses dan koneksi nyata, bukan simulasi satu proses. Jangan menjalankan bersamaan dengan suite lain. Deadlock yang dicoba ulang boleh terjadi, keadaan akhir ganda tidak.
- **Acceptance Criteria & Verification:** Pada (a), (b), dan (d) tepat satu pihak berhasil dan yang lain ditolak dengan 409 atau 422. Pada (e) keadaan akhir selalu `SUBMITTED`, karena jawaban terlambat tetap sah lewat T15. Pada (c) ada satu audit. Pada (f) pembaca menerima 20 pesan. Tidak ada `offer_version` ganda atau loncat, dan `negotiations:verify-audit` lolos. Setiap skenario diulang 10 kali tanpa gagal di kedua engine.

#### NEG-29: Suite keamanan
- **Target Layer:** `Security`
- **Dependencies:** NEG-16, NEG-17, NEG-18, NEG-19
- **Objective & Technical Spec:** `tests/Feature/Negotiation/NegotiationSecurityTest.php` mengambil setiap route `negotiations.*` dan `conversations.*` dari router, lalu memeriksanya untuk: tamu, supplier lain, supplier khusus lokal, finance, accounting, ga, qc, employee, purchaser bukan peserta, mantan peserta, auditor, dan Admin. Tambahkan XSS tersimpan pada pesan, catatan, nama berkas, dan termin; manipulasi `visibility`, `party`, `offer_version`, `supplier_id`, `total_amount`.
- **Edge Cases & Guardrails:** Route baru yang belum punya baris harapan harus membuat tes gagal, supaya tidak ada endpoint yang terlewat. Field yang tidak dikenal tidak pernah disimpan. Laravel melewati CSRF saat testing, jadi pastikan lewat tes bahwa tidak ada route negosiasi yang masuk daftar pengecualian CSRF.
- **Acceptance Criteria & Verification:** Seluruh kombinasi sesuai §3.4; payload XSS tampil sebagai teks di HTML dan JSON; `total_amount` dari browser tidak berpengaruh; isi internal tidak muncul di respons mana pun untuk supplier.

#### NEG-30: Paket bukti negosiasi
- **Target Layer:** `Backend`
- **Dependencies:** NEG-08, NEG-09, NEG-13
- **Objective & Technical Spec:** `NegotiationEvidenceExport` lewat `ExportDispatcher` (async, terdaftar di `SUPPORTED_EXPORT_CLASSES`) dengan lembar Ringkasan, Versi, Baris Versi, Percakapan, dan Jejak Audit. Ringkasan memuat hasil `negotiations:verify-audit` saat dibuat, hash kepala rantai, dan waktu pembuatan. Berkas untuk supplier hanya berisi kanal eksternal, tanpa IP, user agent, dan kejadian approval internal. Pembeli memilih apakah catatan internal disertakan, default tidak. Admin mendapat halaman daftar `admin.negotiations.index` (Tier 1 `<x-ui.ag-grid>`) berisi nomor PR, supplier, status, versi, dan aksi "Unduh paket bukti", dengan kolom konteks sesi di dalam berkasnya. Setiap permintaan mencatat kejadian audit `evidence_exported`.
- **Edge Cases & Guardrails:** Semua sel teks lewat `SpreadsheetCellSanitizer`. Bila rantai rusak, paket tetap dibuat dengan keterangan "Rantai audit tidak utuh mulai seq N", bukan disembunyikan. Jangan menulis klaim "sah secara hukum" pada berkas. Lampiran dicantumkan sebagai nama dan SHA-256, tidak disertakan. Halaman Admin baru harus masuk `config/portal_sessions.php` dan registry menu.
- **Acceptance Criteria & Verification:** `NegotiationEvidenceExportTest`: isi per peran; formula pada catatan menjadi teks; hash kepala sama dengan database; supplier lain tidak bisa memantau atau mengunduh job-nya.

#### NEG-31: Metrik dan rekonsiliasi
- **Target Layer:** `Backend`
- **Dependencies:** NEG-14, NEG-18, NEG-19
- **Objective & Technical Spec:** `NegotiationMetricsService` menghitung per bulan bisnis: median dan persentil 90 lama siklus, jumlah putaran (versi `SUPPLIER` selain `baseline`), lama giliran per sisi dari audit, selisih total versi pertama dan versi yang disepakati, serta jumlah kedaluwarsa. Perintah `negotiations:metrics {--from=} {--to=} {--json}`. Tambahkan ke `procurement:reconcile`: status thread yang tidak cocok dengan status quotation, quotation non-draft tanpa thread, `current_offer_version` yang tidak sama dengan versi terbesar, `content_hash` versi supplier terakhir yang tidak cocok dengan quotation aktif, dan job relay yang masih di `jobs` lebih dari 15 menit. Catat durasi relay dan setiap 409 sebagai log JSON tanpa isi pesan.
- **Edge Cases & Guardrails:** Thread `baseline` dikeluarkan dari metrik siklus. Thread yang di-award tanpa `AGREED` dilaporkan terpisah, bukan dianggap belum selesai. Selisih total hanya dihitung untuk mata uang yang sama. Semua perintah hanya membaca.
- **Acceptance Criteria & Verification:** `NegotiationMetricsTest` dengan data kecil yang dihitung tangan; `NegotiationReconcileTest` menyuntikkan tiap jenis ketidaksesuaian dan memastikan dilaporkan; perintah tidak mengubah satu baris pun.

#### NEG-32: Verifikasi browser, aksesibilitas, dan beban
- **Target Layer:** `Frontend`
- **Dependencies:** NEG-24, NEG-25, NEG-26, NEG-27
- **Objective & Technical Spec:** Jalankan aplikasi pada database demo terpisah (bukan database aplikasi dan bukan `adasi_portal_test`) dengan flag aktif. Alur ujung ke ujung dalam dua browser: supplier mengirim v1, pembeli counter v2, supplier menerima sebagai v3, pembeli menyetujui v3, award, PO. Ulangi dengan Pusher mati, jaringan putus di tengah, dan sesi berakhir. Aksesibilitas: hanya keyboard, pembaca layar pada linimasa dan dialog, zoom 400%, `prefers-reduced-motion`. Beban: utas 2.000 pesan dan 20 versi.
- **Edge Cases & Guardrails:** Catat angka yang benar-benar diukur beserta cara mengukurnya; jangan menulis target sebagai hasil. Dengan `content-visibility: auto`, uji khusus bahwa Tab tetap mencapai kontrol di luar layar.
- **Acceptance Criteria & Verification:** Laporan di `UI-REDESIGN-RESULT/` berisi daftar klik per elemen, error konsol (harus nol), dan hasil ukur. Target usulan yang harus diukur, bukan janji: `negotiations.state` dan `conversations.messages.latest` p95 di bawah 300 ms di staging; pesan baru tampil di bawah 2 detik dengan sinyal aktif dan di bawah 7 detik tanpa sinyal.

#### NEG-33: Rilis dan dokumentasi
- **Target Layer:** `Realtime/Infra`
- **Dependencies:** NEG-28, NEG-29, NEG-30, NEG-31, NEG-32
- **Objective & Technical Spec:** Ikuti §8. Perbarui `AGENTS.md` (bagian baru "Negosiasi Penawaran Impor", daftar policy, model hashid, scheduler, tabel skema), `CLAUDE.md`, dan `DESIGN.md`. Tulis `docs/guides/NEGOTIATION-WORKSPACE.md`: pengaturan approval, rotasi kunci audit, verifikasi rantai, baseline, dan penanganan relay gagal dengan `dlq:inspect` dan `dlq:replay`. Verifikasi bersama hosting: TLS, enkripsi disk dan backup, dan worker yang mendengarkan antrean negosiasi.
- **Edge Cases & Guardrails:** Worker cadangan di `routes/console.php:89` hanya mendengarkan `default,imports,exports`. Bila `NEGOTIATION_QUEUE` diganti ke nama lain tanpa worker, notifikasi berhenti tanpa error. Ekspor panjang pada worker yang sama menunda notifikasi; pakai worker `default` terpisah seperti pada `docs/guides/CPANEL-PERFORMANCE-RUNTIME.md` §5.
- **Acceptance Criteria & Verification:** `php artisan migrate:status` di staging, `menu:sync`, `negotiations:baseline` dry-run lalu `--execute`, `procurement:reconcile` tanpa temuan baru, `negotiations:verify-audit` lolos. Full suite di CI `deep` hijau di kedua engine. Rollback flag diuji di staging.

---

## 7. Ketergantungan dan strategi uji

### 7.1 Directed acyclic graph

```mermaid
flowchart LR
  subgraph F0[Fase 0]
    N01 --> N02
    N01 --> N03
    N01 --> N04
  end
  subgraph F1[Fase 1]
    N01 --> N05
    N05 --> N06
    N05 --> N07
    N04 --> N08
    N07 --> N08
  end
  subgraph F2[Fase 2]
    N07 --> N09
    N08 --> N09
    N06 --> N10
    N09 --> N10
    N08 --> N11
    N10 --> N11
    N11 --> N12
    N02 --> N13
    N06 --> N13
    N09 --> N13
    N12 --> N14
    N11 --> N15
    N13 --> N15
    N13 --> N16
    N12 --> N17
    N13 --> N17
    N14 --> N17
    N15 --> N17
    N11 --> N18
    N15 --> N18
  end
  subgraph F3[Fase 3]
    N12 --> N19
    N13 --> N19
    N19 --> N20
    N03 --> N21
    N10 --> N21
    N17 --> N21
    N20 --> N21
  end
  subgraph F4[Fase 4]
    N21 --> N22
    N22 --> N23
    N23 --> N24
    N16 --> N25
    N22 --> N25
    N16 --> N26
    N22 --> N26
    N14 --> N27
    N22 --> N27
  end
  subgraph F5[Fase 5]
    N12 --> N28
    N14 --> N28
    N15 --> N28
    N18 --> N28
    N16 --> N29
    N17 --> N29
    N18 --> N29
    N19 --> N29
    N08 --> N30
    N09 --> N30
    N13 --> N30
    N14 --> N31
    N18 --> N31
    N19 --> N31
    N24 --> N32
    N25 --> N32
    N26 --> N32
    N27 --> N32
    N28 --> N33
    N29 --> N33
    N30 --> N33
    N31 --> N33
    N32 --> N33
  end
```

`N01` berarti `NEG-01`, dan seterusnya. Setiap task hanya bergantung pada nomor yang lebih kecil, jadi mengerjakannya berurutan dari NEG-01 sampai NEG-33 selalu sah. Kelompok yang tidak saling bergantung dan bisa dikerjakan agent berbeda: NEG-02, NEG-03, NEG-04; lalu NEG-12 bersama NEG-13; lalu NEG-23, NEG-25, NEG-26, NEG-27. Semuanya memakai satu database tes, jadi suite tetap dijalankan bergantian.

### 7.2 Perintah verifikasi

```powershell
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
php artisan test tests/Feature/Negotiation
php artisan test --filter="Conversation|ChatDrawer|QuotationReviewInvariant|QuotationDirectPoGeneration|ItemLevelAward|SupplierDataIsolation|HashidUrlSecurity|MaintenanceModuleRegistry|TranslationParity"
node --test tests/js/negotiation-sync.test.mjs tests/js/negotiation-send-queue.test.mjs tests/js/negotiation-compare.test.mjs tests/js/negotiation-dialogs.test.mjs tests/js/negotiation-composer.test.mjs tests/js/negotiation-search.test.mjs tests/js/app-lazy-modules.test.mjs
php vendor/bin/pint --test <file yang disentuh>
npm.cmd run build
git diff --check
```

`UserFacingCopyInventoryTest` tercatat sudah merah sebelum pekerjaan ini. Bandingkan dengan checkout bersih sebelum menyebut sebuah kegagalan sebagai akibat task.

### 7.3 Pengujian yang paling mungkin menemukan kesalahan desain

1. Catatan internal dengan teks penanda unik dicari di seluruh respons supplier (NEG-13, NEG-29).
2. Setuju melawan revisi dengan dua koneksi nyata (NEG-28).
3. Angka draf supplier dicari di seluruh permukaan Purchasing (NEG-04).
4. Baris audit diubah langsung di database (NEG-09).
5. Transaksi digagalkan setelah setiap langkah §5.7, lalu dipastikan tidak ada sisa versi, pesan, audit, atau job (NEG-11, NEG-12, NEG-19).

---

## 8. Rilis dan rollback

| Urutan | Isi rilis | Flag | Rollback |
|---|---|---|---|
| R1 | NEG-01 s.d. NEG-04 | tidak ada | Kembalikan kode. Tabel draf boleh tetap ada |
| R2 | NEG-05 s.d. NEG-11, lalu `negotiations:baseline` | tidak ada | Kembalikan kode; tabel versi dan audit dibiarkan. Versi yang lahir saat kode lama berjalan tidak tercatat, jadi jalankan `procurement:reconcile` setelah maju lagi |
| R3 | NEG-12 s.d. NEG-21 | `counter_offer_enabled`, approval nonaktif | Matikan flag. Counter yang sedang berjalan tetap bisa dijawab lewat formulir karena quotation sudah `revision_requested` |
| R4 | NEG-22 s.d. NEG-27 | `workspace_enabled` | Matikan flag, tampilan lama kembali |
| R5 | NEG-28 s.d. NEG-33 | semua aktif | Seperti R3 dan R4 |

R3 dan R4 dirilis ke produksi dengan flag mati. Flag baru dinyalakan di produksi setelah NEG-28, NEG-29, dan NEG-32 lolos.

Langkah deploy setiap rilis yang memuat migrasi: backup, uji di staging hasil restore, migrasi, `config:cache`, `route:cache`, `view:cache`, `menu:sync`, restart worker, lalu `procurement:reconcile` dan `negotiations:verify-audit`.

Kebocoran catatan internal ke supplier mengharuskan tindakan segera. Mematikan `workspace_enabled` saja tidak cukup, karena visibilitas ditegakkan di query yang dipakai tampilan lama dan baru: tutup modul `import.chat` lewat Pemeliharaan Portal, perbaiki, lalu buka kembali.

---

## 9. Sumber

**Infor (dibaca):**

- [I-1] RFQ Negotiations `tdpur1606m000`: https://docs.infor.com/ln/2026.x/en-us/lnolh/tdolh/help/td/pur/tdpur1606m000.html
- [I-2] Panduan RFQ: https://docs.infor.com/ln/2023.x/en-us/lnolh/procrfqug/tdom000092.html
- [I-3] Purchase Order Change Requests `tdpur4100m500`: https://docs.infor.com/ln/10.6/en-us/lnolh/help/td/pur/tdpur4100m500.html
- [I-4] Purchase Orders `tdpur4100m000`: https://docs.infor.com/ln/2026.x/en-us/lnolh/tdolh/help/td/pur/tdpur4100m000.html
- [I-5] Supplier Exchange, Negotiating the Proposed PO: https://docs.infor.com/se/12.2.x/en-us/secuhelp/ppomgmtedit.html
- [I-6] FSM Strategic Sourcing, jawaban untuk supplier: https://docs.infor.com/ifsm/2026.10/en-us/ifsmolh/ifsmstratsrcug/cmo1450797864802.html
- [I-7] Lawson, komentar event: https://docs.infor.com/lmproc/10.1/en-us/lmprocolh/ssrcug/ajw1539789002686.html
- [I-8] Lawson, negosiasi syarat kontrak: https://docs.infor.com/lmproc/10.1/en-us/lmprocolh/cmgtug/ihh1539791254346.html
- [I-9] Ming.le 2021-x User Guide: https://support.infor.com/espublic/DLSearch/47756/MIN_2021-X_MINUG_EN-US.PDF?DocFileName=min_2021-x_minug_en-us.pdf
- [I-10] ION Workflow pada CRM: https://docs.infor.com/crm/8.5.x/en-us/webclient/kap1591342858675.html
- [I-11] LN Cloud, integrasi ION Workflow: https://support.infor.com/esknowbase/root/DLPublic/56025/Infor_LN_Cloud_Integration_Guide_for_Infor_ION_Workflows_and_Monitors.pdf

**Infor (cuplikan saja, isi halaman tidak terbaca):**

- LN Enterprise Collaboration Portal: https://docs.infor.com/lncs/2025.x/en-us/lncslib/lncspov/ypy1695119179425.html
- Supplier Exchange 2026.x: https://docs.infor.com/se/2026.x/en-us/se/secuhelp/xpt1576147557486.html

**Sekunder tentang penghentian Ming.le:** https://anthesisglobal.com/blogs/5-things-to-prepare-for-the-ming-le-switch-off-in-april-2024/

**Bukan Infor (dibaca):**

- [N-1] Oracle Sourcing User Guide 12.2: https://docs.oracle.com/cd/E26401_01/doc.122/e48968.pdf
- [N-2] Oracle Fusion Procurement 25B: https://docs.oracle.com/en/cloud/saas/readiness/scm/25b/proc25b/25B-procurement-wn-f36582.htm
- [N-3] Oracle iSupplier: https://docs.oracle.com/cd/E26401_01/doc.122/e48972/T463224T463234.htm
- [N-4] Idempotency-Key, Internet-Draft 07: https://www.ietf.org/archive/id/draft-ietf-httpapi-idempotency-key-header-07.txt
- [N-5] Transactional outbox: https://microservices.io/patterns/data/transactional-outbox.html
- [N-6] Pusher HTTP API: https://pusher.com/docs/channels/library_auth_reference/rest-api/
- [N-7] Pusher WebSocket protocol: https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/
- [N-8] WCAG 2.2, SC 3.3.4: https://www.w3.org/WAI/WCAG22/Understanding/error-prevention-legal-financial-data.html
- [N-9] Teknik ARIA23: https://www.w3.org/WAI/WCAG22/Techniques/aria/ARIA23
- [N-10] UU ITE, sumber sekunder: https://www.hukumonline.com/berita/a/alat-bukti-elektronik-dalam-konteks-uu-ite-lt5fd2e637eb5d8?page=all

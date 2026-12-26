# Rencana Implementasi: Sembilan Ide Portal Supplier

Tanggal: 23 Desember 2026
Status: **disetujui 23 Desember 2026 (Gate 1), dengan seluruh default K1 sampai K12**. Pengerjaan dimulai dari T1 (KOM-08).
Sumber ide: [IDE-IMPROVEMENT-PORTAL-SUPPLIER-20261223.md](IDE-IMPROVEMENT-PORTAL-SUPPLIER-20261223.md)
Peran: sesi utama merencanakan dan mereview; eksekutor Sonnet 5.6, effort high, satu tugas per agen, berurutan.
Ukuran: besar (lintas modul, skema baru, satu dependensi baru).

Label bukti: **[V]** dibaca langsung di kode atau sumber resmi, **[I]** disimpulkan, **[A]** asumsi yang harus dicek eksekutor sebelum menulis kode.

---

## 1. Ringkasan

| Urutan | Ide | Hasil bagi pengguna | Skema baru |
|---|---|---|---|
| T1 | KOM-08 | Jadwal kirim dokumen menolak hari libur; pengingat SLA menghitung hari kerja | `business_holidays` |
| T2 | HRG-01 | PR punya tenggat penawaran, hitung mundur, dan pengingat | 1 kolom di PR, `pr_bidding_events` |
| T3 | HRG-02 | Harga penawaran tertutup bagi Purchasing sampai dibuka setelah tenggat | 3 kolom di PR |
| T4 | QC-04 | Draft klaim terisi dari hasil NG | tidak ada |
| T5 | FIN-05 | PDF bukti pembayaran per invoice | tidak ada |
| T6 | FIN-01 | Saran nomor, tanggal, DPP, dan PPN dari isi PDF invoice | tidak ada |
| T7 | UX-02 | Satu linimasa seragam per dokumen | `document_timeline_events` |
| T8 | UX-03 | Papan status dan kalender kedatangan | tidak ada |
| T9 | UX-01 | Pencarian lintas dokumen dengan Ctrl+K | tidak ada |

Alasan urutan: HRG-02 butuh tenggat dari HRG-01; pengingat HRG-01 dan kalender UX-03 memakai hari libur dari KOM-08; UX-01 terakhir karena mencakup semua jenis dokumen dan harus mematuhi segel HRG-02.

## 2. Temuan yang mengubah rancangan

1. **[V] Pemeriksaan ambang di empat aturan SLA berjalan 7 jam terlalu awal.** `SlaWatchdogService` membandingkan kolom UTC dengan `BusinessTime::now()` (WIB) tanpa `BusinessTime::toStorage()` di baris 83, 162, 246, 322 dan 325. Aturan negosiasi sudah benar. Diperbaiki di T1 karena baris yang sama ikut berubah.
2. **[V] Pengingat penawaran tidak menyentuh PR yang belum dijawab siapa pun.** Aturan `pr_bidding_stale` hanya membaca status `bidding`, sedangkan PR baru menjadi `bidding` saat penawaran pertama masuk (`QuotationSubmissionService.php:270`). HRG-01 harus mencakup `submitted` dan `bidding`.
3. **[V] Jenis transfer selalu tampil sebagai "Koreksi".** `transfer-show.blade.php:7` dan `FinanceDetailLocalGrids.php:668,671` membandingkan dengan `'primary'`, padahal nilai tersimpan `'PRIMARY'`. Diperbaiki di T5.
4. **[V] Pesan jadwal ditulis langsung dalam bahasa Indonesia** di `StoreLocalInvoiceRequest` dan menutupi alasan sebenarnya. Diganti di T1 supaya pesan hari libur sampai ke supplier.
5. **[V] `recordMissedDelivery()` dan `rescheduleDelivery()` tidak dipanggil dari route atau scheduler mana pun.** Menambah hari libur tidak dapat memicu status `EXPIRED`. Rencana ini tidak mengaktifkan keduanya.
6. **[V] Event status PO dikirim setelah commit** (`ShouldDispatchAfterCommit`); event lain berpola sama **[A]**. Listener dapat kehilangan catatan bila proses mati di antaranya. UX-02 menulis catatan di dalam transaksi state engine, bukan lewat listener.
7. **[V] Nomor invoice wajib sama dengan nama berkas** (request dan service menolak bila beda). FIN-01 tidak mengubah aturan itu; isi PDF hanya menjadi saran.
8. **[V] Notifikasi penawaran masuk hanya memuat nama supplier dan nomor PR**, tanpa nominal. Aman bagi HRG-02.
9. **[V] Dua hari Rabu di 2027 adalah hari libur atau cuti bersama:** 10 Maret (Idulfitri) dan 19 Mei (cuti bersama Waisak). Portal saat ini menerima keduanya.

## 3. Keputusan bisnis (default yang dipakai bila disetujui)

| # | Keputusan | Default | Alasan |
|---|---|---|---|
| K1 | Cuti bersama: kantor tutup atau buka? | **Tutup**, dapat diubah per tanggal | Untuk swasta, cuti bersama ditentukan perusahaan. Salah tutup hanya menunda satu minggu; salah buka membuat supplier datang ke kantor kosong |
| K2 | Bila Rabu libur, ada hari pengganti? | **Tidak**, pilih Rabu berikutnya | Aturan "hari Rabu" tidak berubah |
| K3 | Pengelola daftar libur | **Admin dan Finance** | Finance yang menerima dokumen fisik |
| K4 | SLA 48 jam menjadi | **2 hari kerja**; notifikasi hanya terkirim 08.00 sampai 17.00 WIB, Senin sampai Jumat | Angka ambang tetap, artinya menjadi hari kerja |
| K5 | Tenggat penawaran wajib? | **Wajib saat PR di-submit**, jam default 17.00 WIB; PR lama tetap tanpa tenggat | Tanpa kewajiban, pengingat dan segel jarang terpakai |
| K6 | Penawaran setelah tenggat | **Ditolak**; Purchasing dapat memperpanjang dengan alasan | Perpanjangan tercatat dan berlaku bagi semua supplier |
| K7 | Memajukan tenggat | **Tidak boleh**, hanya diperpanjang | Supplier sudah merencanakan berdasarkan tenggat awal |
| K8 | Segel penawaran | **Pilihan per PR** sebelum submit, tidak dapat dicabut sesudahnya | Tidak semua PR perlu tender tertutup |
| K9 | Pembuka segel | **Purchasing aktif mana pun**, lewat tombol setelah tenggat | Pelaku, waktu, dan jumlah penawaran tercatat |
| K10 | Yang terlihat selama tersegel | Supplier mana yang sudah menjawab, **tanpa** harga, mata uang, atau rincian | Purchasing tetap bisa mengejar yang belum menjawab |
| K11 | Nama petugas ADASI di linimasa supplier | **Hanya peran**, misalnya "Purchasing ADASI" | Data karyawan tidak perlu keluar |
| K12 | FIN-01 | **Nonaktif** sampai diukur dengan contoh nyata | Akurasi pada invoice nyata belum diketahui |

Batas segel: ini segel di tingkat aplikasi. Orang dengan akses langsung ke database tetap dapat membaca harga.

## 4. Aturan bersama untuk semua eksekutor

1. Baca `AGENTS.md` utuh, framework kognitif, dan `DESIGN.md` untuk tugas UI. Jalankan `graphify query "<pertanyaan>"` sebelum pencarian pertama.
2. **TDD:** tulis tes, jalankan dan lihat gagal karena alasan yang benar, baru tulis kode. Laporkan keluaran gagal dan lulus.
3. **Jaga pekerjaan yang ada:** working tree sudah berisi banyak perubahan pengguna yang belum di-commit. Jangan `stash`, `reset`, `clean`, `checkout`, atau format ulang berkas. Pada `lang/*`, `smart-panel.js`, dan `workspace-shell.js`, hanya tambah bagian baru dengan edit kecil.
4. Jangan commit. Jangan `migrate` database aplikasi. Tes hanya pada `adasi_portal_test`, satu suite pada satu waktu; cek proses tes lain dulu.
5. Migrasi valid di MySQL 8.0 dan MariaDB 11.4; hapus CHECK dengan `DROP CONSTRAINT`; `down()` menolak bila histori sudah terisi.
6. Route baru wajib didaftarkan di: `config/portal_sessions.php` (halaman), pola non-shell `WorkspaceShell` (JSON dan PDF), `MaintenanceModuleRegistry`, `config/menu_registry.php` (menu), dan `HASHED_PARAM_KEYS` (parameter).
7. Teks di `lang/en` dan `lang/id`; tanpa em dash pada teks UI baru; istilah mengikuti "UI Language Policy". Kamus JS global di bawah 16 KiB, jadi teks halaman dimuat per halaman.
8. UI memakai `x-ui.*`, `<x-ui.icon>`, dan `<x-ui.date-picker>`. Tidak ada kartu banner di atas grid.
9. Penolakan aturan bisnis memakai `BusinessRuleException`; uang memakai `Money`; tanggal memakai `BusinessTime`.
10. Setelah kode berubah: `pint --test` pada berkas yang disentuh, `php -l`, tes sasaran, `npm.cmd run build` bila Blade/CSS/JS berubah, `graphify update .`.
11. Laporan akhir memuat berkas yang berubah, keluaran tes asli, dan hal yang tidak dijalankan. Dilarang menyatakan lulus tanpa menjalankan.

**Arah desain:** halaman kerja ERP untuk operator pengadaan dan keuangan, gaya Infor LN sesuai `DESIGN.md`, dial ENERGY 1 / RHYTHM 1 / MOTION 1. Mode antislop: `during` (preferensi global).

**Aksesibilitas (WCAG 2.2 AA):** elemen native; target minimal 24×24 px; fokus terlihat; Escape menutup dialog dan mengembalikan fokus; status tidak pernah hanya lewat warna; hasil pencarian diumumkan lewat live region yang sopan; hitung mundur **tidak** diumumkan tiap menit.

**Panduan web:** sebelum menulis UI, eksekutor mengambil panduan `modern-web-guidance` yang relevan: `dialog`, `platform-controls-dismiss-dialog`, `html`, `accessibility`, `forms`, dan `css-layout`.

---

## 5. Daftar tugas

### T1. KOM-08: hari libur dan hari kerja

**T1a. Data dan aturan**
- Migrasi `2026_12_23_000001_create_business_holidays_table`: `date` (unik), `name`, `type` (`national|joint_leave|company`, CHECK), `is_closed` (default true), `created_by`, `updated_by`, timestamps.
- Isi awal dari fixture `database/seeders/data/business_holidays_2027.json`: 18 hari libur nasional dan 8 cuti bersama, menurut SKB yang ditandatangani 15 September 2026 (No. 1205, 3, dan 2 Tahun 2026). Tanggal sama di [Setneg](https://setneg.go.id/baca/index/inilah_skb_3_menteri_libur_nasional_dan_cuti_bersama_2027) dan [Kemenko PMK](https://kemenkopmk.go.id/node/6444). Daftar lengkap ada di Lampiran A.
- `App\Support\BusinessCalendar` (scoped per request): `isWorkingDay()`, `subtractWorkingHours()`, `nextDeliveryDate()`, `closedDatesBetween()`, `isWithinOfficeHours()`. Akhir pekan dan jam kantor dari `config/business_calendar.php`.
- `subtractWorkingHours(now, 48)`: mundur 48 jam dan melewati hari tidak kerja secara utuh, zona WIB; hasilnya selalu lewat `toStorage()` sebelum dipakai di query.
- `DeliveryScheduleValidator` menolak tanggal tutup dengan pesan berisi nama libur dan Rabu berikutnya. `StoreLocalInvoiceRequest` meneruskan pesan asli validator.
- Tes: semua Rabu libur 2027 ditolak, Rabu biasa diterima, tahun tanpa data tetap berperilaku seperti sekarang, dua bahasa.
- **Status: selesai 23 Desember 2026, belum di-commit.** Tambahan dari rencana: saklar `BUSINESS_CALENDAR_DELIVERY_ENABLED` (default aktif, nonaktif di `phpunit.xml`); dua seeder demo memilih Rabu yang tidak libur; dua berkas tes masuk CI PR. Saat rilis: jalankan migrasi sebelum kode aktif, dan cari invoice yang sudah dijadwalkan pada 10 Maret atau 19 Mei 2027.

**T1b. SLA**
- Aturan PO, bidding, QC, invoice, dan negosiasi memakai `BusinessCalendar`; `ConversationPresenter::slaMeta` memakai perhitungan yang sama. `ga_advance_settlement_overdue` tetap hari kalender.
- `sla:watchdog` tidak mengirim di luar jam kantor. Klaim tahap dibuat saat pengiriman, jadi tahap yang jatuh malam hari terkirim pada jam kantor berikutnya.
- Perbaiki selisih 7 jam (temuan 1), dengan tes tepat sebelum dan sesudah ambang.
- Saklar: `BUSINESS_CALENDAR_SLA_ENABLED` (default aktif, `phpunit.xml` nonaktif untuk suite lama).

**T1c. Halaman kelola dan date picker**
- `BusinessHolidayController` dengan daftar AG Grid, tambah, ubah, hapus; policy `BusinessHolidayPolicy` (Admin, Finance); route `admin.business-holidays.*` dan `finance.business-holidays.*`; audit lewat `master_data_audit_logs` **[A]** (cek batasan jenis entity-nya).
- Menambah libur pada tanggal yang sudah dijadwalkan menampilkan jumlah invoice terdampak dan mengirim satu notifikasi per supplier berisi Rabu berikutnya.
- `date-picker` mendapat prop `disabled-dates` (tanggal dan nama); `calendar.js` menandainya nonaktif dan menyebut nama libur lewat teks, bukan warna saja. Server tetap penentu.
- Pengingat ke pengelola setiap Desember bila tahun berikutnya belum punya data.

- **Status T1b dan T1c: selesai 23 Desember 2026, belum di-commit.** Direview, lalu diperbaiki: tautan notifikasi kantor tutup membuka daftar invoice, pengingat Desember baru berhenti setelah libur nasional tahun depan diisi, dan form ubah tidak lagi memakai URL kiriman browser. Dicek di browser (tambah, ubah, gagal validasi, hapus, date picker, tema gelap). Saat rilis: jalankan juga `menu:sync`.

**Selesai bila:** supplier tidak dapat memilih atau mengirim 10 Maret 2027, melihat alasannya, dan pengingat SLA tidak terkirim pada akhir pekan.

### T2. HRG-01: tenggat penawaran

**T2a. Skema dan penegakan**
- Migrasi `2026_12_23_000002`: `purchase_requisitions.quotation_deadline_at` (timestamp UTC, nullable, indeks bersama status) dan tabel append-only `pr_bidding_events` (`pr_id`, `event` `deadline_set|deadline_extended|offers_opened`, `payload`, `reason`, `actor_id`, `created_at`); model menolak update dan delete.
- Validasi `SavePurchaseRequisitionRequest`: wajib saat submit dan harus di masa depan. Draft boleh kosong. Tiga jalur tulis di `PurchaseRequisitionSubmissionService` memakai satu helper.
- `PurchaseRequisition::isQuotationClosed()` adalah satu-satunya predikat. `QuotationSubmissionService::save()` memeriksanya **setelah** kunci PR, hanya untuk pengajuan pertama, dengan kode baru `CODE_DEADLINE_PASSED`. Revisi yang diminta Purchasing dan penyimpanan draft tetap boleh.
- Perpanjangan: `POST purchasing.requisitions.deadline.extend`, alasan wajib, kunci PR, harus lebih lama dari tenggat sekarang, notifikasi ke supplier undangan aktif.
- Tes dua koneksi (testsuite Serial): submit supplier berlomba dengan perpanjangan, dan submit tepat pada detik tenggat.
- Saklar: `PROCUREMENT_REQUIRE_QUOTATION_DEADLINE` (default aktif, `phpunit.xml` nonaktif).

**T2b. Tampilan dan pengingat**
- Form PR (dua permukaan: flush dan card), detail PR, daftar PR, halaman permintaan supplier, form penawaran, dan dashboard supplier menampilkan tanggal mutlak beserta sisa waktu. Zona mengikuti `$regionalFormatter`.
- Modul lazy `quotation-deadline.js` memperbarui sisa waktu tiap menit dari jam server; tanpa JS, tanggal mutlak tetap terbaca. Isian supplier tidak dikunci mendadak saat tenggat lewat: tombol kirim nonaktif dan alasannya tampil.
- Aturan SLA baru `pr_quotation_deadline` untuk PR `submitted` dan `bidding`: pengingat 2 hari kerja dan 1 hari kerja sebelum tenggat ke supplier yang belum menjawab; pemberitahuan ke pembuat PR saat tenggat lewat. PR bertenggat dikeluarkan dari `pr_bidding_stale`. Perpanjangan memulai siklus pengingat baru.
- Pengingat hanya lewat notifikasi portal. Email (KOM-01) di luar lingkup.

**Selesai bila:** supplier yang belum menjawab menerima dua pengingat, dan pengajuan setelah tenggat ditolak server walau form sudah terbuka sebelumnya.

- **Status: selesai 24 Desember 2026, belum di-commit.** Setelah review diperbaiki: PR terbuka tanpa daftar undangan juga mendapat pengingat, supplier yang undangannya dicabut tidak bisa membaca tenggat lewat polling, filter, atau urutan, dan halaman draft lama tidak bisa menimpa PR yang sudah di-submit. Sudah diuji di MariaDB 11.4.13. Saat rilis: jalankan migrasi sebelum kode aktif; sejak itu PR baru wajib bertenggat.

### T3. HRG-02: penawaran tersegel

**T3a. Inti**
- Migrasi `2026_12_23_000003` pada PR: `is_sealed` (default false), `offers_opened_at`, `offers_opened_by`; CHECK: PR tersegel selain draft wajib bertenggat, dan PR tak tersegel tidak punya waktu buka.
- Predikat tunggal: `PurchaseRequisition::hasSealedOffers()` dan `Quotation::isSealedFor(User)`; kembaran SQL `Quotation::scopeUnsealed()` dan satu helper untuk query `DB::table`. Supplier pemilik selalu melihat miliknya; semua peran lain, termasuk Admin, tidak.
- `SealedBiddingService::open()`: kunci PR, tenggat harus sudah lewat, idempoten, tulis event `offers_opened` dengan jumlah penawaran, naikkan versi cache perbandingan. Tidak ada pembukaan lewat GET.
- Tenggat masih boleh diperpanjang selama penawaran belum dibuka.
- Saklar `PROCUREMENT_SEALED_BIDDING_ENABLED` (default nonaktif) hanya mengatur pembuatan PR tersegel baru. Mematikannya **tidak** membuka PR yang sudah tersegel.

**T3b. Penutupan semua jalur baca dan aksi**

| Kelompok | Titik | Perlakuan |
|---|---|---|
| Daftar dan detail | `QuotationListController`, `PurchasingQuotationGridBuilder`, PR `show`/`showLine`, `ProcurementDetailLocalGrids`, `MmtSatelliteLocalGrids` | Baris tanpa mata uang, total, dan rincian; detail menampilkan "Tersegel" beserta tenggatnya. Filter dan urutan tidak boleh membocorkan nilai |
| Perbandingan | Antar Supplier, Historical, vs Harga Terbaik, `QuotationHistoryService`, `VsBestPriceQueryService`, `ComparisonEligiblePrs`, lookup terkait | Dikeluarkan dari query, termasuk agregat |
| Keputusan | accept, reject, minta revisi, award, konsolidasi, pembuatan PO | Ditolak setelah kunci PR |
| Negosiasi dan chat | `ConversationAccessService::start`, `ConversationPresenter`, `ConversationGridBuilder`, `NegotiationPresenter`, bukti export | Ditolak atau tanpa nominal |
| Export dan saran | `QuotationsExport`, `QuotationDetailExport`, `ExportDocumentLookup`, `ExportSearchSuggestionController` | Dikeluarkan dari query, dievaluasi ulang di worker |
| Lain | `AttachmentPolicy` (MTC lama), `DocumentChainResolverService`, dashboard | Berkas ditolak; node tanpa tautan; hitungan boleh |

- Tes utama `SealedOfferLeakTest`: penawaran berisi harga penanda unik, lalu setiap route GET Purchasing dan Admin yang dapat dijangkau dipanggil dan isinya dipastikan tidak memuat penanda. Setelah dibuka, penanda harus muncul di halaman yang seharusnya, supaya tes tidak lulus karena halaman kosong.
- Tes arsitektur: setiap berkas `app/` yang membaca `quotations` atau `quotation_items` harus ada di daftar dengan perlakuan yang tercatat. Berkas baru membuat tes gagal sampai diputuskan.

**T3c. Tampilan**
- Pilihan "Segel penawaran sampai tenggat" pada form PR, tombol "Buka penawaran" dengan dialog konfirmasi yang menyebut dampaknya, dan status pada detail PR.

**Selesai bila:** tidak ada satu pun respons yang memuat harga penanda sebelum pembukaan.

- **Status: selesai 24 Desember 2026, belum di-commit.** Setelah review diperbaiki: pemberitahuan tenggat tidak lagi membocorkan jumlah penawaran yang seluruhnya tidak tersedia, urutan kolom status dan mata uang PR biasa kembali seperti semula, dan dialog pembukaan menyebut bahwa tenggat tidak bisa diperpanjang lagi. Migrasi serta tes konkurensi T1 sampai T3 lulus di MariaDB 11.4.13. PR tersegel yang dibatalkan tetap tersegel.

### T4. QC-04: draft klaim dari hasil NG

> Status 24 Desember 2026: selesai di working tree, belum di-commit. Berat pesanan pada QC dan klaim kini memakai berat yang ditawarkan supplier (fallback berat PR), sama dengan `OrderedLine`; baris tanpa shipment ditulis "requested", bukan "ordered".

- `App\Support\Procurement\ClaimDraftBuilder` membaca `QcItem::measurements()` untuk baris NG dan menyusun teks: material, ukuran dipesan, ukuran aktual, selisih persen, dan catatan QC. Dimensi tanpa ukuran aktual tidak ditulis; tidak ada angka karangan.
- Teks berbahasa Inggris (Import Core) dan menjadi nilai awal `description`; `old()` tetap menang; Purchasing bebas mengubahnya. `resolution_expected` tetap kosong.
- Tabel ukuran dipesan lawan aktual tampil di halaman buat klaim dan di detail klaim Purchasing serta Supplier, dari sumber yang sama. Muat relasi dengan eager loading.
- Foto NG sudah terlihat supplier melalui inspeksi **[V]**; tidak disalin.
- Batas minimum tanggal respons memakai `BusinessTime`, bukan tanggal UTC (`date('Y-m-d')`).
- Tes: baris OK tidak ikut, PO lama tanpa shipment, 60 baris NG, escape HTML pada catatan QC, supplier lain ditolak.

### T5. FIN-05: PDF bukti pembayaran

> Status 24 Desember 2026: selesai di working tree, belum di-commit. "Invoice lain pada transfer yang sama" hanya memuat invoice yang transfernya sudah dicatat Finance. Purchasing ikut dapat mengunduh, sama seperti receipt. Rilis memerlukan `menu:sync`.

- `PaymentAdviceController` dengan route `local-supplier.invoices.payment-advice.print` dan `finance.invoices.payment-advice.print` (budget limiter `pdf`), policy `view` invoice; 404 bila belum ada settlement.
- View `pdf/payment-advice.blade.php` memakai `pdf.layout`; English tetap seperti formulir lain.
- Isi: penerima dan rekening tersamar, nomor invoice, PO, GR, DPP, PPN, PPh, nilai bersih, daftar transfer (jenis, tanggal, referensi, nilai), total ditransfer, sisa atau lebih bayar, dan invoice lain milik supplier yang sama dalam transfer yang sama.
- Bank fee tampil sebagai informasi dengan pembagian yang sama seperti Voucher Bayar. Pembagian itu dipindah dari Blade ke satu helper yang dipakai keduanya; keluaran voucher tidak boleh berubah. Fee **tidak** dikurangkan dari nilai transfer yang dicatat Finance.
- Settlement yang belum lunas diberi judul "Partial Payment".
- Perbaiki perbandingan jenis transfer (temuan 3).
- Tombol di detail invoice dan detail transfer. Invoice lama tanpa settlement tidak menampilkan tombol.
- Tes: isolasi antar supplier, koreksi, lebih bayar, beberapa invoice dalam satu transfer, jumlah pembagian fee, sama di kedua locale.

### T6. FIN-01: baca isi PDF invoice

> Status 24 Desember 2026: selesai di working tree, belum di-commit, nonaktif (`INVOICE_PDF_READING_ENABLED=false`). CSP tidak berubah; worker dimuat dari domain sendiri. Akurasi pada invoice nyata belum diukur: jalankan `tests/js/invoice-pdf-accuracy.mjs` dengan `INVOICE_PDF_SAMPLE_DIR` sebelum mengaktifkan.

**Pilihan teknologi**

| Pilihan | Kelebihan | Kekurangan |
|---|---|---|
| **`pdfjs-dist` di browser (dipilih)** | Apache-2.0; pembacaan tidak menambah pengiriman berkas; PDF berbahaya tidak diurai di server | Chunk besar, dimuat hanya di form ini |
| `smalot/pdfparser` di server | PHP murni | LGPL-3.0; PDF tak tepercaya memakan memori web; butuh unggah sementara, yang dilarang aturan repo |
| OCR atau layanan luar | Membaca hasil scan | Layanan luar berarti dokumen keuangan keluar dari portal |

- Versi dipin eksak, build `legacy`, worker dari domain sendiri. CSP tidak punya `worker-src`, jadi jatuh ke `script-src 'self'` **[A]** (buktikan di browser).
- `invoice-pdf-reader.js` membaca maksimal 3 halaman dengan batas waktu 10 detik; `invoice-pdf-parse.js` adalah fungsi murni untuk nomor, tanggal, DPP, PPN, dan nomor faktur pajak, termasuk format angka `1.234.567,89` dan `1,234,567.89`.
- Hasil **tidak pernah** mengisi field sendiri. Di bawah tiap field tampil "Dibaca dari PDF: ..." dengan tombol "Pakai". PPN hanya dibandingkan dengan hasil hitung portal. Bila nomor di PDF beda dengan nama berkas, tampil peringatan; aturan nama berkas tetap berlaku.
- PDF hasil scan, terkunci, atau rusak: satu kalimat bahwa isi tidak terbaca, form berjalan seperti biasa.
- Nilai ambigu (dua kandidat DPP) tidak disarankan.
- Saklar `INVOICE_PDF_READING_ENABLED` (default nonaktif).
- Pengukuran: `tests/js` memakai PDF sintetis; contoh nyata dibaca dari folder di luar repo lewat variabel env dan hanya menghasilkan angka akurasi per field. Usulan ambang aktivasi: saran yang salah paling banyak 2% pada minimal 30 invoice dari 10 supplier.

### T7. UX-02: linimasa per dokumen

> Status 24 Desember 2026: selesai di working tree, belum di-commit. Migrasi `2026_12_24_000001` wajib dijalankan sebelum kode dipakai: setiap perubahan status menulis ke tabel itu di transaksi yang sama. Dicek di browser 24 Desember 2026 sebagai Purchasing dan supplier (halaman klaim dan PO, Smart Panel di ponsel); jam di header halaman kini WIB seperti linimasa.

- Migrasi `2026_12_23_000004_create_document_timeline_events_table`: `subject_type` (kunci pendek), `subject_id`, `event`, `from_status`, `to_status`, `actor_id`, `reason`, `context` (JSON), `occurred_at`; indeks `(subject_type, subject_id, occurred_at, id)`; append-only.
- `DocumentTimelineRecorder` dipanggil di dalam transaksi state engine PR, penawaran, PO, shipment, inspeksi QC, dan klaim. Catatan gagal berarti transisi batal. Eksekutor mendata lebih dulu penulisan status yang tidak lewat state engine.
- `DocumentTimelineService` menggabungkan catatan itu dengan histori yang sudah ada (status invoice lokal, undangan PR, `pr_bidding_events`, event award, progress item) melalui adaptor. Histori lama tidak disalin.
- Kejadian sebelum rilis tidak direka ulang. Linimasa dokumen lama menyebut sejak kapan rincian tercatat.
- Tampilan: `<x-ui.timeline>` (daftar berurutan, waktu, pelaku, perubahan status) di tab Timeline yang sudah ada pada PR, PO, shipment, klaim, dan invoice lokal, serta tab baru di Smart Panel lewat `context-panel.timeline`.
- Otorisasi memakai pemeriksaan `DocumentChainResolverService` yang sama. Supplier hanya melihat peran petugas ADASI, tanpa alasan internal, tanpa kejadian supplier lain, dan tanpa informasi penawaran tersegel.
- Tes: rollback tidak meninggalkan catatan, isolasi supplier, urutan stabil pada waktu yang sama, jumlah query tetap.

### T8. UX-03: papan status dan kalender

> Status 24 Desember 2026: selesai di working tree, belum di-commit. Halaman ini tertutup bila akses menu Purchase Order atau Shipment dicabut. Rilis memerlukan `menu:sync`.

- Satu halaman per portal, "Jadwal Kedatangan": `purchasing.arrival-schedule.index` dan `supplier.arrival-schedule.index`, dengan tab Papan PO, Papan Shipment, dan Kalender lewat `AdasiServerTabs`. Daftar AG Grid yang ada tidak berubah.
- Papan hanya baca. Status PO dan shipment diturunkan dari proses, jadi kartu tidak dapat diseret. Tiap kolom maksimal 50 kartu dengan jumlah sebenarnya dan tautan ke daftar terfilter. Terlambat memakai `PurchaseOrder::whereOverdue()`.
- Kalender: `<table>` bulan dengan judul kolom hari, estimasi dan kedatangan aktual, hari libur dari T1; di layar sempit menjadi daftar per tanggal. Tanggal kalender tidak dikonversi zona.
- Tanpa nominal pada kartu. Filter supplier (Purchasing), pencarian nomor, dan bulan.
- Tes: isolasi supplier, batas bulan, PO tanpa estimasi tampil di bagian tersendiri, jumlah query tetap, navigasi keyboard.

### T9. UX-01: pencarian lintas dokumen

> Status 24 Desember 2026: selesai di working tree, belum di-commit. 27 tes PHP (349 assertion) dan 17 tes JS lulus. Review kode dan hak akses selesai, temuannya diperbaiki: supplier melihat status penawarannya sendiri (bukan status PR), Smart Panel tidak lagi menunjukkan "Bidding" kepada supplier, dan batas laju pencarian terpisah. Browser dicek sebagai Purchasing (ponsel, desktop, gelap, keyboard). Belum dicek: pembaca layar, Cmd+K di Mac.

- `GET /search/documents` (`global-search.index`, `no-store`, `throttle:60,1`), minimal 2 karakter, maksimal 5 hasil per jenis.
- `GlobalSearchService` dengan satu penyedia per jenis: PR, PO Impor, shipment, klaim, PO Lokal, invoice lokal, voucher, DRP, klaim GA, dan supplier. Setiap penyedia memeriksa peran, scope, menu access, dan kepemilikan sebelum query. Hasil hanya nomor, nama, status, dan tautan; tanpa nominal, email, atau rekening.
- Cocok di awal nomor didahulukan, lalu mengandung kata, dengan `escapeLike`. Ukur `EXPLAIN` pada data besar sebelum menambah indeks.
- Dialog `<dialog>` native dengan pola combobox: panah memilih, Enter membuka di tab workspace, Escape menutup dan mengembalikan fokus. Request lama dibatalkan. Ada keadaan awal, memuat, kosong, dan gagal.
- Ctrl+K atau Cmd+K dipasang di jendela atas dan semua iframe workspace; tidak aktif saat dialog lain terbuka. Tombol pencarian di navbar tersedia untuk mouse dan layar sentuh.
- Tes: matriks peran dan jenis, supplier dua scope, menu dicabut, karakter `%` dan `_`, maintenance per modul, Ctrl+K dari dalam iframe.

---

## 6. Review, verifikasi, dan rilis

1. Tiap tugas: eksekutor menyelesaikan, sesi utama membaca diff dan menjalankan ulang tesnya, lalu `code-reviewer`. `security-reviewer` wajib untuk T1c, T2, T3, T4, T5, T6, T7, T8, dan T9. Temuan CRITICAL dan HIGH diselesaikan sebelum tugas berikutnya.
2. Setelah T3 dan setelah T9: suite Procurement, LocalInvoice, Negotiation, Maintenance, Grid, dan terjemahan. Di akhir: suite penuh satu kali, dibandingkan dengan kegagalan yang sudah ada.
3. Uji browser pada database uji terpisah: tiap tombol diklik, keyboard saja, tema terang dan gelap, lebar 375 px dan 1440 px, zoom 200%.
4. MariaDB 11.4 diuji untuk migrasi dan tes konkurensi T2 serta T3.
5. `AGENTS.md` diperbarui lebih dulu, lalu `CLAUDE.md` dan `DESIGN.md`.
6. **Gate 2:** ringkasan diff dan pesan commit `feat:` per ide, dari branch baru. Hanya potongan milik pekerjaan ini yang di-stage. Tidak ada commit sebelum disetujui.
7. Langkah rilis: backup, migrasi, `menu:sync`, `config:cache`, `route:cache`, `view:cache`, build, lalu saklar segel dan baca PDF diaktifkan terpisah.

## 7. Risiko utama

| Risiko | Penanganan |
|---|---|
| Harga tersegel bocor lewat jalur yang terlewat | Sapu route dengan harga penanda, tes arsitektur, review keamanan |
| Tenggat wajib mengganggu PR yang sedang dibuat | Draft lama tetap terbuka; kewajiban hanya saat submit; ada saklar |
| Linimasa memperlambat transisi | Satu INSERT per transisi, tanpa query tambahan |
| Libur 2028 lupa diisi | Pengingat Desember di T1c |
| Tabrakan dengan perubahan yang belum di-commit di `lang/*` | Edit tambahan saja, staging per potongan |

## 8. Di luar lingkup

Email atau WhatsApp (KOM-01), OCR, penjadwalan ulang dokumen fisik oleh supplier, menyeret kartu untuk mengubah status, isi ulang histori lama, dan pencarian isi berkas.

## Lampiran A. Hari libur 2027

**Libur nasional (18):** 1 Jan Tahun Baru Masehi; 5 Jan Isra Mikraj 1448 H; 6 Feb Imlek; 8 Mar Nyepi; 10 dan 11 Mar Idulfitri; 26 Mar Wafat Yesus Kristus; 28 Mar Paskah; 1 Mei Hari Buruh; 6 Mei Kenaikan Yesus Kristus; 17 Mei Iduladha; 20 Mei Waisak; 1 Jun Hari Lahir Pancasila; 6 Jun Tahun Baru Islam; 15 Agu Maulid Nabi; 17 Agu Kemerdekaan; 25 Des Natal; 26 Des Isra Mikraj 1449 H.

**Cuti bersama (8):** 5 Feb Imlek; 9, 12, dan 15 Mar Idulfitri; 25 Mar Wafat Yesus Kristus; 18 Mei Iduladha; 19 Mei Waisak; 24 Des Natal.

Tanggal Idulfitri dan Iduladha masih mengikuti Keputusan Menteri Agama, sehingga daftar harus dapat diubah.

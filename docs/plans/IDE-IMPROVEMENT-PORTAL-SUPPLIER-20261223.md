# Ide improvement portal supplier: riset dan katalog lengkap

*Dibuat: 23 Desember 2026. Sumber: 65 halaman luar. Status: bahan ide, belum disetujui dan belum dikerjakan.*

*Keyakinan: tinggi untuk kondisi portal dan tarif bea masuk (dibaca dari kode dan naskah resmi), sedang untuk praktik industri, rendah untuk angka yang berasal dari vendor.*

## 1. Ringkasan

Alur transaksi portal ini sudah lengkap. Celah terbesarnya ada di empat tempat lain:

1. **Pengguna baru tahu ada pekerjaan kalau sedang membuka portal.** Ada 57 jenis notifikasi dan 24 di antaranya menuntut tindakan, tetapi semuanya hanya muncul di dalam portal. Email dan WhatsApp belum ada.
2. **Harga per kg belum sama dengan biaya sebenarnya.** Portal tidak menyimpan negara asal barang, nomor COO, atau tarif bea masuk. Padahal pada 8 dari 20 kode HS di aturan portal, COO Jepang yang sah menurunkan bea masuk dari 5% menjadi 0%. Pelat karbon dari Tiongkok malah kena tambahan 10,47%.
3. **Data mutu dan kinerja terkumpul, tetapi belum bisa dipakai menilai supplier.** Klaim tidak punya kode cacat atau nilai uang, dan supplier tanpa transaksi tampil dengan skor 100%.
4. **Supplier lokal belum bisa melayani diri sendiri untuk pajak dan pembayaran.** Bukti potong, bukti transfer, dan rekap bulanan belum tersedia di portal.

Satu hal punya tenggat dekat: dukungan keamanan PHP 8.2 berakhir **31 Desember 2026**.

Bagian 5 memuat 147 ide per tema dan bagian 6 memuat 22 ide liar. Kalau hanya sempat membaca satu bagian lagi, baca bagian 4.

## 2. Cara membaca

- **Ukuran** adalah perkiraan relatif, bukan waktu. **S**: satu modul, tanpa pihak luar. **M**: beberapa modul atau satu layanan luar. **L**: mengubah asumsi dasar (misalnya kepemilikan data) atau bergantung pada ERP, bank, atau pemerintah.
- **Dampak** adalah perkiraan saya dari kode dan riset, belum diuji dengan data produksi (lihat bagian 8).
- Ide tanpa tautan berasal dari pembacaan kode portal, bukan dari riset luar.
- Tanda *(vendor)* berarti klaimnya berasal dari penjual produk.

**Yang sudah ada dan tidak saya usulkan lagi:** skor supplier versi awal, pengawas SLA, panel rantai dokumen, konfirmasi PO, ruang negosiasi, tiga halaman perbandingan harga, harga referensi, import/export Excel, preset export, tampilan tabel tersimpan, salin PR, inspeksi pra-kirim (PSI), checklist audit supplier, cocok tiga arah, klaim GA, 2FA/SSO, mode gelap, dan mode pemeliharaan.

## 3. Temuan yang mengubah prioritas

### 3.1 Bea masuk berbeda jauh menurut kode HS dan negara asal

Saya mencocokkan 20 kode HS di [aturan HS portal](../../database/data/hs_code_rules.json) dengan Buku Tarif dan aturan preferensi Jepang (IJEPA).

| Kelompok | Kode HS | Bea masuk umum | Dengan COO Jepang |
|---|---|---|---|
| Paduan dan pipa yang bisa hemat | 7226.91.10, 7226.91.90, 7228.30.10, 7228.30.90, 7304.31.40, 7304.31.90, 7304.51.90, 7304.59.90 | 5% | 0% |
| Paduan dan HSS yang memang 0% | 7225.40.90, 7226.20.10, 7228.10.10, 7228.40.10, 7228.40.90 | 0% | 0% |
| Baja karbon | 7208.51.00, 7208.52.00, 7208.53.00, 7211.29.20, 7214.10.11, 7214.10.19 | 15% | tidak ada potongan |
| Baja karbon | 7214.99.92 | 5% | tidak ada potongan |

Sumber: [Buku Tarif, PMK 26/2022](https://jdih.kemenkeu.go.id/dok/26-pmk-010-2022/summary), dengan pos-pos ini ditandai "Tetap" pada [PMK 62/2025](https://jdih.kemenkeu.go.id/dok/pmk-62-tahun-2025) dan [PMK 50/2026](https://jdih.kemenkeu.go.id/dok/pmk-50-tahun-2026). Preferensi Jepang dari [PMK 60/2026](https://jdih.kemenkeu.go.id/dok/pmk-60-tahun-2026), berlaku sejak 1 Agustus 2026.

Artinya:

- **Paduan dan pipa.** Pada delapan kode pertama, setiap Rp1 miliar nilai pabean membawa selisih Rp50 juta antara COO yang sah dan yang tidak ada.
- **Baja karbon dari Jepang.** Preferensi biasa tidak berlaku, tetapi ketujuh kodenya ada di daftar skema khusus USDFS yang memberi 0% ([PMK 69/2026](https://jdih.kemenkeu.go.id/api/download/7d4613bc-ba8e-4826-b468-6b3a13644ec8/2026pmkeuangan069.pdf)). Syaratnya berat: perusahaan harus ditetapkan sebagai pengguna, lulus verifikasi industri dengan rencana impor 12 bulan, memisahkan catatan stok, menyimpan dokumen 10 tahun, dan memakai seluruh bahan untuk produksinya sendiri ([PMK 61/2026](https://jdih.kemenkeu.go.id/api/download/fb2d13b4-0f2b-4c87-b5c8-d05cefb8ab37/2026pmkeuangan061.pdf)).
- **Pelat karbon 7208.51 dan 7208.52.** Ada bea antidumping 10,47% (Tiongkok), 12,50% (Singapura), atau 12,33% (Ukraina) yang **ditambahkan** ke bea masuk biasa, selama lima tahun sejak Februari 2025 ([PMK 9/2025](https://jdih.kemenkeu.go.id/dok/pmk-9-tahun-2025)). Contoh: dengan harga sama dan tanpa COO preferensi, pelat dari Tiongkok menjadi sekitar 9% lebih mahal daripada pelat dari negara yang tidak kena antidumping (faktor 1,2547 dibanding 1,15).

Batasannya: tarif dibaca dari teks hasil ekstraksi PDF, jadi tim exim perlu mencocokkan ulang di INSW sebelum dipakai menghitung. Preferensi untuk barang Tiongkok (Form E), Korea, dan RCEP belum saya cek. PPN dan PPh 22 impor belum dihitung.

### 3.2 Aturan impor baja 2026 menuntut data yang cocok antar dokumen

Permendag 18/2026 memperketat pencocokan elektronik. Nomor dan tanggal Persetujuan Impor harus sama antara PIB dan Laporan Surveyor, sistem memeriksa kode HS dan jumlah, dan kelalaian laporan realisasi berujung pemblokiran akses ([Transcon](https://www.transcon-indonesia.com/en/blog/permendag-18-2026-stricter-digitalization-of-steel-import-systems-a-corporate-compliance-guide), [Jakarta Globe](https://jakartaglobe.id/business/indonesia-changes-import-rules-to-ease-cargo-delays-improve-compliance), [Mahia Ekspres](https://mahiaekspres.com/understanding-permendag-and-permenperin-requirements-for-steel-imports-into-indonesia/)). Ketiganya sumber sekunder dan tidak sepakat soal tanggal berlaku (4 Juni atau 4 Juli 2026). Naskah resminya belum saya baca.

### 3.3 Negosiasi otomatis terbukti untuk nilai kecil, bukan untuk mill strategis

Walmart melaporkan penghematan rata-rata sekitar 3%, dan sekitar tiga dari empat supplier lebih suka bernegosiasi dengan bot. Itu untuk kontrak kecil di luar barang dagangan ([Engadget](https://www.engadget.com/walmarts-suppliers-would-rather-negotiate-with-ai-than-a-human-162131831.html), [Fox Business](https://foxbusiness.com/technology/walmart-using-ai-negotiate-cost-purchase-terms-vendors-shorter-timeframe); angka perusahaan, April 2023).

Lelang terbalik lebih berisiko. Penghematan saat lelang ditutup bisa jauh menyusut di akhir transaksi, dan supplier yang merasa dipaksa mencari cara membalas ([MIT Sloan](https://sloanreview.mit.edu/article/ebusiness-potential-pitfalls-of-eauctions), [CIO](https://www.cio.com/article/2442030/consumer-technology/reverse-auctions-cutting-costs.html)). Buktinya sebagian besar dari 2001 sampai 2002.

### 3.4 Beberapa komponen mendekati akhir masa dukungan

| Komponen | Dukungan keamanan berakhir | Posisi sekarang |
|---|---|---|
| PHP 8.2 | [31 Desember 2026](https://www.php.net/supported-versions.php) | Dipakai di lokal dan CI. [Panduan cron](../guides/PRODUCTION-CRON-COMMANDS-20261012.md) menyebut CLI produksi sudah 8.3; versi PHP untuk web belum saya cek |
| Laravel 12 | [24 Februari 2027](https://endoflife.date/laravel) | Laravel 13 memerlukan PHP 8.3 ke atas |
| MySQL 8.0 | [30 April 2026, sudah lewat](https://endoflife.date/mysql) | Hanya dipakai di lokal dan CI |
| MariaDB 11.4 | [29 Mei 2029](https://endoflife.date/mariadb) | Dipakai di produksi, aman |

## 4. Rekomendasi urutan

### Kerjakan dulu: kecil dan langsung terasa

| Ide | Kenapa didahulukan |
|---|---|
| **KOM-01** Email untuk notifikasi yang perlu tindakan | Hampir semua ide lain bergantung pada supplier yang tahu ada tugas menunggu |
| **OPS-01** PHP 8.3 di lokal, CI, dan web | Dukungan keamanan 8.2 berakhir 31 Desember 2026 |
| **LOG-01** Negara asal per baris penawaran | Satu data yang membuka LOG-02 sampai LOG-04 dan HRG-06 |
| **HRG-01** Tenggat penawaran di PR | PR sekarang tidak punya batas waktu menjawab |
| **VDR-01** Perbaiki skor supplier | Supplier tanpa riwayat tampil 100%, lebih tinggi daripada supplier lama yang benar-benar dinilai |
| **QC-01, QC-02** Kode cacat dan nilai klaim | Tanpa keduanya, penyebab cacat dan nilai kerugian tidak bisa dijumlahkan |
| **FIN-03** Kode alasan revisi invoice | Menunjukkan penyebab revisi sebelum membangun solusi yang lebih mahal |
| **FIN-05** Bukti transfer per pembayaran | Datanya sudah ada di portal, tinggal disajikan |
| **KOM-08** Kalender libur | Rabu yang jatuh di hari libur masih diterima sebagai jadwal penyerahan |

### Nilai terbesar: perlu desain dulu

| Ide | Yang harus diputuskan di awal |
|---|---|
| **HRG-06** Biaya sampai gudang di halaman perbandingan | Siapa yang memelihara tabel tarif dan ongkir |
| **LOG-02, LOG-05** Register COO serta PI/LS | Pembagian kerja antara tim exim dan PPJK |
| **FIN-01** Baca isi invoice, bukan nama berkas | Contoh invoice nyata untuk mengukur akurasi |
| **KOM-12** Beberapa akun per supplier | Mengubah arti `supplier_id` di seluruh portal, risiko tertinggi di daftar ini |
| **FIN-19** Sinkron PO/GR dari Infor LN | Jenis instalasi Infor dan akses API-nya |

### Perlu keputusan bisnis lebih dulu

WhatsApp (KOM-03, ada biaya per pesan), skema USDFS untuk baja karbon (LOG-10), potongan bayar cepat (FIN-16), dan batas persetujuan menurut nilai (HRG-25).

## 5. Katalog ide per tema

### 5.1 Komunikasi dan adopsi (KOM)

**Sekarang:** notifikasi hanya masuk ke portal ([SystemNotification.php](../../app/Notifications/SystemNotification.php#L73)). Lupa password diselesaikan manual lewat email atau WhatsApp ([PasswordAssistanceController.php](../../app/Http/Controllers/Auth/PasswordAssistanceController.php#L10)). Satu perusahaan supplier sama dengan satu akun login. Percakapan hanya tersedia untuk PR dan PO Impor.

**Dari riset:** dalam survei HICX, 61% supplier merasa sulit memberi yang terbaik kepada pembeli besar, dan 73% mau berusaha lebih untuk pelanggan yang mudah diajak bekerja ([HICX](https://www.hicx.com/news/over-60-of-suppliers-reveal-they-cant-do-their-best-for-big-brands/), *vendor*).

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| KOM-01 | **Email untuk notifikasi yang perlu tindakan.** Mulai dari 24 jenis yang sudah ditandai, dengan tautan langsung ke dokumennya dan pilihan mematikan per jenis. | Tinggi | S | Server email resmi |
| KOM-02 | **Ringkasan harian atau mingguan.** Satu email berisi semua yang menunggu, supaya kotak masuk tidak banjir. Sudah tercatat di [rencana notifikasi](IMPLEMENTATION-PLAN-NOTIFICATION-PREFERENCES-UX-20261002.md) bagian C. | Sedang | M | KOM-01 |
| KOM-03 | **WhatsApp resmi untuk hal mendesak**, misalnya revisi invoice dan jadwal dokumen fisik. Meta menagih per pesan terkirim dan mewajibkan persetujuan penerima ([Meta](https://developers.facebook.com/docs/whatsapp/pricing)). Perkiraan pihak ketiga sekitar Rp357 per pesan utilitas ([useinvent](https://www.useinvent.com/whatsapp-pricing/indonesia), *vendor*). | Tinggi | M | Akun WhatsApp Business, persetujuan supplier |
| KOM-04 | **Notifikasi di HP lewat web push.** Di iPhone baru jalan bila portal dipasang ke layar utama, iOS 16.4 ke atas ([WebKit](https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/)). Jadi pelengkap email, bukan pengganti. | Rendah | M | HTTPS, izin pengguna |
| KOM-05 | **Jam tenang dan bisukan per dokumen.** Sudah ada di rencana notifikasi yang sama. | Rendah | S | - |
| KOM-06 | **Laporan notifikasi paling berisik untuk admin.** Jenis yang paling sering dimatikan berarti salah sasaran. Sudah ada di rencana notifikasi yang sama. | Rendah | S | - |
| KOM-07 | **Langganan kalender (ICS).** Jadwal penyerahan Rabu, ETA, tenggat klaim, dan tenggat audit muncul di Outlook atau Google Calendar. | Sedang | S | - |
| KOM-08 | **Kalender libur nasional dan jam kerja.** Validasi jadwal hanya memeriksa "hari Rabu" ([DeliveryScheduleValidator.php](../../app/Services/LocalInvoice/DeliveryScheduleValidator.php#L29)), dan pengawas SLA ikut menghitung malam serta akhir pekan. | Sedang | S | Daftar libur tahunan |
| KOM-09 | **Bantuan di dalam halaman.** Penjelasan tiap halaman, arti tiap status, dan tur singkat untuk pengguna baru. | Sedang | S | - |
| KOM-10 | **Halaman "Yang baru".** Supplier tahu apa yang berubah tanpa perlu pelatihan ulang. | Rendah | S | - |
| KOM-11 | **Pengumuman bertarget dengan tanda baca.** Pilih kelompok supplier, lampirkan berkas, dan lihat siapa yang belum membaca. Sekarang pengumuman hanya berisi judul dan teks. | Sedang | S | - |
| KOM-12 | **Beberapa akun per supplier dengan peran berbeda**: penjualan, dokumen kirim, keuangan, pemilik. Sekarang satu akun dipakai bersama, sehingga riwayat tidak menunjukkan siapa yang bertindak. | Tinggi | L | Desain ulang kepemilikan data |
| KOM-13 | **Reset password mandiri.** | Sedang | S | KOM-01 |
| KOM-14 | **Bahasa Jepang dan Mandarin untuk mill.** Mekanisme dua bahasa sudah ada; yang mahal adalah menerjemahkan istilah baja dengan benar. | Sedang | M | Penerjemah istilah baja |
| KOM-15 | **Terjemahan pesan chat.** Pesan asli tetap disimpan sebagai bukti. Sengaja di luar cakupan ruang negosiasi yang sekarang. | Sedang | M | Layanan terjemahan |
| KOM-16 | **Template balasan chat** untuk pertanyaan yang berulang. | Rendah | S | - |
| KOM-17 | **Satu daftar "Perlu tindakan saya" lintas modul**, satu baris per dokumen, urut menurut tenggat. Dasbor sekarang menampilkan jumlah per jenis pekerjaan, dan antreannya berbeda untuk tiap peran. Coupa menyediakan tampilan tugas serupa bagi supplier ([Digital Commerce 360](https://www.digitalcommerce360.com/2025/12/01/coupa-agentic-ai-features-procurement-platform/?noamp=mobile)). | Tinggi | M | - |
| KOM-18 | **Survei singkat dua kali setahun, lengkap dengan tindak lanjutnya.** Survei hanya memperbaiki hubungan bila hasilnya ditindaklanjuti ([Gartner](https://www.gartner.com/en/documents/7073698)). | Sedang | S | - |
| KOM-19 | **Dasbor adopsi per supplier**: terakhir login, waktu membalas, dokumen yang sering telat. | Sedang | S | - |
| KOM-20 | **Onboarding terpandu dan akun latihan** dengan data contoh, supaya supplier baru bisa mencoba tanpa takut salah. | Sedang | M | - |
| KOM-21 | **Tanya-jawab per invoice untuk supplier lokal.** Sekarang komunikasi dengan Finance hanya lewat catatan revisi dan penolakan. | Tinggi | M | - |
| KOM-22 | **Pemberitahuan sebelum pemeliharaan terjadwal.** Admin sudah bisa menjadwalkan pemeliharaan, tetapi pengguna baru tahu saat halamannya terblokir. | Sedang | S | - |

### 5.2 Sourcing dan harga (HRG)

**Sekarang:** PR tidak punya tenggat penawaran, tanggal butuh, atau anggaran ([PurchaseRequisition.php](../../app/Models/PurchaseRequisition.php#L37)). Perbandingan memakai harga per kg yang dikonversi. Bea masuk tidak ikut dihitung, dan pada PR dengan incoterm FOB, ongkir juga tidak. Skor supplier belum tampil di halaman perbandingan.

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| HRG-01 | **Tenggat penawaran di PR**, dengan hitung mundur dan pengingat bagi supplier yang belum menjawab. | Tinggi | S | KOM-01 agar efektif |
| HRG-02 | **Penawaran tersegel sampai tenggat lewat.** Pembukaannya tercatat di audit. | Sedang | S | HRG-01 |
| HRG-03 | **Tanggal butuh per baris PR**, supaya lead time penawaran langsung terlihat cukup atau terlambat. | Sedang | S | - |
| HRG-04 | **Target harga atau anggaran internal per PR**, hanya terlihat Purchasing. | Sedang | S | - |
| HRG-05 | **Alasan "tidak menawar" yang terstruktur**: grade tidak dibuat, kapasitas penuh, dimensi, lead time, harga. Berguna untuk memilih siapa yang diundang berikutnya. | Sedang | S | - |
| HRG-06 | **Biaya sampai gudang di halaman perbandingan**: ongkir, asuransi, bea masuk menurut HS dan negara asal, antidumping, PPN, PPh 22. Lihat 3.1. | Tinggi | L | LOG-01, LOG-03 |
| HRG-07 | **Skor supplier tampil saat membandingkan dan memilih pemenang.** Sekarang hanya ada di profil, audit, dan dasbor. | Sedang | S | VDR-01 |
| HRG-08 | **Indeks surcharge paduan dan perkiraan biaya wajar.** Produsen menerbitkan surcharge bulanan untuk nikel, molibdenum, dan unsur lain ([Carpenter](https://www.carpentertechnology.com/raw-materials-surcharge), [Industeel](https://industeel.arcelormittal.com/wp-content/uploads/2025/12/Alloy-Extra-Tables-February-2026.pdf), [Abrams](https://files.abrams-industries.com/steel/en_eu/legierungsnotiz-01-2026.pdf)). Bahan negosiasi menjadi selisih terhadap indeks. | Tinggi | M | Komposisi per grade, izin memakai data |
| HRG-09 | **Peringatan harga janggal** bila penawaran jauh dari riwayat atau harga referensi. Datanya sudah ada. | Sedang | S | - |
| HRG-10 | **Penyaring pola penawaran mencurigakan**: harga yang bergerak serempak, pemenang bergiliran. Tanda ini bukan bukti dan perlu dicek manusia ([OECD](https://one.oecd.org/document/DAF/COMP/WP3%282022%295/en/pdf)). | Rendah | M | Volume data cukup |
| HRG-11 | **Saran pembagian award.** Sistem mengusulkan kombinasi supplier termurah dengan batas kapasitas, MOQ, dan ketergantungan. | Sedang | M | HRG-06 |
| HRG-12 | **Perencana muatan kontainer.** Berat dan dimensi sudah ada; tunjukkan sisa kapasitas dan item yang bisa ditambahkan. | Sedang | M | - |
| HRG-13 | **Putaran penawaran terakhir (BAFO).** Sengaja di luar cakupan ruang negosiasi sekarang. | Sedang | M | Ruang negosiasi aktif |
| HRG-14 | **Lelang terbalik** khusus barang generik dengan banyak penjual. Lihat bagian 7. | Rendah | L | Kebijakan pengadaan |
| HRG-15 | **Pelacak penghematan**: harga menang dibanding rata-rata penawaran, harga referensi, dan pembelian terakhir. | Tinggi | S | Definisi "hemat" yang disepakati |
| HRG-16 | **Dasbor belanja**: Pareto, ketergantungan per supplier, grade, dan negara. | Tinggi | M | - |
| HRG-17 | **Kontrak payung dengan panggilan kirim.** Harga disepakati sekali, pengiriman dipanggil bertahap. | Tinggi | L | - |
| HRG-18 | **Draft kurs otomatis dari BI dan Kemenkeu, manusia yang menyetujui.** BI menyediakan [layanan kurs](https://www.bi.go.id/biwebservice/wskursbi.asmx); Kemenkeu memberi [API kurs pajak](https://fiskal.kemenkeu.go.id/layanan/layanan-api-nilai-kurs) gratis untuk badan hukum yang mendaftar. Kurs pajak perlu disimpan terpisah karena dipakai menghitung bea masuk dan pajak impor. | Sedang | M | Pendaftaran API |
| HRG-19 | **Paparan kurs**: total komitmen PO per mata uang dan simulasi bila kurs bergerak. | Sedang | S | - |
| HRG-20 | **Saran supplier untuk PR baru** menurut grade, bentuk, dan riwayat menjawab. | Sedang | S | - |
| HRG-21 | **Profil kemampuan supplier**: grade, rentang dimensi, lead time normal, sertifikat. | Sedang | M | - |
| HRG-22 | **Padanan grade antar standar** (JIS, AISI, DIN, GB), supaya lebih banyak mill bisa menawar. | Sedang | M | Persetujuan ahli material |
| HRG-23 | **Berbagi perkiraan kebutuhan ke mill**, dengan konfirmasi kapasitas dari mereka. | Sedang | M | Kesepakatan kerahasiaan |
| HRG-24 | **Papan stok siap kirim.** Supplier memasang stok yang bisa dikirim cepat, Purchasing mengubahnya menjadi PR. | Sedang | M | - |
| HRG-25 | **Batas persetujuan award dan PO menurut nilai.** Persetujuan menurut nilai sekarang hanya tersedia di ruang negosiasi, dan secara bawaan nonaktif. | Tinggi | M | Matriks wewenang |
| HRG-26 | **Pesanan contoh dan status kualifikasi grade per supplier.** Supplier baru lulus uji dulu sebelum menerima volume. | Sedang | M | - |
| HRG-27 | **Tempel dari Excel ke baris PR dan penawaran**, tanpa membuat berkas import. | Sedang | S | - |
| HRG-28 | **Stok titipan supplier di gudang**, dibayar saat dipakai. Praktik umum di industri, tetapi belum saya cari sumbernya. | Sedang | L | Perjanjian, Infor |
| HRG-29 | **Isi penawaran dari harga terakhir supplier sendiri.** Supplier tinggal menyesuaikan angkanya, bukan mengetik ulang. | Sedang | S | - |

### 5.3 Logistik dan kepabeanan (LOG)

**Sekarang:** shipment menyimpan nomor invoice dan tanggal, tanpa nomor BL, kapal, atau kontainer ([Shipment.php](../../app/Models/Shipment.php#L44)). COO hanya satu status dokumen bernama "Form E / COO" ([ShipmentDocument.php](../../app/Models/ShipmentDocument.php#L23)). Negara asal barang tidak disimpan; yang ada hanya negara eksportir, supplier, dan lokasi barang di data PSI. Tarif bea masuk tidak ada di mana pun.

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| LOG-01 | **Negara asal dan nama mill per baris penawaran.** | Tinggi | S | - |
| LOG-02 | **Register COO**: jenis formulir (JIEPA, E, AK, RCEP), nomor, tanggal, negara asal, kode HS. Sistem menandai shipment yang seharusnya dapat tarif 0% tetapi COO-nya belum ada. | Tinggi | M | LOG-01 |
| LOG-03 | **Tabel tarif per kode HS**: umum, preferensi, dan antidumping, dengan tanggal berlaku dan dasar hukumnya. | Tinggi | M | Penanggung jawab dari tim exim |
| LOG-04 | **Tanda bea antidumping otomatis** saat supplier menawarkan pelat karbon dari negara yang terkena. Ada juga antidumping untuk [baja canai panas gulungan](https://jdih.kemenkeu.go.id/dok/pmk-103-tahun-2024) dari tujuh negara, bila jenis itu mulai dibeli. | Sedang | S | LOG-01, LOG-03 |
| LOG-05 | **Register Persetujuan Impor dan Laporan Surveyor**: sisa kuota, masa berlaku dibanding ETA, dan peringatan sebelum PO dibuat. Lihat 3.2. | Tinggi | L | Data dari tim exim |
| LOG-06 | **Pengingat laporan realisasi impor.** | Sedang | S | LOG-05 |
| LOG-07 | **Data BL dan kapal yang terstruktur**: nomor BL, kapal, kontainer, ETD, ETA. | Tinggi | S | - |
| LOG-08 | **Pelacakan kontainer otomatis.** Pilihan: [Terminal49](https://terminal49.com/pricing) (ada paket gratis dengan API), [ShipsGo](https://g2.com/products/shipsgo-container-tracking/pricing) (sistem kredit), atau standar [DCSA](https://dcsa.org/standards/track-and-trace) langsung ke pelayaran. | Sedang | M | LOG-07, langganan |
| LOG-09 | **Pencocokan otomatis invoice, packing list, BL, COO, dan PO**: jumlah, berat, kode HS, nomor. Selisih ditemukan sebelum kapal tiba. | Tinggi | L | LOG-07, AI-02 |
| LOG-10 | **Register USDFS untuk baja karbon Jepang**: kuota, pemakaian, dan stok terpisah. Hanya berguna bila perusahaan menjadi pengguna skema ini. | Tergantung | M | Keputusan bisnis, verifikasi industri |
| LOG-11 | **Nomor heat dan negara peleburan per baris.** Uni Eropa menuju permintaan data serupa ([aturan 2026/1963](https://eur-lex.europa.eu/eli/reg_impl/2026/1963/oj), naskahnya belum bisa saya buka). | Sedang | S | - |
| LOG-12 | **Hitung mundur masa bebas biaya kontainer** supaya tidak kena demurrage. | Sedang | S | LOG-07 |
| LOG-13 | **Paket dokumen untuk PPJK**: satu ZIP per shipment, atau akses terbatas untuk forwarder. | Sedang | M | - |
| LOG-14 | **Perkiraan tiba dari riwayat** per supplier dan rute, bukan hanya tanggal yang diketik. | Sedang | M | LOG-07 |
| LOG-15 | **Jadwal pembayaran impor** (TT, LC, jatuh tempo). Alur Impor sekarang berhenti sebelum pembayaran. | Tinggi | M | Keputusan Finance |
| LOG-16 | **Biaya impor rencana dibanding realisasi** per shipment. | Sedang | M | HRG-06 |
| LOG-17 | **Daftar kewajiban menurut incoterm** (FOB, CFR, CIF) supaya tidak ada pihak yang salah menanggung biaya. | Rendah | S | - |
| LOG-18 | **Jadwal kirim dan surat jalan ber-QR untuk supplier lokal.** Portal baru tahu barang lokal datang setelah GR diimpor. | Sedang | M | Kesiapan gudang memindai |

### 5.4 Penerimaan, mutu, dan klaim (QC)

**Sekarang:** inspeksi mencatat dimensi, berat, status, dan catatan ([QcItem.php](../../app/Models/QcItem.php#L14)). Klaim berisi teks bebas tanpa kode cacat, nilai uang, atau tindakan perbaikan ([MaterialClaim.php](../../app/Models/MaterialClaim.php#L33)). Form klaim sudah terbuka dari hasil inspeksi NG, tetapi isinya diketik manual.

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| QC-01 | **Kode cacat dan penyebab**: dimensi, permukaan, kekerasan, label salah, karat, kurang kirim. Dari sini Pareto cacat bisa dibuat. | Tinggi | S | Daftar kode dari QC |
| QC-02 | **Nilai klaim dan nota kredit**: berapa yang diklaim, disetujui, dan sudah diterima. | Tinggi | S | - |
| QC-03 | **Tindakan perbaikan 8D di dalam klaim**, dengan tenggat per tahap dan pemeriksaan efektivitas. [Graco](https://graco.com/us/en/suppliers/corrective-action-request.html) dan [DeLaval](https://www.delaval.com/globalassets/global/suppliers/8d_info-for-suppliers_2026_07.pdf) memakai pola ini. | Tinggi | M | QC-01 |
| QC-04 | **Isi klaim otomatis dari hasil NG**: ukuran pesanan, ukuran aktual, selisih, dan foto langsung masuk ke draft. | Sedang | S | - |
| QC-05 | **Baca sertifikat mill dan bandingkan dengan spesifikasi grade.** Ada standar data terbuka untuk sertifikat baja ([S1Seven EN 10168](https://s1seven.github.io/SEP/EN10168)). Vendor ekstraksi yang saya temukan tidak menerbitkan angka akurasi, jadi perlu diuji dengan sertifikat sendiri. | Tinggi | L | AI-02, tabel spesifikasi |
| QC-06 | **Hasil uji di luar dimensi**: kekerasan, ultrasonik, komposisi kimia, dengan template per grade. | Sedang | M | - |
| QC-07 | **Label QR per bundel**, dicetak supplier dari portal dan dipindai saat barang datang. | Tinggi | M | Kesediaan supplier |
| QC-08 | **Pindai dengan kamera HP.** Pemindaian yang ada sekarang baru untuk kasir, lewat alat pemindai. | Sedang | S | - |
| QC-09 | **Mode HP untuk QC di gudang**, tetap jalan saat sinyal hilang. | Sedang | L | - |
| QC-10 | **Inspeksi mengikuti riwayat**: diperketat setelah reject, dilonggarkan untuk supplier yang konsisten. Graco memeriksa sedikitnya tiga kiriman berikutnya setelah reject. | Sedang | M | QC-01 |
| QC-11 | **Angka mutu standar**: persen kg ditolak per supplier, grade, dan bulan. | Tinggi | S | - |
| QC-12 | **Biaya mutu buruk**: nilai material, ongkos balik, dan penggantian. | Sedang | M | QC-02 |
| QC-13 | **Lacak dari heat sampai potongan milik pelanggan.** | Sedang | L | LOG-11, data Infor |
| QC-14 | **Temuan audit dan tindak lanjutnya di portal.** Sekarang temuan diisi di berkas Excel hasil export. JAGGAER baru menambahkan audit dengan tindakan korektif ([rilis 26.3](https://www.jaggaer.com/wp-content/uploads/26.3-S2P-General-Enhancements.pdf), *vendor*). | Sedang | M | - |
| QC-15 | **Panduan foto bukti**: foto label, foto cacat dengan penggaris, foto keseluruhan. | Rendah | S | - |
| QC-16 | **Pustaka contoh cacat dan batas terima**, dibagikan ke supplier. | Rendah | S | - |

### 5.5 Invoice, pajak, dan pembayaran (FIN)

**Sekarang:** nomor invoice dan faktur dibaca dari **nama berkas** ([InvoiceFilenameParser.php](../../app/Services/LocalInvoice/InvoiceFilenameParser.php#L17)). Invoice ganda hanya ketahuan bila nomornya persis sama ([InvoiceSubmissionService.php](../../app/Services/LocalInvoice/InvoiceSubmissionService.php#L74)). Alasan revisi berupa teks bebas. Halaman forecast menghitung invoice yang siap dibayar, bukan proyeksi uang keluar ([PaymentForecastService.php](../../app/Services/Payment/PaymentForecastService.php#L22)).

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| FIN-01 | **Baca isi PDF invoice** (nomor, tanggal, DPP, PPN) lalu minta supplier memastikan. Satu penelitian mencatat akurasi sekitar 94% keseluruhan dan 91% untuk baris barang ([arXiv](https://arxiv.org/pdf/2510.15727)), jadi konfirmasi manusia tetap wajib. | Tinggi | M | Contoh invoice nyata |
| FIN-02 | **Cek mandiri sebelum kirim.** Supplier melihat hasil pemeriksaan yang sama dengan Finance, sebelum menekan kirim. | Tinggi | M | FIN-03 |
| FIN-03 | **Kode alasan revisi** supaya penyebab terbanyak terlihat. | Tinggi | S | - |
| FIN-04 | **Unduh bukti potong PPh.** Finance mengunggah sekaligus, sistem mencocokkan ke invoice. Bukti potong kini juga bisa dicek wajib pajak di Coretax ([DDTC](https://news.ddtc.co.id/berita/nasional/1821358/sudah-terintegrasi-wp-bisa-cek-faktur-pajak-dan-bupot-di-coretax)). | Tinggi | M | - |
| FIN-05 | **Bukti transfer per pembayaran** dalam PDF: invoice mana, dipotong apa, ditransfer berapa. | Tinggi | S | - |
| FIN-06 | **Rekap bulanan per supplier**: tagihan, potongan, dibayar, sisa. | Sedang | S | - |
| FIN-07 | **Perkiraan tanggal dibayar** pada tiap invoice, menurut jatuh tempo dan jadwal batch pembayaran. | Tinggi | S | Persetujuan Finance |
| FIN-08 | **Proyeksi uang keluar per minggu** dari invoice, klaim karyawan, dan batch pembayaran. | Tinggi | M | - |
| FIN-09 | **Deteksi invoice ganda yang mirip**: `INV-001` dengan `INV001`, atau nilai sama di tanggal berdekatan. Bahkan di perusahaan terbaik, sekitar 0,8% pengeluaran tahunan adalah pembayaran dobel atau keliru ([APQC lewat CFO.com](https://www.cfo.com/news/metric-of-the-month-detect-and-prevent-duplicate-or-erroneous-payments/)). | Tinggi | S | - |
| FIN-10 | **Validasi faktur dan NPWP lewat penyedia resmi (PJAP).** QR faktur Coretax tidak bisa dipakai mengisi data otomatis karena meminta captcha ([Pajakku](https://pajakku.com/artikel/coretax-kini-bisa-validasi-dan-unduh-dokumen-via-qr-code)). | Sedang | L | Kontrak PJAP |
| FIN-11 | **Draft invoice dari GR.** Supplier memilih barang yang sudah diterima, angkanya terisi, lalu melampirkan faktur. | Sedang | S | - |
| FIN-12 | **Pilih jam penyerahan dokumen**, supaya antrean hari Rabu terbagi. | Sedang | M | KOM-08 |
| FIN-13 | **Kurangi dokumen fisik** dengan tanda tangan elektronik dan e-Meterai (Rp10.000 per keping, [Bisnis](https://kabar24.bisnis.com/read/20260521/243/1975415/apa-itu-e-materai-ini-fungsi-harga-dan-cara-menggunakannya-di-2026)). Biaya API penyedianya tidak saya temukan. | Sedang | L | Persetujuan pajak dan audit |
| FIN-14 | **Cocokkan nama pemilik rekening ke bank.** Contohnya [BRI](https://developers.bri.co.id/en/docs/api-docs-account-name-validation) dan [SNAP lewat Midtrans](https://docs.midtrans.com/reference/external-account-inquiry). Untuk BCA belum terkonfirmasi. | Tinggi | M | Kerja sama bank |
| FIN-15 | **Masa tunggu setelah rekening berubah**, ditambah pemberitahuan ke kontak lama. Di AS, 79% organisasi mengalami percobaan atau kejadian penipuan pembayaran pada 2024 ([AFP](https://www.financialprofessionals.org/about/learn-more/press-releases/Details/survey-79-percent-of-organizations-were-victims-of-attempted-or-actual-payments-fraud-activity-in-2024)). | Tinggi | S | KOM-01 |
| FIN-16 | **Bayar lebih cepat dengan potongan.** Potongan 2% untuk maju 20 hari setara sekitar 37% per tahun ([Corpay](https://www.corpay.com/resources/blog/early-payment-discounts-dynamic-discounting), *vendor*), jadi mahal bagi supplier dan perlu tawaran yang wajar. | Sedang | M | Keputusan Finance |
| FIN-17 | **Pembiayaan rantai pasok lewat bank.** Tersedia di [BRI](https://www.euromoney.com/article/cz5wocteuugo0c8cwwgg4g8so/corporate-banking/indonesias-best-supply-chain-finance-bank-2026-bri/), [BNI](https://bni.co.id/en-us/corporate/solusi-wholesale/supply-chain), [Mandiri](https://www.bankmandiri.co.id/en/mandiri-financial-supply-chain-management), dan [SMBC Indonesia](https://www.smbci.com/en/produk-dan-pelayanan/transaksi-perbankan/supply-chain-financing). | Sedang | L | Perjanjian bank |
| FIN-18 | **Transfer dan rekonsiliasi lewat API bank**, menggantikan berkas transfer. | Sedang | L | Kerja sama bank |
| FIN-19 | **Sinkron PO dan GR dari Infor LN**, menggantikan import Excel. Infor menyediakan data PO dan penerimaan aktual lewat OData ([dokumentasi](https://developer.infor.com/tdapipurpurchaseorder-odata-svc/actualreceipts/get-entity-from-actualreceipts-by-key)). Ketersediaannya di instalasi sendiri belum diketahui. | Tinggi | L | Akses Infor |
| FIN-20 | **Kalender batas akhir dan jadwal bayar** yang bisa dilihat supplier. | Sedang | S | KOM-08 |
| FIN-21 | **Satu invoice untuk beberapa PO, atau untuk sebagian GR.** Sekarang satu invoice terikat ke satu PO dan GR harus utuh. | Sedang | L | Keputusan Finance dan pajak |

### 5.6 Penilaian dan risiko supplier (VDR)

**Sekarang:** supplier tanpa transaksi mendapat skor 100% dengan keterangan "belum ada riwayat", dan semua ukuran berbobot sama tanpa batas waktu ([SupplierScorecardService.php](../../app/Services/VendorMaster/SupplierScorecardService.php#L238)). Dokumen legal tidak punya tanggal kedaluwarsa.

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| VDR-01 | **Perbaiki skor supplier**: tanpa transaksi tampil "belum dinilai", pakai data 12 bulan terakhir, beri bobot, dan tampilkan tren. | Tinggi | S | Bobot yang disepakati |
| VDR-02 | **Masukkan mutu, harga, dan kecepatan membalas** ke dalam skor. | Sedang | M | QC-11 |
| VDR-03 | **Laporan kinerja PDF per supplier** untuk rapat evaluasi. | Sedang | S | VDR-01 |
| VDR-04 | **Masa berlaku dokumen legal dan pengingatnya**, sekaligus pembaruan data supplier setahun sekali. | Tinggi | S | - |
| VDR-05 | **Validasi NPWP dan NIB.** Untuk NPWP ada penyedia seperti [Klikpajak](https://klikpajak.id/cek-validasi-npwp/) (*vendor*). Sumber untuk NIB belum saya temukan. | Sedang | M | Kontrak penyedia |
| VDR-06 | **Penyaringan daftar sanksi dan berita negatif.** [OpenSanctions](https://www.opensanctions.org/licensing/) mensyaratkan lisensi untuk pemakaian komersial. | Sedang | M | Lisensi |
| VDR-07 | **Kelompokkan supplier** (strategis, rutin, sekali beli) dan bedakan perlakuannya. | Sedang | S | - |
| VDR-08 | **Status percobaan, pengawasan, dan blokir**, lengkap dengan alasan dan pengaruhnya ke undangan PR. | Sedang | S | Kebijakan pengadaan |
| VDR-09 | **Keuntungan untuk supplier berkinerja baik**: inspeksi lebih ringan, pembayaran didahulukan, atau dokumen fisik lebih sedikit. | Sedang | M | VDR-01 |
| VDR-10 | **Arsip kontrak, NDA, dan kode etik** dengan persetujuan di portal dan tanggal berakhir. | Sedang | M | - |
| VDR-11 | **Kuesioner keberlanjutan dan emisi per kg.** Relevan bila pelanggan hilir mengekspor ke Eropa. Perluasan CBAM ke 180 produk hilir baja dan aluminium masih berupa usulan ([Parlemen Eropa](https://eprs.europarl.europa.eu/contents/publications/EPRS/2026/07/EPRS_BRI%282026%29789314.html)). | Rendah | M | Permintaan pelanggan |
| VDR-12 | **Tanda rekening, alamat, atau kontak yang sama di dua supplier.** Email, NIB, dan NPWP ganda sudah dicegah saat registrasi. | Sedang | S | - |
| VDR-13 | **Peta barang yang hanya punya satu sumber.** | Sedang | S | - |
| VDR-14 | **Posisi anonim dibanding supplier lain**, misalnya "ketepatan kirim Anda peringkat 3 dari 8". | Sedang | S | VDR-01 |

### 5.7 Bantuan AI (AI)

**Prinsip:** AI menyiapkan, manusia memutuskan. Tidak ada AI yang menyetujui award, rekening, atau pembayaran.

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| AI-01 | **"Tanya portal", mulai dari dokumen panduan saja.** Oracle memulai dengan cara yang sama: menjawab dari dokumen kebijakan, bukan dari data transaksi ([Oracle](https://docs.oracle.com/en/cloud/saas/readiness/scm/25c/proc25c/25C-procurement-wn-f39460.htm)). | Sedang | M | KOM-09 sebagai bahan |
| AI-02 | **Satu layanan ekstraksi dokumen** untuk invoice, sertifikat mill, BL, dan COO, dengan layar pemeriksaan yang sama. | Tinggi | M | Uji akurasi |
| AI-03 | **Ringkasan penawaran dan saran balasan harga** berdasarkan riwayat dan indeks. | Sedang | M | HRG-08 |
| AI-04 | **Draft pengingat dokumen telat** yang dikirim setelah disetujui staf. | Sedang | M | KOM-01 |
| AI-05 | **Tanda risiko telat atau NG** sebelum terjadi. Mulai dari aturan sederhana, baru model bila datanya cukup. | Sedang | M | LOG-07, QC-01 |
| AI-06 | **Ringkasan mingguan untuk manajemen.** Angkanya dari database, kalimatnya dari AI. | Sedang | S | - |
| AI-07 | **Server MCP internal** supaya asisten AI kantor bisa membaca data portal sesuai hak akses. | Rendah | M | - |
| AI-08 | **Saran kode HS dan grade untuk material baru**, melengkapi aturan yang sudah ada. | Sedang | M | - |
| AI-09 | **Negosiasi otomatis untuk pembelian kecil** dengan batas harga dan syarat dari Purchasing. Lihat 3.3. | Sedang | L | Batas wewenang tertulis |

### 5.8 Produktivitas harian (UX)

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| UX-01 | **Cari lintas dokumen (Ctrl+K)**: ketik nomor PO, invoice, atau nama supplier dari halaman mana pun. | Tinggi | M | - |
| UX-02 | **Linimasa per dokumen**: siapa melakukan apa dan kapan. Sebagian modul sudah mencatatnya, tetapi belum seragam. | Sedang | M | - |
| UX-03 | **Tampilan kalender dan papan status** untuk PO dan shipment. | Sedang | M | - |
| UX-04 | **Persetujuan dari HP** dalam satu halaman ringkas. | Sedang | S | - |
| UX-05 | **Delegasi persetujuan saat cuti**, dengan tanggal mulai dan selesai. | Tinggi | M | Kebijakan wewenang |
| UX-06 | **Catatan internal dan sebut rekan (@)** di PO dan invoice. Catatan internal sekarang hanya ada di ruang negosiasi. | Sedang | M | - |
| UX-07 | **Laporan terjadwal**: preset export dikirim sendiri setiap Senin. | Sedang | M | KOM-01 |

### 5.9 Platform dan operasi (OPS)

| Kode | Ide | Dampak | Ukuran | Butuh |
|---|---|---|---|---|
| OPS-01 | **Naikkan PHP ke 8.3 atau lebih baru, lalu Laravel 13.** Lihat 3.4. | Tinggi | M | Uji penuh di dua database |
| OPS-02 | **Pembaruan paket rutin dan pemeriksaan otomatis di CI.** | Tinggi | S | - |
| OPS-03 | **Samakan database lokal dengan produksi (MariaDB 11.4).** MySQL 8.0 sudah lewat masa dukungan. | Sedang | S | - |
| OPS-04 | **Pemantauan error, antrean, dan ketersediaan** dengan peringatan ke tim. | Tinggi | S | KOM-01 |
| OPS-05 | **Uji coba fitur per supplier** sebelum dibuka untuk semua. | Sedang | S | - |
| OPS-06 | **Login passkey.** Keberhasilan masuk 93% dibanding 78% untuk password dan MFA biasa, menurut data 12 perusahaan peserta ([FIDO](https://fidoalliance.org/wp-content/uploads/2026/10/Passkey-Index-October-2026.pdf)). | Sedang | M | Paket masih versi 0.x |
| OPS-07 | **API dan webhook untuk supplier besar** yang punya sistem sendiri. | Sedang | L | Permintaan nyata dari supplier |
| OPS-08 | **Data baca-saja untuk Power BI atau alat serupa.** | Sedang | S | - |
| OPS-09 | **Pindah dari shared hosting**, supaya pekerja antrean bisa berjalan terus dan pemrosesan dokumen lebih leluasa. | Sedang | L | Anggaran server |
| OPS-10 | **Latihan pemulihan backup** secara berkala. | Tinggi | S | - |
| OPS-11 | **Rapikan berkas sisa di root repositori.** Ada beberapa berkas uji dan arsip yang tidak dilacak Git. | Rendah | S | - |

## 6. Ide liar

Setiap ide disertai uji kecil supaya bisa dicoba tanpa membangun sistemnya dulu. Ide liar tanpa tautan adalah gagasan saya sendiri dan belum saya cari pembandingnya.

| Kode | Ide | Uji kecilnya | Yang bisa membuatnya gagal |
|---|---|---|---|
| LIAR-01 | **Menara kendali**: peta kapal, PO, dan risiko dalam satu layar | Satu peta untuk 10 shipment aktif, diisi manual | Data kapal belum terstruktur (LOG-07) |
| LIAR-02 | **Pasar sisa potong**: menjual potongan sisa ke bengkel lokal. Sudah ada contoh serupa ([Online Metals](https://digitalcommerce360.com/2024/05/31/onlinemetals-com-grows-as-a-metals-and-plastics-marketplace), [repurposedMATERIALS](https://www.repurposedmaterialsinc.com/steel-metal/page/2/)) | Satu halaman berisi 20 potongan dan nomor kontak penjualan | Biaya melayani pembeli kecil |
| LIAR-03 | **Belanja bersama perusahaan afiliasi** untuk volume lebih besar | Bandingkan kebutuhan satu grade di dua perusahaan | Aturan persaingan usaha, perlu cek hukum |
| LIAR-04 | **Agen AI kita bernegosiasi dengan agen AI supplier** ([SCMR](https://www.scmr.com/article/the-invisible-handshake-ai-to-ai-procurement-negotiations)) | Simulasi memakai PR lama dan supplier tiruan | Tanggung jawab hukum atas kesepakatan |
| LIAR-05 | **Harga yang bergerak sendiri** mengikuti indeks logam dan kurs | Hitung ulang 12 bulan pembelian satu grade | Mill menolak rumusnya |
| LIAR-06 | **Sensor kelembapan dan guncangan di kontainer** untuk klaim karat | Lima pencatat data di rute yang sering bermasalah | Biaya lebih besar dari nilai klaim |
| LIAR-07 | **Ukur dan cari cacat dari foto HP** | Uji pada foto NG yang sudah ada di portal, ditambah foto barang OK | Foto lama tidak seragam |
| LIAR-08 | **PR membuat dirinya sendiri** dari stok minimum di Infor | Kirim daftar usulan mingguan, bukan PR | Data stok tidak akurat |
| LIAR-09 | **Harga karbon bayangan** di halaman perbandingan | Satu kolom tambahan pada satu PR | Data emisi mill tidak tersedia |
| LIAR-10 | **Telepon AI untuk menagih dokumen kirim** | Mulai dari pesan suara WhatsApp yang disetujui staf | Supplier merasa terganggu |
| LIAR-11 | **Paspor digital per batang**: pelanggan memindai QR dan melihat grade, heat, serta sertifikat. Uni Eropa menyiapkan kewajiban serupa untuk baja ([Komisi Eropa](https://single-market-economy.ec.europa.eu/single-market/digital-product-passport/iron-steel_en), jadwalnya masih indikatif) | Satu pelanggan, satu jenis barang, QR menuju PDF sertifikat | Pelacakan putus saat batang dipotong |
| LIAR-12 | **Simulasi "bagaimana kalau"**: mill X berhenti enam minggu, kurs naik 10% | Hitungan di spreadsheet untuk grade yang hanya punya satu sumber | Asumsi stok dan permintaan |
| LIAR-13 | **RFQ kilat dua jam** untuk kebutuhan mendesak | Tiga supplier, satu item, lewat jalur biasa | Mill beda zona waktu |
| LIAR-14 | **Pasar slot rolling**: mill membuka kapasitas kosong, kita memesan slot | Minta satu mill membagikan jadwal bulan depan | Mill enggan membuka kapasitas |
| LIAR-15 | **Bot status di WhatsApp**: ketik nomor invoice, langsung dijawab | Baca-saja untuk lima supplier lokal | Pembuktian identitas pengirim |
| LIAR-16 | **Kotak masuk dokumen**: supplier meneruskan email, sistem menaruhnya di shipment yang benar | Satu alamat email, dipilah manual selama masa uji | Lampiran salah alamat |
| LIAR-17 | **Cari barang dari foto label** | Uji baca pada 50 foto label | Label kotor atau tulisan tangan |
| LIAR-18 | **Tiga paket setara dalam satu klik**: harga lebih rendah, tempo lebih panjang, atau volume lebih besar | Template pesan di ruang negosiasi | Nilai antar paket sulit disetarakan |
| LIAR-19 | **Saran waktu beli** dari indeks dan kurs | Uji mundur pada riwayat pembelian | Prediksi harga sering salah |
| LIAR-20 | **Peringatan kejadian di rute**: topan, mogok pelabuhan | Pantau berita untuk dua pelabuhan utama | Terlalu banyak alarm palsu |
| LIAR-21 | **Klaim keterlambatan otomatis** dengan asuransi parametrik | Hitung keterlambatan 12 bulan terakhir | Produknya mungkin belum tersedia di sini |
| LIAR-22 | **Portal ini dijual ke distributor lain** | Tawarkan ke dua perusahaan afiliasi | Biaya dukungan dan pemisahan data |

## 7. Yang tidak saya sarankan

- **Lelang terbalik untuk mill strategis.** Risikonya ke hubungan jangka panjang lebih besar daripada potongan sesaat (3.3). Simpan untuk barang generik saja.
- **Blockchain untuk ketertelusuran.** Portal sudah punya catatan audit berantai untuk negosiasi. Masalahnya ada di data masuk, bukan di tempat menyimpannya.
- **AI yang menyetujui sendiri** award, perubahan rekening, atau pembayaran.
- **Mengisi data faktur dari QR Coretax.** Halamannya meminta captcha, jadi tidak dirancang untuk otomatisasi.
- **Pembayaran tanpa invoice supplier.** Faktur pajak tetap harus diterbitkan supplier PKP ([ITR](https://internationaltaxreview.com/article/2a68rfy5bw2ycq10jss4c/indonesia-the-importance-of-tax-invoice)), jadi batasnya di FIN-11.
- **WhatsApp untuk semua notifikasi.** Biayanya per pesan, dan pesan yang terlalu sering akan diabaikan.
- **Aplikasi HP terpisah.** Portal yang bisa dipasang di HP sudah cukup sampai ada bukti sebaliknya.

## 8. Langkah pertama: ukur dulu

Delapan angka ini bisa dihitung dari data yang sudah ada. Ambil dari produksi, karena data lokal bukan cerminan pemakaian nyata.

| Yang diukur | Dari mana | Menentukan |
|---|---|---|
| Supplier yang login dalam 30 dan 90 hari | log audit autentikasi | KOM-01, KOM-03, KOM-12 |
| Waktu dari undangan sampai penawaran | undangan PR dan penawaran | HRG-01, HRG-05 |
| Invoice yang disetujui tanpa pernah direvisi | nomor revisi invoice | FIN-01, FIN-02, FIN-03 |
| Waktu dari dokumen fisik diterima sampai siap bayar | invoice lokal | FIN-02, FIN-12 |
| Waktu dari siap bayar sampai dibayar | invoice dan transfer | FIN-07, FIN-08, FIN-16 |
| Selisih ETA dan tiba sebenarnya | shipment | LOG-07, LOG-08, LOG-14 |
| Persen kg NG per supplier | hasil inspeksi | QC-01, QC-10, VDR-02 |
| Nilai pembelian per kode HS dan negara eksportir | PO dan data PSI (baru ada sejak November 2026) | HRG-06, LOG-02, LOG-04 |

## 9. Pertanyaan yang mengubah urutan

1. Apakah sudah ada server email resmi yang boleh dipakai portal?
2. Apakah tim exim sudah selalu memakai Form JIEPA untuk delapan kode HS yang bisa hemat 5%?
3. Apakah perusahaan sudah, atau berminat, menjadi pengguna USDFS untuk baja karbon Jepang?
4. Siapa yang memegang data Persetujuan Impor dan Laporan Surveyor sekarang, dan dalam bentuk apa?
5. Infor LN dipasang di server sendiri atau cloud, dan apakah API-nya bisa diakses?
6. Bolehkah supplier melihat perkiraan tanggal pembayaran?
7. Adakah pelanggan yang mengekspor ke Eropa dan mulai meminta data asal atau emisi?

## 10. Bahan siap pakai

Versi dan syarat dicek di registry pada 23 Desember 2026. "Cocok" berarti memenuhi PHP 8.2 dan Laravel 12.

| Kebutuhan | Kandidat | Kecocokan | Saran |
|---|---|---|---|
| Email dan ringkasan | Laravel Mail bawaan | Cocok | Pakai |
| WhatsApp | `netflie/laravel-notification-whatsapp` 1.5.0 | Cocok | Pakai, bungkus dengan preferensi pengguna |
| Web push | `laravel-notification-channels/webpush` 13.0.1 | Cocok | Pakai bila KOM-04 dipilih |
| Kalender ICS | `sabre/vobject` 5.0.0 | Cocok | Pakai |
| Baca teks PDF | `smalot/pdfparser` 2.15.0 (LGPL) | Cocok | Coba dulu untuk PDF yang berisi teks |
| Pemindai kamera | `html5-qrcode` 2.3.9 atau `@zxing/browser` 0.2.1 | Cocok | Uji di HP yang dipakai gudang |
| Pencarian | `laravel/scout` 11.11.0 | Cocok | Mulai dari pencarian database biasa |
| Pemantauan | `laravel/pulse` 1.12.0, `spatie/laravel-health` 1.43.0, `spatie/laravel-schedule-monitor` 4.3.5 | Cocok | Pilih satu atau dua |
| Uji coba per supplier | `laravel/pennant` 1.28.0 | Cocok | Pakai |
| Passkey | `laravel/passkeys` 0.3.1 | Cocok, masih 0.x | Tunggu versi stabil |
| Server MCP | `laravel/mcp` 1.4.0 | Cocok | Tunda sampai ada kebutuhan |
| Peta | `leaflet` 1.9.4 atau `maplibre-gl` 6.23.1 | Cocok | Hanya untuk LIAR-01 |
| AI bawaan Laravel | `laravel/ai` 1.7.0 | Perlu PHP 8.3 | Setelah OPS-01 |
| Webhook keluar | `spatie/laravel-webhook-server` 4.0.0 | Perlu PHP 8.4 dan Laravel 13 | Tunda |
| Biaya sampai gudang, register COO, 8D, skor supplier | Tidak ada paket yang pas | - | Bangun sendiri |

## 11. Sumber

**Aturan dan sumber resmi**

1. [PMK 26/PMK.010/2022](https://jdih.kemenkeu.go.id/dok/26-pmk-010-2022/summary): Buku Tarif, bea masuk umum per kode HS.
2. [PMK 62/2025](https://jdih.kemenkeu.go.id/dok/pmk-62-tahun-2025) dan [PMK 50/2026](https://jdih.kemenkeu.go.id/dok/pmk-50-tahun-2026): perubahan Buku Tarif; pos baja di aturan portal ditandai tetap.
3. [PMK 60/2026](https://jdih.kemenkeu.go.id/dok/pmk-60-tahun-2026): tarif preferensi Jepang per kode HS sampai 2031 dan seterusnya.
4. [PMK 61/2026](https://jdih.kemenkeu.go.id/api/download/fb2d13b4-0f2b-4c87-b5c8-d05cefb8ab37/2026pmkeuangan061.pdf): tata cara dan syarat skema USDFS.
5. [PMK 69/2026](https://jdih.kemenkeu.go.id/api/download/7d4613bc-ba8e-4826-b468-6b3a13644ec8/2026pmkeuangan069.pdf): daftar kode HS USDFS terbaru.
6. [PMK 9/2025](https://jdih.kemenkeu.go.id/dok/pmk-9-tahun-2025): antidumping pelat canai panas.
7. [PMK 103/2024](https://jdih.kemenkeu.go.id/dok/pmk-103-tahun-2024) dan [PMK 31/2026](https://jdih.kemenkeu.go.id/dok/pmk-31-tahun-2026/summary): antidumping baja canai panas gulungan dan perubahannya.
8. [Layanan kurs Bank Indonesia](https://www.bi.go.id/biwebservice/wskursbi.asmx): fungsi kurs transaksi dan JISDOR.
9. [Kurs pajak Kemenkeu](https://fiskal.kemenkeu.go.id/informasi-publik/kurs-pajak) dan [API-nya](https://fiskal.kemenkeu.go.id/layanan/layanan-api-nilai-kurs): kurs mingguan dan cara mendaftar.
10. Masa dukungan [PHP](https://www.php.net/supported-versions.php), [Laravel](https://endoflife.date/laravel), [MySQL](https://endoflife.date/mysql), dan [MariaDB](https://endoflife.date/mariadb).
11. [Paspor produk digital baja, Komisi Eropa](https://single-market-economy.ec.europa.eu/single-market/digital-product-passport/iron-steel_en) dan [usulan perluasan CBAM, Parlemen Eropa](https://eprs.europarl.europa.eu/contents/publications/EPRS/2026/07/EPRS_BRI%282026%29789314.html).
12. [Data dan penyaringan persekongkolan tender, OECD 2022](https://one.oecd.org/document/DAF/COMP/WP3%282022%295/en/pdf).
13. [Aturan pelaksana Uni Eropa 2026/1963](https://eur-lex.europa.eu/eli/reg_impl/2026/1963/oj): data negara peleburan baja. Hanya ringkasan pencarian, naskahnya tidak terbuka.

**Aturan lewat sumber sekunder**

14. [Transcon](https://www.transcon-indonesia.com/en/blog/permendag-18-2026-stricter-digitalization-of-steel-import-systems-a-corporate-compliance-guide), [Jakarta Globe](https://jakartaglobe.id/business/indonesia-changes-import-rules-to-ease-cargo-delays-improve-compliance), [Mahia Ekspres](https://mahiaekspres.com/understanding-permendag-and-permenperin-requirements-for-steel-imports-into-indonesia/): Permendag 18/2026.
15. [DDTC tentang Coretax](https://news.ddtc.co.id/berita/nasional/1821358/sudah-terintegrasi-wp-bisa-cek-faktur-pajak-dan-bupot-di-coretax), [Pajakku tentang QR faktur](https://pajakku.com/artikel/coretax-kini-bisa-validasi-dan-unduh-dokumen-via-qr-code), [ITR tentang faktur pajak](https://internationaltaxreview.com/article/2a68rfy5bw2ycq10jss4c/indonesia-the-importance-of-tax-invoice), [Bisnis tentang e-Meterai](https://kabar24.bisnis.com/read/20260521/243/1975415/apa-itu-e-materai-ini-fungsi-harga-dan-cara-menggunakannya-di-2026).

**Riset, survei, dan praktik perusahaan**

16. [HICX](https://www.hicx.com/news/over-60-of-suppliers-reveal-they-cant-do-their-best-for-big-brands/) dan [Gartner](https://www.gartner.com/en/documents/7073698): pengalaman supplier dan tindak lanjut survei.
17. [Engadget](https://www.engadget.com/walmarts-suppliers-would-rather-negotiate-with-ai-than-a-human-162131831.html), [Fox Business](https://foxbusiness.com/technology/walmart-using-ai-negotiate-cost-purchase-terms-vendors-shorter-timeframe), [SCMR](https://www.scmr.com/article/the-invisible-handshake-ai-to-ai-procurement-negotiations): negosiasi dengan AI.
18. [MIT Sloan](https://sloanreview.mit.edu/article/ebusiness-potential-pitfalls-of-eauctions) dan [CIO](https://www.cio.com/article/2442030/consumer-technology/reverse-auctions-cutting-costs.html): risiko lelang terbalik.
19. [arXiv 2510.15727](https://arxiv.org/pdf/2510.15727): akurasi ekstraksi invoice.
20. [APQC lewat CFO.com](https://www.cfo.com/news/metric-of-the-month-detect-and-prevent-duplicate-or-erroneous-payments/) dan [AFP](https://www.financialprofessionals.org/about/learn-more/press-releases/Details/survey-79-percent-of-organizations-were-victims-of-attempted-or-actual-payments-fraud-activity-in-2024): salah bayar dan penipuan pembayaran.
21. [Graco](https://graco.com/us/en/suppliers/corrective-action-request.html) dan [DeLaval](https://www.delaval.com/globalassets/global/suppliers/8d_info-for-suppliers_2026_07.pdf): cara perusahaan meminta 8D dari supplier.
22. [FIDO Passkey Index](https://fidoalliance.org/wp-content/uploads/2026/10/Passkey-Index-October-2026.pdf): keberhasilan login passkey.
23. [Carpenter](https://www.carpentertechnology.com/raw-materials-surcharge), [Industeel](https://industeel.arcelormittal.com/wp-content/uploads/2025/12/Alloy-Extra-Tables-February-2026.pdf), [Abrams](https://files.abrams-industries.com/steel/en_eu/legierungsnotiz-01-2026.pdf): contoh surcharge paduan bulanan.
24. [S1Seven EN 10168](https://s1seven.github.io/SEP/EN10168): format data sertifikat baja.

**Dokumentasi dan halaman vendor**

25. [Meta](https://developers.facebook.com/docs/whatsapp/pricing), [useinvent](https://www.useinvent.com/whatsapp-pricing/indonesia), [WebKit](https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/): biaya WhatsApp dan batas web push.
26. [Oracle](https://docs.oracle.com/en/cloud/saas/readiness/scm/25c/proc25c/25C-procurement-wn-f39460.htm), [JAGGAER 26.3](https://www.jaggaer.com/wp-content/uploads/26.3-S2P-General-Enhancements.pdf), [Coupa lewat Digital Commerce 360](https://www.digitalcommerce360.com/2025/12/01/coupa-agentic-ai-features-procurement-platform/?noamp=mobile): fitur supplier di produk besar.
27. [Infor LN](https://developer.infor.com/tdapipurpurchaseorder-odata-svc/actualreceipts/get-entity-from-actualreceipts-by-key), [BRI](https://developers.bri.co.id/en/docs/api-docs-account-name-validation), [Midtrans](https://docs.midtrans.com/reference/external-account-inquiry), [Klikpajak](https://klikpajak.id/cek-validasi-npwp/), [OpenSanctions](https://www.opensanctions.org/licensing/): layanan yang bisa disambungkan.
28. [DCSA](https://dcsa.org/standards/track-and-trace), [Terminal49](https://terminal49.com/pricing), [ShipsGo](https://g2.com/products/shipsgo-container-tracking/pricing): pelacakan kontainer.
29. [Corpay](https://www.corpay.com/resources/blog/early-payment-discounts-dynamic-discounting), [BRI](https://www.euromoney.com/article/cz5wocteuugo0c8cwwgg4g8so/corporate-banking/indonesias-best-supply-chain-finance-bank-2026-bri/), [BNI](https://bni.co.id/en-us/corporate/solusi-wholesale/supply-chain), [Mandiri](https://www.bankmandiri.co.id/en/mandiri-financial-supply-chain-management), [SMBC Indonesia](https://www.smbci.com/en/produk-dan-pelayanan/transaksi-perbankan/supply-chain-financing): bayar cepat dan pembiayaan rantai pasok.
30. [Online Metals](https://digitalcommerce360.com/2024/05/31/onlinemetals-com-grows-as-a-metals-and-plastics-marketplace) dan [repurposedMATERIALS](https://www.repurposedmaterialsinc.com/steel-metal/page/2/): pasar logam dan barang sisa.

## 12. Metode dan batasan

- **Pertanyaan riset:** apa yang membuat supplier memakai portal; fitur apa yang ditawarkan produk besar; apa yang berubah di aturan impor baja, pajak, dan pembayaran Indonesia; apa yang terbukti dari AI di pengadaan; dan apa yang belum ada di portal ini.
- **Cara kerja:** 45 pencarian web, pembacaan halaman penting, dan ekstraksi teks dari naskah PDF resmi. Ide yang menyangkut fitur portal dicocokkan dengan kode supaya yang sudah ada tidak diusulkan lagi.
- **Tidak semua sumber dibaca penuh.** Naskah aturan bea masuk dibaca langsung. Banyak halaman lain hanya dibaca lewat ringkasan hasil pencarian, jadi periksa halamannya sebelum mengutip angkanya ke pihak lain.
- **Alat yang tidak tersedia:** Firecrawl dan Exa, sehingga riset memakai pencarian web biasa. Beberapa halaman tidak bisa dibuka, antara lain panduan OECD 2025, aturan Uni Eropa 2026/1963, dan sebagian dokumentasi Infor.
- **Tarif bea masuk** dibaca dari ekstraksi teks. Jumlah baris dan nomor urut sudah saya cocokkan, dan tiga pos sama dengan situs pihak ketiga, tetapi konfirmasi di INSW tetap perlu.
- **Kode HS** diambil dari berkas awal di repositori. Isi database produksi bisa berbeda.
- **Tidak dilakukan:** wawancara pengguna, pengukuran di produksi, dan perhitungan biaya proyek. Kolom Dampak dan Ukuran adalah penilaian, bukan hasil ukur.

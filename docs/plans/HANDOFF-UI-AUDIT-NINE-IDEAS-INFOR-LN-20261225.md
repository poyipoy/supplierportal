# Serah terima: audit UI/UX sembilan fitur baru terhadap gaya Infor LN

Tanggal: 25 Desember 2026. Penerima: agent auditor UI/UX yang belum mengenal pekerjaan ini.

- **Bagian 1 sampai 4** adalah konteks: apa yang dibangun, di mana letaknya, dan apa yang tidak boleh berubah.
- **Bagian 5** adalah prompt siap tempel.

Rencana asal dan keputusan bisnis K1 sampai K12: [IMPLEMENTATION-PLAN-NINE-IDEAS-20261223.md](IMPLEMENTATION-PLAN-NINE-IDEAS-20261223.md).

## 1. Status

- Semua fitur ada di working tree branch `security/quick-wins-1-10`, di atas commit `cc111c64`, dan **belum di-commit**.
- Working tree yang sama memuat perubahan lain yang bukan bagian fitur ini: scorecard supplier, dokumen legal, short-close PO, migrasi Alpine CSP, dan perbaikan keamanan. Jangan mengaudit atau mengubahnya.
- Pada suite penuh 24 Desember 2026 tidak ditemukan kegagalan yang tersisa dari T1 sampai T9. Suite itu masih punya kegagalan dari sebelum T1 dan dari perubahan lain tersebut.
- Pemeriksaan browser baru sebagian. Yang belum diperiksa ada di bagian 4.

## 2. Fitur dan permukaan UI

Path view relatif terhadap `resources/views/`. Fitur Impor memakai UI English-first dan fitur Lokal Indonesian-first, tetapi setiap teks ada di `lang/en` dan `lang/id`.

### T1. Kalender hari libur (KOM-08)

Admin dan Finance mengelola hari libur. Jadwal penyerahan dokumen pada Rabu yang libur ditolak, dan pesannya menyebut Rabu berikutnya yang buka.

| Permukaan | Route | Berkas |
|---|---|---|
| Daftar hari libur dan dialognya | `admin.business-holidays.index`, `finance.business-holidays.index` | `business-holidays/index.blade.php` |
| Pemilih tanggal dengan hari tutup | form invoice lokal | `components/ui/date-picker.blade.php`, `resources/js/calendar.js`, `local-invoices/form.blade.php` |

Pola saat ini: `x-ui.grid-page-title`, `x-ui.ag-grid` dengan command bar, dialog `.ui-infor-dialog`.

### T2. Tenggat penawaran (HRG-01)

PR wajib punya tenggat saat di-submit. Tenggat hanya bisa diperpanjang, dengan alasan. Penawaran pertama setelah tenggat ditolak.

| Permukaan | Route | Berkas |
|---|---|---|
| Field tanggal dan jam di form PR | `purchasing.requisitions.create`, `.edit` | `purchasing/pr/_quotation_deadline_fields.blade.php`, `_logistics_fields.blade.php`, `components/ui/time-picker.blade.php` |
| Tenggat, dialog perpanjangan, riwayat | `purchasing.requisitions.show` | `purchasing/pr/_deadline_dialog.blade.php`, `_deadline_history.blade.php`, `show.blade.php` |
| Tenggat dan sisa waktu bagi supplier | `supplier.requests.show`, `supplier.dashboard`, form penawaran | `components/procurement/quotation-deadline.blade.php`, `supplier/requests/show.blade.php`, `supplier/quotations/create.blade.php`, `supplier/dashboard.blade.php`, `resources/js/quotation-deadline.js` |

### T3. Penawaran tersegel (HRG-02), nonaktif

Purchasing memilih segel per PR sebelum submit. Sampai dibuka setelah tenggat, pengguna internal, termasuk Admin, hanya melihat siapa yang sudah menjawab.

| Permukaan | Berkas |
|---|---|
| Pilihan segel di form PR | `purchasing/pr/_sealed_field.blade.php` |
| Dialog buka penawaran | `purchasing/pr/_open_offers_dialog.blade.php` |
| Halaman penawaran saat tersegel | `purchasing/quotations/sealed.blade.php` |
| Perbandingan harga saat tersegel | `purchasing/comparison/_sealed_state.blade.php`, `_historical_pr_sealed.blade.php` |
| Ruang negosiasi saat tersegel | `conversations/workspace.blade.php` |

### T4. Draft klaim dari hasil NG (QC-04)

Isi klaim material disusun dari baris inspeksi NG, lengkap dengan perbandingan ukuran pesanan dan hasil ukur.

Berkas: `claims/_ng-comparison.blade.php`, `purchasing/claims/create.blade.php`, `purchasing/claims/show.blade.php`, `supplier/claims/show.blade.php`, `components/ui/textarea.blade.php`, `resources/js/record-workspace.js`.

### T5. Bukti pembayaran PDF (FIN-05)

Tombol unduh PDF di halaman invoice yang sudah punya catatan pembayaran.

- Route: `local-supplier.invoices.payment-advice.print`, `finance.invoices.payment-advice.print`.
- Halaman: `local-invoices/detail.blade.php`, `finance/invoices/show.blade.php`, `purchasing/local-vendors/invoice-show.blade.php`.
- PDF: `pdf/payment-advice.blade.php`. Ini formulir cetak bersama yang monokrom dan selalu berbahasa Inggris. Audit konsistensinya terhadap formulir PDF lain, bukan terhadap layar Infor LN.

### T6. Baca isi PDF invoice (FIN-01), nonaktif

Browser membaca PDF lalu menyarankan nilai. Pengguna menekan tombol pakai; tidak ada field yang terisi sendiri.

Berkas: `local-invoices/form.blade.php`, `local-invoices/partials/pdf-reading.blade.php`, `pdf-suggestion.blade.php`, `pdf-file-status.blade.php`, `resources/js/invoice-pdf-suggestions.js`.

### T7. Linimasa dokumen (UX-02)

Riwayat dokumen dalam satu urutan waktu, sudah disaring sesuai penonton di server.

| Permukaan | Berkas |
|---|---|
| Komponen | `components/ui/timeline.blade.php` |
| Smart Panel (`context-panel.timeline`) | `components/ui/smart-panel.blade.php`, `resources/js/smart-panel.js`, `resources/js/smart-panel-timeline.js` |
| Halaman detail Purchasing | `purchasing/pr/show`, `purchasing/po/show`, `purchasing/shipments/show`, `purchasing/claims/show`, `purchasing/local-vendors/invoice-show` |
| Halaman detail Supplier | `supplier/po/show`, `supplier/shipments/show`, `supplier/claims/show` |
| Invoice lokal | `local-invoices/detail`, `finance/invoices/show` |

### T8. Jadwal kedatangan (UX-03)

Halaman yang hanya dibaca: papan PO, papan shipment, dan kalender bulanan.

- Route: `purchasing.arrival-schedule.index`, `supplier.arrival-schedule.index`.
- View: folder `arrival-schedule/`.
- CSS: `resources/css/arrival-schedule.css`, `resources/css/flush/arrival-schedule.css`.

Pola saat ini: `x-ui.grid-page-title`, `x-ui.server-tab-nav`, `x-ui.filter-bar`. Isi papan berupa kolom berisi kartu, bukan grid. Dari pembacaan kode, fitur inilah yang paling mungkin menyimpang dari pola Infor LN di portal, jadi periksa paling awal.

### T9. Pencarian dokumen (UX-01)

Dialog dari tombol navbar atau Ctrl/Cmd+K. Hasilnya hanya dokumen yang boleh dibuka pengguna itu.

Berkas: `components/ui/global-search.blade.php`, `partials/navbar.blade.php`, `resources/js/global-search-trigger.js`, `resources/js/global-search.js`, `resources/css/global-search.css`. Endpoint: `global-search.index`.

## 3. Yang tidak boleh berubah demi tampilan

- **Kerahasiaan penawaran tersegel.** Sebelum dibuka, jangan menampilkan harga, mata uang, jumlah, atau rincian penawaran.
- **Kerahasiaan terhadap supplier.** Supplier hanya melihat peran petugas ADASI di linimasa, bukan nama. Supplier tidak boleh melihat alasan internal, kejadian supplier lain, atau status `bidding`.
- **Saran PDF tidak pernah mengisi field sendiri.**
- **Tenggat hanya bisa diperpanjang**, dan alasannya wajib.
- **Waktu.** Tenggat dan timestamp harus tetap menyebut zona waktunya, lewat `$regionalFormatter` atau `BusinessTime`.
- **Kontrak teknis.** Pertahankan nama route, nama field, atribut `data-*` yang dipakai JS dan tes, bentuk payload, throttle, dan otorisasi.
- **Aksesibilitas WCAG 2.2 AA.** Bila gaya Infor LN bertabrakan dengan aksesibilitas, aksesibilitas menang. Catat tabrakannya.
- **CSP.** `'unsafe-eval'` dan handler inline tidak diizinkan. Alpine memakai build CSP.

## 4. Belum diperiksa di browser

- T2, T4, dan T8 sisi supplier: sebagian tampilan ponsel, mode gelap, dan zoom 200%.
- T6: form revisi invoice.
- T7: linimasa shipment. Halaman PR dan invoice lokal baru dipastikan terbuka (HTTP 200), belum dilihat.
- T9: sebagai Finance, GA, QC, dan Admin; Cmd+K di Mac.
- Semua fitur: pembaca layar.

Flag yang diperlukan di lingkungan uji:

| Kebutuhan | Flag |
|---|---|
| T1, penolakan Rabu libur | `BUSINESS_CALENDAR_DELIVERY_ENABLED=true` (default config aktif, tetapi `.env.example` menuliskan `false`) |
| T3 | `PROCUREMENT_SEALED_BIDDING_ENABLED=true` |
| T6 | `INVOICE_PDF_READING_ENABLED=true` |
| Permukaan Infor LN | `UI_FLUSH_LAYOUT_ENABLED=true` |

Fitur ini juga memerlukan migrasi `2026_12_23_000001` sampai `000003` dan `2026_12_24_000001`, serta `menu:sync` agar menu baru muncul. Keduanya mengubah database, jadi minta pengguna menjalankannya.

## 5. Prompt untuk agent auditor

Salin seluruh blok berikut.

```text
Kamu auditor UI/UX untuk ADASI Portal Supplier (Laravel 12, Blade, Tailwind 4 berprefix tw:, komponen x-ui.*, AG Grid, Alpine CSP). Audit sembilan fitur baru dan nilai apakah tampilan serta cara kerjanya mengikuti gaya Infor LN yang sudah menjadi standar portal ini.

TAHAP INI HANYA AUDIT. Jangan mengubah kode. Hasilnya laporan temuan bernomor. Setelah laporan jadi, berhenti dan tunggu saya memilih nomor yang diperbaiki.

BACA DULU, berurutan:
1. docs/plans/HANDOFF-UI-AUDIT-NINE-IDEAS-INFOR-LN-20261225.md (daftar fitur, berkas, batasan)
2. AGENTS.md, terutama "Panduan UI" dan "UI Language Policy"
3. DESIGN.md, terutama bagian 6 (pola halaman), 9 (aksesibilitas), 10 (responsif), 11 (do/don't), 14 (drift yang diketahui)
4. Semua gambar di folder "INFOR REFERENCE". Buka gambarnya, jangan menebak dari nama berkas.

SUMBER KEBENARAN
"Gaya Infor LN" berarti yang terlihat di INFOR REFERENCE dan yang sudah ditetapkan AGENTS.md serta DESIGN.md. Jangan memakai ingatanmu tentang Infor sebagai bukti. Bila gambar berbeda dari kedua dokumen itu, ikuti dokumennya dan catat perbedaannya. Bila tidak ada rujukan untuk suatu pola, tulis "tidak ada rujukan" dan bandingkan dengan halaman portal sejenis:
- Daftar: halaman grid Purchase Order Purchasing
- Detail: halaman yang memakai x-ui.record-workspace
- Form: Create/Edit PR
- Dialog: Advanced Export dan zoom lookup
- Dashboard: Invoice Register 360 dan dashboard QC

URUTAN FITUR
T8 Jadwal kedatangan, T9 Pencarian, T7 Linimasa, T1 Hari libur, T2 Tenggat, T4 Draft klaim, T3 Penawaran tersegel, T6 Baca PDF, T5 Bukti pembayaran.
Untuk T8, jawab secara khusus: apakah papan kartu masih layak, atau sebaiknya menjadi grid dengan kolom status? Bandingkan untung ruginya bagi operator yang memindai puluhan PO, lalu beri satu rekomendasi.

YANG DIPERIKSA PER FITUR
1. Kerangka: judul sesi, command bar, tab, panel, status bar, kerapatan, dan jarak sama dengan halaman pembanding.
2. Komponen: memakai x-ui.* yang ada, bukan markup buatan sendiri dengan fungsi sama. Tidak ada kartu bersarang, badge tanpa makna, garis warna dekoratif di sisi kiri, atau alert card di atas grid.
3. Cara kerja: letak dan nama perintah, dialog, urutan tab, pintasan, dan aksi baris mengikuti pola portal.
4. State: kosong, memuat, gagal, ditolak, dan data banyak. Pesan menyebut sebab dan langkah berikutnya.
5. Aksesibilitas WCAG 2.2 AA: keyboard, fokus terlihat, nama kontrol, kontras, target minimal 24px, makna tidak hanya lewat warna.
6. Responsif: 1366x768, 768px, 390px, dan zoom 200%. Terang dan gelap.
7. Teks: Inggris dan Indonesia, istilah konsisten, tidak terpotong, zona waktu tertulis.
8. Console browser tanpa error.

PEMERIKSAAN BROWSER
Lihat halaman di browser untuk setiap peran terkait dan simpan screenshot. Akun dan cara menjalankan ada di .claude/skills/verify/SKILL.md. Pakai data uji, bukan data asli. Jangan menjalankan migrate, menu:sync, seed, atau perintah lain yang mengubah database, dan jangan membuka atau mengubah .env; minta saya bila itu diperlukan. Bila sebuah halaman tidak bisa dibuka, tandai "belum dilihat di browser" dan audit dari kode. Jangan mengaku sudah memeriksa yang belum dilihat.

BATASAN
- Patuhi bagian 3 dokumen serah terima. Usulan yang melanggarnya tidak sah, sebagus apa pun tampilannya.
- Working tree berisi pekerjaan lain yang belum di-commit. Jangan menyentuhnya, dan jangan memakai git stash, reset, checkout, restore, clean, commit, atau push.
- Jangan mengusulkan package baru atau mendesain ulang komponen bersama hanya untuk satu halaman.
- Drift di DESIGN.md bagian 14 sudah diketahui; jangan dilaporkan sebagai temuan baru.

FORMAT LAPORAN
Simpan ke UI-REDESIGN-RESULT/nine-ideas-infor-ln-20261225/AUDIT.md, screenshot di folder yang sama. Isinya:
1. Ringkasan paling banyak 10 baris: fitur mana yang sudah sesuai, mana yang paling jauh, dan rekomendasi T8.
2. Tabel per fitur: Sesuai / Sebagian / Tidak sesuai, dan apakah dilihat di browser.
3. Temuan bernomor, urut dari yang paling berdampak. Setiap temuan memuat:
   - fitur, peran, dan halaman
   - berkas:baris
   - yang terlihat sekarang
   - yang seharusnya, dengan rujukan (nama gambar INFOR REFERENCE, bagian DESIGN.md, atau halaman pembanding)
   - dampak bagi pengguna
   - usulan perbaikan terkecil dan tes yang perlu disesuaikan
   - tingkat: Tinggi (menghambat kerja atau gagal WCAG), Sedang (tidak konsisten dengan pola portal), Rendah (kerapian)
   - bukti: dilihat di browser, atau hanya dari kode
4. Tabrakan antara gaya Infor LN dan aksesibilitas atau aturan bisnis, serta pilihan yang kamu ambil.
5. Yang tidak sempat atau tidak bisa diperiksa.

Jangan menambah temuan hanya agar laporan terlihat panjang. Bila sebuah fitur sudah sesuai, katakan begitu. Balas dalam Bahasa Indonesia yang ringkas, lalu tanyakan nomor temuan mana yang disetujui untuk diperbaiki.
```

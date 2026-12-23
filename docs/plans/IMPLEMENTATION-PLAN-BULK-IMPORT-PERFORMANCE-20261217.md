# Rencana Optimasi Performa: Bulk Import PO & GR Lokal

**Tanggal:** 2026-12-17 · **Status:** Fase 1, 2, 3 dan sisa Tahap 4 sudah ditulis dan diuji di lokal (§7, §8); belum di-deploy dan migrasinya belum diterapkan ke database aplikasi · **Pembaca:** developer dan operator portal

**Dokumen terkait:** [panduan import](../guides/LOCAL-PROCUREMENT-IMPORTS.md) · [panduan worker cPanel](../guides/CPANEL-PERFORMANCE-RUNTIME.md) · [hasil import besar, Oktober](../results/LOCAL-PROCUREMENT-LARGE-IMPORT-RESULT-20261008.md), yang mencatat kapasitas shared string sebagai belum terbukti. Dokumen ini mengukurnya.

Label bukti:

- **[Terukur]**: hasil eksekusi di laptop pengembangan (i5-11400H, Windows, PHP 8.2.30, `memory_limit` 512M, MySQL 8.0.30, buffer pool 256 MB), dengan skema uji terpisah dan data GR sintetis.
- **[Kode]**: dibaca langsung dari repositori.
- **[Rancangan]**: usulan yang belum dibangun atau diukur.
- **[Belum diverifikasi]**: harus dicek di staging atau produksi (MariaDB 11.4, cPanel).

Angka detik berlaku untuk laptop itu, bukan untuk server produksi. Yang dapat dibawa ke server lain adalah perbandingannya.

---

## 0. Ringkasan

**Pembakar CPU terbesar adalah pembacaan file XLSX, bukan database dan bukan ORM.** Sebagian pekerjaan itu berjalan di dalam request web saat upload. Pipeline yang ada sudah memakai antrean, staging, lookup per batch, insert massal, laporan error CSV, dan transaksi per file. Karena itu yang diperlukan adalah perbaikan terarah, bukan arsitektur baru.

| 70.000 baris XLSX, 1 baris per GR [Terukur] | Sekarang | Setelah Fase 1 | Setelah Fase 2 |
|---|---:|---:|---:|
| CPU PHP di request upload | 19,0 s | 6,0 s | **0,13 s** |
| CPU PHP di worker preview | 148–194 s | 26 s | **10,9 s** ¹ |
| Durasi preview (batas 300 s) | 156–213 s | 33 s | 17,5 s ¹ |
| Durasi commit, yaitu lama kunci ditahan (batas 60 s) | 19–36 s | 20 s | **6–7 s** ² |
| Puncak memori PHP | ≤ 102 MB | ≤ 102 MB | ≤ 64 MB |

¹ Belum termasuk satu inspeksi keamanan XLSX yang pindah ke worker. Bila tetap menjadi langkah terpisah, biayanya sekitar 6 s CPU. Lihat §2.2.
² Tiga dari empat run. Satu run memerlukan 14 s, dengan CPU database yang sama.

Hasil semua varian identik: 70.000 GR dan 70.000 baris audit dibandingkan field demi field pada sembilan run (baseline dan prototipe). [Terukur]

### Koreksi terhadap asumsi umum

| Dugaan umum | Keadaan di portal ini |
|---|---|
| OOM karena seluruh file dimuat ke memori | Tidak terjadi. Pembacaan sudah streaming dengan puncak 42–102 MB |
| N+1 pada Vendor, SKU, gudang, pajak, UoM | Tidak ada. Supplier, PO, dan GR dicari dengan `whereIn` per 500 baris. Importer tidak memproses SKU, gudang, atau pajak |
| `INSERT` satu per satu dan trigger | Tidak ada. Insert 500 baris sekaligus, tanpa trigger |
| Import memblokir server karena sinkron | Sebagian. Validasi sudah di antrean, tetapi inspeksi XLSX masih di request web |
| `open_qty`, toleransi over-receipt, konversi UoM, stok gudang | Belum ada dalam sistem, dan importer PO tidak membaca kuantitas pesanan (§3.1) |

---

## TAHAP 1. Diagnosis akar masalah

### 1.1 File parsing dan deserialisasi: penyebab utama

Perbandingan metode untuk XLSX 20.000 baris [Terukur]:

| Metode | CPU | Memori | Catatan |
|---|---:|---:|---|
| DOM penuh (PhpSpreadsheet `load`) | 6,5 s (durasi 33,9 s) | +208 MB | Semua sel menjadi objek |
| Streaming OpenSpout (dipakai sekarang) | 5,6 s | stabil | Tetap membentuk semua 21 kolom |
| `XMLReader` yang hanya mengambil kolom terpakai | **0,81 s** | stabil | Data identik, termasuk pada dua file Infor asli |
| CSV, seluruh preview | 1,8 s | stabil | Tanpa ZIP dan XML |

PHP memakai reference counting, jadi "GC thrashing" seperti di Java atau Node bukan gejala utamanya. Padanannya di PHP adalah jutaan alokasi objek sel yang langsung dibuang. Memori tetap rendah, tetapi CPU habis.

Ada tiga cacat konkret:

1. **Inspeksi XLSX mendalam berjalan empat kali untuk satu file.** Setiap inspeksi mengekstrak semua bagian XML ke disk lalu membacanya simpul demi simpul, sekitar 6 s CPU per 70.000 baris. Tiga di antaranya berjalan di request web: `inspectFile()` dan `storeUpload()` di `LocalProcurementImportService::start()`, lalu `rows()` di `LocalProcurementStreamingReader` untuk fast path. Yang keempat di worker. Pemeriksaan metadata ZIP saja hanya perlu sekitar 3 ms. [Terukur]
2. **Tebing shared string.** OpenSpout memperkirakan 12 KB per teks unik. Bila jumlah teks unik × 12 KB melebihi `memory_limit`, ia pindah ke cache berbasis file dan menjadi sekitar 8× lebih lambat. Untuk file yang sama: **150 s dibanding 19 s**, padahal cache memori hanya memuncak di 38 MB. [Terukur]

   | `memory_limit` | Batas teks unik sebelum melambat | CPU pada 20.000 baris dan 15.937 teks unik |
   |---|---:|---:|
   | 512M | ± 43.700 | 5,5 s |
   | 128M | ± 10.900 | 18,8 s |
   | `-1` | 10.000-an | 25,5 s |

   Nilai `-1` justru yang terburuk. Opsi worker `--memory=384` tidak mengubah `memory_limit`. Nilai CLI produksi **[Belum diverifikasi]**.
3. **Probe fast path terbuang.** `start()` membaca hingga 2.001 baris untuk menentukan jalur cepat, lalu membuang hasilnya bila file lebih besar. Pekerjaan ini dilakukan sambil menahan kunci baris `users` operator.

Batas lain: CSV 70.000 baris berukuran sekitar 13 MB pada data uji, sedangkan batas upload 10 MiB. Format termurah justru ditolak pada skala besar. [Terukur]

Benchmark yang ada (`tests/Support/local-procurement-import-benchmark.php`) memakai inline string, sehingga tidak pernah menyentuh tebing shared string. Itu sebabnya masalah ini tidak terlihat sebelumnya. [Kode]

### 1.2 Aplikasi dan ORM

- Hidrasi Eloquent bukan pusat beban pada preview, karena staging memakai query builder. Pada commit, CPU PHP 8–9 s untuk 70.000 GR habis untuk membaca JSON staging, menyusun baris, memilih ulang ID, dan membentuk audit. Commit berbasis himpunan menurunkannya ke 0,06 s. [Terukur]
- **Deduplikasi error bersifat kuadratik.** `LocalGrImportService::validate()` memindai semua error yang sudah terkumpul untuk setiap error baru. Untuk 500 baris: 4,7 ms bila valid, **162,5 ms** bila semuanya salah. File yang salah menghabiskan CPU jauh lebih besar daripada file yang benar. Perbaikannya menurunkan 20.000 baris salah dari 6,9 s menjadi 2,6 s dengan daftar error yang sama. [Terukur]
- PHP tidak memiliki event loop. Padanan "API terblokir" adalah satu proses PHP web yang tersita 6–22 s per upload XLSX. Di hosting dengan jumlah proses terbatas, beberapa upload bersamaan dapat menghabiskan slot untuk pengguna lain.

### 1.3 Validasi dan lookup master

- Validasi penuh 500 GR memerlukan 21,9 ms. Parsing tanggal 500 nilai sekitar 1 ms. Regex bukan titik panas. [Terukur]
- Tidak ada N+1. [Kode]
- **`recordBatches()` memindai dari `id = 0`** pada batch pertama, melewati staging semua import yang masih disimpan tiga hari: 286.500 baris dalam 282 ms, dibanding 500 baris dalam 0,28 ms bila dimulai dari `min(id)`. Ini terjadi di dalam transaksi commit dan memburuk seiring jumlah import. [Terukur]

### 1.4 Penulisan database dan indeks

- Database menyumbang sekitar 5–15% dari CPU preview, tetapi lebih dari separuh CPU commit (12,2 dari 20,6 s). [Terukur]
- `local_goods_receipts` memiliki satu indeks unik, lima indeks sekunder, dan empat foreign key. Biaya ini wajar untuk tabel keuangan. Mematikan `foreign_key_checks` atau menghapus indeks selama import **tidak disarankan**: yang pertama membuka jalan bagi data yatim, yang kedua memperlambat dan menghilangkan jaminan unik bagi transaksi lain.
- Staging menyimpan nilai sebagai JSON dengan tiga indeks sekunder. Kolom bertipe seharusnya lebih murah. [Rancangan]

### 1.5 Urutan penyebab

| # | Penyebab | Bukti | Fase |
|---|---|---|---|
| 1 | Cache shared string berbasis file | 150 s → 19 s | 1 |
| 2 | Inspeksi mendalam 4× (3× di web) | ± 6 s masing-masing | 1 dan 2 |
| 3 | Semua kolom dibentuk menjadi objek | 19,0 s → 2,9 s | 2 |
| 4 | Commit bolak-balik PHP dan DB | 19–36 s → 6–7 s | 2 |
| 5 | Deduplikasi error kuadratik | 6,9 s → 2,6 s per 20.000 baris salah | 1 |
| 6 | Pemindaian staging dari `id = 0` | 282 ms → 0,28 ms | 1 |
| 7 | Probe fast path terbuang di bawah kunci | hingga 2.001 baris per upload | 1 |

---

## TAHAP 2. Arsitektur pemrosesan

### 2.1 Asynchronous offloading dan isolasi sumber daya

**Upload.** Request web hanya melakukan pekerjaan murah, lalu menjawab `202`:

1. Otorisasi, throttle, kuota aktif, dan ukuran file.
2. Pemeriksaan magic bytes dan metadata ZIP (jumlah entry, ukuran setelah ekstraksi, path traversal).
3. Simpan ke disk private, hitung SHA-256, dan catat inspeksi sebagai `PENDING`.
4. Masukkan job ke antrean `imports`.

Worker melakukan inspeksi mendalam dan baru mengubah status menjadi `VALIDATED`. Pola `PENDING` sudah dipakai untuk ZIP dokumen PO. `FileAccessGuard` hanya meloloskan `VALIDATED` dan `HISTORICAL_UNVERIFIED`, sehingga file belum dapat diunduh siapa pun sebelum diperiksa. [Kode]

**Presigned URL / object storage: tidak disarankan sekarang.** Aplikasi berjalan pada satu server dengan disk private, dan file maksimal puluhan MB. Beban upload ada pada inspeksi, bukan pada transfer. Presigned URL menambah kredensial, CORS, dan verifikasi ulang tanpa mengurangi CPU. Pertimbangkan bila web dan worker dipisah ke server berbeda.

**Worker.**

| Kontrol | Nilai | Alasan |
|---|---|---|
| Konkurensi | 1 worker `imports` dengan `flock` (sudah ada) | Import di worker paling banyak memakai satu core PHP |
| Prioritas CPU | `nice -n 10`, dan `ionice -c2 -n7` bila tersedia | Pengguna web didahulukan saat CPU penuh, tanpa memperlambat import saat server senggang |
| Pacing (opsional) | jeda antar-batch = waktu batch × (1 ÷ target − 1) | Target 0,6 menghasilkan rata-rata 60% satu core |
| `memory_limit` CLI | eksplisit, mis. `-d memory_limit=512M` | Perilaku pembaca tidak bergantung pada konfigurasi hosting |
| Backpressure | tolak upload baru bila ≥ 10 import menunggu | Operator mendapat pesan jelas, bukan menunggu tanpa kepastian |

Pacing hanya untuk tahap baca dan validasi. **Jangan pernah memberi jeda di dalam transaksi commit**, karena jeda itu memperpanjang kunci yang ditunggu pengguna lain.

Dukungan `nice` dan batas CPU akun hosting **[Belum diverifikasi]**.

### 2.2 Streaming parser

**Fase 1: pembaca OpenSpout tetap dipakai, strategi cache diperbaiki.** Gunakan factory cache yang memilih memori hanya bila aman. Jumlah teks unik ditulis oleh pembuat file, jadi tidak boleh dipercaya begitu saja:

```php
$useMemory = $uniqueCount !== null
    && $uniqueCount <= 500_000
    && $uniqueCount * 5 <= $actualSharedStringsBytes   // "<si/>" = 5 byte, menolak angka palsu
    && $actualSharedStringsBytes <= 64 * 1024 * 1024;

return $useMemory ? new InMemoryStrategy($uniqueCount) : new FileBasedStrategy($tempFolder, 10_000);
```

**Fase 2: pembaca terproyeksi.** Satu kali jalan dengan `XMLReader`, hanya mengambil enam kolom GR atau lima kolom PO. Untuk 70.000 baris: 2,9 s dibanding 19,0 s. [Terukur]

Pemeriksaan keamanan yang sekarang ada wajib tetap lengkap setelah digabung ke pembaca:

- Penolakan `DOCTYPE`/`ENTITY`, dan akses jaringan XML dimatikan (`LIBXML_NONET`).
- Penolakan makro, ActiveX, dan objek tertanam, **termasuk pada bagian XML yang tidak dibaca importer**.
- Batas ukuran setelah ekstraksi, jumlah entry, dan waktu.
- Deteksi formula, kalender tanggal 1900/1904, peringatan sheet tambahan dan header.

Prototipe belum mencakup semua butir itu. Karena itu inspeksi mendalam tetap dijalankan sebagai langkah terpisah di worker (± 6 s per 70.000 baris) sampai paritasnya dibuktikan dengan korpus file berbahaya.

Memori tidak sepenuhnya O(1): baris diproses per batch, tetapi tabel shared string XLSX tetap O(teks unik), dibatasi oleh guard di atas. CSV benar-benar konstan.

### 2.3 Boundary-aware batching

Ada dua algoritma, dan pilihannya bergantung pada urutan file.

**A. Carry-over langsung dari stream.** Benar hanya bila semua baris satu dokumen berurutan:

```php
/** @return Generator<list<array>> batch dengan dokumen yang selalu utuh */
function documentBatches(iterable $rows, string $key, int $target = 1000, int $maxDocument = 5000): Generator
{
    $batch = []; $document = []; $current = null; $closed = [];
    foreach ($rows as $row) {
        $number = documentKey($row[$key]);                 // aturan sama dengan kolasi database
        if ($number !== $current) {
            if ($batch !== [] && count($batch) + count($document) > $target) {
                yield $batch;
                $batch = [];
            }
            array_push($batch, ...$document);
            if ($current !== null) { $closed[$current] = true; }
            if (isset($closed[$number])) { throw new NonContiguousDocument($number); }
            $document = []; $current = $number;
        }
        $document[] = $row;
        if (count($document) > $maxDocument) { throw new DocumentTooLarge($number); }
    }
    if ($batch !== [] && count($batch) + count($document) > $target) {
        yield $batch;
        $batch = [];
    }
    array_push($batch, ...$document);
    if ($batch !== []) { yield $batch; }
}
```

**B. Staging, lalu baca terurut menurut kunci dokumen.** Benar untuk urutan apa pun. Potongan 500 baris saat membaca file tidak perlu menghormati batas dokumen, karena pengelompokan terjadi sesudahnya.

**Rekomendasi: tetap B.** Portal sudah memakainya: `consolidate()` membaca staging menurut `po_key`/`gr_key` dan menahan grup terakhir saat berpindah batch. [Kode] Tidak ada jaminan bahwa file selalu berurutan menurut nomor GR, sehingga A dapat menolak file yang sah. Batch 500 dipertahankan; ukuran 1.000–2.000 belum diukur dan sebaiknya hanya dipakai bila terbukti lebih cepat.

### 2.4 Dari pemrosesan per baris ke himpunan

Commit GR dipindahkan menjadi beberapa perintah SQL di dalam satu transaksi yang sama. Prototipe menurunkan jumlah query dari 1.010 menjadi 47. [Terukur]

```sql
-- 1. Data staging yang sudah tervalidasi menjadi tabel bertipe, terurut menurut nomor GR
INSERT INTO tmp_gr (gr_number, po_id, gr_date, qty, uom, description, source_lines)
SELECT … FROM local_procurement_import_records
WHERE import_id = ? AND attempt = ? AND kind = 'GR' ORDER BY document_key;

-- 2. Kunci semua PO induk, urut id, lalu pastikan semuanya masih OPEN
SELECT id, status FROM local_purchase_orders WHERE id IN (…) ORDER BY id FOR UPDATE;

-- 3. Tandai GR yang sudah ada; berbeda isi atau CANCELLED = seluruh file ditolak
UPDATE tmp_gr t JOIN local_goods_receipts g ON g.gr_number = t.gr_number SET t.existing_id = g.id;

-- 4. Simpan per 5.000 baris, diikuti audit dari baris yang baru dibuat
INSERT INTO local_goods_receipts (…) SELECT … FROM tmp_gr
WHERE seq > ? AND seq <= ? AND existing_id IS NULL ORDER BY seq;
INSERT INTO local_finance_audit_logs (…) SELECT …, JSON_OBJECT(…) FROM tmp_gr t JOIN local_goods_receipts g …;
```

Catatan:

- `LOAD DATA` tidak dipakai. `local_infile` nonaktif di lokal, sering dilarang di shared hosting, dan membuka jalur baca file. Insert staging hanya 5–6 s dari keseluruhan preview 70.000 baris, jadi keuntungannya terbatas.
- `UNLOGGED` adalah fitur PostgreSQL. Padanannya di sini adalah `CREATE TEMPORARY TABLE … ENGINE=InnoDB`.
- **Aturan bisnis kini berada di dua tempat**, yaitu `createImportBatch()` (PO, fast path) dan SQL. Kendalikan dengan tes paritas yang menjalankan kedua jalur pada fixture yang sama.
- Staging bertipe (`gr_number`, `po_id`, `qty DECIMAL`, `gr_date DATE`, `uom`) menggantikan `JSON_EXTRACT` lewat migrasi additive. Kolom JSON tetap ada untuk import lama sampai masa simpan tiga hari lewat.
- Perbandingan nomor dokumen harus memakai satu aturan. MySQL memakai `utf8mb4_unicode_ci`, sedangkan PHP memakai `mb_strtolower`; keduanya berbeda untuk huruf beraksen. Tambahkan tes untuk kasus itu.

---

## TAHAP 3. Integritas domain

### 3.1 Pencocokan GR terhadap PO

**Yang berlaku sekarang dan harus dipertahankan [Kode]:**

| Aturan | Penegakan |
|---|---|
| GR hanya untuk PO terdaftar berstatus `OPEN` | Validasi preview, lalu dicek ulang di bawah kunci saat commit |
| Nomor PO dan GR unik | Indeks unik database |
| Satu GR memakai satu satuan | Satuan campuran ditolak saat konsolidasi |
| Batas nilai | Dijaga saat invoice: total DPP ≤ `local_purchase_orders.total_amount` |

**Yang belum dapat dibuat: `open_qty` dan over-receipt.** PO lokal hanya menyimpan nilai total rupiah. Importer PO membaca nomor, supplier, tanggal, nilai, dan PR, tanpa kuantitas pesanan. Tanpa `ordered_qty`, rumus `ordered_qty − total_received_qty` tidak dapat dihitung, dan menebaknya dari nilai rupiah akan menghasilkan penolakan yang salah. Portal juga tidak menyimpan stok gudang.

**Rancangan bila bisnis menyediakan baris PO dengan kuantitas** [Rancangan, di luar cakupan saat ini menurut keputusan D1; disimpan sebagai acuan]:

```sql
local_purchase_order_lines (id, local_purchase_order_id, line_no, item_code,
    ordered_qty DECIMAL(15,3), uom CHAR(3), over_receipt_pct DECIMAL(5,2) DEFAULT 0,
    received_qty DECIMAL(15,3) DEFAULT 0,
    UNIQUE (local_purchase_order_id, line_no), CHECK (received_qty >= 0))
uom_conversions (item_code, from_uom, to_uom, factor DECIMAL(18,9), UNIQUE (item_code, from_uom, to_uom))
```

Validasi dan pembaruan dilakukan sekali per baris PO, bukan per baris file:

```sql
-- Agregasi dulu, dalam satuan PO. Faktor konversi kosong = error, bukan dianggap 1.
CREATE TEMPORARY TABLE tmp_receipt AS
SELECT t.po_line_id, SUM(t.qty * IF(t.uom = l.uom, 1, c.factor)) AS qty,
       SUM(t.uom <> l.uom AND c.factor IS NULL) AS missing_factor
FROM tmp_gr_line t JOIN local_purchase_order_lines l ON l.id = t.po_line_id
LEFT JOIN uom_conversions c ON c.item_code = l.item_code AND c.from_uom = t.uom AND c.to_uom = l.uom
GROUP BY t.po_line_id;

-- Setelah baris PO dikunci urut id: daftar pelanggaran untuk laporan error
SELECT l.id, l.ordered_qty - l.received_qty AS open_qty, r.qty
FROM local_purchase_order_lines l JOIN tmp_receipt r ON r.po_line_id = l.id
WHERE r.missing_factor > 0
   OR l.received_qty + r.qty > l.ordered_qty * (1 + l.over_receipt_pct / 100);

-- Satu UPDATE massal untuk kuantitas diterima
UPDATE local_purchase_order_lines l JOIN tmp_receipt r ON r.po_line_id = l.id
SET l.received_qty = l.received_qty + r.qty;
```

- `received_qty` hanya bertambah dari GR yang **baru** dibuat. Pembatalan dan pemulihan GR wajib mengubah angka itu dalam transaksi yang sama.
- `PARTIALLY_RECEIVED` dan `FULLY_RECEIVED` disimpan sebagai status penerimaan tersendiri, dihitung sekali per PO yang tersentuh. Jangan mengganti status `OPEN`/`CLOSED`/`CANCELLED`, karena invoice bergantung padanya.
- Bila kelak ada stok, tulis ledger mutasi append-only per baris GR, lalu satu `INSERT … SELECT … GROUP BY item, gudang ON DUPLICATE KEY UPDATE qty_on_hand = qty_on_hand + …`, urut `(item_id, warehouse_id)`.
- Sediakan rekonsiliasi read-only yang membandingkan `received_qty` dengan jumlah GR.

### 3.2 Konkurensi dan deadlock

Siapa yang menunggu selama commit 70.000 GR [Terukur]:

| Transaksi lain saat commit berjalan | Sekarang | Himpunan, REPEATABLE READ | Himpunan, READ COMMITTED |
|---|---:|---:|---:|
| Aksi lain yang diaudit oleh operator yang sama | 17–20 s | 0 s | **0 s** |
| GR manual pada PO lain, nomor di ujung rentang nomor file | 20 s | 3–13 s | **0 s** |
| Transaksi pada PO yang ada dalam file | 20 s | 3–12 s | 4 s |
| Pengguna lain, data tidak terkait | 0 s | 0 s | 0 s |

Lama tunggu bergantung pada kapan transaksi lain datang; batas atasnya adalah sisa waktu commit. Baris kedua mudah terlewat: PO-nya tidak berhubungan, tetapi pengguna tetap terhenti karena gap lock pada indeks nomor GR. Supplier yang mengajukan invoice untuk PO dalam file termasuk baris ketiga.

Dua import GR bersamaan dengan nomor berselang-seling, 5.000 GR per import [Terukur, masing-masing tiga kali]:

| Strategi | Deadlock | Hasil |
|---|---|---|
| Sekarang | 3 dari 3 | Pulih lewat pengulangan otomatis; import yang kalah mengulang dari awal |
| Himpunan + REPEATABLE READ | 3 dari 3 | Pulih bila diulang, gagal bila tidak |
| Himpunan + READ COMMITTED | 0 dari 3 | Keduanya berhasil |
| Himpunan + READ COMMITTED + kunci advisory | 0 dari 3 | Berurutan, beban database tidak bertumpuk |

**Aturan yang dirancang:**

1. Urutan kunci tetap: `users` supplier (import PO) → `local_purchase_orders` urut `id` → insert GR urut nomor GR. Urutan `users` sebelum PO harus tetap sama dengan jalur submit invoice.
2. Kunci baris `users` operator berubah dari eksklusif menjadi shared selama commit. Otorisasi tetap dicek ulang; hanya perubahan akun operator yang menunggu.
3. `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` hanya untuk transaksi commit import. Syarat: `binlog_format` `ROW` atau `MIXED`; nilai produksi **[Belum diverifikasi]**.
4. Satu commit pada satu waktu per jenis melalui `GET_LOCK`, karena commit kecil berjalan sinkron di web dan dapat bertemu commit worker. Untuk jalur web, waktu tunggunya harus singkat, lalu pekerjaan dialihkan ke antrean.
5. Deadlock dan lock timeout tetap diulang maksimal tiga kali, dengan jeda acak.
6. Tanpa gap lock, GR manual bernomor sama dapat masuk di sela pemeriksaan dan insert. Indeks unik akan menolak seluruh import. Tangkap error `1062` itu, batalkan transaksi, dan tampilkan sebagai "data berubah, periksa ulang", bukan kegagalan teknis.

Optimistic locking tidak dipakai untuk commit massal: satu versi yang berubah akan menggagalkan seluruh file setelah pekerjaan selesai. Kunci terurut yang singkat lebih dapat diprediksi.

### 3.3 Batas transaksi

| | All-or-Nothing per file | Atomic per dokumen |
|---|---|---|
| Hasil bagi operator | Jelas: semua masuk atau tidak ada | Sebagian masuk, sisanya dilaporkan |
| Lama kunci | Sepanjang commit (kini 19–36 s, target 6–7 s) | Singkat per batch |
| Satu baris salah | Menahan seluruh file | Hanya menahan dokumennya |
| Risiko | File besar tertahan satu kesalahan | Data parsial dianggap lengkap; invoice dibuat saat GR belum lengkap |
| Kecocokan dengan kontrak saat ini | Sesuai: "transaksi seluruh file" di AGENTS.md | Perlu persetujuan bisnis |

**Keputusan D2: tetap All-or-Nothing per file.** Alasan teknis terkuat untuk memecah transaksi adalah lama kunci, dan itu sudah berkurang tajam. Validasi terjadi sebelum commit, jadi operator mengetahui kesalahan sebelum satu baris pun disimpan.

Acuan bila keputusan ini dibuka lagi: simpan `outcome` per dokumen di tabel record (`SAVED`, `SKIPPED`, `REJECTED`), commit per 500 dokumen utuh, tambahkan status akhir `COMPLETED_WITH_REJECTIONS`, dan lanjutkan dari dokumen tanpa `outcome` saat job diulang.

### 3.4 Idempotensi

| Lapisan | Mekanisme | Status |
|---|---|---|
| Klik ganda dan job terkirim ulang | Token konfirmasi, `owner_job_key`, dan nomor percobaan | Ada |
| File yang sama diunggah ulang | Dokumen identik dilewati; tanpa data baru, import ditolak sebagai tidak ada perubahan | Ada |
| File sudah diperbaiki lalu diunggah ulang | Nomor PO/GR sebagai kunci eksternal: identik dilewati, berbeda isi ditolak | Ada |
| Jaminan terakhir | Indeks unik `po_number` dan `gr_number` | Ada |
| Peringatan "file ini sudah pernah disimpan" | Cari SHA-256 yang sama (sudah tersimpan) berstatus `COMPLETED` | Fase 3 |

Checksum hanya menjadi peringatan, tidak memblokir. File yang sama kadang sah diunggah ulang.

### 3.5 Laporan error dan progres

- Laporan CSV error sudah dialirkan baris demi baris, dibatasi 10 kali per menit, dan dilindungi dari formula injection. Dipertahankan. [Kode]
- Fase 3: tambahkan kolom nilai asli dan saran perbaikan di **ujung** kolom, agar pemakai CSV lama tidak terganggu.
- Progres tetap polling ringan setiap 3 s. SSE menahan satu proses PHP sepanjang import, justru sumber daya yang ingin dihemat. Notifikasi Pusher boleh ditambahkan untuk satu kejadian "selesai"; polling tetap menjadi sumber utama.

---

## TAHAP 4. Trade-off, observabilitas, dan implementasi

### 4.1 Perbandingan arsitektur

| 70.000 baris, 1 baris per GR [Terukur] | Sekarang | A. Streaming + batch insert | B. Staging + SQL himpunan |
|---|---:|---:|---:|
| CPU aplikasi, upload sampai commit | 176–222 s | ± 26 s ³ | **± 11 s** ⁴ |
| CPU database, preview + commit | 20–23 s | ± 21 s | **± 14 s** |
| Durasi commit | 19–36 s | 21 s | **6–7 s** ² |
| Memori PHP | ≤ 102 MB | ≤ 102 MB | ≤ 64 MB |
| Transaksi lain yang terhambat | hingga 20 s | hingga sepanjang commit | 0–4 s dengan READ COMMITTED |
| Pemeliharaan | – | Rendah: aturan hanya di PHP | Sedang: aturan commit juga di SQL |
| Ketergantungan database | Rendah | Rendah | Sedang: diuji di MySQL dan MariaDB |

³ Dengan pembaca terproyeksi; inspeksi mendalam satu kali masih di web. ⁴ Ditambah sekitar 6 s bila inspeksi mendalam tetap langkah terpisah di worker.

**Rekomendasi: gabungan.** Baca dan validasi format di PHP (streaming), simpan dengan SQL himpunan. Validasi per baris sengaja tetap di PHP, karena pesan errornya dwibahasa, rinci per kolom, dan biayanya kecil. Untuk PO, jalur batch insert dipertahankan dulu: ada aturan kelayakan supplier dan pengisian PR, dan jalur itu belum diukur di sini.

Sebagai cadangan kapasitas di atas batas 70.000: pada 100.000 baris, prototipe B memerlukan CPU web 0,16 s, CPU preview 15,7 s, dan commit 7,5 s dengan memori ≤ 64 MB. [Terukur]

### 4.2 Alur sistem (Fase 2)

```mermaid
sequenceDiagram
    actor U as Operator
    participant W as Web
    participant S as Disk private
    participant Q as Antrean imports
    participant K as Worker (1 proses, nice)
    participant D as Database
    U->>W: Upload file
    W->>W: Otorisasi, kuota, magic bytes, metadata ZIP
    W->>S: Simpan + SHA-256
    W->>D: Import QUEUED + inspeksi PENDING + job (1 transaksi)
    W-->>U: 202 + URL status
    Q->>K: Job preview
    K->>S: Inspeksi mendalam, lalu VALIDATED
    loop per 500 baris
        K->>D: Validasi format, simpan ke staging
    end
    K->>D: Konsolidasi terurut nomor dokumen, cek master per batch
    K->>D: READY atau VALIDATION_FAILED
    loop setiap 3 detik
        U->>W: Status ringan
    end
    U->>W: Simpan (token)
    W->>D: IMPORTING + job
    Q->>K: Job commit
    K->>D: GET_LOCK, BEGIN (READ COMMITTED)
    K->>D: Kunci PO urut id, cek OPEN dan konflik
    K->>D: INSERT SELECT GR + audit per 5.000, status COMPLETED
    K->>D: COMMIT, RELEASE_LOCK
    U->>W: Status: COMPLETED
```

### 4.3 Kontrak yang tidak boleh berubah

| Batas | Kontrak | Penjaga |
|---|---|---|
| Endpoint preview, confirm, status | URI, kode `200`/`202`/`422`, nama status, nama field. Field baru hanya ditambah | Tes kontrak payload `status()` |
| Progres | `progress_only=1`; `COMPLETED` hanya dari database | `LocalImportProgressTest` |
| Audit | Bentuk `after_values` sama dengan jalur Eloquent | Tes paritas semua baris, bukan sampel |
| Hasil import | Jumlah, pesan, dan nomor baris error sama | Tes paritas pembaca lama dan baru |

Satu perubahan perilaku yang disengaja pada Fase 2 (keputusan D4): XLSX besar yang rusak atau berbahaya ditolak oleh worker beberapa detik kemudian sebagai `VALIDATION_FAILED`, bukan langsung `422`. File kecil tetap diperiksa dan dijawab langsung.

### 4.4 Observabilitas dan batas pengaman

Catat satu baris log JSON per tahap (`inspect`, `read`, `validate`, `consolidate`, `commit`) ke channel `queue` yang sudah ada, tanpa isi baris atau nama supplier.

| Metrik | Sumber | Peringatan awal ⁵ |
|---|---|---|
| CPU per tahap dan % per worker | `getrusage()` dibagi durasi | > 90% satu core selama > 120 s |
| Baris per detik (baca, commit) | jumlah baris ÷ durasi | < 1.000 baris/s untuk file > 20.000 baris |
| Memori puncak | `memory_get_peak_usage(true)` | > 256 MB |
| Jenis cache shared string dan jumlah teks unik | factory cache | cache file dipakai |
| Siklus GC | `gc_status()` | tren naik; PHP 8.2 tidak menyediakan waktu jeda GC |
| Kedalaman dan umur job tertua di `imports` | tabel `jobs` | ≥ 5 job, atau umur > 5 menit |
| Durasi commit, deadlock, pengulangan | timer dan event `TransactionBeginning` | > 30 s, atau ada import gagal karena deadlock |
| p95 halaman lain selama import | access log | naik > 20% |

⁵ Ambang awal, disetel ulang setelah baseline staging.

| Batas | Sekarang | Usulan |
|---|---|---|
| Baris per file | 70.000 (config dan angka tetap di reader) | Tetap 70.000 (keputusan D3). XLS tetap 65.535 |
| Ukuran file | 10 MiB | XLSX 10 MiB; CSV 25 MiB. Batas upload PHP dan profil inspeksi harus ikut |
| Setelah ekstraksi | 512 MiB, 1.000 entry | Tetap |
| Import aktif | 2 per pengguna | Tetap, ditambah maksimal 10 menunggu untuk seluruh portal |
| Laju upload | 15 per menit per pengguna | Tetap |
| Waktu | preview 300 s, commit 60 s | Tetap; jangan dinaikkan untuk menutupi regresi |
| Sakelar darurat | `local_procurement_imports.paused` | Tetap, ditambah flag `set_based_commit` dan `projected_reader` |

Portal ini melayani satu perusahaan, jadi "batas per organisasi" sama dengan batas seluruh portal.

### 4.5 Rencana bertahap

#### Fase 1: Quick Wins (tanpa migrasi)

| # | Perubahan | File |
|---|---|---|
| 1.1 | Pilih cache shared string dengan guard §2.2 | `LocalProcurementStreamingReader` |
| 1.2 | Satu inspeksi mendalam per proses; hasilnya dipakai ulang untuk file dan hash yang sama | `LocalProcurementStreamingReader`, `LocalProcurementImportService` |
| 1.3 | Deduplikasi error memakai kunci array `baris\|kolom\|pesan` | `LocalGrImportService::validate()` |
| 1.4 | `recordBatches()` mulai dari `min(id) − 1` | `LocalProcurementImportService` |
| 1.5 | Lewati probe fast path bila ukuran menunjukkan file besar, dan keluarkan pembacaan dari kunci `users` | `LocalProcurementImportService::start()` |
| 1.6 | Tambah skenario shared string, 1 baris per GR, dan semua baris salah ke benchmark | `local-procurement-import-benchmark.php` |
| 1.7 | `nice` dan `memory_limit` eksplisit pada cron worker | panduan cPanel |
| 1.8 | Batas ukuran CSV 25 MiB agar 70.000 baris benar-benar dapat diunggah; XLSX dan XLS tetap 10 MiB. Cocokkan `upload_max_filesize` dan `post_max_size` server | config import, profil inspeksi file, validasi upload, teks batas di UI |

Dampak terukur untuk 1.1, 1.2, 1.3, dan bagian "lewati probe" dari 1.5: CPU upload 19 → 6 s, CPU preview 148–194 → 26 s.
Rollback: kembalikan kode. Tidak ada perubahan data.

**Kerjakan 1.1 lebih dulu.** Perubahannya kecil, dan ia menghapus risiko preview menembus batas 300 s.

#### Fase 2: Core Pipeline Refactor

| # | Perubahan | Syarat aktif |
|---|---|---|
| 2.1 | Web hanya memeriksa metadata; inspeksi mendalam di worker (`PENDING` → `VALIDATED`) | Tes file berbahaya tetap ditolak sebelum satu baris pun dibaca |
| 2.2 | Commit GR berbasis himpunan, di balik flag | Tes paritas GR dan audit di MySQL 8.0 dan MariaDB 11.4 |
| 2.3 | READ COMMITTED, kunci shared pada operator, `GET_LOCK`, penanganan `1062` | Tes balapan dua koneksi |
| 2.4 | Pembaca XLSX terproyeksi, di balik flag | Paritas data, peringatan, dan korpus file berbahaya |
| 2.5 | Kolom staging bertipe (migrasi additive, nullable) | Import lama masih terbaca |

Deploy: jeda penerimaan import, tunggu import aktif selesai, migrasi, deploy, restart worker, aktifkan flag satu per satu.
Rollback: matikan flag. Jalur lama dipertahankan minimal satu rilis.

#### Fase 3: Resilience & UX

- Progres per tahap dengan perkiraan sisa waktu dari baris per detik yang aktual.
- Posisi antrean dan pesan "antrean penuh" yang jelas.
- Peringatan checksum yang sama, kolom tambahan pada CSV error, dan satu notifikasi selesai.
- Panel kesehatan import untuk admin dari log §4.4.
- `open_qty`, konversi satuan, dan status penerimaan **di luar cakupan** (keputusan D1).

### 4.6 Kriteria uji beban

Jalankan di staging yang meniru produksi, bukan di produksi. Minimal lima kali per skenario, laporkan median dan nilai terburuk.

**Skenario:** 20.000 dan 70.000 baris × {1, 5} baris per GR × {XLSX shared string, XLSX inline, CSV}; semua baris salah; 60.000 teks unik; nomor GR tidak berurutan; file ulang tanpa data baru; PO 20.000 baris; XLS 65.535 baris.

| Kriteria lulus | Batas ⁶ |
|---|---|
| CPU request upload, file apa pun dalam batas | ≤ 0,5 s |
| Preview 70.000 baris | CPU PHP ≤ 25 s, durasi ≤ 45 s |
| Commit 70.000 GR | median ≤ 10 s, terburuk ≤ 20 s |
| Memori puncak PHP | ≤ 128 MB, dan tidak naik > 20% dari 20.000 ke 70.000 baris |
| Skala waktu | 70.000 baris ≤ 4,2× waktu 20.000 baris (linear = 3,5×) |
| File salah semua | ≤ 2× CPU file valid |
| p95 halaman lain selama import | naik ≤ 20% dibanding tanpa import |
| GR manual pada PO lain selama commit | menunggu ≤ 0,5 s |
| Dua import bersamaan | 0 import gagal karena deadlock |
| Kebenaran | GR, audit, dan error identik dengan jalur lama |
| Worker dimatikan di tengah commit | 0 GR tersimpan, lalu berhasil setelah periksa ulang |

⁶ Batas awal dengan kelonggaran di atas hasil laptop. Setel ulang setelah baseline staging.

---

## 5. Keputusan

| # | Pertanyaan | Keputusan |
|---|---|---|
| D1 | Apakah portal harus mengontrol kuantitas terbuka dan over-receipt? | **Diputuskan 17 Desember 2026: tidak sekarang.** Infor LN tetap mengendalikannya. Bila dibuka lagi, portal perlu ekspor baris PO dengan kuantitas lebih dulu |
| D2 | Transaksi per file atau per dokumen? | **Diputuskan 17 Desember 2026: per file.** Satu dokumen salah menolak seluruh file, sama seperti sekarang |
| D3 | Batas baris 100.000 dan CSV 25 MiB? | **Diputuskan 17 Desember 2026: tetap 70.000 baris.** Turunannya: batas ukuran CSV perlu naik ke 25 MiB, karena CSV 70.000 baris (± 13 MB pada data uji) melewati 10 MiB |
| D4 | XLSX besar yang rusak ditolak beberapa detik kemudian oleh worker? | **Diputuskan 17 Desember 2026: ya.** File kecil tetap diperiksa dan dijawab langsung |

## 6. Batas verifikasi

**Belum diuji:** MariaDB 11.4; `memory_limit`, batas CPU, dan cron produksi; import PO dan XLS pada skala ini; file Infor asli berukuran puluhan ribu baris; pengaruh import terhadap p95 halaman lain; pacing dan `nice`; kelengkapan keamanan pembaca terproyeksi.

**Sebelum Fase 1, periksa di server:** `memory_limit` dan `max_execution_time` dari PHP yang dipakai cron, `binlog_format`, ketersediaan `nice`/`ionice`, serta batas proses dan CPU akun.

Bagian ini menggambarkan keadaan saat analisis. Hasil implementasi ada di §7.

## 7. Hasil implementasi Fase 1 dan 2 (17 Desember 2026)

Angka berikut dari kode final lewat `local-procurement-import-benchmark.php`, satu run per baris, di laptop yang sama. Jalur cepat berarti `projected_reader` dan `set_based_commit` aktif. [Terukur]

| 70.000 baris | CPU request upload | CPU preview | Durasi preview | Durasi simpan | Puncak memori |
|---|---:|---:|---:|---:|---:|
| GR XLSX, jalur lama | 0,08 s | 20,8 s | 29,8 s | 19,1 s | 90 MB |
| GR XLSX, jalur cepat | 0,08–0,09 s | 17,2–18,7 s | 25,1–34,4 s | **4,8–5,0 s** | 90 MB |
| GR CSV, jalur cepat | 0,11 s | 9,7 s | 16,9 s | 8,0 s | 66 MB |
| GR XLSX, semua baris salah | 0,06 s | 10,3 s | 14,7 s | tidak ada | 64 MB |
| PO XLSX, jalur cepat ⁷ | 0,06 s | 15,8 s | 23,0 s | 17,1 s | 78 MB |
| GR XLSX di MariaDB 11.4.13, jalur lama | 0,08 s | 19,6 s | 23,0 s | 10,9 s | 90 MB |
| GR XLSX di MariaDB 11.4.13, jalur cepat | 0,06 s | 18,2 s | 22,7 s | **3,1 s** | 90 MB |

⁷ Simpan PO tetap memakai jalur per batch; hanya pembacaannya yang dipercepat.

Semua angka memenuhi kriteria §4.6 yang dapat diukur di laptop, kecuali durasi simpan PO, yang belum punya kriteria sendiri. Pembaca terproyeksi menghemat lebih sedikit daripada prototipe, karena preview sekarang juga memuat inspeksi keamanan yang dulu berjalan di request upload.

**Temuan tambahan:** simpan PO menahan setiap PO baru di memori sampai selesai (286 MB untuk 70.000 PO). Data itu tidak dibaca lagi sejak import gabungan dihapus, jadi dilepas; puncaknya turun ke 78 MB.

Fase 3 dan sisa Tahap 4 dikerjakan kemudian, lihat §8.

**MariaDB:** uji paritas, balapan dua koneksi, dan seluruh uji import lulus di MariaDB 11.4.13 portabel, versi yang sama dengan produksi. Migrasi lama `2026_10_12_000003` menolak MariaDB, jadi pada pengujian itu migrasi tersebut dilewati. Di produksi, periksa `migrate:status` lebih dulu dan jalankan migrasi import ini dengan `--path`.

**Belum diverifikasi:** server cPanel (`nice`, `memory_limit`, `binlog_format`, batas upload PHP), file Infor asli berukuran puluhan ribu baris, dan p95 halaman lain selama import. Urutan aktivasi ada di [panduan import](../guides/LOCAL-PROCUREMENT-IMPORTS.md#activation-switches).

## 8. Hasil implementasi Fase 3 dan Tahap 4 (17 Desember 2026)

| Butir rencana | Implementasi |
|---|---|
| Progres per tahap dan sisa waktu | Snapshot READING, VALIDATING, SAVING; `rate_per_second` dan `eta_seconds` di respons status (§3.5 tetap polling 3 s) |
| Posisi antrean dan pesan antrean penuh | `queued_at`, `queue_position`; upload/periksa ulang yang perlu worker ditolak 422 pada 10 import belum selesai (`LOCAL_PROCUREMENT_MAX_QUEUE_WORK`) |
| Peringatan checksum sama | `previous_import` pada READY/VALIDATION_FAILED, tidak memblokir (§3.4) |
| Kolom tambahan CSV error | Nilai di file dan saran perbaikan di ujung kolom (§3.5) |
| Satu notifikasi selesai | Per tahap worker yang selesai, kunci per percobaan dan tahap |
| Panel kesehatan admin | Admin → Kesehatan Import, dari `stage_metrics` dan tabel `jobs`/`failed_jobs` |
| Log JSON per tahap (§4.4) | `local_import.stage` di channel `queue`, tanpa isi baris |
| Batas antrean seluruh portal (§4.4) | Sama dengan pesan antrean penuh di atas |
| Kriteria uji beban (§4.6) | `tests/Support/local-procurement-import-load-criteria.php`; p95 halaman lain dan worker yang dimatikan tetap manual di staging |

### Hasil kriteria uji beban

Ukuran penuh, jalur cepat aktif, laptop, **satu run** per skenario (kriteria meminta minimal lima). [Terukur]

| Kriteria | Hasil | Batas | |
|---|---:|---:|---|
| CPU request upload, file yang dikirim ke worker | 0,09 s | 0,5 s | Lulus |
| Preview 70.000 GR, CPU / durasi | 19,3 s / 28,6 s | 25 s / 45 s | Lulus |
| Simpan 70.000 GR | 10,9 s | median 10 s | **Tidak lulus pada run ini** |
| Puncak memori PHP | 82 MB | 128 MB | Lulus |
| Kenaikan memori 20.000 ke 70.000 baris | 17% | 20% | Lulus |
| Rasio waktu preview 70.000/20.000 | 4,0 | 4,2 | Lulus, tipis |
| CPU file salah semua / file valid | 0,77 | 2 | Lulus |
| Kebenaran data GR XLSX, GR CSV, PO, file salah | 0 run salah | 0 | Lulus |

Tiga run simpan sebelumnya pada hari yang sama memerlukan 4,8–5,1 s. Penyebab run 10,9 s belum dipastikan, jadi ulangi lima kali di staging sebelum menganggap kriteria ini terpenuhi.

Uji ini juga menemukan XLSX menengah (sampai ±15.000 baris) masih diinspeksi penuh di request, 0,56 s CPU untuk 10.500 baris. Ambang `expanded_xlsx_bytes` diturunkan dari 8 ke 2 MiB, dan perkiraan jumlah baris dipakai untuk mengirim file langsung ke worker.

Jangan menjalankan benchmark bersamaan dengan PHPUnit: keduanya memakai folder disk palsu yang sama, sehingga file uji terhapus di tengah jalan.

Migrasi tambahan: `2026_12_17_000003` (kolom `queued_at`, `stage_metrics`, dua indeks). Panduan operasional: [panduan import](../guides/LOCAL-PROCUREMENT-IMPORTS.md#queue-progress-and-monitoring-17-december-2026).

Pembaca terproyeksi dan simpan GR cepat tetap nonaktif sampai diaktifkan satu per satu; `open_qty` tetap di luar cakupan (D1).

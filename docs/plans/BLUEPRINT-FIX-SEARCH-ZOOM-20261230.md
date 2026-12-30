# Perbaikan Supplier - Zoom pada Purchase Order dan pencegahan regresi Zoom

30 Desember 2026 · Gate 1 · Diagnosis selesai, implementasi belum dimulai. Basis inspeksi `master` di `c4283362` dengan perubahan lokal. Jalankan dalam mode lokal, tanpa commit atau push otomatis.

**Hasil yang dituju.** Pada Purchasing → Purchase Orders → Find → Supplier → Zoom (tombol atau Ctrl+B), tampilkan nama supplier unik dari baris PO yang dikembalikan server. OK atau Enter di Zoom mengisi kolom Find. Klik OK di dialog pencarian untuk menerapkan filter supplier. Semua grid server yang memakai adapter yang sama harus ikut pulih. Dialog lookup, ekspor dan sumber lokal tetap memakai kontrak masing-masing.

## Diagnosis dan bukti

1. Urutan kolom pada gambar sesuai [grid PO Purchasing](../../app/Support/Grid/PurchaseOrderGridBuilder.php#L34) dari [#poGrid](../../resources/views/purchasing/po/index.blade.php#L30). Field target adalah `supplier_name`. [Route](../../routes/web.php#L1173) → [PurchaseOrderController::gridData](../../app/Http/Controllers/Purchasing/PurchaseOrderController.php#L118) → `PurchaseOrderGridBuilder::gridResponse/mapRow` mengirim sel bertipe dari nama supplier pada PO. Filter `supplier_id` memiliki fungsi terpisah.
2. [GridResponse::toArray](../../app/Support/Grid/GridResponse.php#L163) memetakan properti PHP `$this->rows` ke **`data`** pada JSON. [Transport grid utama](../../resources/js/grid/adasi-ag-transport.js#L189) dan [tes endpoint PO](../../tests/Feature/Procurement/PurchasingPurchaseOrderStatusBadgeTest.php#L101) membaca `data`.
3. [Find](../../resources/js/grid/adasi-ag-commands.js#L261) memasang [buildAgGridZoomItemsFetcher](../../resources/js/grid/adasi-ag-search-dialog.js#L253). [launchZoom](../../resources/js/infor-search-dialog.js#L400) meneruskan `fieldKey` sebagai `field`. Adapter membangun header dari metadata kolom, lalu pada [baris 395–396](../../resources/js/grid/adasi-ag-search-dialog.js#L395) membaca **`payload.rows`** dari HTTP dan mengganti properti yang hilang dengan `[]`. Akibatnya HTTP 200 dengan data valid diperlakukan sebagai sukses kosong. [Dialog](../../resources/js/infor-search-zoom.js#L643) menerima format internal `{columns, rows}` tanpa baris. Jalur error/Retry tidak terpanggil, header tetap ada, OK nonaktif.
4. Dua mock HTTP di [tes Zoom baris 545](../../tests/js/infor-search-zoom.test.mjs#L545) dan [786](../../tests/js/infor-search-zoom.test.mjs#L786) memakai `rows`. Keduanya meniru kesalahan adapter. Mock `fetchItems` yang **sudah** berada di sisi internal dialog memang harus memakai `rows`.

**Reproduksi terisolasi yang telah dijalankan.** PHP melalui `vendor/autoload.php` → `GridRequest('paginated',1,100,0,100)` → `GridPageResult` → `GridResponse::fromPage` dengan `GridCells` sintetis → JSON → mock HTTP 200 → adapter asli → `openSearchZoomModal` dengan `createZoomLookupFixture()` dari tes Node. Tiga PO, nama PT Alfa, PT Alfa, PT Beta, tanpa filter. Request `mode=paginated&per_page=100&page=1`. Tidak ada koneksi DB.

| Masukan ke adapter | Baris hasil pemetaan | Ringkasan dialog | OK |
|---|---:|---|---|
| JSON PHP asli dengan `data`, total 3 | 0 | Records 0-0 of 0 | Nonaktif |
| Kontrol eksperimen, hanya mengganti key `data` menjadi `rows` | 3 | Records 1-2 of 2 | Memilih PT Alfa |
| JSON dengan `data: []`, total 0 | 0 | Records 0-0 of 0 | Nonaktif |

Kontrol hanya mengisolasi penyebab. Pertahankan API PHP. Suite Zoom asli lulus 11/11. Dengan hanya dua key mock HTTP diubah menjadi `data` di memori, 9 lulus dan 2 gagal karena `rows[0]` tidak ada (`value` dan `cellMeta`). Ini membuktikan cacat adapter. Respons jaringan sesi pada gambar dan hasil browser setelah perbaikan belum diverifikasi.

## Batas dampak

| Sumber Zoom | Kontrak yang harus dipertahankan | Perlindungan |
|---|---|---|
| AG Grid server, termasuk PO Purchasing, [Shipments](../../resources/views/purchasing/shipments/index.blade.php#L18) dan [PO Supplier](../../resources/views/supplier/po/index.blade.php#L18) | `*.grid-data` → `data[]` berisi `cells` → `{columns, rows}` | Perbaiki satu adapter. Mode induk records, paginated atau infinite tetap meminta halaman pertama Zoom, maksimal 100 baris. |
| AG Grid local dan client quick find | `api.forEachNode`, abaikan pinned rows | Tanpa fetch. Periksa [penentuan isLocalFind](../../resources/js/grid/adasi-ag-commands.js#L88) dan [Blade](../../resources/views/components/ui/ag-grid.blade.php#L114). |
| Browse/Zoom utama, Zoom di dalam lookup, Advanced Export | [LookupRegistry::payload](../../app/Support/Ui/LookupRegistry.php#L2677) dan [ExportDocumentLookup](../../app/Support/Export/ExportDocumentLookup.php#L125) → `rows[]`, maks. 50 | [fetchLookupBlock](../../resources/js/lookup-modal-window.js#L118) menerima array, tetapi default ke kosong jika salah bentuk. [Lookup Search](../../resources/js/lookup-modal-search.js#L141) dapat mempertahankan data lama jika key salah. Ini risiko serupa, belum ada bukti endpoint ini mengirim key salah. |
| [Form PR](../../resources/js/pr-infor-form.js#L1067) dan [Inter-Supplier](../../resources/js/inter-supplier-offer-grid.js#L937) | Baris lokal → `{columns, rows}` | Uji pemilihan ulang. Jangan mengubah format internal [normalizeZoomPayload](../../resources/js/infor-search-zoom-model.js#L127). |

Pemindaian statis menemukan 62 tag `x-ui.ag-grid` di 54 template Blade dengan `data-url`, `command-bar` dan `searchable` literal. Ini kandidat yang berbagi jalur, bukan jumlah halaman yang telah dibuktikan gagal. Ulangi inventaris saat implementasi, termasuk URL dinamis dan pemanggil baru dengan `rg -n 'getZoomItems|buildAgGridZoomItemsFetcher|createInforSearchDialog' resources/js`. Jangan menyamakan Zoom pencarian dengan dialog Record Details atau MMT.

## Instruksi untuk setiap agent

Baca [AGENTS.md](../../AGENTS.md), [CLAUDE.md](../../CLAUDE.md), [framework Laravel](../../claudes-cognitive-framework-for-laravel-development.md), [DESIGN.md](../../DESIGN.md), instruksi direktori dan [context.md](../../context.md) bila menyentuh domain lokal. Jalankan `graphify query "buildAgGridZoomItemsFetcher GridResponse lookup-modal-search"` sebelum pencarian kode bila graph tersedia. Periksa `git status --short` dan diff. Pertahankan pekerjaan lokal, termasuk perubahan model PO dan CI. Lingkungan inspeksi tidak memiliki `gh`. Jangan migrasi, mengubah data aplikasi, konfigurasi, dependensi, policy, query bisnis, atau kontrak server.

Kerjakan setelah persetujuan implementasi. **Z1 → Z2**, **Z3 bisa paralel dengan Z1/Z2**, lalu **Z2 + Z3 → Z4**. Bagi kepemilikan file sesuai langkah. Hanya satu proses pengujian pada DB MySQL tes bersama. Tiap langkah dapat direview terpisah. Serahkan Z1 dan Z2 bersama agar suite yang sengaja merah tidak dirilis.

### [ ] Z1 · Reproduksi dan kontrak PHP–JS · agent pengujian, default · tanpa dependensi

- Miliki `tests/js/infor-search-zoom.test.mjs` dan bila perlu satu helper sintetis di `tests/Support/`. Ubah hanya mock **respons HTTP grid** di dua lokasi di atas menjadi `data`. Pertahankan assertion nilai mentah, format uang, metadata status, tanggal dan serialisasi filter.
- Tambahkan tes integrasi adapter → dialog dengan tiga PO sebagaimana reproduksi. Buat JSON dari serializer PHP sesungguhnya tanpa boot aplikasi atau query. Gunakan pola `execFileSync('php', ...)` di [po-progress-history.test.mjs](../../tests/js/po-progress-history.test.mjs#L52), input konstan, tanpa shell. CI Node sudah menyediakan PHP dan autoload Composer. Pastikan tes gagal bila kontrak PHP berubah. Jangan menambahkan alias `rows` ke respons.
- Uji supplier unik 2, nomor PO 3, All Fields 3, OK/Enter mengembalikan nilai, filter nama mempersempit hasil dan Clear Filters mengembalikannya. Simulasikan server yang menjawab sesuai query. Gunakan pula grid Shipments dengan `shipment_number` dan `supplier_name`. Pastikan `data: []` memberi empty state dan OK nonaktif, sedangkan JSON rusak, `{}`, `{rows: [...]}` atau `data` non-array memberi error dan Retry. Uji Retry dengan respons valid berikutnya.
- **Lulus tahap merah** bila `node --test tests/js/infor-search-zoom.test.mjs` gagal tepat pada kehilangan baris atau salah penanganan respons rusak, dengan kontrol lokal tetap lulus. Catat kegagalan dan teruskan ke Z2. Jika tidak merah, periksa perubahan kontrak sebelum melanjutkan. Rollback bersama Z2 dengan membatalkan hanya hunk tes milik langkah ini.

### [ ] Z2 · Pulihkan semua Search Zoom AG Grid server · agent frontend, default · setelah Z1

- Miliki `resources/js/grid/adasi-ag-search-dialog.js`. Pada cabang remote `buildAgGridZoomItemsFetcher`, setelah cek HTTP dan parsing JSON, validasi `Array.isArray(payload?.data)`. Gunakan `payload.data` sebagai `rawRows`. Jika tidak valid, lempar error generik ke penanganan [runFetch](../../resources/js/infor-search-zoom.js#L654) yang sudah menampilkan pesan terlokalisasi dan Retry. Jangan menerima `rows` sebagai cadangan, mengambil node lokal setelah error, atau memakai `pagination.total` untuk mengarang hasil.
- Jaga `isSafeGridUrl`, kredensial same-origin, handoff 401/419, abort dan urutan respons, `extraParams`, QBE, sort serta batas halaman. Jangan menampilkan data internal, URL aksi, isi respons mentah atau HTML. Pertahankan `resolveCellPayload`, pemetaan `cells/rawCells/cellMeta`, pilihan nilai, deduplikasi dan cabang lokal. Jangan memuat seluruh halaman atau menambah endpoint baru.
- Jalankan `node --test tests/js/infor-search-zoom.test.mjs tests/js/infor-search-dialog.test.mjs tests/js/adasi-ag-commands.test.mjs tests/js/adasi-ag-grid.test.mjs`. **Selesai** jika Z1 hijau, termasuk Retry dan grid kedua. Rollback hanya perubahan adapter beserta Z1 bila perlu, tanpa perubahan DB.

### [ ] Z3 · Cegah hasil kosong palsu pada lookup lain · agent frontend dan reviewer keamanan, tingkat tertinggi · mandiri

- Miliki `resources/js/lookup-modal-window.js`, `resources/js/lookup-modal-search.js` dan `tests/js/lookup-*.test.mjs`. Mulai dari baseline [lookup-modal-window.test.mjs](../../tests/js/lookup-modal-window.test.mjs#L262). Pada 9 file uji di Z4, 108/109 lulus sebelum perubahan. Mock `makeEl` tidak menyediakan `appendChild` yang dipakai [ikon QBE](../../resources/js/zoom-qbe-criteria.js#L223) atau `dataset` yang dipakai wrapper. Menambahkan dua kemampuan itu di memori membuat 16/16 tes file tersebut lulus. Perbaiki hanya mock, pertahankan assertion.
- Tulis tes merah pada dua pembaca respons lookup. `rows: []` valid. HTTP 200 dengan JSON rusak, `rows` hilang atau bukan array harus memicu error, termasuk ketika `state.rows` lama berisi pilihan. Pertahankan keberhasilan `rows` valid untuk entity lookup dan lookup dokumen ekspor. Jangan menerapkan pembacaan `data` milik AG Grid di sini.
- Validasi array di batas HTTP lookup. Pada Zoom bertingkat pastikan kesalahan format tidak tertelan oleh blok `catch` yang memakai baris lama. Pertahankan jalur lokal tanpa URL, penanganan jaringan yang ada, 401/419, serta mekanisme `Retry-After` 429 yang sudah ada pada lookup utama. Jangan longgarkan hak akses, filter konteks, batas 50, atau salin data lintas dialog. Uji reset/reopen, respons terlambat dan keberhasilan setelah error.
- Jalankan `node --test tests/js/lookup-modal-window.test.mjs tests/js/lookup-modal-rate-limit.test.mjs tests/js/lookup-proxy.test.mjs tests/js/pr-infor-lines.test.mjs tests/js/inter-supplier-offer-grid.test.mjs` dan tes lookup baru jika dipisahkan. **Selesai** jika hasil valid tetap dapat dipilih dan respons salah format tidak tampil kosong atau memakai baris lama. Rollback mandiri dengan membatalkan hanya hunk Z3.

### [ ] Z4 · Verifikasi lintas dialog dan review · reviewer independen, tingkat tertinggi · setelah Z2 dan Z3

Jalankan dari root di PowerShell. Sertakan file uji baru jika ada.

```powershell
node --test tests/js/infor-search-zoom.test.mjs tests/js/infor-search-dialog.test.mjs tests/js/adasi-ag-commands.test.mjs tests/js/adasi-ag-grid.test.mjs tests/js/lookup-modal-window.test.mjs tests/js/lookup-modal-rate-limit.test.mjs tests/js/lookup-proxy.test.mjs tests/js/pr-infor-lines.test.mjs tests/js/inter-supplier-offer-grid.test.mjs
npm.cmd run build
git diff --check
```

Untuk verifikasi Laravel, pastikan konfigurasi efektif termasuk cache dan DB_URL menunjuk MySQL `adasi_portal_test` eksklusif. Hanya jika aman, jalankan berurutan.

```powershell
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
php artisan test --filter='GridResponseContractTest|PurchasingPurchaseOrderStatusBadgeTest|LookupEndpointTest|ExportDocumentLookupTest|SupplierDataIsolationTest'
```

| Pemeriksaan browser dengan akun uji sah | Kriteria penerimaan |
|---|---|
| Purchasing → PO → Find → Supplier, lalu PO Number dan All Fields | Tanpa filter, cocokkan tiap field dengan nilai unik yang tidak kosong tanpa membedakan kapital. All Fields harus memuat seluruh `data.length` pada halaman yang diterima. Periksa header, OK/Enter, Cancel, Clear Filters di Zoom, OK dan Clear Fields di Find, refresh dan buka ulang. Tidak ada request ganda saat membuka. |
| Purchasing → Shipments dan Supplier → PO milik sendiri | Hasil ada untuk fixture valid. Filter, sort dan scope aktif tetap berlaku. Supplier tidak menerima PO milik akun lain. |
| Lookup biasa → Find → Zoom, Advanced Export → Zoom Pencarian, AG Grid local, baris PR, Inter-Supplier | Pilihan benar kembali ke field pemanggil, tanpa baris lama atau request grid pada sumber lokal. Cek locale ID dan EN. |
| Respons kosong sah, salah bentuk, gagal, tertunda dan sesi berakhir dengan mock | Bedakan kosong dari gagal, Retry berhasil pada Search Zoom, respons lama tidak menimpa hasil baru, tidak ada data lama yang bocor. |

**Selesai** setelah reviewer memeriksa diff, bukti merah → hijau, build dan matriks di atas. Catat yang terblokir secara eksplisit, pisahkan hasil otomatis dan browser. Simpan bukti UI yang disamarkan di `UI-REDESIGN-RESULT/` bila diperlukan. Jangan simpan cookie, token, nama supplier nyata atau payload penuh. Batas lama tetap berlaku, Zoom AG Grid menangani 100 baris pertama per query dan angka setelah deduplikasi dapat lebih kecil dari total server.

**Pemulihan dan perubahan rencana.** Jika ada regresi, tahan rilis, isolasi Z2 atau Z3, batalkan hanya perubahan terkait dan bangun ulang aset. Z4 tidak mengubah runtime. Jika kontrak berbeda pada checkout baru, catat bukti, tanggal, ID langkah, penanggung jawab, dependensi serta kriteria pengganti di sini sebelum memecah atau mengubah langkah. Jangan melewati tes merah atau review. Gate 2 memerlukan konfirmasi terpisah sebelum commit.

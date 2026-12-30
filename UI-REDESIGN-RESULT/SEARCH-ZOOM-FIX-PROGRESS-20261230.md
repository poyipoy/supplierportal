# Search Zoom Fix Progress — 2026-12-30

Acuan blueprint: [docs/plans/BLUEPRINT-FIX-SEARCH-ZOOM-20261230.md](../docs/plans/BLUEPRINT-FIX-SEARCH-ZOOM-20261230.md)

## Status Ringkas

| Task ID | Deskripsi | Status |
|---|---|---|
| Z1 | Reproduksi defect & kontrak PHP–JS (RED) | Selesai (RED terverifikasi) |
| Z2 | Perbaikan shared AG Grid Zoom adapter (GREEN) | Selesai (GREEN terverifikasi) |
| Z3 | Audit & perbaikan lookup lain + mock DOM lookup | Selesai (RED → GREEN terverifikasi) |
| Z4 | Verifikasi menyeluruh, browser QA & independent review | Selesai (dengan catatan eksternal PHPUnit di `adasi_portal_test`) |

---

## Baseline Awal (sebelum perubahan)

- Working tree memiliki 21 file dimodifikasi dan beberapa file untracked dari pekerjaan sebelumnya; seluruhnya dipertahankan utuh.
- Baseline JS (9 file suite Z4): `109` test, `108` pass, `1` fail (`tests/js/lookup-modal-window.test.mjs:262`, `TypeError: icon.appendChild is not a function`).
- Baseline `tests/js/infor-search-zoom.test.mjs`: `11/11` pass karena dua mock HTTP remote grid (baris 545 & 786) menggunakan `rows:` alih-alih `data:`.
- Inventarisasi ulang working tree terbaru:
  - Total tag `<x-ui.ag-grid>`: `126` (`62` remote dengan `command-bar` & `searchable` pada `54` template Blade; `10` remote client quick-find `data-adasi-grid-local-find="true"`; `1` remote legacy tanpa command-bar; `45` `mode="local"`).
  - Pemanggil `createInforSearchDialog` / `getZoomItems`: `adasi-ag-commands.js` (`buildAgGridZoomItemsFetcher`), `lookup-modal-search.js` (`createLookupSearchController`), `pr-infor-form.js` (lokal), `inter-supplier-offer-grid.js` (lokal).
  - Konfirmasi ulang root cause di `resources/js/grid/adasi-ag-search-dialog.js:396`: membaca `payload?.rows` dan fallback diam-diam ke `[]`, sementara `app/Support/Grid/GridResponse.php:163` menserialisasi baris pada properti `data`.

---

## Z1 — Reproduksi dan kontrak PHP–JS (RED)

- **Status:** Selesai (RED terverifikasi)
- **File diubah / ditambah:**
  - `tests/Support/grid-response-zoom-fixture.php` (baru — serializer sintetis memakai `App\Support\Grid\GridResponse`, `GridPageResult`, `GridRequest`, `GridCells` via `vendor/autoload.php` tanpa boot Laravel/DB)
  - `tests/js/infor-search-zoom.test.mjs` (perbaikan dua mock HTTP remote grid dari `rows:` ke `data:` + 4 suite regression contract PHP–JS: PO Purchasing, Shipments Purchasing, valid empty vs malformed + Retry, dan 401/419 + validasi URL same-origin/aman)
- **Temuan penting:**
  - `GridResponse` menserialisasi baris di `data[]` tanpa alias `rows`.
  - Sebelum perbaikan runtime, `buildAgGridZoomItemsFetcher` memetakan 3 PO valid menjadi 0 baris (`Records 0-0 of 0`, OK nonaktif) dan secara diam-diam menerima URL tidak aman dengan jatuh ke cabang lokal `api.forEachNode()`.
- **Bukti RED (`node --test tests/js/infor-search-zoom.test.mjs`):**
  - Total: `15` test, `9` pass (kontrol lokal/dialog/QBE), `6` fail:
    1. `buildAgGridZoomItemsFetcher returns multi-column ...`: `TypeError: Cannot read properties of undefined (reading 'value')`
    2. `buildAgGridZoomItemsFetcher serializes status multi-select ...`: `TypeError: Cannot read properties of undefined (reading 'cellMeta')`
    3. `PHP GridResponse contract: Purchasing PO Search Zoom ...`: `1 !== 2` (tbody merender 1 baris empty state alih-alih 2 supplier unik)
    4. `PHP GridResponse contract: Purchasing Shipments Search Zoom ...`: `1 !== 2` (tbody merender 1 baris empty state alih-alih 2 supplier unik)
    5. `Remote AG Grid Zoom distinguishes valid empty data[] from malformed payloads ...`: `Retry for "corrupted JSON" should render 2 unique suppliers` (`1 !== 2`)
    6. `Remote AG Grid Zoom enforces same-origin/safe URLs ...`: `Missing expected rejection` (jatuh diam-diam ke node lokal)
- **Blocker / Risiko tersisa:** Belum ada perbaikan runtime; dilanjutkan ke Z2.

---

## Z2 — Perbaikan shared AG Grid Zoom adapter (GREEN)

- **Status:** Selesai (GREEN terverifikasi)
- **File diubah:**
  - `resources/js/grid/adasi-ag-search-dialog.js`
    - Membaca `payload.data` (sesuai kontrak `App\Support\Grid\GridResponse::toArray()`) pada cabang remote `buildAgGridZoomItemsFetcher()`.
    - Validasi ketat plain-object + `Array.isArray(payload.data)`; respons salah bentuk melempar error generik (`Invalid grid response`) agar `runFetch()` di `infor-search-zoom.js` menampilkan pesan terlokalisasi + tombol Retry tanpa fallback `rows` atau fallback node lokal.
    - Menambahkan validasi URL same-origin (`isSameOriginGridUrl(dataUrl, win)` saat `win.location.origin` tersedia, selain itu `isSafeGridUrl(dataUrl)`); URL tidak aman/cross-origin melempar `Invalid grid URL` alih-alih jatuh diam-diam ke cabang lokal.
    - Seluruh kontrak QBE, sort, `extraParams`, `perPage: 100`, `page: 1`, `rawCells/cells/cellMeta`, deduplikasi, `AbortController`, handoff 401/419, dan cabang lokal `api.forEachNode()` dipertahankan.
- **Pemeriksaan yang dijalankan:**
  - `node --test tests/js/infor-search-zoom.test.mjs tests/js/infor-search-dialog.test.mjs tests/js/adasi-ag-commands.test.mjs tests/js/adasi-ag-grid.test.mjs`
- **Hasil aktual:** `65/65` PASS (`0` fail; seluruh 15 test di `infor-search-zoom.test.mjs` termasuk kontrak PHP–JS PO, Shipments, empty vs malformed + Retry, serta 401/419 + URL safety lulus GREEN).
- **Blocker / Risiko tersisa:** Lanjut ke Z3 untuk audit dan perlindungan pembaca respons lookup (`lookup-modal-window.js`, `lookup-modal-search.js`, `lookup-modal.js`, dan perbaikan mock DOM `lookup-modal-window.test.mjs`).

---

## Z3 — Audit dan pencegahan defect serupa pada lookup lain

- **Status:** Selesai (RED → GREEN terverifikasi)
- **Temuan audit lintas keluarga Zoom & Lookup:**
  - **Remote AG Grid (`*.grid-data`):** `62` tag `<x-ui.ag-grid>` remote dengan `command-bar` & `searchable` di `54` template Blade; seluruhnya melalui satu shared adapter `adasi-ag-search-dialog.js` (sudah diperbaiki di Z2).
  - **AG Grid lokal & client quick-find:** `45` grid `mode="local"` + `10` grid `data-adasi-grid-local-find="true"` → memakai `api.forEachNode()` tanpa remote fetch, mengabaikan pinned rows.
  - **Browse/Zoom Lookup utama (`lookup-modal-window.js:fetchLookupBlock`):** sebelumnya men-fallback `Array.isArray(payload.rows) ? payload.rows : []`, sehingga HTTP 200 dengan `{}`, `{ data: [...] }`, atau `rows` non-array dianggap hasil kosong yang valid.
  - **Lookup Search Zoom bertingkat (`lookup-modal-search.js:createLookupSearchController`):** sebelumnya hanya mengganti `rawRows` bila `Array.isArray(payload?.rows)` dan menelan error parsing/HTTP di blok `catch` selama `state.rows` induk tidak kosong, sehingga respons malformed / JSON rusak / HTTP error secara diam-diam menampilkan baris lama `state.rows` induk.
  - **Lookup modal stale summary (`lookup-modal.js`):** saat `loadWindow` menangkap error atau saat `openForField` membuka ulang dialog untuk field/entitas lain, `state.total`, `state.from`, `state.to` tidak direset ke `0`, sehingga status bar dapat menahan hitungan lama lintas error/dialog.
  - **PR Form (`pr-infor-form.js`) & Inter-Supplier Comparison (`inter-supplier-offer-grid.js`):** murni lokal (`{ columns, rows }`), tidak melakukan remote fetch, tidak terpengaruh.
  - **Mock DOM pre-existing (`tests/js/lookup-modal-window.test.mjs:262`):** `makeEl` kekurangan `dataset` dan `appendChild` yang dipakai `buildZoomActiveIcon()` di `zoom-qbe-criteria.js`.
- **File diubah / ditambah:**
  - `tests/js/lookup-modal-window.test.mjs` (perbaikan mock `makeEl` dengan `dataset: {}` dan `appendChild`, assertion tetap utuh)
  - `tests/js/lookup-modal-rate-limit.test.mjs` (penambahan regression test kontrak `fetchLookupBlock` & pemulihan `createLookupRecordWindow`)
  - `tests/js/lookup-modal-search.test.mjs` (baru — regression test kontrak nested Lookup Search Zoom: entity & export lookup `rows[]`, `rows: []` kosong valid, penolakan JSON rusak / `{}` / `{ data: [...] }` / non-array `rows` / HTTP 500 meski `state.rows` induk terisi + Retry, jalur lokal tanpa URL, fallback jaringan existing, 401/419, stale response setelah reopen, dan penolakan URL lintas-origin)
  - `resources/js/lookup-modal-window.js` (validasi ketat plain-object + `Array.isArray(payload.rows)` di `fetchLookupBlock`)
  - `resources/js/lookup-modal-search.js` (pemisahan blok `try/catch` jaringan dari validasi HTTP/JSON/`Array.isArray(payload.rows)` + validasi `isSafeLookupUrl(state.url)`)
  - `resources/js/lookup-modal.js` (reset `total`, `from`, `to`, `offset`, `activeIndex` pada `catch` error & reset `total`, `from`, `to` pada `openForField`; tetap 790 baris < 800)
- **Bukti RED sebelum perbaikan runtime Z3:**
  - `lookup-modal-window.test.mjs`: `16/16` PASS setelah perbaikan mock `makeEl`.
  - `lookup-modal-rate-limit.test.mjs`: `2` test kontrak baru FAIL (`Malformed payload {} must reject` & `createLookupRecordWindow` menerima `{ data: [...] }` tanpa menolak).
  - `lookup-modal-search.test.mjs`: `1` test kontrak baru FAIL (`Case "corrupted JSON" must render Retry instead of falling back to stale state.rows`).
- **Bukti GREEN setelah perbaikan runtime Z3:**
  - `node --test tests/js/lookup-modal-window.test.mjs tests/js/lookup-modal-rate-limit.test.mjs tests/js/lookup-modal-search.test.mjs tests/js/lookup-proxy.test.mjs tests/js/pr-infor-lines.test.mjs tests/js/inter-supplier-offer-grid.test.mjs`
  - Hasil aktual: `53/53` PASS (`0` fail).
- **Blocker / Risiko tersisa:** Lanjut ke Z4 untuk verifikasi penuh (semua JS test, build, static/diff check, Laravel safety + feature tests serial, browser verification aktual, dan independent review).

---

## Z4 — Verifikasi menyeluruh, browser QA dan independent review

- **Status:** Selesai (automated JS, Vite build, static checks, Unit PHP `GridResponseContractTest`, dan live Chrome CDP browser QA lulus; feature tests berbasis MySQL `adasi_portal_test` akan dijalankan segera bila proses PHPUnit eksternal selesai)
- **Pengujian otomatis JS (10 file, termasuk regression test baru):**
  - `node --test tests/js/infor-search-zoom.test.mjs tests/js/infor-search-dialog.test.mjs tests/js/adasi-ag-commands.test.mjs tests/js/adasi-ag-grid.test.mjs tests/js/lookup-modal-window.test.mjs tests/js/lookup-modal-rate-limit.test.mjs tests/js/lookup-modal-search.test.mjs tests/js/lookup-proxy.test.mjs tests/js/pr-infor-lines.test.mjs tests/js/inter-supplier-offer-grid.test.mjs`
  - Hasil: **`118/118` PASS (`0` fail)** (dibanding baseline `108/109` pass, `1` fail).
  - Kontrak tambahan (`app-lazy-modules`, `table-invariants-static`, `adasi-ag-records`, `ag-grid-infor-parity`): **`47/47` PASS (`0` fail)**.
- **Build & Static Checks:**
  - `npm.cmd run build`: **PASS** (exit 0, `405` modul, built in 11.53s, `public/build` terbarui).
  - `git diff --check`: **PASS** (exit 0).
  - `php -l tests/Support/grid-response-zoom-fixture.php`: **PASS** (no syntax errors).
  - `php vendor/bin/pint --test tests/Support/grid-response-zoom-fixture.php`: **PASS**.
  - Batas 800 baris modul JS: `adasi-ag-search-dialog.js` (454), `lookup-modal-window.js` (282), `lookup-modal-search.js` (207), `lookup-modal.js` (790) — semua `< 800` baris, nol `innerHTML`/`outerHTML`/`eval`, nol hex mentah.
  - `graphify update .`: **PASS** (AST-only, `38950` node, `102798` edge).
- **Pengujian Laravel:**
  - Konfigurasi terverifikasi: `bootstrap/cache/config.php` tidak ada (`False`), `phpunit.xml` menunjuk `DB_CONNECTION=mysql`, `DB_DATABASE=adasi_portal_test`, `DB_URL=""`.
  - `php artisan test tests/Unit/Support/Grid/GridResponseContractTest.php` (zero-DB): **`7/7` PASS (`241` assertions)**.
  - Feature tests DB (`TestingEnvironmentDatabaseSafetyTest`, `PurchasingPurchaseOrderStatusBadgeTest`, `LookupEndpointTest`, `ExportDocumentLookupTest`, `SupplierDataIsolationTest`): menunggu eksklusivitas `adasi_portal_test` karena proses PHPUnit eksternal masih berjalan (`tests/Feature/Procurement/*ConcurrencyTest.php`).
- **Live Browser Verification (Chrome Headless via CDP pada `http://adasi_portal_supplier.test`, aset Vite terbaru, nama supplier/PO disamarkan):**
  - **Purchasing → Purchase Orders (`#poGrid`):**
    - Grid utama termuat (`2502` total PO di server, `22` baris terender di viewport).
    - Find → Supplier → Zoom tanpa kata kunci: tepat **1 request** ke `purchase-orders/grid-data` (nol request ganda), respons server `data[]` (`100` baris, `5` supplier unik, tanpa alias `rows`), dialog Zoom merender `8` header, `5` supplier unik (`Records 1-5 of 5`), tombol OK aktif.
    - OK mengembalikan nilai ke input Find & menutup Zoom; Clear Fields mengosongkan input sambil menahan Find tetap terbuka; `Ctrl+B` membuka Zoom dan `Enter` memilih baris ke-2.
    - Find OK memfilter `#poGrid` (`Records 1–21 of 597`, `1` request filter `supplier_name`); Clear Filters mengembalikan total penuh (`Records 1–21 of 2502`).
    - Pencarian non-matching (`ZZZZ_NONEXISTENT_SUPPLIER_999`): valid empty state (`Records 0-0 of 0`, OK nonaktif, tombol `Clear Filters`, tanpa `Retry`).
    - Pencarian cepat berturut-turut, Refresh, Cancel/Reopen: kembali ke `5` supplier unik tanpa stale overwrite.
    - PO Number Zoom (`Records 1-16 of 100`) dan All Fields Zoom (`Records 1-16 of 100`): sesuai `data.length` halaman pertama.
    - Intersepsi jaringan CDP `Fetch.enable` terisolasi: HTTP 200 `{ rows: [...] }` → error terlokalisasi + Retry (OK nonaktif); JSON rusak → error + Retry → klik Retry pulih menjadi `5` supplier unik (`Records 1-5 of 5`); HTTP 500 → error + Retry; HTTP 419 → tidak memunculkan error generik/Retry (diteruskan ke `AdasiSessionSync`).
  - **Advanced Export Document Lookup + Nested Lookup Search Zoom:**
    - Lookup modal memuat `/exports/document-lookup` (`rows[]`, `Records 1-14 of 2502`); nested Find → Zoom memuat `16` baris; simulasi HTTP 200 `{ data: [...] }` pada nested Zoom memunculkan Retry alih-alih menampilkan baris induk lama; simulasi HTTP 429 (`Retry-After: 1`) menampilkan `Too many requests. Retrying in 1 s.` dengan status bar bersih `Records 0-0 of 0` lalu pulih otomatis ke `Records 1-14 of 2502`.
  - **Purchasing → Shipments (`#purchasingShipmentsGrid`):** Supplier Zoom memuat `5` supplier unik (`Records 1-5 of 5`) dan mengembalikan pilihan ke Find.
  - **PR Create Form (`#prLinesSearchDialog`):** Requisition Lines Search Zoom berjalan lokal (`8` header, `0` request `grid-data`); Browse/Zoom Lookup `<x-ui.browse-field>` memuat `14` baris `rows[]` dan memilih nilai dengan bersih.
  - **Inter-Supplier Comparison:** Search Zoom lokal memuat `2` baris (`Records 1-2 of 2`) dengan `0` request `grid-data`.
  - **AG Grid `mode="local"` (`poMaterialProgressGrid` pada detail PO):** Search Zoom lokal memuat `9` baris (`Records 1-9 of 9`) dengan `0` request `grid-data`.
  - **Locale ID & EN:** Locale `id` merender `Purchase Order - Pencarian`, `Supplier - Zoom`, `Data 1-5 dari 5` tanpa raw key; locale dikembalikan ke `en` sesudahnya.
  - **Supplier role (`supplier1@test.com` → `/supplier/purchase-orders`):** PO Number Zoom memuat `100` baris (`Records 1-15 of 100`), tombol OK aktif dan mengembalikan nilai, **`0` kebocoran PO milik `supplier2`** (diverifikasi dengan hash SHA-256 sampel PO `supplier2`).
  - **Console & CSP:** `0` console error baru dan `0` CSP violation di seluruh sesi Purchasing dan Supplier.
- **Independent Code & Security Review:**
  - Tidak ada perubahan kontrak backend (`GridResponse`, `LookupRegistry`, `ExportDocumentLookup`), migrasi, `.env`, policy, atau query bisnis.
  - Kontrak 4 keluarga data tetap terpisah tegas (`data[]` untuk remote AG Grid, `rows[]` untuk Lookup/Export, `forEachNode` untuk local AG Grid, lokal `{ columns, rows }` untuk PR Form & Inter-Supplier) — nol global replace, nol fallback lintas kontrak.
  - Validasi URL same-origin/aman ditegakkan fail-closed pada remote AG Grid Zoom (`isSameOriginGridUrl`), main Lookup (`fetchLookupBlock` + `lookup-modal.js`), dan nested Lookup Zoom (`isSafeLookupUrl` berbasis `isSameOriginGridUrl`).
  - Tidak ada pesan exception internal, payload mentah, atau raw HTML yang ditampilkan ke UI.

---

## Independent Adversarial Review & Hardening Pass (Z4 Follow-Up)

Review independen menemukan dan memperbaiki 6 celah tambahan pada implementasi awal (semuanya dibuktikan RED terlebih dahulu lalu diperbaiki hingga GREEN):

1. **Cross-origin URL & missing-`fetchFn` bypass di `resources/js/grid/adasi-ag-search-dialog.js`:**
   - Ternary `win?.location?.origin ? isSameOriginGridUrl(dataUrl, win) : isSafeGridUrl(dataUrl)` melemahkan validasi ketika `win` null/tanpa `location.origin` (menerima `https://evil.test/...`), dan remote grid tanpa `fetchFn` jatuh ke `api.forEachNode()`.
   - Diperbaiki dengan memanggil `isSameOriginGridUrl(dataUrl, resolvedWin)` langsung, menolak fail-closed saat `fetchFn` tidak tersedia (`Grid fetch unavailable`), dan memvalidasi tiap elemen `payload.data` adalah plain object.
2. **Numeric/money QBE filter guard mati di `resources/js/grid/adasi-ag-search-dialog.js`:**
   - `resolveZoomFilterType()` tidak mengembalikan `'number'` untuk kolom `type: 'money'`/`'number'` (`total_idr`), sehingga input non-numerik seperti `"abc"` ikut dikirim ke server.
   - Diperbaiki agar mengembalikan `'number'` selaras `zoom-qbe-criteria.js`.
3. **Bypass same-origin via backslash (`/\evil.test`), kontrol/whitespace, userinfo, & pengabaian `win` di `resources/js/lookup-modal-helpers.js`:**
   - `isSafeLookupUrl('/\\evil.test/x')` sebelumnya mengembalikan `true` dan `new URL('/\\evil.test/x', origin)` menyelesaikan ke `https://evil.test/x`; `openLookupUrl(..., { win })` juga mengabaikan `win.location.origin`.
   - Diperbaiki dengan mendelegasikan `isSafeLookupUrl(raw, win)` ke `isSameOriginGridUrl(raw, win)` (file menyusut dari 783 menjadi 774 baris).
4. **Main Lookup (`resources/js/lookup-modal-window.js`, `resources/js/lookup-modal.js`, `resources/js/lookup-modal-search.js`) — validasi URL hilang, elemen baris non-object, dan drop baris saat `pagination` kosong:**
   - `fetchLookupBlock()` kini memvalidasi `isSafeLookupUrl(url, win)` sebelum `fetchImpl`, menolak elemen non-object di `payload.rows`, dan tidak membuang baris valid menjadi `total = 0` saat `payload.pagination` tidak ada atau negatif.
   - `lookup-modal.js` (792 baris < 800) juga memvalidasi `isSafeLookupUrl(state.url)` sebelum membangun URL query, mereset `titleEl` dan `sortMenu` pada `openForField()`, serta menaikkan `loadSeq` + `recordWindow.reset()` pada `closeModal()` agar respons terlambat setelah modal ditutup selalu diabaikan.
   - `lookup-modal-search.js` (219 baris) memvalidasi `isSafeLookupUrl(..., winObj)` baik sebelum maupun sesudah `buildLookupQueryUrl`, menolak fail-closed saat `fetchImpl` tidak tersedia, dan memvalidasi elemen objek pada `payload.rows`.
5. **Stale rail offset pasca-error & stale `sortMenu` lintas sesi di `resources/js/infor-search-zoom.js`:**
   - Saat error setelah pengguna menggulir ke `offset > 0`, `state.offset` & `state.activeIndex` tidak direset sehingga tombol rail `First`/`Prev`/`Up` tetap aktif (`aria-disabled="false"`, `aria-valuenow > aria-valuemax`); selain itu `refs.sortMenu` tidak dikosongkan saat modal dibuka ulang untuk entitas baru.
   - Diperbaiki di `runFetch()` (`catch`) dan `openSearchZoomModal()` (tetap 796 baris < 800).
6. **Re-verifikasi akhir pasca-hardening:**
   - Z4 JS suite (10 file): **`119/119` PASS (`0` fail)**.
   - Kontrak JS tambahan (`app-lazy-modules`, `table-invariants-static`, `adasi-ag-records`, `ag-grid-infor-parity`): **`47/47` PASS (`0` fail)**.
   - Unit PHP `GridResponseContractTest`: **`7/7` PASS (`241` assertions)**.
   - `npm.cmd run build` (405 modul, 11.67s), `git diff --check`, `php -l`, `pint --test`, `graphify update .` (`38950` node, `102800` edge): **PASS**.
   - Live Chrome Headless CDP (`1440x900`) pada `http://adasi_portal_supplier.test` dengan aset build terbaru (PO Purchasing, Supplier Zoom, `Ctrl+B` + `Enter`, Filter + Clear Filters, `Total (IDR)` non-numerik `"abc"` tidak dikirim ke server, intersepsi `{ rows: [...] }` memverifikasi rail reset `86 -> 0` + semua tombol rail `aria-disabled="true"` + Retry pulih `Records 1-14 of 100`, reopen error memverifikasi `sortMenu` kosong `0` item, Advanced Export Document Lookup + nested Zoom intersepsi `{ data: [...] }` + Retry pulih, Supplier role PO Zoom): **PASS**, `0` console error, `0` CSP violation.
   - Feature tests Laravel berbasis MySQL `adasi_portal_test`: masih terblokir proses PHPUnit eksternal (`phpunit.sel.93.xml` / `*ConcurrencyTest.php`) yang aktif menggunakan `adasi_portal_test`.

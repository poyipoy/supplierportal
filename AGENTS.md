# AGENTS.md — ADASI Portal Supplier

> Baca file ini sepenuhnya sebelum menulis satu baris kode pun.

> Diselaraskan dengan working tree repositori pada **28 September 2026**, termasuk migrasi sampai `2026_09_25_000002`. Keberadaan migrasi bukan bukti sudah diterapkan pada database lokal, staging, atau produksi.
>
> Diperbarui **8 Oktober 2026** untuk perubahan sesudahnya (migrasi sampai `2026_10_07_000003`): preferensi user dan lokalisasi, Advanced Export, UoM pada GR, kanonikalisasi tipe klaim GA, pencabutan `refund_reference`, penghapusan draft DRP oleh role GA, serta (migrasi `2026_10_08_000002`–`000003`) kuesioner & Company Profile registrasi supplier dan aturan berkas tidak hilang saat validasi gagal. **9 Oktober 2026:** fitur Supplier Audit (migrasi `2026_10_09_000001`–`000002`), lihat bagian "Supplier Audit". Bagian yang tidak menyebut perubahan itu terakhir dicocokkan penuh pada 28 September.
>
> **2 November 2026:** dicocokkan dengan `master` (migrasi sampai `2026_10_19_172830`, tabel `oauth_*` Passport): Gate 2 procurement (logistics terms PR/PO, ordered line dan spec acceptance pada award, event award, sinkronisasi dokumen PO dengan Shipment; migrasi `2026_10_14_000002`–`000005`), jumlah policy dan model hashid, serta tautan ke [DESIGN.md](DESIGN.md). Perubahan working tree yang belum di-commit tidak dicatat sebagai fakta.
>
> **17 November 2026 (diselaraskan dengan perubahan working tree aktif):** mendokumentasikan `WorkspaceShell` + cache prarendering embed sekali pakai (`WrapWorkspaceShell`), navigasi tab *render-first* dengan ambang loader `2500 ms` (`SHOW_DELAY = 2500`), Auth Splash pasca-login instan via handshake `X-Auth-Splash-Client`, animasi fade-in konten terpusat `500 ms` (`.ui-page-fade` / `workspace-panel-enter`), serta optimasi performa (`ReferencePriceResolver::preload()`, memoization history inter-supplier, cache ringkasan `vs-best` terfilter, lazy `po-document-upload`, dan ringkas payload `JsTranslations` < 16 KiB).
>
> **25 November 2026:** pelepasan 100% jQuery 4.1.0 dan Bootstrap 5 (`bootstrap.min.css`, `bootstrap.bundle.min.js`, `dataTables.bootstrap5`, seluruh variabel `--bs-*`, serta utilitas/komponen Bootstrap non-PDF): UI kini berjalan di atas Minimal ADASI Document Foundation (`resources/css/app.css` & `auth.css`), utilitas `tw:*` + sistem komponen `x-ui.*` / `.ui-*`, kontrol natif web standar (`AdasiModal` `<dialog>`, `AdasiDropdown` Popover API + CSS Anchor Positioning, `AdasiTooltip` WCAG 1.4.13, `AdasiTabs` roving `tabindex`, `#chatDrawer` `<aside role="dialog">`, Alpine `x-show`).
>
> **7 Desember 2026 (Infor LN Enterprise Table Standardization):** standardisasi penuh seluruh tabel operasional dan penghapusan total `yajra/laravel-datatables-oracle`, DataTables 3.x CDN (`cdn.datatables.net`), `app/Support/DataTables/*`, `resources/js/datatables-{skin,events}.js`, serta seluruh route `*.data` / `*.data-*` lama. Tabel operasional volume tinggi kini berjalan di atas **AG Grid Community `36.3.0`** (lazy dynamic chunk di `resources/js/grid/`, nol di entry `app-*.js`, nol `innerHTML`), kontrak backend JSON terstruktur bebas-HTML **`App\Support\Grid\*`** (`*.grid-data`, `no-store`, `JSON_HEX_TAG`, `GridColumn::SENSITIVE_COLUMNS`, QBE multi-kolom & multi-sort maks. 3 kolom), komponen **`<x-ui.ag-grid>`** + **`<x-ui.splitter>`** (MMT split workspace), personalisasi kolom & tampilan tersimpan **`UserTableView`** (`user_table_views`, `UserTableViewPolicy`, `TableViewRegistry`), matriks form input Tier 3 **`AdasiMatrixGrid`** (`resources/js/grid/adasi-matrix-grid.js`), serta **`<x-ui.data-table>`** untuk daftar ringan/detail. Seluruh tabel 2-baris (Class A stacked cells) memakai tier tinggi baris khusus `STACKED_ROW_HEIGHTS` (`[52, 48, 44, 40, 36]px`) tanpa mengecilkan tipografi dan mempertahankan lantai sentuh WCAG `>= 24px`.
>
> **9 Desember 2026 (Infor LN Flush Session Workspace & Grid Conversion P0-P6):** permukaan workspace standar beralih ke mode **Flush Session** (`UI_FLUSH_LAYOUT_ENABLED=true`, `App\Support\Ui\Surface::flush()`, `<html data-surface="flush">`, CSS terisolasi `@media screen` di `resources/css/flush/*.css`, cabang `card` flag-off tetap byte-identik). Seluruh 18 halaman daftar operasional berdiri sendiri (announcements, exchange rates, conversations, export history, departments, audit/approval queues, vendor/supplier requests, price/quotation/request histories, local-supplier information, maintenance) kini memakai **Tier 1 `<x-ui.ag-grid>` + `*.grid-data`** (termasuk anggota `departments/show`); 12 sub-tabel detail terbatas dan 6 satelit MMT memakai **`<x-ui.ag-grid variant="detail" mode="local">`** (`App\Support\Grid\LocalGridRows`, cap 500 / maks. keras 2000, `adasi-ag-local.js` + `adasi-ag-local-match.js`); kolom panah drill-down (`drill-action="detail"`, `adasi-ag-drill.js`) diadopsi lintas grid; `<x-ui.page-header>` mendukung slot overflow `<x-slot:menu>`, `<x-ui.server-tab-nav>` (`ServerTabNav`) menggantikan strip tab manual, form memakai `.ui-field-grid` berbasis container query, dan jaring pengaman gutter sementara di `canvas.css` telah dicabut serta dikunci tes statis `tests/js/flush-surface-css.test.mjs`.

> **10 Desember 2026 (Infor LN UI Parity: Universal Checkboxes, Adaptive Toolbar, Corner Filter, 6-Button Scrollbar, Invoice 360 Workbench, PR Form `tdpur2600m000`, Browse/Zoom Lookup Modal):** pada permukaan Flush (`Surface::flush()`), seluruh grid `<x-ui.ag-grid>` (mode `records`, `paginated`, dan `local`) memakai checkbox baris persisten berbasis ID (`adasi-ag-bulk.js`, termasuk di mode `records` saat jendela bergeser, tanpa memicu muat satelit MMT), mewajibkan kolom `[Checkbox, Drill Arrow]` paling kiri dan di-pin kiri sementara kolom data utama tidak di-pin default (`pinSchema: 2`), mendemosi sel tautan primer menjadi teks biasa bila `drill-action` tersedia (tautan dokumen sekunder non-drill tetap aktif), menghapus kolom `Actions` per baris (seluruh operasi baris digerakkan toolbar via `adasi-ag-row-commands.js` hanya dari `row.actions[]` terotorisasi server + fallback double-click/`Enter`), memindahkan tombol toggle Filter Row ke pojok kanan atas di atas scrollbar vertikal (`adasi-ag-corner-filter.js`, klik kiri toggle QBE, klik kanan menu filter), menerapkan scrollbar vertikal 6 tombol Infor LN (`First Record`, `Previous Record(s)`, `Previous Record`, `Next Record`, `Next Record(s)`, `Last Record`, `aria-disabled` + tooltip kiri) secara menyeluruh ke semua grid Flush (`adasi-ag-scrollbar.js`), scrollbar garis PR, dan dialog Zoom (`<x-ui.lookup-modal>`), menyatukan ringkasan seleksi ke `.ui-ag-statusbar` bawah dengan aksi massal inline di kanan `Actions`, melengkapi item menu toolbar Infor LN (`Save & Exit`, `Save`, `Revert`, `New`, `Duplicate`, `Delete`, `Refresh`, `Print/Export CSV`, `Find`, `Document Chain`, `Bookmark`, `Favorite`, `Text/Notes`, `Views`, `References`, `Actions`, `Help ?`, `Settings`), memperluas filter QBE ke 22 kolom operasional + 6 kolom lokal, mengonversi Finance Invoice Register (`finance.invoices.index`) menjadi 2-section `<x-ui.workbench-360>` (`cisli3600m000`, `InvoiceWorkbenchSummaryService` + `GET /finance/invoices/summary`, tanpa kode perusahaan `0520`, tanpa "Show data as table" di chart register, heading section 17px-18px bold non-uppercase, `<x-ui.splitter>` + 4 tab antrean, nama menu sidebar tetap), mendesain ulang Create/Edit PR (`purchasing/pr/{create,edit}.blade.php`) mengikuti pola `tdpur2600m000`, dan menyediakan field browse/zoom reusable `<x-ui.browse-field>` + `<x-ui.lookup-modal>` (`GET /ui/lookups/{entity}` lewat `LookupRegistry` & `LookupController`) pada filter Invoice Register, form PR, audit supplier, master pengadaan lokal, laporan, histori harga supplier, dan form master karyawan GA.

> **File ini adalah satu-satunya sumber fakta proyek untuk semua agent.** [CLAUDE.md](CLAUDE.md) meng-import file ini (`@AGENTS.md`) dan hanya menambahkan *quick reference* berbahasa Inggris berupa ringkasan/penunjuk, tanpa fakta baru; file ini menang bila keduanya berbeda. Perubahan aturan, skema, atau konvensi ditulis **di sini**, satu kali.

## Inisialisasi Konteks dan Cara Kerja

Sebelum merencanakan, menganalisis, mengubah, atau mereview kode pada setiap task baru:

1. Baca `AGENTS.md` dan [claudes-cognitive-framework-for-laravel-development.md](claudes-cognitive-framework-for-laravel-development.md) sepenuhnya. [CLAUDE.md](CLAUDE.md) meng-import file ini dan hanya memuat ringkasan penunjuk (dimuat otomatis oleh Claude Code). Jika file tidak ada, nyatakan dan lanjutkan dengan panduan yang tersedia.
2. Cari `AGENTS.md` yang lebih spesifik pada direktori yang disentuh. Untuk Local Supplier, GA, vendor master, atau payment engine, baca [context.md](context.md) sebagai kontrak domain tambahan. Untuk pekerjaan UI (Blade, CSS, JS tampilan), baca [DESIGN.md](DESIGN.md): token, komponen `x-ui.*`, pola halaman, dan drift desain yang diketahui.
3. Cocokkan dokumentasi dengan routes, middleware, requests, policies, models, migrations, services, konfigurasi, dan tests yang terlibat. Framework kognitif adalah metodologi, bukan sumber fakta skema atau versi proyek.
4. Periksa `git status` dan diff awal. Pertahankan perubahan pengguna yang sudah ada; jangan melakukan commit, push, reset, clean, atau mutasi database tanpa instruksi yang sesuai.

Prioritas: aturan platform → instruksi eksplisit pengguna → `AGENTS.md` paling spesifik (direktori yang disentuh) → `AGENTS.md` root → [context.md](context.md) untuk detail Local Supplier/GA/payment (punya drift yang diketahui, lihat akhir bagian Local Supplier) → framework kognitif → konvensi umum Laravel. **Kode, migrasi, dan tes adalah sumber kebenaran akhir.** Bila dokumentasi bertentangan dengan implementasi, verifikasi ke sumber itu dan laporkan perbedaan yang material.

Pilih perubahan terkecil yang memenuhi kebutuhan. Pertahankan kontrak route, selector JavaScript, public model methods, otorisasi, snapshot keuangan, dan histori. Jangan menambah layer repository/service/interface, package, atau migrasi hanya untuk merapikan arsitektur. Pisahkan hasil **diinspeksi**, **diverifikasi lewat eksekusi**, **inferensi**, dan **belum diverifikasi** saat melaporkan pekerjaan.

Aturan kerja tambahan:

- Pahami misi sebelum mengedit dan nyatakan ulang cakupannya bila ambigu. Baca file terdampak, pemanggilnya, dan tesnya; repo ini punya konvensi yang tidak standar Laravel, jadi asumsi Laravel bawaan sering salah.
- Ikuti pola yang sudah dipakai modul yang disentuh dan pertahankan business logic kecuali misi memintanya diubah.
- Batasi perubahan pada misi: tanpa refactor oportunistik, pembersihan modul lain, atau rename yang merambat. Jangan mengganti arsitektur yang berfungsi hanya karena alternatifnya tampak lebih rapi.
- Pertahankan kompatibilitas route, nama route, kolom DB, dan public model methods; view dan JS yang ada bergantung padanya.
- Jangan menambah package kecuali kemampuan yang ada benar-benar tidak cukup. Bila terpaksa, pertimbangkan dampak bundle/CDN/provider (`bootstrap/providers.php`)/publish config, pin versi eksak, dan jelaskan alasannya. Utamakan yang sudah ada: Laravel Excel, dompdf, AG Grid Community (`ag-grid-community`), hashids, google2fa, blade-lucide-icons, Alpine, Chart.js, SweetAlert2, `cally`.
- Sebutkan apa yang diverifikasi setelah implementasi dan apa yang tidak bisa diverifikasi.

---

## Tentang Proyek

**Nama Sistem:** ADASI Portal Supplier  
**Perusahaan Mitra:** PT. Astra Daido Steel Indonesia (ADASI)  
**Jenis:** Portal pengadaan dan pembayaran dengan dua core pada auth dan UI shell bersama.
**Tujuan:** Mendigitalisasi pengadaan Impor, pengelolaan Local Supplier, invoice lokal, reimbursement GA, dan pembayaran melalui DRP.

| Core | Alur utama | Batas domain |
|---|---|---|
| **Import Procurement** | Period → PR → invitation → quotation → item award / konsolidasi PO → shipment → QC → material claim | Material, HS code, berat, kurs snapshot; UI English-first |
| **Local Supplier & Payment** | Local PO/GR → invoice → penerimaan fisik kasir → verifikasi A/B → DRP → Voucher Bayar → settlement; GA claim masuk payment engine yang sama | IDR, vendor master, pajak, rekening, reimbursement; UI Indonesian-first |

Keduanya berbagi `users`, notifikasi, export, dan design system. Jangan menyamakan `PurchaseOrder` Impor dengan `LocalPurchaseOrder`, atau memaksakan workflow dan aturan dokumen satu core ke core lainnya.

---

## Tech Stack

| Layer | Teknologi |
|---|---|
| Backend | PHP `^8.2` + Laravel `^12.0` (lihat `composer.json` dan `composer.lock`) |
| Frontend | Blade Template + Tailwind CSS 4 utilities (prefix `tw:`) + design system ADASI (`x-ui.*` / `.ui-*`) + Minimal ADASI Document Foundation |
| Database | MySQL (Laragon untuk dev) |
| Interaktivitas | Vanilla ES Modules + Fetch API + `@alpinejs/csp` 3.17.6 + AG Grid Community 36.3.0 (lazy ES module, tanpa jQuery, tanpa Bootstrap, tanpa DataTables) |
| Realtime | Pusher Channels melalui Laravel Echo; polling unread-count 30 detik sebagai fallback |
| Grafik | Chart.js (di-load per halaman via CDN) |
| Export Excel | Laravel Excel (Maatwebsite) — export data operasional async lewat queue `exports`; template import tetap direct download |
| PDF / QR | Laravel Dompdf + `chillerlan/php-qrcode`; receipt menggunakan verifikasi signature |
| Email | Laravel Mail + SMTP |
| Auth | Laravel built-in Auth + Middleware RBAC + 2FA (google2fa) + Turnstile |
| Lokalisasi | `lang/en` dan `lang/id`; bahasa dipilih per user (lihat bagian Lokalisasi dan Preferensi Tampilan) |

Aplikasi ini server-rendered Blade tanpa API layer. Satu-satunya endpoint JSON adalah feed AG Grid (`*.grid-data`), manajemen saved views (`table-views.*`), polling status export, badge notifikasi/chat, katalog kolom export, dan beberapa endpoint search/preview/satellite.

---

## Role Pengguna

> Route operasional **WAJIB** diproteksi auth, role, dan scope/policy yang sesuai. Route publik yang disengaja (login, registrasi, verifikasi receipt) mengikuti proteksi khususnya.

| Role | Deskripsi |
|---|---|
| `admin` | Kelola user, kurs, master, audit, serta modul yang secara eksplisit menerima role admin |
| `purchasing` | PR, penawaran, PO Impor, shipment, klaim; Local PO/GR, DRP Purchasing, review registrasi/vendor sesuai route; kelola Master Material & HS Code (termasuk hapus terjaga bila tidak direferensikan), Master Harga Referensi, serta Kurs (Exchange Rates) |
| `supplier` | Portal Impor dan/atau Local Supplier menurut scope — **hanya data milik sendiri** |
| `qc` | Input hasil inspeksi material, tentukan OK / NG |
| `finance` | Penerimaan fisik invoice, verifikasi, DRP, voucher, settlement/refund, vendor master, Local PO/GR |
| `ga` | Employee master, pengajuan/revisi reimbursement claim, dan basic verification. Batch DRP GA dibuat oleh Finance (`finance.drp.ga*`), bukan role `ga` |
| `accounting` | Role legacy pada jalur kompatibilitas `accounting.*`; jangan dianggap memiliki seluruh akses `finance.*` |

`users.role` adalah enum MySQL; tidak ada permissions package. `RoleMiddleware` memeriksa daftar role secara eksplisit—admin tidak otomatis melewati route yang tidak menyebutnya. Migrasi `2026_09_11_000001` memindahkan user accounting yang ada ke finance sambil mempertahankan nilai enum accounting.

Menu sidebar per role berasal dari `config/menu_registry.php` yang disalin ke tabel `menus`. Rilis yang mengubah registry wajib menjalankan `php artisan menu:sync` (idempoten; menu yang dihapus dinonaktifkan, izin yang diatur admin tidak ditimpa). Sampai itu dijalankan, `MenuAccessService::filterDynamicGates()` melewati baris menu yang route-nya sudah tidak ada.

### Scope Supplier dan Registrasi

- `supplier_scopes` memetakan `supplier_id → users.id` ke `import` dan/atau `local`. Gunakan `User::importEligible()`, `localEligible()`, `isImportEligible()`, atau `isLocalEligible()`; eligibility memeriksa role, `is_active`, `account_status = ACTIVE`, dan scope.
- Portal Impor memakai `supplier.scope:import`; Local Supplier memakai `supplier.scope:local`. `SupplierScopeMiddleware` menyimpan scope ke `session('supplier_context')`. Landing page dan menu menggunakan `PortalContext`; supplier dengan dua scope memilih konteks jika belum ada konteks valid.
- `EnforceSupplierDomain` selalu aktif di stack web dan menjaga shared endpoints antar core: user finance/accounting (`isLocalOperator()`) mendapat 403 pada `attachments.*`, `conversations.*`, dan `shared.pdf.*`; supplier tanpa scope `import` mendapat 403 pada `exports.*`, `supplier.*`, dan endpoint shell Impor yang sama. Attachment `LocalPurchaseOrder`, `SupplierOverpaymentRefund`, dan `SupplierAudit` memiliki pengecualian domain pada `attachments.show` yang tetap memerlukan `AttachmentPolicy`; pertahankan ketiganya.
- Registrasi publik (`/supplier/register`) khusus untuk **Local Supplier** melalui `SupplierRegistrationService`: akun awal `PENDING` dan tidak aktif, revisi membuat attempt baru, dan approval melalui `supplier-registrations.approve` mengaktifkan akun serta menetapkan scope `local` secara otomatis (`ApproveRegistrationRequest` menolak scope `import` pada endpoint publik). Status akun (`PENDING`, `REVISION`, `ACTIVE`, `REJECTED`) berbeda dari status attempt (`PENDING`, `REVISION`, `APPROVED`, `REJECTED`).
- **Import Supplier** didaftarkan langsung oleh Purchasing/Admin melalui `purchasing.import-suppliers.create` / `store` (`VendorChangeRequestService::registerImportSupplier`) dengan input awal minimalis (`company_name`, `email`, `password` minimal 12 karakter): akun langsung `ACTIVE` (`is_active = true`), scope `import`, dan `must_change_password = true`. Detail profil perusahaan (`address`, `phone`, `category`) serta PIC (`pic_name`, `pic_email`, `pic_phone`) dilengkapi kemudian baik langsung oleh Purchasing (`purchasing.import-suppliers.contact.update`) maupun melalui usulan Import Supplier di `supplier.company-profile.show` yang direview Purchasing (`SupplierChangeRequest::TYPE_CONTACT`). Penambahan dual-scope (`import` + `local`) pada akun existing tetap melalui `Admin -> Users`.
- Wizard registrasi 5 langkah: Akun & Profil → Kuesioner Kualitas & Kepatuhan → Legalitas/PIC/Bank → Dokumen → Tinjau. Kuesioner (6 pertanyaan Ya/Tidak) didefinisikan **hanya** di `App\Support\SupplierComplianceQuestionnaire` (key, jawaban yang diharapkan, rules, normalisasi); wajib dijawab tetapi **tidak memblokir** pengiriman. Jawaban yang menyimpang dari harapan hanya ditandai untuk reviewer. Jawaban disimpan di `suppliers.compliance_questionnaire` dan disalin ke `submission_snapshot` attempt.
- Password registrasi memakai `SupplierRegistrationRequest::registrationPasswordRule()` (8–255 karakter, huruf besar dan kecil, angka, simbol, dan konfirmasi cocok). Akun internal dan ganti password memakai `Password::defaults()` (minimum default 12 karakter). Di produksi, keduanya memakai pemeriksaan password bocor Laravel `uncompromised()` saat `auth_security.password.uncompromised_in_production` aktif (default aktif, ambang `uncompromised_threshold` 3). Checklist JS di `auth/supplier-register.blade.php` mengikuti aturan panjang, komposisi, dan konfirmasi registrasi. Pemeriksaan kebocoran hanya dilakukan di server. Tes registrasi produksi memakai tiruan `UncompromisedVerifier` tanpa menghubungi layanan eksternal.
- Pelacakan registrasi memakai reference/access key dan `registration.session`, bukan login operasional. Review dilindungi `role:admin,finance,purchasing`. Pertahankan validasi duplikasi email/NIB/NPWP, dokumen private, audit, dan pembatasan akses dokumen ke attempt terkait.
- Setelah APPROVED/REJECTED, `revoked_at` tetap mencabut hak workflow. Kedua metode pelacakan masih boleh melihat hasil final melalui `supplier.registration.status`, termasuk akses existing yang dicabut saat keputusan final; hanya nomor registrasi, status, tanggal keputusan, alasan penolakan, dan tautan login/daftar ulang yang ditampilkan. Edit/resubmit/download ditolak backend. Kode akses tetap mengikuti expiry 30 hari; email/password yang benar boleh memperpanjang expiry tanpa menghapus `revoked_at`. Binding user/reference dan attempt terbaru diperiksa ulang; referensi/sesi siklus lama tidak membuka siklus baru. Pending/revision yang dicabut tetap ditolak.
- Registrasi yang berhasil commit menampilkan nomor registrasi dan kode akses melalui flash session satu kali, dengan tombol salin/unduh TXT dan respons private/no-store. Success controller mengambil lalu menghapus flash; refresh mengarah ke akses status. Database menyimpan hash kode, bukan plaintext; respons POST hanya berisi URL redirect. Duplikat email/NIB/NPWP menghasilkan error kolom yang jelas, tidak disamarkan sebagai sukses. Pengajuan baru wajib tersedia pada daftar reviewer; akun tetap PENDING/inactive sampai approval. Email/password tetap jalur alternatif pelacakan. Initial submit memakai maksimal tiga percobaan transaksi deadlock, dengan cleanup berkas dari percobaan yang rollback.
- Login normal mensyaratkan `is_active` dan `account_status = ACTIVE`; scope tidak boleh dipakai untuk melewati aktivasi/review.
- CAPTCHA registrasi bersifat opsional, termasuk produksi: kedua key Turnstile kosong menonaktifkan verifikasi. Jika salah satu key terisi, konfigurasi harus lengkap dan verifikasi wajib Passed; token invalid/expired maupun error provider tetap memblokir pengiriman. Rate limit, validasi data/dokumen, akun PENDING dan approval supplier tetap berlaku ketika CAPTCHA nonaktif.
- **Pembatasan zona negara registrasi publik (zero third-party, opt-in):** `config/supplier_registration.php` (`geo`, default `SUPPLIER_REGISTRATION_GEO_ENABLED=false`, `SUPPLIER_REGISTRATION_GEO_COUNTRIES=ID`, `SUPPLIER_REGISTRATION_GEO_ALLOWLIST_CIDRS`, `SUPPLIER_REGISTRATION_GEO_FAIL_OPEN=true`) dijalankan melalui `App\Services\Geo\{IpBinaryMath,RirCountryDatabase,RirDelegatedStatsSyncService,RegistrationGeoGate}` dan file biner lokal `storage/app/private/geoip/rir-country.bin` yang dikompilasi dari NRO Extended Delegated Statistics (`geoip:sync`, dijadwalkan Rabu & Sabtu 03:00 WIB saat flag aktif; diagnostik `geoip:check`). Saat aktif, pengunjung di luar negara allowlist tidak melihat `.auth-registration-actions` di `/login` maupun `/oauth/authorize`, mendapat `404` stealth pada seluruh grup registrasi/pelacakan publik via middleware `registration.geo` (`EnforceRegistrationGeoAccess`, diprioritaskan sebelum `ThrottleRequests`), dan fallback guest `LocaleController` diarahkan ke `login`; route review internal (`supplier-registrations.*`) tidak terpengaruh. Panduan: [docs/guides/REGISTRATION-GEO-ACCESS.md](docs/guides/REGISTRATION-GEO-ACCESS.md).

### Isolasi Data Supplier

Supplier **tidak boleh** melihat atau mengubah data supplier lain. Untuk model yang memiliki kolom owner `supplier_id`—termasuk `Quotation`, `PurchaseOrder`, `Shipment`, `MaterialClaim`, `LocalInvoice`, dan `LocalPurchaseOrder`—query supplier-facing wajib difilter:

```php
->where('supplier_id', auth()->id())
```

> **Penting — semantik `supplier_id`:** owner supplier pada dokumen Impor, Local Supplier, scope, dan pivot invitation adalah foreign key ke **`users.id`**, *bukan* ke `suppliers.id`. Tabel `suppliers` hanya menyimpan profil perusahaan dan di-key oleh `user_id`.
>
> Karena itu `->where('supplier_id', auth()->id())` memang benar. Untuk model yang sudah ter-load, bandingkan `(int) $model->supplier_id === (int) auth()->id()`. Jangan join ke `suppliers` untuk keperluan otorisasi.

Tidak semua data supplier-facing memiliki kolom owner tersebut. `PurchaseRequisition` memakai `scopeVisibleToSupplier()` berdasarkan pivot invitation dan quotation milik supplier; percakapan memakai membership/`supplier_user_id` serta policy; `LocalGoodsReceipt` melalui PO pemiliknya. Ikuti scope atau policy model terkait—jangan menambahkan filter pada kolom yang tidak ada.

Jalankan `SupplierDataIsolationTest` untuk Impor dan `LocalInvoiceScopeIsolationTest` untuk Local Supplier setelah mengubah boundary terkait; registrasi memiliki suite `tests/Feature/SupplierRegistration/`.

Policy aktif berada di `app/Policies/` dan memakai **auto-discovery**: tidak ada array `$policies` atau `Gate::policy()`, sehingga policy harus bernama `App\Policies\<Model>Policy` agar terikat. Saat ini ada 30 policy (termasuk `UserTableView`, `Department`, `FormDraft`, `PaymentVoucher`, `PaymentVoucherDocument`, `HistoricalBenchmarkLine`, `ReferencePriceRule`, serta `Attachment`, `Conversation`, `ExchangeRate`, `ExportPreset`, `GaClaim`, `GaClaimDocument`, `HsCodeRule`, `LocalInvoice`, `LocalInvoiceDocument`, `LocalInvoiceReceipt`, `LocalProcurementImport`, `LocalPoDocumentBatch`, `LocalPurchaseOrder`, `MaterialMaster`, `MaterialReferencePrice`, `PurchaseOrder`, `Quotation`, `Shipment`, `Supplier`, `SupplierAudit`, `SupplierGoodsLocation`, `SupplierMasterDocument`). Pertahankan `Gate::authorize()` / `$this->authorize()` pada jalur yang sudah menggunakannya. Untuk aksi Core 2 baru, tambahkan method policy, bukan `abort_unless` inline. Sebagian besar controller Core 1 masih memakai pengecekan role/ownership inline; ikuti gaya controller yang sedang dikerjakan. Model binding/hashid bukan pengganti otorisasi.

---

## Skema Database

> Skema di bawah adalah peta domain, bukan DDL lengkap. **Sumber kebenaran tetap `database/migrations/`** dan `$fillable` / `casts()` / relasi masing-masing model. Jumlah migrasi terus berubah; jangan memakai angka snapshot dokumentasi untuk menentukan status database.

```
users                  id, name, email, password, role, is_active, account_status,
                          + kolom auth security (2FA, session version, dsb.)
suppliers              profil perusahaan keyed by user_id; NPWP/NIB/PIC,
                          vendor_category, is_pkp, payment_term_days,
                          compliance_questionnaire (JSON kuesioner registrasi), dsb.
supplier_scopes        supplier_id → users.id, scope[import|local]
supplier_bank_accounts rekening vendor + status verifikasi
supplier_change_requests / supplier_master_documents   perubahan & dokumen vendor
supplier_registration_attempts / supplier_registration_access /
supplier_registration_audits   attempt, akses status, audit registrasi
periods                id, name, month (nullable = periode tahunan), year,
                          status[open|closed], created_by
purchase_requisitions  id, period_id, created_by, pr_number, notes,
                          status[draft|submitted|rejected|bidding|completed], created_at,
                          port_of_discharge, incoterm (logistics terms, nullable)
purchase_requisition_suppliers  id, pr_id, supplier_id → users.id, invited_at
pr_supplier_invitation_events  histori append-only penambahan/penghapusan supplier undangan pada PR submitted/bidding (migrasi `2026_11_03_000002`)
pr_items               id, pr_id, material_master_id, hs_code, material_name, quantity,
                          shape, thickness, d_inner, d_outer, width, length,
                          weight_needed, remark, + metadata resolusi HS code & berat
quotations             id, pr_id, supplier_id → users.id, exchange_rate_id, currency,
                          status[draft|submitted|revision_requested|accepted|rejected|all_unavailable],
                          submitted_at, reviewed_at, reviewed_by, reviewer_notes,
                          estimated_delivery, payment_terms, validity_period
quotation_items        id, quotation_id, pr_item_id, price_per_kg, amount,
                          is_available, available_qty, available_* (dimensi),
                          offered_weight_per_unit, offered_weight_source, notes
exchange_rates         id, currency, rate_to_idr, valid_from, created_by
purchase_orders        id, supplier_id → users.id, currency, exchange_rate_id, po_number,
                          status[draft|active|waiting_qc|claim_needed|overdue|completed|cancelled],
                          created_by, created_at, estimated_arrival, actual_arrival, notes,
                          port_of_discharge, incoterm (snapshot dari PR)
po_quotations          id, po_id, quotation_id     ← pivot PO ⇄ Quotation
po_documents           id, po_id, doc_type[invoice|bl|packing_list|form_e], status, updated_at
pr_item_awards         award per PR item, quotation item, supplier, PO assignment,
                          ordered_qty/_weight_per_unit/_total_weight_kg/_price_per_kg/_amount,
                          spec_accepted_by/_at/_acceptance_snapshot/_acceptance_hash
pr_item_award_events   histori append-only seleksi, ordered qty, spec acceptance, freeze
po_item_progress_updates    histori progress per award
shipments / shipment_items / shipment_documents   pengiriman, shipped_qty,
                          actual_weight_kg, dokumen; relasi QC/claim ke shipment
qc_inspections         id, po_id, inspected_by, status[ok|ng], inspected_at
qc_items               id, inspection_id, pr_item_id, actual_thickness, actual_d_inner,
                          actual_d_outer, actual_width, actual_length, actual_weight, status
material_claims        id, inspection_id, po_id, submitted_by, supplier_id → users.id,
                          status, description, resolution_expected, deadline, supplier_response
claim_attachments      id, claim_id, file_path, uploaded_by   ← legacy relation; upload aktif memakai attachments
attachments            id, attachable_type, attachable_id, file_path, file_name,
                          file_type, uploaded_by, created_at
announcements          id, title, content, created_by, published_at
document_sequences     id, type (PR, PO, SHP, dsb.), year, month, last_number
material_masters / material_aliases / hs_code_rules   ← master data material & HS code
master_data_audit_logs  audit append-only Material Master / HS Code Rule / Department
                          (created, updated, status_changed, deleted, delete_refused)
material_reference_prices      Master Harga (versi, supersede/void; tanpa edit/hapus)
award_reference_price_snapshots  snapshot harga referensi per award saat PO dibuat (immutable)
conversations / messages     ← negosiasi Purchasing ⇄ Supplier
export_jobs            id, user_id, label, export_class, export_args, file_name, disk, status,
                          format[xlsx|csv], export_options
export_presets         user_id, export_key, name, columns, filters, format, is_default
                          ← preset pribadi Advanced Export; unique per user+export_key+name
user_preferences / notification_mutes   tema, density, sidebar, dashboard, regional, locale,
                          preferensi notifikasi per user; mute percakapan
auth_audit_logs / auth_known_devices   audit keamanan & perangkat dikenal

local_purchase_orders id, po_number, supplier_id → users.id, total_amount,
                          currency[IDR], status[OPEN|CLOSED|CANCELLED], po_date, source
local_goods_receipts   id, local_purchase_order_id, gr_number, gr_date, qty, uom (nullable, 3 char),
                          description, status[AVAILABLE|RESERVED|INVOICED|CANCELLED],
                          current_invoice_id, source, created_by, updated_by
local_invoices        invoice lokal, local_purchase_order_id, invoice_amount (DPP),
                          tax_amount, tax_invoice_number, revision_number,
                          scheduled_physical_delivery_date, cashier_received_at,
                          payment_term_days_snapshot, due_date, ready_to_pay_at, status
local_invoice_revisions / local_invoice_documents / local_invoice_receipts /
local_invoice_physical_verifications / local_invoice_verifications /
local_invoice_status_histories   revision, dokumen, receipt, verifikasi, timeline
local_invoice_goods_receipts    relasi whole-GR + state, gr_qty_snapshot & gr_uom_snapshot
departments            id, name (unik case-insensitive), head_employee_id (FK restrict), is_active, created_by, updated_by
employees / ga_claims / ga_claim_documents / ga_claim_receipts /
ga_claim_status_histories       reimbursement GA & historinya (employees.department_id + mirror department, ga_claims.department_id snapshot, status PENDING_DEPT_HEAD + dept_head_* audit/eskalasi)
payment_vouchers       voucher manual & voucher klaim GA (status PENDING_APPROVAL/FINAL/CANCELLED, source_department, company_branch, payee_department_id / payee_department_snapshot immutable)
ga_entertainment_details → ga_entertainment_relations   data nominatif Entertainment Sales & Advance Entertainment (1:N kegiatan per klaim; tiap kegiatan punya sort_order, amount, total_person)
ga_advance_settlements / ga_advance_settlement_histories   pertanggungjawaban Advance Payment
form_drafts / form_draft_documents   draft form klaim, settlement, Payment Voucher (per pemilik)
payment_batches → payment_groups → payment_items    DRP; payable polymorphic
local_invoice_vouchers / local_invoice_payments / local_invoice_payment_transfers
                          voucher & settlement per invoice; PRIMARY/CORRECTION
supplier_overpayment_refunds    piutang lebih bayar & pengembalian
local_finance_audit_logs        audit perubahan master/reservasi/voucher/settlement
supplier_audit_templates → supplier_audit_sections → supplier_audit_criteria
                          checklist audit berversi (sheet_number untuk export 4 sheet)
supplier_audits           supplier_id → users.id, template, period_label, due_date (date),
                          status[ASSIGNED|DRAFT|SUBMITTED|REVISION_REQUESTED|RESULT_PUBLISHED|CANCELLED]
supplier_audit_answers    snapshot section/kriteria + answer[YES|NO|SCORED|NA] + score (CHECK: YES 1–5, SCORED 0–4)
supplier_audit_status_histories   timeline audit (termasuk deadline_changed)
```

### Perubahan Skema dalam Repositori

Beberapa struktur awal proyek sudah berubah. Ini yang berlaku sekarang:

| Dulu | Sekarang |
|---|---|
| tabel `purchase_requirements` | **`purchase_requisitions`** — di-rename oleh migrasi `2026_06_08_160000`, beserta pivot `purchase_requisition_suppliers` dan nilai `conversable_type` di `conversations`. Model: `PurchaseRequisition` |
| `purchase_orders.quotation_id` (1 PO = 1 quotation) | **pivot `po_quotations`** (satu PO bisa mengonsolidasi beberapa quotation). Relasi aktif: `PurchaseOrder::quotations()` dan `Quotation::purchaseOrders()`, keduanya `belongsToMany`. Kolom `supplier_id`, `currency`, `exchange_rate_id` kini ada langsung di `purchase_orders` (migrasi `2026_05_22_000001`) |
| currency `USD` / `JPY` | **`USD`, `JPY`, `IDR`, `CNY`** pada `quotations`, `purchase_orders`, dan `exchange_rates` (migrasi `2026_05_28_000004`). Konstanta: `ExchangeRate::CURRENCIES` |
| amount quotation selalu berdasarkan berat PR | Penawaran baru memakai Offer Amount dari offered total weight; requested amount dan fallback legacy tetap tersedia pada `QuotationItem` |
| shipment berdasarkan alokasi berat saja | `shipment_items.shipped_qty` (pcs integer) dan `actual_weight_kg`; jangan menghidupkan kembali kolom berat/alokasi lama |
| satu dokumen lokal per tipe/revision | Migrasi `2026_09_17_000001` menghapus `local_document_type_unique`; request mendukung beberapa berkas per tipe |
| `local_goods_receipts.received_amount` / `gr_amount_snapshot` | Dihapus oleh `2026_09_24_160000`; GR menggunakan `qty`, `description`, dan `gr_qty_snapshot`. DPP dibatasi financial ceiling PO, bukan jumlah nominal GR |
| semua supplier langsung aktif | `account_status` dan workflow registrasi ditambahkan `2026_09_23_*`; eligibility menuntut akun ACTIVE dan scope yang sesuai |
| GR tanpa satuan | `2026_10_07_000001` menambah `local_goods_receipts.uom` dan `local_invoice_goods_receipts.gr_uom_snapshot` (keduanya nullable, maks. 3 karakter) |
| `supplier_overpayment_refunds.refund_reference` | Dihapus `2026_10_07_000003`; `down()` hanya mengembalikan kolom kosong. Jangan menulis atau memvalidasi reference refund. `refund_date` dan proof tetap ada |
| `ga_claims.claim_type` `Entertain Sales` / `UPD Sales` / `UPD GA` / `Reimburse/Claim` | Enum menjadi `Entertainment`, `Business Travel`, `Reimburse/Claim` (`2026_10_07_000002`); `down()` melempar exception bila data kanonik sudah ada |
| `ga_claims.claim_type` 3 nilai | 6 nilai (`2026_12_02_000001`): `Entertainment` dipetakan ke `Entertainment Sales`, tambah `UPD Employee`, `UPD Sales`, `Advance Payment`; `down()` melempar exception bila ada baris UPD/Advance. `2026_12_02_000002` membuat `form_drafts`; `000003` menambah `ga_claims.advance_category`/`advance_claim_id` (CHECK kategori), tabel nominatif, settlement (CHECK hasil vs nominal), dan `ga_claim_documents.ga_advance_settlement_id`. `2026_12_05_000003` mengubah `ga_entertainment_details` dari 1:1 menjadi 1:N kegiatan per klaim (tambah `sort_order`, `amount`, `total_person`, CHECK `amount > 0 AND total_person >= 1`, `business_purpose` nullable) serta menambah `company_branch` (`deltamas`/`deltasilicon8`/`tangerang`, CHECK) pada `ga_claims` dan `payment_vouchers`; `down()` melempar exception bila ada klaim multi-kegiatan atau cabang non-default |
| role `ga` membuat draft DRP GA | Dihapus. Finance membuat batch GA (`finance.drp.ga.create`); `payments:cleanup-legacy-ga-drafts` (preflight dulu, `--execute` untuk hapus) membersihkan reservasi draft lama |
| preferensi user hanya tema/sidebar | `user_preferences` (`2026_09_28`–`2026_10_04`) kini juga memuat dashboard, regional, notifikasi, dan `locale`; `notification_mutes` untuk mute percakapan |
| export hanya XLSX tanpa opsi | `export_jobs.format` / `export_options` dan tabel `export_presets` (`2026_10_07_000001`–`000002`) |
| registrasi supplier tanpa kuesioner / company profile | `suppliers.compliance_questionnaire` JSON nullable (`2026_10_08_000002`) berisi `{version, answers, answered_at}`; enum `supplier_master_documents.document_type` + `COMPANY_PROFILE` (`2026_10_08_000003`, `down()` melempar exception bila data `COMPANY_PROFILE` sudah ada) |
| PR/PO tanpa syarat pengiriman | `port_of_discharge` (`TANJUNG_PRIOK`, `TANJUNG_PERAK`) dan `incoterm` (`CFR`, `CIF`, `FOB`) pada `purchase_requisitions` dan `purchase_orders` (`2026_10_14_000002`–`000003`), dijaga CHECK constraint biner |
| qty/KG/amount PO selalu diturunkan dari offer | Kolom `ordered_*` dan `spec_accept*` pada `pr_item_awards` (`2026_10_14_000004`, CHECK nilai positif/non-negatif) dan tabel `pr_item_award_events` (`000005`) |
| login hanya form portal | Tabel `oauth_*` Passport (`2026_10_19_*`) untuk login OAuth + PKCE opt-in (lihat bagian Auth dan Konfigurasi) |
| `employees.department` teks bebas tanpa tabel master | Tabel **`departments`** + `employees.department_id` (`2026_12_03_000001`, backfill normalisasi + mirror `employees.department`) dan snapshot immutable `ga_claims.department_id` + `payment_vouchers.payee_department_id` (`2026_12_03_000002`, `down()` aman melepas kolom/FK) |
| Advance Payment langsung `READY_TO_PAY` tanpa persetujuan Dept Head | Migrasi `2026_12_04_000001` menambah status `PENDING_DEPT_HEAD` + kolom audit/eskalasi `dept_head_*` pada `ga_claims` (CHECK mutually exclusive approve/reject) dan mendukung `payment_vouchers.status = PENDING_APPROVAL`; `down()` menolak rollback bila ada data pending/keputusan Dept Head |
| Entertainment Sales / Business Travel / UPD dan pertanggungjawaban Advance Entertainment langsung ke Finance | Migrasi `2026_12_07_000001` menambah status `PENDING_GA` pada `ga_claims.status` dan `ga_advance_settlements.status`, kolom `ga_claims.ga_approved_by/_at`, `ga_rejected_by/_at` (CHECK `ga_claims_ga_decision_chk`: tidak boleh keduanya terisi) serta `ga_advance_settlements.ga_approved_by/_at`; `down()` menolak rollback bila ada baris `PENDING_GA` atau keputusan GA |
| Supplier Audit hanya Ya/Tidak + Score 1–5 (checklist ISO, 121 kriteria) | `2026_12_05_000001` menambah `supplier_audit_templates.scoring_scheme` (`YES_NO_1_5` default / `SCALE_0_4_NA`) dan nilai `SCORED`/`NA` pada `supplier_audit_answers.answer` dengan CHECK yang diperluas; `000002` men-seed template v2 "Checklist Audit Subcont" (26 kriteria) sebagai template aktif. `down()` keduanya menolak bila template v2 sudah dipakai audit atau jawaban skala sudah ada |
| Konfigurasi kolom tabel tanpa saved views | Tabel **`user_table_views`** (`2026_12_10_000001_create_user_table_views_table.php`, model `UserTableView`, `UserTableViewPolicy`, `TableViewRegistry`): menyimpan urutan/lebar/visibilitas/pin kolom, multi-sort, QBE filter, page length, dan split ratio MMT per `table_key` (pribadi atau shared team view untuk role staf tertentu; tabel personal supplier/employee wajib `team_eligible => false`) |

Migrasi `2026_09_25_*` menambah indeks Ready to Pay/status dan price comparison. Periksa indeks yang sudah ada sebelum menambahkan yang baru.

### Soft Deletes

Dokumen legal/penting memakai Soft Deletes: `purchase_requisitions`, `quotations`, `purchase_orders`, `qc_inspections`, `material_claims`, `announcements`. Query pada tabel-tabel ini harus sadar soft delete, dan jangan menambahkan hard delete di sana.

> **4 tanggal penting yang harus selalu ditracking per PO:**
> - `purchase_requisitions.created_at` — tanggal permintaan dibuat
> - `purchase_orders.created_at` — tanggal PO dibuat
> - `purchase_orders.estimated_arrival` — estimasi material datang (diisi Purchasing)
> - `purchase_orders.actual_arrival` — material tiba melalui jalur shipment Purchasing atau jalur penerimaan QC legacy yang memenuhi guard

Jangan menghapus histori keuangan/GR/master karena model tersebut tidak memakai `SoftDeletes`. Jalur Local PO/GR menyediakan close/cancel, tanpa route delete.

### Attachment (Polymorphic)

Tabel `attachments` bersifat **polymorphic** — bisa dipakai oleh banyak modul:

```php
// Contoh relasi di Model
public function attachments(): MorphMany
{
    return $this->morphMany(Attachment::class, 'attachable');
}

// Menyimpan attachment
$model->attachments()->create([
    'file_path'   => $path,        // storage/app/private/attachments/...
    'file_name'   => $originalName,
    'file_type'   => $mimeType,
    'uploaded_by' => auth()->id(),
]);
```

Jalur polymorphic aktif meliputi MTC pada `Shipment` (attachment `Shipment` = MTC saja; MTC historis pada `QuotationItem` tetap dapat diunduh, read-only), bukti NG pada `QcInspection`, respons `MaterialClaim`, percakapan `Message`, `ShipmentDocument`, PDF `LocalPurchaseOrder`, dan bukti refund `SupplierOverpaymentRefund`. Relasi `attachments()` pada model lain belum tentu berarti ada endpoint upload aktif.

**Pengecualian domain yang disengaja:** invoice lokal memakai `local_invoice_documents` dengan linkage revision, GA memakai `ga_claim_documents`, dan vendor/registrasi memakai `supplier_master_documents`. Pertahankan tabel dan controller/policy masing-masing; jangan memigrasikannya ke polymorphic `attachments` hanya demi menyeragamkan struktur.

---

## Struktur File

```
app/
├── Models/             PurchaseRequisition.php, QuotationItem.php   (PascalCase)
├── Http/
│   ├── Controllers/    Admin/, Purchasing/, Supplier/, LocalSupplier/, Qc/,
│   │                   Finance/, Accounting/, Ga/, shared document/auth controllers
│   ├── Middleware/     RoleMiddleware.php, DecodeHashids.php, ShareAuthSplashState.php,
│   │                   WrapWorkspaceShell.php, ...
│   └── Requests/       material/HS code/PR, LocalInvoice/, SupplierRegistration/, Auth/
├── Services/           Materials/, Auth/, LocalInvoice/, Payment/, Ga/, VendorMaster/, Employee/,
│                       Pricing/, SupplierAudit/, FileSecurity/, Dashboard/, Export/,
│                       ShipmentService, PrItemAwardService, PoShipmentDocumentStatusService,
│                       PurchaseOrderGenerationService, SupplierRegistrationService,
│                       UserPreferenceService, RegionalDisplayFormatter, NotificationService
├── Data/Materials/     objek hasil immutable (ProcessedPrItemResult, dsb.)
├── Support/            BusinessTime, Money, PortalContext, ExportDispatcher, Export/ExportDefinitions,
│                       Grid/ (GridRequest, GridColumn, GridColumnMap, GridQueryApplier, GridResponse,
│                       GridCells, GridAction, GridUrl, GridEloquentFilters, TableViewRegistry, ...),
│                       SpreadsheetCellSanitizer, JsTranslations, StatusHelper, NotificationCategory,
│                       NotificationDomain, HashidCodec, PortalPath, PageRegistry, ServerTabsResponse,
│                       WorkspaceShell, Procurement/ (OrderedLine, LogisticsTerms, ProcurementFeatures), ...
├── Exports/ Imports/   Laravel Excel; Exports/Advanced/ = ExportDefinition + katalog kolom
├── Jobs/               ProcessExportJob, GenerateWorkbookJob, FinalizeExportJob
├── Listeners/          ApplyNotificationPreferences (didaftarkan manual di AppServiceProvider)
├── Traits/             HasHashids.php
└── Policies/           30 policy, auto-discovery (lihat bagian Isolasi Data Supplier)

resources/js/
├── app.js              Entry Vite global + lazy dynamic imports berdasarkan penanda DOM
├── grid/               Modul lazy AG Grid Community (`adasi-ag-{grid,columns,renderers,qbe,pager,
│                       theme,transport,bulk,bulk-actions,interactions,personalize,dom}.js`, <800 baris/file)
└── grid/adasi-matrix-grid.js  Helper matriks form input Tier 3 (keyboard arrow/Tab/Enter navigation)

resources/views/
├── layouts/            app.blade.php, auth.blade.php, guest.blade.php, workspace-shell.blade.php
├── partials/           navbar.blade.php, sidebar.blade.php, alerts.blade.php,
│                       auth-splash-bootstrap.blade.php, workspace-tab-bar.blade.php
├── components/ui/      komponen bersama: x-ui.button, x-ui.ag-grid, x-ui.splitter, x-ui.data-table, x-ui.icon, ...
├── components/export/  advanced-modal.blade.php (UI Advanced Export Tier 1)
├── purchasing/         dashboard, pr/, po/, comparison/, shipments/, drp/, ...
├── supplier/           dashboard, quotations/, po/, shipments/, price-history/, claims/, ...
├── local-supplier/     invoices/, purchase-orders/, vendor-profile/, ...
├── local-invoices/     shared invoice detail/form/table/filter/partials untuk multi-role
├── finance/            invoices/, local-procurement/, drp/, vouchers/, ...
├── accounting/         legacy invoice/report views
├── ga/                 employees/, claims/   (draft DRP GA sudah dihapus)
├── qc/                 dashboard, inspections/
└── admin/              dashboard, users/, material-hs-code, ...

lang/
├── en/ id/             terjemahan UI; kedua locale wajib berpasangan (js.php untuk AdasiI18n)

routes/
├── web.php             Seluruh route HTTP: Impor, Local Supplier, Finance, Accounting,
│                       GA, shared, registrasi, login, MFA, password, session/security
├── console.php         scheduler & console entrypoint
└── channels.php        otorisasi channel broadcasting

docs/
├── audits/             laporan audit teknis/non-UI
├── guides/             panduan operasional dan deployment
├── plans/              rencana, prompt, dan dokumen persiapan
└── results/            hasil implementasi teknis/non-UI

UI-REDESIGN-RESULT/     seluruh checkpoint, progress, dan hasil redesign UI

ADASI-UI-REDESIGN-PHASE2-MISSIONS/
└── ADASI-UI-REDESIGN-PHASE2-MISSIONS/
    └── *.md             kontrak dan source-of-truth mission Phase 2
```

### Struktur Dokumentasi

- Dokumen baru tidak ditaruh di root. Entrypoint `README.md`, `AGENTS.md`, `CLAUDE.md`, `DESIGN.md`, framework kognitif, dan `context.md` tetap di root; jangan memindahkan dokumen historis/root sebagai efek samping task lain.
- Simpan audit umum di `docs/audits/`.
- Simpan panduan operasional atau deployment di `docs/guides/`.
- Simpan planning, prompt, atau dokumen persiapan di `docs/plans/`.
- Simpan laporan hasil implementasi non-UI di `docs/results/`.
- Simpan seluruh laporan, checkpoint, progress, dan hasil final UI di `UI-REDESIGN-RESULT/`.
- Jangan membuat salinan laporan yang sama di root dan di folder tujuan.
- Sebelum memindahkan atau menghapus duplikat, bandingkan isi/hash dan pertahankan satu file canonical.
- Setelah memindahkan dokumen, perbarui semua referensi path relatif yang terkait.
- Jangan memindahkan kontrak mission Phase 2 dari folder source-of-truth-nya tanpa instruksi eksplisit.

---

## Definisi Route

Letakkan seluruh route HTTP baru pada section domain yang sesuai di `routes/web.php`. Pertahankan batas group role/scope, pengecualian akses shared, dan urutan route statis sebelum parameter dinamis. `routes/console.php` tetap untuk command/scheduler dan `routes/channels.php` untuk otorisasi channel broadcasting; jangan memasukkan keduanya ke group HTTP. Contoh grup Impor:

```php
// Purchasing — perhatikan resource-nya bernama "requisitions", bukan "requirements"
Route::middleware(['auth', 'role:purchasing', 'purchasing.navigation'])
    ->prefix('purchasing')->name('purchasing.')->group(function () {
        Route::get('/dashboard', [PurchasingController::class, 'dashboard'])->name('dashboard');
        Route::resource('requisitions', PurchaseRequisitionController::class);
        // ...
    });

// Supplier
Route::middleware(['auth', 'role:supplier', 'supplier.scope:import'])->prefix('supplier')->name('supplier.')->group(function () {
    Route::get('/dashboard', [SupplierController::class, 'dashboard'])->name('dashboard');
    Route::resource('quotations', QuotationController::class)->only(['index', 'show']);
    // ...
});
```

Grup `admin` dan `qc` mengikuti pola yang sama. Route yang boleh diakses lebih dari satu role menyebut semuanya, contoh `role:qc,purchasing` untuk detail inspeksi dan `role:purchasing,supplier,admin` untuk PDF PO.

Penamaan route: `role.resource.action` — contoh: `purchasing.requisitions.create`

URL gaya Infor bersifat opt-in melalui `config/portal_urls.php`: `PORTAL_PATH_PREFIX_ENABLED=false`, `PORTAL_PATH_PREFIX=v2/ADASI_PRD`, `PORTAL_LONG_HASHIDS_ENABLED=false`, `PORTAL_LONG_HASHIDS_LENGTH=24` (16–40), dan `PORTAL_PAGE_REGISTRY_ENABLED=false`. Prefix adalah string tetap dari `PortalPath`, bukan parameter tenant. Ketika aktif, seluruh route operasional/profile terautentikasi berprefix; `/`, login GET/POST, two-factor challenge GET/POST, logout, confirm-password GET/POST, password update, `oauth/*` (termasuk token), `sso/callback`, `verify-receipt/*`, `locale/*`, `up`, serta `broadcasting/auth` tetap di root. Halaman forgot-password, registrasi supplier publik (`supplier/register`) dan pelacakan status (`supplier/registration/*`) ikut berprefix; GET lama di root dialihkan 301, sedangkan POST lama tidak dialihkan. Nama route dan middleware tujuan tidak berubah. Prefix divalidasi saat boot (1–4 segmen alfanumerik/underscore/hyphen, maksimal 64 karakter, tanpa bentrokan segmen root atau direktori `public/`). Fallback murni hanya GET/HEAD melakukan 301 dua arah ke path yang cocok dengan route aktif, mempertahankan query, dan tidak menjalankan middleware/aksi tujuan; request berikutnya menegakkan akses. Metode mutasi tidak di-redirect. Registry memetakan UUID v4 literal stabil ke named route GET tanpa parameter wajib; `PageRegistry::url()` dipakai menu, `portal.page` memvalidasi akses melalui `PortalSessionAuthorizer` (menolak lintas role/scope dengan `404` tanpa `Location`), dan `pageUuid` bukan parameter Hashids. Untuk Canonical Infor-Style Context URLs (`PORTAL_CONTEXT_URLS_ENABLED=false`, `PORTAL_CONTEXT_APP_UUID`, `config/portal_sessions.php`, `PortalContextCodec` / `resources/js/portal-context-url.js`), `PortalPageController` merender langsung `layouts.workspace-shell` (`200 OK`, `X-Frame-Options: DENY`, `frame-ancestors 'none'`, tolak `_embed=1` dengan `403`) sembari memuat rute internal di iframe `?_embed=1` tanpa mempercayai `LogicalId` atau `description`. Proyeksi link halaman/konten bersifat opt-in terpisah lewat `PORTAL_LINK_PROJECTION_ENABLED=false` (memerlukan `PORTAL_CONTEXT_URLS_ENABLED=true`): middleware `ProjectPortalLinks` (`PortalLinkHtmlRewriter`) menulis ulang `<a href>` pada respons HTML & fragmen `ServerTabsResponse` secara *lossless* (melewati `<script>`/`<style>`/`<textarea>`, binding Alpine, signed/eksternal/publik), didukung proyektor klien di `workspace-embed-bridge.js` / `smart-panel.js` dan resolver `server-tabs.js`; tautan non-shell terautentikasi (dokumen, PDF, export/template, halaman keamanan top-level) memakai allowlist terpisah `config/portal_resources.php` (`type: "resource"`, `PortalSessionAuthorizer::canAccessResource()`) yang diselesaikan `PortalPageController` lewat 302 Redirect top-level `no-store, private` (tetap menolak `_embed=1` / iframe dengan `403`, cross-role/scope `404` tanpa `Location`) agar middleware/policy asli (`password.confirm`, `EnforceSupplierDomain`, `EnforceMaintenance`, `LimitOperationalRequests`) tidak terlewati. Setiap perubahan flag/prefix memerlukan `config:cache` lalu `route:cache`; pertahankan prefix historis di `prefix.legacy_values` untuk rollback. Panduan: [INFOR-STYLE-URLS.md](docs/guides/INFOR-STYLE-URLS.md).

`Finance\LocalProcurementController` dipakai oleh `finance.local-procurement.*` **dan** `purchasing.local-procurement.*` untuk dataset Local PO/GR yang sama. View `local-invoices/` dipakai bersama supplier, accounting, finance, dan purchasing; perubahan di sana harus mempertimbangkan seluruh audience.

Shared document routes juga memakai role dan policy. Verifikasi receipt publik menggunakan signature QR dan throttle; jangan mengubahnya menjadi endpoint data invoice/GA tanpa proteksi. Registrasi publik merupakan pengecualian eksplisit terhadap grup `supplier.*` operasional.

### Hashids pada URL

Model dengan trait `HasHashids` mengembalikan hash pada `getRouteKey()`. Daftar aktif mencakup:

- Impor/shared: `User`, `PurchaseRequisition`, `Quotation`, `PurchaseOrder`, `PrItemAward`, `Shipment`, `QcInspection`, `MaterialClaim`, `Conversation`, `ExportJob`, `ExportPreset`, **`Attachment`**. Total 30 model dengan trait ini per 6 November 2026, termasuk `MaterialReferencePrice` (parameter route `{referencePrice}`, implicit binding) dan `MaintenanceRecord` (admin, parameter `{maintenance}`; detail memakai `withTrashed()` lewat `resolveSoftDeletableRouteBinding`); verifikasi ulang dengan `grep -rl "App.Traits.HasHashids" app/Models/`.
- Lokal: `Department` (parameter `{department}` di `HASHED_PARAM_KEYS`), `Employee`, `EmployeeBankAccount`, `LocalInvoice`, `LocalInvoiceDocument`, `LocalInvoicePayment`, `LocalInvoiceVoucher`, `LocalPurchaseOrder`, `LocalGoodsReceipt`, `LocalProcurementImport`, `LocalPoDocumentBatch`, `PaymentBatch`, `PaymentGroup`, `PaymentVoucher`, `PaymentVoucherDocument`, `SupplierOverpaymentRefund`, `SupplierMasterDocument`, `GaClaim`, `GaClaimDocument`, `SupplierRegistrationAttempt`, `SupplierAudit` (parameter route `{supplierAudit}`, implicit binding), `FormDraft` dan `FormDraftDocument` (parameter `{draft}` / `{draftDocument}` di `HASHED_PARAM_KEYS`).

Periksa trait model sebelum menambah URL; daftar ini tidak berarti semua model/domain item memakai hashid.

`App\Support\HashidCodec` menjadi satu-satunya pintu encode/decode aplikasi: koneksi `main` existing tetap dipertahankan, `long` memakai salt/alfabet sama dan panjang minimum default 24. Encode mengikuti flag; decode selalu menerima kedua format dengan round-trip tepat satu integer positif, termasuk saat rollback. Middleware `DecodeHashids` mengirim 301 GET/HEAD ke format aktif dengan query asli, termasuk implicit binding melalui parameter aslinya; metode mutasi menerima kedua format tanpa redirect. `HasHashids`, filter tersimpan yang memakai model binding, dan resolver notifikasi memakai codec tanpa menulis ulang notifikasi. Jangan mengganti `HASHIDS_SALT`/alfabet; salt produksi di bawah 32 karakter menghasilkan warning, sedangkan guard salt kosong/default/tes existing tetap berlaku.

- Di view, pakai `$model->hash` atau kirim instance model ke `route()` — **jangan** `$model->id`.
- Route yang memakai parameter mentah (`{id}`, `{pr_id}`, `{po_id}`, dsb.) di-decode oleh middleware `DecodeHashids`. Kalau menambah route dengan nama parameter hashed yang baru, **daftarkan nama parameter itu di `HASHED_PARAM_KEYS`**, kalau tidak controller akan menerima string hash padahal mengharapkan integer.
- `Attachment` sekarang memakai hashid dan implicit binding pada `attachments.show`; jangan perlakukan sebagai ID plain integer atau menambahkannya kembali ke `PLAIN_ROUTE_PREFIXES`.
- Route plain untuk Period, Notification, Announcement, ExchangeRate, dan PoDocument mengikuti `PLAIN_ROUTE_PREFIXES`; pengecualian nama route mengikuti `PLAIN_ROUTE_NAMES` di middleware (endpoint email verification sudah tidak tersedia). Parameter implicit binding lokal dan `attempt` juga tercakup dalam `HASHED_PARAM_KEYS`; jaga penolakan raw integer.
- **URL halaman tidak boleh memuat ID database mentah (14 Desember 2026).** Halaman detail baris/record memakai model ber-`HasHashids`: `PrItem`, `ShipmentItem`, `PaymentItem`, `LocalInvoiceGoodsReceipt`, `LocalInvoicePaymentTransfer`, `SupplierBankAccount`, `SupplierChangeRequest` (termasuk endpoint `purchasing.pr-items.*`). Jangan pasang `whereNumber()` pada parameter ber-hashid. Setiap route `SHELL_PAGE` wajib terdaftar di `config/portal_sessions.php` agar menjadi URL konteks; endpoint JSON dimasukkan ke pola non-shell `WorkspaceShell`, dan token klien opak (`printJob`, `recordJob`) ada di `PortalContextCodec::TOKEN_KEYS`. Route direktori tidak boleh mengizinkan `search`/`q` di `query_allowlist` (PII). Dijaga `PortalSessionRegistryCompletenessTest`.
- Mengirim integer mentah ke parameter hashed akan `abort(404)` — itu memang disengaja. Dijaga oleh `tests/Feature/HashidUrlSecurityTest.php`.

---

## Konversi Kurs

**Mata uang yang didukung:** `USD`, `JPY`, `IDR`, `CNY` (lihat `ExchangeRate::CURRENCIES`).

### 1. Requested Amount dan Offer Amount berbeda

`Supplier\QuotationController` me-query ulang PR item, men-sanitize availability/offer data, dan menghitung `amount` di backend. Total kiriman browser tidak dipercaya. Gunakan helper pada `QuotationItem` sesuai maknanya:

```php
// App\Models\QuotationItem
$requested = QuotationItem::calculateRequestedAmount($prItem, $pricePerKg);
$offer = QuotationItem::calculateOfferAmount($offeredTotalWeight, $pricePerKg);
$resolved = $quotationItem->resolved_amount; // stored offer + fallback legacy
```

`PrItem::total_weight` adalah **`weight_needed × quantity_value`** (minimum quantity 1). Itu basis requested amount; offer baru memakai offered total weight dan harga/kg. `calculateAmount()` tetap alias backward-compatible untuk requested amount, **bukan** pengganti universal perhitungan offer. `resolved_amount` memprioritaskan amount tersimpan, memakai offer fallback untuk row baru, dan requested fallback untuk row legacy; item unavailable menghasilkan nol.

Dimensi mengikuti `PrItem::relevantDimensionFields()` dan `QuotationItem::sanitizeAvailabilityData()`. Pertahankan quantity, rentang panjang, sumber berat offer, dan nulling dimensi yang tidak relevan; jangan memasukkan input off-shape atau menyamakan requested specification dengan supplier offer.

Pipeline material tetap di `app/Services/Materials/`: `PrItemProcessor`, resolver material/HS code, weight calculator, dan synchronizer. Gunakan hasil immutable di `app/Data/Materials/`; jangan memindahkan perhitungan ini ke Blade atau menduplikasinya dalam controller.

### 2. Kurs di-snapshot, bukan diambil live

`quotations` dan `purchase_orders` sama-sama menyimpan `exchange_rate_id`; pemilihan snapshot mengikuti jalur dokumen:

- quotation mengambil `ExchangeRate::latestRate($currency)` dan menyimpan ID-nya saat quotation di-submit; draft dapat memiliki `exchange_rate_id = null`;
- PO pada `PurchaseOrderGenerationService` memakai `exchange_rate_id` quotation dari award pertama dalam group supplier. Jika kosong, service memakai `ExchangeRate::latestRate()` untuk kurs currency yang sudah efektif pada tanggal bisnis; ID hasilnya disimpan pada PO.

Untuk total dokumen, konversi ke IDR menggunakan amount authoritative yang sesuai offer/legacy, lalu dikalikan dengan `rate_to_idr` dari snapshot:

```php
$amount = $quotationItem->resolved_amount;
$idr = $amount * (float) $quotation->exchangeRate->rate_to_idr;
```

*Nilai dokumen* (total quotation/PO, daftar PO, ekspor, PDF) memakai **kurs snapshot** dokumen (`exchange_rate_id`) dan tidak pernah dihitung ulang. Mata uang asing tanpa snapshot ditampilkan "—"/"Exchange Rate Unavailable": tidak pernah dianggap 1 atau 0. IDR→IDR = 1.

*Analitik Perbandingan Harga* (Best Current Offer, Historical Best/Average, Master Reference Price, grafik) memakai **Exchange Rate Benchmark** (`exchange_rates`). Kurs yang dipakai adalah yang berlaku pada **tanggal evaluasi = `BusinessTime::today()`** (Asia/Jakarta, satu tanggal per request) melalui `ExchangeRateResolver::rateAsOf()`. Kurs bertanggal masa depan tidak dipakai. Nilai tanpa kurs dikeluarkan dari perhitungan dan dilaporkan.

`latestRate()` tetap hanya untuk membuat snapshot baru. Jangan mencampur kedua lapisan.

**Historical Purchasing memakai kurs tahunan** (`annual_exchange_rates`), khusus halaman Historical (termasuk mode PR, drawer, ringkasan dan grafik). Tahun kurs berasal dari tanggal PO untuk histori pembelian dan tanggal submit quotation untuk penawaran berjalan (fallback `created_at` untuk data legacy), melalui kalender `BusinessTime`. Mata uang analisis pilihan berlaku juga saat kedua sumber memiliki mata uang asing yang sama. Konversi = harga × kurs asal tahun transaksi ÷ kurs tujuan tahun transaksi; IDR selalu 1. Kurs tahunan kosong menghasilkan null dan dikeluarkan dari agregasi, tanpa fallback ke snapshot/kurs efektif/tahun lain. Agregasi berbobot mengelompokkan tahun dan mata uang sebelum konversi. Antar Supplier, vs Harga Terbaik, serta snapshot dokumen tetap memakai kontrak sebelumnya.

Admin mengelola matriks kurs tahunan melalui `admin.exchange-rates.annual.store`; dashboard hanya ringkasan baca. Exchange Rates memisahkan tab kurs efektif (default) dan tahunan. Matriks tahunan menampilkan lima tahun tersimpan per halaman, tahun menyamping secara kronologis; `annual_year` adalah filter, sedangkan `annual_edit_year` memilih satu kolom input tanpa menghilangkan tahun pembanding. Tambah tahun (`annual_new=1`, `annual_new_year`) hanya membuat kolom draft di tampilan sampai disimpan. Selama edit, filter/pagination/aksi tahun lain nonaktif; satu form POST membungkus tabel agar input dan pengingat perubahan existing tetap terhubung. Error tahunan mempertahankan nilai serta token revisi lama melalui error bag `annualRates`; error kurs efektif terpisah. Sukses membuka halaman matriks yang memuat tahun tersimpan. Satu revisi lengkap USD/JPY/CNY disimpan atomik; IDR tidak memerlukan row. Koreksi append-only, unique `(year, revision, currency)`, memakai expected revision untuk menolak form stale. Setelah tiga retry transaksi habis, hanya deadlock MySQL/MariaDB `40001`/`1213` yang dikembalikan sebagai penolakan tahunan untuk muat ulang/tinjau; error DB lain tetap diteruskan. `AnnualExchangeRateResolver` scoped per request membaca revisi terbaru; tidak ada cache hasil Historical yang melintasi request. Migrasi additive `2026_11_03_000001` tidak mengisi kurs otomatis dan rollback menolak histori yang sudah terisi. Keberadaan file migrasi bukan bukti penerapan pada database aplikasi.

Interaksi kedua tab Exchange Rates (tab, filter, pagination, Tambah/Ubah/Batal, serta Simpan) memakai fragmen Blade melalui `AdasiServerTabs` dan adapter lazy `exchange-rates.js`, tanpa reload dokumen. GET fragmen hanya dikenali lewat `X-Adasi-Server-Tabs: 1`; respons memuat `html`, `nav`, `tab`, `url` dan `Cache-Control: private, no-store`. Tidak ada cache/prefetch fragmen pada halaman ini agar token revisi selalu segar. POST JSON mengembalikan `redirect` dan `message` tanpa flash; POST biasa tetap redirect/flash. Validasi JSON 422 mempertahankan input/token lama dan konflik menawarkan tindakan tinjau terbaru yang eksplisit. Pengingat perubahan, proteksi Back/Forward, penguncian input saat GET mengganti form, serta pencegahan submit ganda tetap berlaku. Modal kurs efektif permanen di luar fragmen; kalender disinkronkan setelah reset. Shared SDK/unsaved guard memakai opt-in managed history; perilaku menu lain tetap mengikuti default existing.

### 3. Kurs terbaru hanya dipilih ketika snapshot baru dibuat

```php
$rate = ExchangeRate::latestRate($currency); // dipakai saat quotation di-submit; cache 60 menit
```

Cache di-invalidate otomatis lewat `booted()` saat ada `ExchangeRate` baru dibuat.

Fallback kurs terbaru pada pembuatan PO hanya dipakai ketika snapshot quotation tidak tersedia. Setelah `exchange_rate_id` tersimpan pada dokumen, pembacaan historis harus menggunakan relasi snapshot, bukan mengulang query kurs terbaru.

> Jangan overwrite kurs lama — selalu `INSERT` baru agar histori dan snapshot tetap akurat.

---

## Format Nomor Dokumen

Format PR : `REQ/MM/YYYY/XXX` | Contoh: `REQ/05/2025/001`
Format PO : `PO/MM/YYYY/XXX`  | Contoh: `PO/05/2025/001`
Format Shipment : `SHP/MM/YYYY/XXX` — gunakan `Shipment::generateShipmentNumber()`.

Penomoran memakai tabel **`document_sequences`** (`type`, `year`, `month`, `last_number`, unique per `type+year+month`) di dalam transaksi dengan `lockForUpdate()`, supaya dua user yang submit bersamaan tidak mendapat nomor yang sama.

**Selalu pakai helper yang sudah ada — jangan menghitung nomor sendiri:**

```php
$prNumber = PurchaseRequisition::generatePrNumber();  // REQ/05/2025/001
$poNumber = PurchaseOrder::generatePoNumber();        // PO/05/2025/001
$shipmentNumber = Shipment::generateShipmentNumber();
```

> Pola lama `count() + 1` **tidak boleh dipakai lagi** — pola itu menghasilkan nomor duplikat saat ada submit bersamaan, dan tidak sinkron dengan `document_sequences`.
>
> Nomor PR baru di-generate saat PR **di-submit**; PR berstatus `draft` boleh punya `pr_number` bernilai `null`.

PO tidak memiliki lagi kolom `quotation_id`. Jangan membuat query, validasi, atau relasi baru yang mengandalkan `purchase_orders.quotation_id`; gunakan pivot `po_quotations` melalui `PurchaseOrder::quotations()` atau `Quotation::purchaseOrders()`.

---

## Modul Perbandingan Harga

Sudah ada 3 view terpisah di `resources/views/purchasing/comparison/` (`inter-supplier`, `historical`, `vs-best`), ditangani `InterSupplierComparisonController`, `HistoricalPriceComparisonController`, `VsBestPriceComparisonController`, dan `PriceComparisonAwardController` (logika bersama di `Concerns\PriceComparisonSharedTrait`):

| View | Isi |
|---|---|
| Antar Supplier | Semua quotation satu PR ditampilkan side-by-side + grafik batang |
| Historis | Grafik garis harga satu material dari satu supplier lintas periode |
| vs Harga Terbaik | Harga saat ini vs `MIN(price_per_kg)` histori material yang sama |

> Analitik perbandingan (Mission 07) memakai Exchange Rate Benchmark pada tanggal evaluasi, dalam mata uang analisis pilihan (`?currency=` IDR/USD/JPY/CNY, default IDR); lihat §Konversi Kurs → 2. Sel matriks inter-supplier dan nilai dokumen tetap memakai kurs snapshot. Riwayat pembelian dihitung `PurchaseHistoryPriceService` (rata-rata tertimbang Σ(harga×KG pesanan)/ΣKG lintas mata uang, BCMath); mata uang tanpa kurs dikeluarkan dan dilaporkan, tidak pernah `COALESCE(rate, 1)`. Pada tab Historical, filter **Shape** (`#historicalShapeFilter`, di kanan Material) hanya mempersempit daftar Material di sisi klien dan tidak ber-`name` (tidak ikut submit); bentuk yang dianalisis selalu berasal dari opsi Material terpilih lewat hidden `shape`, dan fallback ke bentuk pertama untuk nama material yang tidak cocok tetap berlaku.

Sisi supplier punya modul serupa yang terbatas pada datanya sendiri: `SupplierPriceHistoryController` + `SupplierPriceHistoryBuilder`.

**Grid perbandingan (11 Desember 2026):** tabel daftar pada tab Historical (supporting bulanan/tahunan, ringkasan per material) dan Commercial Overview Antar Supplier memakai `<x-ui.ag-grid variant="detail" mode="local">` yang dibangun `App\Support\Grid\PriceComparisonLocalGrids`; matriks award, indikator harga, dan tabel perbandingan berpasangan tetap tabel semantik. Company-Wide Reference Price tidak lagi menjadi tabel terpisah di halaman: kolom grid `company_ref_price` / `company_ref_delta` tersembunyi default dan ditampilkan lewat toggle toolbar `aria-pressed` (`#historicalCompanyRefToggle`, daftar kolom dari `data-period-fields`), sedangkan ringkasannya ada di dialog menu References (`#historicalCompanyReferenceDialog`): per material satu grid lokal kategori aturan × tahun (rata-rata tertimbang, terendah, pembelian terakhir, basis PO/kg + jumlah baris impor) dengan tautan ke tab Benchmark Historis (`purchasing.master-data.reference-prices.index?tab=benchmark&search=`), tanpa pilihan kategori, blok KPI YTD, atau daftar PO sumber. `buildCompanyWideReferenceBenchmarks()` menghitung benchmark (PO portal + histori impor, seluruh supplier, kurs tahunan) untuk **setiap** kategori aturan aktif per material (`items[].categories`, dimuat batch lewat `HistoricalReferencePriceService::preloadForMaterialRules()`), dan `attachCompanyReference()` membandingkan setiap baris bulanan dengan kategori (`category_key`, fallback label `range_classification`) dan tahun bisnisnya sendiri; baris di luar semua aturan berstatus `no_category`, tanpa data tahun/kategori itu `unavailable`, dan baris tahunan (agregat lintas kategori) `mixed_categories`, ketiganya tanpa angka. Grid vs Harga Terbaik menambah kolom `reference_price` / `ref_delta` (non-sort/non-filter, dihitung per halaman lewat `ReferencePriceBenchmarkResolver` seperti Antar Supplier). Payload JSON polos (`tableData`) hanya bertambah field `category_key`. Skrip ketiga tab berada di `public/assets/js/price-comparison.js` dan `price-comparison-pr.js` (bukan Blade, supaya di-cache browser); `_scripts.blade.php` hanya mengirim teks terjemahan dan ikon lewat JSON `#priceComparisonConfig`, jadi teks baru didaftarkan di sana dan dibaca lewat `comparisonCopy['key']`. Uji: `HistoricalBenchmarkIntegrationTest`.

---

### Master Harga Referensi dan Master Data Material

- Master Material / HS Code dikelola Admin dan Purchasing (`MaterialMasterPolicy`, `HsCodeRulePolicy`; route Purchasing `purchasing.master-data.*`, tanpa akses area Admin lain). Hapus permanen hanya bila tidak direferensikan, dua fase lewat `MasterDataDeletionService`: hapus + audit `deleted` dalam satu transaksi; penolakan (termasuk backstop FK RESTRICT) diaudit `delete_refused` setelah transaksi. Audit di `master_data_audit_logs` bersifat append-only.
- Kurs (`ExchangeRatePolicy`): Kurs Efektif dan Matriks Kurs Tahunan dikelola Admin (`admin.exchange-rates.*`) dan Purchasing (`purchasing.master-data.exchange-rates.*`) melalui `ExchangeRateController` di bawah trait `ResolvesMasterDataRoutes`. Purchasing menaruh menu Kurs pada grup Master Data di sidebar navigasi. Role non-admin/purchasing ditolak (`403`).
- `material_reference_prices` (Master Harga): versi append-only lewat `MaterialReferencePriceService` (create, supersede = versi lama ditutup X−1, void dengan alasan, catatan); tidak ada edit harga atau hapus. Overlap dimensi/tanggal (akhir terbuka = 9999-12-31) per material+bentuk+mata uang dicegah di bawah lock baris `material_masters`.
- `ReferencePriceResolver` hanya membaca, memakai dimensi kunci **penawaran** (Flat: tebal; Round/Hollow: diameter luar) tanpa fallback ke PR, dan tidak pernah memblokir. Service ini terdaftar sebagai `scoped` di `AppServiceProvider` (otomatis di-reset pada `RouteMatched`, `JobProcessing`, serta model event `MaterialReferencePrice::saved` / `deleted`), dan menyediakan `preload(array $materialMasterIds)` untuk batch-load seluruh band aktif sekaligus. `InterSupplierComparisonController::interSupplier()` memanggil `preload()` sebelum loop item PR serta memoize `PurchaseHistoryPriceService::summarize()` per `(material_master_id, material_name, shape, key, currency, evaluation_date)` dalam satu request (`$historySummaryMemo`). `PurchaseOrderGenerationService` menulis tepat satu `award_reference_price_snapshots` per award (matched/not_available) di transaksi pembuatan PO; snapshot immutable dan PO sebelum aktivasi tidak di-backfill ("not captured"). `procurement:reconcile` melaporkan `po_missing_reference_snapshot_after_activation`.
- Pada `VsBestPriceComparisonController::vsBestGridData()` (`purchasing.comparison.vs-best.grid-data`, mode `infinite` opt-in), ringkasan default tak-terfilter tetap memakai cache 5 menit (`VsBestPriceQueryService::vsBestSummaryCacheKey()`), sedangkan ringkasan hasil filter (`date_from`, `date_to`, `material_name`/`shape`, `search`, dan QBE `filters`) di-cache 60 detik berdasarkan kunci terparameterisasi untuk menghindari scan ulang pada scrolling/sorting AG Grid.

## Item Award dan Shipment Impor

- `PrItemAwardService` memilih supplier per PR item; item harus available dan quotation harus award-eligible (`submitted`/`accepted`). `all_unavailable` bukan penawaran yang dapat di-award.
- Quotation yang dirujuk award atau PO (termasuk PO soft-deleted) dibekukan: tidak boleh accept/reject/request revision dan tidak boleh direvisi supplier. Satu-satunya aturan adalah `Quotation::isReferencedByAwardOrPurchaseOrder()`, dipakai `canApproveBy()`/`canRequestRevision()`, halaman review Purchasing (lock PR → Quotation), quick action chat, `ConversationPresenter`, dan form revisi supplier. Jangan menulis ulang query ini inline. `procurement:reconcile` melaporkan `unassigned_award_on_ineligible_quotation_count` untuk data lama. Uji: `Procurement/QuotationReviewInvariantTest`.
- PO komersial memakai item yang di-award jika award tersedia, dengan fallback legacy yang sudah ada. Gunakan `PurchaseOrder::commercialQuotationItems()`, `commercialQuotations()`, dan `withResolvedTotalIdr()`; jangan menjumlahkan seluruh isi quotation untuk PO yang hanya menerima sebagian item.
- `ShipmentService` menangani draft, submit, cancel, arrival, dokumen, dan alokasi di dalam transaksi/row locks. Fulfillment memakai `shipped_qty` integer pcs; `actual_weight_kg` adalah berat aktual, bukan pengganti quantity.
- Gunakan helper fulfillment dan `reconcileOperationalStatus()` pada `PurchaseOrder` untuk status/penerimaan. Jalur legacy arrival dijaga `isLegacyArrivalEligible()`/`hasLegacyOnlyArrivalState()`; jangan melewati guard untuk mengubah PO legacy menjadi shipment-based receiving.
- Dokumen shipment terhubung ke `ShipmentDocument::attachments()`; `customsDocumentationSummary()` (baca) dan `reconcileCustomsDocumentationStatus()` (tulis) memakai status turunan di bawah untuk Invoice/BL/Packing List/Form E pada PO.
- **Sinkronisasi dokumen PO dengan Shipment (Gate 2, Decision B; satu sumber 3 November 2026):** `shipment_documents.status` adalah sumber kebenaran per shipment. Status level PO **diturunkan** = status paling belum maju (rank `PoDocument::STATUS_RANKS`) di antara shipment aktif (`submitted`/`arrived`), `pending` bila belum ada; PO legacy tetap status manual. Satu rumus: `CustomsDocumentationProgressCalculator::derivedStatuses()` / `derived_status`; halaman PO Purchasing, PO Supplier, header X/4 dan dashboard membaca hasil yang sama, dan GET tidak menulis. `po_documents.status` non-legacy hanyalah cache dua arah (naik **dan** turun) yang ditulis `PoDocument::recomputeForPurchaseOrders()` **setelah commit** (`recomputeAfterCommit()`, di bawah lock `po_documents`) oleh setiap penulisan dokumen shipment, submit shipment, dan cancel shipment; jangan menghitungnya di dalam transaksi tulis (snapshot basi/deadlock). Semua perubahan status oleh Purchasing, baik dialog halaman PO (`updateSelected()`) maupun form halaman Shipment (`updateShipmentDocument()`), lewat inti service yang sama: target per `doc_type` (`ALLOWED_TARGETS`), shipment aktif, bukti file valid untuk verified/done, alasan wajib saat turun/setara, cek stale (409), audit di `notes`, notifikasi pembuat PO, dan notifikasi Supplier (`shipment.document_status_updated`). Keempat jenis dokumen (Invoice, Packing List, BL, Form-E) memakai alur yang sama `pending → received → verified`; status lama BL/Form-E (`issued`/`processing`/`done`) tetap terbaca (rank) tetapi bukan target lagi, dan form menampilkannya sebagai opsi nonaktif. Upload Supplier pada dokumen `pending` memberi `received` (`INITIAL_UPLOAD_STATUS`); re-upload tidak mengubah status; verified/done menolak upload. Endpoint `po_documents` legacy hanya untuk PO legacy; PO berbasis award tanpa Shipment aktif menampilkan state menunggu shipment, bukan status manual. Drift cache dilaporkan `procurement:reconcile` (`po_document_status_drift_count`) dan diperbaiki `procurement:resync-document-status` (dry-run default, `--execute`; tidak mengubah `shipment_documents`). Uji: `Procurement/PoShipmentDocument*Test` (termasuk `PoShipmentDocumentStatusConsistencyTest`).
- **Ordered line (Gate 2):** `PurchaseOrder::orderedLines()` adalah satu-satunya resolver qty/KG/amount per baris PO, dengan urutan nilai award yang dibekukan → `ordered_qty` terpilih → award legacy (offer) → PO legacy tanpa award. Hasilnya `App\Support\Procurement\OrderedLine` (decimal string skala 4); PDF PO, detail export, dan halaman PO membaca dari sana. Jangan menurunkan ulang angka dari offer.
- **Spec acceptance dan event award:** `PrItemAwardService::applySelection()` menulis `spec_acceptance_snapshot` + hash saat seleksi award Purchasing menerima spesifikasi offer, dan mencatat setiap seleksi, ordered qty, acceptance/revoke, dan freeze ke `pr_item_award_events`. Model event menolak update/delete.
- **Kelola supplier undangan setelah PR submitted:** `PurchaseRequisitionSupplierController` (role purchasing mana pun) menambah/menghapus undangan hanya saat status `submitted`/`bidding` dan PR sudah punya daftar undangan (PR tanpa undangan terbuka untuk semua supplier, jadi menambah satu akan menutupnya: ditolak). Hapus ditolak bila supplier sudah punya quotation (termasuk soft-deleted) atau merupakan undangan terakhir. PR dikunci `lockForUpdate` dan status/guard dicek ulang; setiap perubahan masuk `pr_supplier_invitation_events`, penambahan memicu notifikasi `pr.supplier_invited` ke supplier.
- **Logistics terms:** submit PR mewajibkan `port_of_discharge` dan `incoterm`; draft boleh kosong atau sebagian. Daftar kode ada di `config('procurement.logistics')` / `LogisticsTerms` dan dicerminkan CHECK constraint. PO menyalin logistics dari PR; konsolidasi PR dengan logistics berbeda (termasuk kosong lawan terisi) ditolak tanpa menulis apa pun. Uji: `PrLogisticsSubmissionTest`, `PoLogisticsGuardTest`.
- **Gate Ready to Ship dan status Arrived (3 November 2026):** supplier hanya dapat menyimpan draft atau submit shipment untuk item ber-award yang progress supplier terakhirnya `ready_to_ship` (tanpa baris progress = belum siap). `ShipmentService` menegakkannya di `syncDraftItemsWithinTransaction` dan `submitShipment`, setelah lock PO, lewat `PrItemAward::isReadyToShip()` (satu-satunya predikat; jangan menulis ulang query-nya); penolakan memakai `BusinessRuleArgumentException`. Picker `Supplier\SupplierShipmentController::create/edit` hanya menawarkan item siap dan menjelaskan jumlah yang disembunyikan; draft lama yang itemnya tak lagi siap tetap bisa dibuka (ditandai), tetapi simpan/submit ditolak. PO legacy tanpa award tidak digate. Flag `require_ready_to_ship_for_shipment` (`PROCUREMENT_REQUIRE_READY_TO_SHIP`, default aktif) adalah saklar rollback; `phpunit.xml` mematikannya untuk suite umum dan `Procurement/ShipmentReadyToShipGuardTest` menyalakannya. Aturan ini menggantikan keputusan 8 September 2026 bahwa Ready to Ship tidak menggate shipment. **Arrived** hanyalah status tampilan turunan (`MaterialProgressService::projectionForAward` → `progress_status/label/tone/badge`): muncul bila tidak ada sisa qty di supplier, tidak ada yang in transit, dan ada qty yang sudah tiba/diterima QC; kedatangan parsial dengan sisa qty tetap menampilkan stage manual. Ia tidak disimpan, tidak masuk `PoItemProgressUpdate::STATUSES`/`STAGE_RANKS`, sehingga supplier tidak dapat menyetelnya; key `manual_progress_*` tetap stage tersimpan. Uji: `PoItemMaterialProgressTest` (P-12a..e), `Procurement/ShipmentReadyToShipGuardTest`.
- **Overdue dan proyeksi:** `actual_arrival` adalah kedatangan terakhir, bukan penerimaan penuh; PO berbasis shipment yang aktif lagi setelah kedatangan parsial tetap overdue. Accessor `is_overdue` dan kembarannya `PurchaseOrder::whereOverdue()` adalah satu-satunya predikat untuk daftar, filter, dan export. `fulfillmentProjection()` hanya untuk tampilan; `ShipmentService`, QC, dan guard wajib membaca ulang data segar.
- **Feature flag procurement** (`config/procurement.php`, dibaca lewat `ProcurementFeatures`): `po_generation_enabled` (kill switch pembuatan PO, default aktif), `ordered_quantity_write_enabled` (default nonaktif), `allow_offer_surplus` (hanya berlaku bila jalur tulis ordered qty aktif; kombinasi tidak konsisten fail-closed), `shipment_mtc_enabled`, `require_ready_to_ship_for_shipment` (gate Ready to Ship, default aktif), `require_po_acknowledgement_before_shipment` (`PROCUREMENT_REQUIRE_PO_ACK`, default nonaktif), `require_sales_contract_before_shipment` (`PROCUREMENT_REQUIRE_SALES_CONTRACT`, default aktif), `require_commercial_invoice_for_shipment` (`PROCUREMENT_SHIPMENT_INVOICE_REQUIRED`, default aktif), serta `require_preshipment_for_shipment` (`PROCUREMENT_REQUIRE_PSI`, default aktif; `phpunit.xml` mematikannya untuk suite umum). `procurement:reconcile` melaporkan nilai flag dan metrik logistics.
- **Pre-Shipment Inspection (PSI, 19 November 2026):** Data master PSI per supplier dibagi menjadi 1 Exporter default (`supplier_preshipment_profiles`, `exporter_*`) dan banyak Location of Goods (`supplier_goods_locations`, soft-delete, `is_default`, maks. 20 aktif per supplier, dikelola lewat `supplier.goods-locations.*` + `SupplierGoodsLocationPolicy`), sedangkan setiap shipment menyimpan snapshot immutable di `shipment_preshipment_inspections` (`goods_location_id`, `supplier_same_as_exporter`, `revision_count`, `last_revised_at`, `updated_by`). Logika terpusat di `PreshipmentInspectionService` dan `PreshipmentValidation`: "Same as Exporter" menyalin field di server, master hanya diperbarui bila supplier opt-in saat Draft, edit post-submit hanya boleh saat `submitted` (terkunci saat `arrived`/`cancelled`) dengan audit revisi + notifikasi `shipment.preshipment_revised` ke Purchasing (read-only), dan persistensi PSI selalu mengikuti gate Sales Contract (D4/E1). Negara memakai kode ISO 3166-1 alpha-2 (`App\Support\CountryCatalog`), Port of Loading teks bebas dengan saran per-supplier. Uji: `Procurement/PreshipmentInspectionTest`, `Procurement/PreshipmentGoodsLocationTest`, `Procurement/PreshipmentGoodsLocationConcurrencyTest`, `Procurement/PreshipmentMigrationTest`, `tests/js/psi-form.test.mjs`.
- **PO Acknowledgement & Smart Panel (10 November 2026):** Khusus **`PurchaseOrder` (Impor)** (PO Lokal tidak memerlukan acknowledgement supplier), kolom `acknowledgement_status` (`PENDING`, `ACKNOWLEDGED`, `CHANGE_REQUESTED`, `ACCEPTED_CHANGE`), `supplier_promised_date`, `acknowledged_at/by`, dan `acknowledgement_notes` dikelola lewat `PoAcknowledgementService` (Gate `acknowledge` / `respondPromiseChange` + `lockForUpdate()`, `canAcknowledge()` ketat pada status `PENDING`). Endpoint `GET /context-panel/{entityType}/{hash}` (`context-panel.show`, `DocumentChainResolverService` + `<x-ui.smart-panel>`) menegakkan `Gate::authorize('view', ...)` serta isolasi `supplier_id = auth()->id()`.
- **Import Supplier Performance Scorecard v2 (24 Desember 2026; migrasi `2026_12_25_000001`–`000002`, keberadaan file bukan bukti sudah diterapkan):** Evaluasi live berbasis rolling **3 / 6 / 12 bulan WIB** (`Asia/Jakarta`, default 12 bulan, `subMonthsNoOverflow()`) dengan presisi BCMath penuh (`ImportSupplierScorecardService`, `ScorecardDatasetLoader` O(1) batch query, `ScorecardMath`, 6 evaluator di `App\Services\Scorecard\Evaluators\`, `ImportSupplierScorecardData`, `ScorecardPeriod`, `<x-ui.supplier-scorecard>`). Enam KPI berbobot: **Quality (20%)** rasio NG aktual per PO (`qc_items.good_qty/ng_qty`, kumulatif termasuk replacement), **Quantity (15%)** rasio fisik tiba `[Good+NG]` non-replacement pada PO selesai/terinspeksi penuh termasuk short-close (`PurchaseOrderShortCloseService`, `purchasing.purchase-orders.short-close`), **Harga (25%)** delta harga per item vs PO valid sebelumnya pada `(material_master_id + shape)` / fallback `(nama + shape)` dibobotkan `kg` dengan konversi IDR lintas mata uang, **Pengiriman (20%)** rata-rata hari kalender WIB `shipment.submitted_at → MIN(qc.inspected_at)` non-replacement (`shipments.is_replacement`), **After Sales (15%)** Ketersediaan maks 70 + Respon Quotation maks 20 (`purchase_requisition_suppliers.invited_at` / `purchase_requisitions.submitted_at` → `quotations.first_submitted_at`) + Kelengkapan 5 Dokumen maks 10, serta **Legalitas (5%)** dokumen terverifikasi non-kedaluwarsa yang lulus `FileInspection` di `supplier_import_legal_documents` (`ImportSupplierLegalDocumentService`, `SupplierImportLegalDocumentPolicy`: Business License 70, Export License 20, ISO Certificate 10; 0 dokumen = `0.00` dengan bobot 5% tetap aktif). Normalisasi proporsional `(Σ skor berbobot × 100) / bobot aktif` diterapkan bila ada `>= 1` PO terinspeksi QC dan sebagian KPI tidak memiliki sampel; Grade dari Total Skor pembulatan half-up 2 desimal (`A >= 80.00`, `B 50.00–79.99`, `C < 50.00`, `N/A` jika `< 1` PO QC). Dashboard (`{purchasing,admin}.supplier-scorecards.index`), Detail (`{purchasing,admin}.supplier-scorecards.show`), dan export XLSX 7 sheet async (`ImportSupplierScorecardExport`, `{purchasing,admin}.supplier-scorecards.export`) hanya untuk Purchasing & Admin; Import Supplier melihat miliknya di `supplier.dashboard` + `supplier.scorecard.show` tanpa export XLSX. Skor di `supplier.dashboard` berasal dari `recentSummary()` (cache 5 menit per supplier dan periode, tanpa rincian PO); halaman Detail, dashboard Purchasing/Admin, dan export tetap menghitung langsung lewat `evaluate()`. **Local Supplier Scorecard sudah dihapus.** Uji: `tests/Unit/Scorecard/`, `tests/Feature/Scorecard/`, `tests/Feature/Procurement/PurchaseOrderShortCloseTest.php`, `tests/Feature/VendorMaster/SupplierScorecardComponentTest.php`.
- Perubahan award/alokasi/arrival/QC harus mempertahankan ownership supplier, FK/unique constraints, lock ordering, dan histori claim/replacement. Uji `ItemLevelAwardTest`, `PriceComparisonItemAwardTest`, `Purchasing/SplitAwardPoGenerationTest`, dan suite Shipment sesuai jalur yang disentuh.

### Modul QC: antrean, inspeksi, dan dashboard (16 Desember 2026)

- **Antrean:** `PurchaseOrder::scopeAwaitingQcInspection()` adalah satu-satunya predikat antrean (`waiting_qc`, atau `claim_needed` yang shipment penggantinya sudah `arrived` dan belum diinspeksi), dan `PurchaseOrder::linesAwaitingQcExpression()` satu-satunya hitungan material yang harus diinspeksi. Daftar Inspeksi QC (jumlah tab, kolom dan filter Total Item) dan dashboard memakai keduanya; jangan menulis ulang query-nya.
- **Panah drill:** nilai `drill-action` pada `<x-ui.ag-grid>` wajib sama dengan key aksi yang dikirim barisnya. Key yang tidak cocok membuat panah hilang tanpa error. Grid Menunggu Inspeksi memakai `start_inspection`, grid Riwayat memakai `detail`. `GridDrillActionContractTest` memeriksa setiap grid ber-`drill-action` yang memuat `*.grid-data`. Tautan `?tab=history` membuka tab Riwayat.
- **Halaman detail:** `<x-ui.record-workspace>` dengan satu grid lokal `QcLocalGrids::inspectionItems()`, satu baris per material, sehingga tinggi halaman tidak bertambah bersama jumlah material. Selisih terhadap pesanan dihitung `QcItem::measurements()` (BCMath; pembandingnya ukuran yang dibeli PO dari `QuotationItem::orderedSpecification()`, atau PR untuk data tanpa shipment) dan ditandai bila lebih dari `QcItem::DIFFERENCE_LIMIT_PERCENT` (5%). Penanda ini informasi bagi pembaca, bukan penentu OK/NG.
- **Form inspeksi:** tabel form biasa, satu baris per material (`qc/inspections/_entry_lines.blade.php`, `resources/js/qc-inspection-form.js`, `resources/css/qc-inspection.css`). Filter dan pencarian hanya menyembunyikan baris: inputnya tetap aktif dan terkirim, karena server menolak inspeksi yang kurang satu material. Simpan memakai `requestSubmit()` dengan `data-async-submit`, bukan `form.submit()`, supaya foto NG tidak hilang saat ditolak, dan pesan error menyebut nomor baris. Foto per satu kali simpan dibatasi `FileInspectionService::maxFilesPerRequest()`, karena PHP membuang berkas di atas `max_file_uploads` tanpa error; sisanya ditambahkan lewat tab Bukti NG. `compareToOrder()` di JS harus tetap sama dengan `QcItem::measurements()`.
- **Dashboard:** `<x-ui.workbench-360>` pada permukaan Flush. Panel atas yang bisa diatur user adalah `qc.waiting` (wajib), `qc.metrics`, dan `qc.charts`, dibangun dari `<x-qc.figure-tile>` (`resources/css/qc-dashboard.css`, `resources/css/flush/qc.css`); daftar Menunggu Inspeksi dan Inspeksi Terbaru di bawahnya tetap. Key lama `qc.queue` sudah dihapus dan diabaikan pada layout tersimpan. Semua angka dihitung di SQL; jangan memuat seluruh inspeksi ke memori.
- Uji: `tests/Feature/Qc/`, `Architecture/GridDrillActionContractTest`, `ShipmentDocumentsAndQcIntegrationTest`, `tests/js/qc-inspection-form.test.mjs`. Fixture bersama ada di `tests/Support/QcInspectionFixtures.php`.

## Ruang Negosiasi Penawaran Impor

Rencana [IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md](docs/plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md), panduan operasi [NEGOTIATION-WORKSPACE.md](docs/guides/NEGOTIATION-WORKSPACE.md), dan progres [NEGOTIATION-WORKSPACE-PROGRESS.md](docs/results/NEGOTIATION-WORKSPACE-PROGRESS.md). Implementasi lokal Wave 2 bertanggal 21 Desember 2026. Aktivasi staging/produksi mengikuti gate di panduan.

- `NegotiationThread` terkait satu quotation Impor. Versi dan baris snapshot bersifat append-only; status tersimpan `SUBMITTED`, `COUNTERED`, `PENDING_APPROVAL`, `AGREED`, `REJECTED`, `EXPIRED` (status enum `DRAFT` merepresentasikan quotation yang belum memiliki thread). Giliran `BUYER`, `SUPPLIER`, `APPROVER` atau `NONE`. Status efektif kedaluwarsa dibaca menurut `BusinessTime` sebelum scheduler. Counter tidak mengubah harga quotation sampai respons supplier sah. Jangan memakai jumlah dari browser, versi baru dihitung di server. Mutasi mengikat memakai `expected_offer_version` dan `Idempotency-Key`, dengan lock PR, PR items, quotation, thread, lalu conversation. Award dan PO membaca versi disepakati atau guard kompatibilitas data lama; pivot PO menyimpan basis versi.
- `ConversationPolicy` dan `NegotiationThreadPolicy` memeriksa peserta aktif, role, scope import, serta kemampuan keputusan. Auditor dapat membaca. Catatan `internal` hanya untuk Purchasing peserta aktif; predicate `Message::visibleTo()` juga dipakai read receipt, search, attachment, preview, unread dan export. Supplier hanya melihat kanal eksternal dan label buyer reviewing selama approval. Approval default nonaktif; konfigurasi Admin menjaga pemohon tidak menyetujui permintaan sendiri. Akses route admin bukti tidak memberi akses chat biasa.
- Rantai `negotiation_audit_events` memakai HMAC, seq dan prev hash per thread. Kunci kosong menutup aksi mengikat di produksi. Rotasi mempertahankan semua ID kunci verifikasi lama. History dan bukti audit dipertahankan; `negotiations:baseline` dry-run default, `negotiations:verify-audit` read-only dan `negotiations:expire-due` idempoten; scheduler masing-masing 02:45 WIB dan setiap 15 menit. `negotiations:metrics` dan `procurement:reconcile` read-only.
- Flag `NEGOTIATION_WORKSPACE_ENABLED`/`NEGOTIATION_COUNTER_OFFER_ENABLED` default konfigurasi false, `NEGOTIATION_REALTIME_SIGNAL_ENABLED` true. Workspace flag-off mempertahankan UI legacy. Job `RelayNegotiationEvent` disimpan dalam transaksi yang sama dengan mutasi pada antrean `NEGOTIATION_QUEUE` (default `default`); sinyal Pusher hanya membawa identitas/hash dan versi, klien membaca kembali via policy. Antrean non-default membutuhkan worker yang mendengarkan nama itu. Jalur export evidence XLSX `NegotiationEvidenceExport` memakai `ExportDispatcher`, queue `exports`, otorisasi ulang saat generate dan download, serta audit `evidence_exported`. Supplier mendapat bukti eksternal, Purchasing memilih internal secara eksplisit, Admin dapat membaca konteks sesi dari halaman `admin.negotiations.index`. Isi lampiran berupa nama dan SHA-256; tidak menyertakan berkas aslinya.
- Grid Purchasing/Supplier memakai kolom negosiasi server-side ketika flag aktif, QBE, saved view, serta prioritas giliran sendiri dan deadline. Drawer memakai composer, send queue dan sync bersama workspace; aksi mengikat kembali ke workspace penuh. Uji utama `tests/Feature/Negotiation/`, `tests/Unit/Negotiation/`, `tests/js/negotiation-*.test.mjs`. Konkurensi nyata ditaruh di Serial. Verifikasi staging, CI deep, Pusher aktif, worker, TLS/enkripsi penyimpanan dan rollback flag tetap menjadi gate operasional.

## Kalender Bisnis, Tenggat dan Segel Penawaran, Linimasa, Jadwal Kedatangan, Pencarian (24 Desember 2026)

Rencana dan keputusan K1 sampai K12: [IMPLEMENTATION-PLAN-NINE-IDEAS-20261223.md](docs/plans/IMPLEMENTATION-PLAN-NINE-IDEAS-20261223.md). Migrasi `2026_12_23_000001` sampai `000003` dan `2026_12_24_000001`; keberadaan file bukan bukti sudah diterapkan.

- **Hari libur (`business_holidays`, `App\Support\BusinessCalendar`):** satu-satunya sumber hari kerja. Dikelola Admin dan Finance (`BusinessHolidayPolicy`, `admin|finance.business-holidays.*`), awal 2027 diisi dari `database/seeders/data/business_holidays_2027.json`; cuti bersama dihitung tutup dan dapat diubah per tanggal. `DeliveryScheduleValidator` menolak Rabu yang tutup dan menyebut Rabu berikutnya. Aturan `sla:watchdog` memakai hari kerja dan hanya mengirim pada jam kantor, kecuali `ga_advance_settlement_overdue` (hari kalender). Saklar `BUSINESS_CALENDAR_DELIVERY_ENABLED` dan `BUSINESS_CALENDAR_SLA_ENABLED` (default aktif; `phpunit.xml` mematikan keduanya).
- **Tenggat penawaran (`purchase_requisitions.quotation_deadline_at`, UTC):** wajib saat PR di-submit (`PROCUREMENT_REQUIRE_QUOTATION_DEADLINE`, default aktif), hanya dapat diperpanjang dengan alasan (`QuotationDeadlineService`, `purchasing.requisitions.deadline.extend`). `PurchaseRequisition::isQuotationClosed()` satu-satunya predikat; pengajuan pertama setelah tenggat ditolak di bawah kunci PR, sedangkan draft dan revisi yang diminta Purchasing tetap boleh. Kejadian masuk `pr_bidding_events` (append-only).
- **Penawaran tersegel (`is_sealed`, `offers_opened_at`):** pilihan per PR sebelum submit (`PROCUREMENT_SEALED_BIDDING_ENABLED`, default nonaktif, hanya mengatur PR baru). Sampai dibuka lewat `SealedBiddingService::open()` setelah tenggat, semua peran selain supplier pemilik, termasuk Admin, hanya melihat siapa yang sudah menjawab. Predikat: `PurchaseRequisition::hasSealedOffers()` dan kembaran SQL `App\Support\Procurement\SealedOffers`. Kode baru yang membaca `quotations` atau `quotation_items` wajib memakai keduanya dan didaftarkan di `SealedOfferReadPathGuardTest`; `SealedOfferLeakTest` memeriksa isi respons. PR tersegel yang dibatalkan tetap tersegel. Ini segel tingkat aplikasi, bukan enkripsi database.
- **Status PR bagi supplier:** status `bidding` berarti sudah ada yang menawar, jadi jangan tampilkan kepada supplier. Pakai `PurchaseRequisition::statusFor($viewer)` atau status penawaran milik supplier sendiri.
- **Berat pesanan pada QC dan klaim:** `QuotationItem::orderedWeight()` (berat yang ditawarkan, fallback berat PR), sama dengan `OrderedLine`. Draft klaim dari baris NG disusun `ClaimDraftBuilder`.
- **Linimasa (`document_timeline_events`, append-only):** `DocumentTimelineRecorder` dipanggil di dalam transaksi state engine PR, penawaran, PO, shipment, QC, dan klaim serta jalur pembuatannya; catatan gagal berarti transisi batal, sehingga **migrasinya wajib jalan sebelum kode aktif**. Penulisan status baru wajib lewat state engine atau memanggil recorder. `DocumentTimelineService` menggabungkannya dengan histori yang sudah ada dan menyaring untuk penonton: supplier hanya melihat peran petugas, tanpa alasan internal, tanpa kejadian supplier lain, dan tanpa status `bidding`. Tampil di `<x-ui.timeline>` dan Smart Panel (`context-panel.timeline`).
- **Jadwal Kedatangan (`purchasing|supplier.arrival-schedule.index`):** papan PO, papan shipment, dan kalender yang hanya dibaca, lewat `AdasiServerTabs`. Terlambat memakai `PurchaseOrder::whereOverdue()`. Halaman mengembalikan 403 bila akses menu Purchase Order atau Shipment dicabut.
- **Pencarian dokumen (Ctrl/Cmd+K, `global-search.index`):** `App\Services\GlobalSearch\GlobalSearchService` dengan satu `SearchProvider` per jenis. `pages()` menyebut route yang wajib terbuka bagi user (peran, scope, menu access, maintenance) dan `query()` menerapkan aturan baris dari daftar atau policy yang sama; jenis dokumen baru ditambah sebagai provider dengan aturan itu dan baris di matriks `GlobalSearchTest`. Hasil hanya nomor, nama, status, dan tautan. Dialognya satu di jendela teratas; iframe workspace memintanya lewat `window.parent.AdasiGlobalSearch`.
- Uji: `tests/Feature/BusinessCalendar/`, `tests/Feature/Timeline/`, `tests/Feature/GlobalSearch/`, `Procurement/{QuotationDeadline*,SealedBidding*,SealedOfferLeak,ArrivalSchedule}Test`, `SealedOfferReadPathGuardTest`, `tests/js/global-search.test.mjs`.

## Contact Person Supplier Impor

- PIC tunggal di `suppliers.pic_name/pic_email/pic_phone`, dipakai bersama Impor dan Lokal (tanpa kolom PIC terpisah). Ditampilkan ke Purchasing lewat `quotations._supplier_pic` (Decision 10).
- Supplier Impor mengusulkan PIC di `supplier.company-profile.*` → `SupplierChangeRequest` dengan `change_type = contact` (`TYPE_CONTACT`, payload hanya `CONTACT_FIELDS`). Request `profile` tetap jalur Vendor Profile Lokal dan tetap mensyaratkan `isLocalEligible()`.
- Review di `purchasing.import-suppliers.*` oleh Purchasing (service juga menerima Admin; Finance ditolak). Antrean Finance Vendor Master dan Purchasing Local Vendors memakai `excludingContact()`.
- Satu pending `contact` per supplier: submit baru dan edit langsung (`VendorChangeRequestService::updateContact()`, alasan wajib) meng-`CANCELLED` pending lama di bawah lock `users`. Approve menolak request stale bila PIC saat ini ≠ `current_data_snapshot`. Audit `vendor_contact_approved` / `vendor_contact_updated` di `local_finance_audit_logs`; notifikasi domain `import`. Uji: `ImportSupplierContactTest`.

---

## Local Supplier, GA, dan Unified Payment Engine

### Local PO/GR dan Financial Ceiling

- Local PO memiliki satu `pr_number` opsional (maks. 100 karakter; migrasi `2026_10_14_000001`). Satu PR dapat dipakai beberapa PO; bukan relasi ke PR core Impor. Impor PO menambahkan Q berjudul `PR`, mempertahankan A–P dan berkas lama. Pengulangan PO menggabungkan kosong dengan satu PR; dua PR berbeda memblokir seluruh file. PO existing yang cocok dapat diisi PR-nya bila kosong, tanpa mengganti/menghapus PR terisi. `FILL_PR`/`po_pr_filled` membuat impor PR-only dapat dikonfirmasi; audit dan perubahan metadata tetap atomik dalam transaksi file dengan lock PO. Create PO manual dan edit PO yang PR-nya kosong mendukung PR existing atau input baru melalui mode opsional searchable-select; PR terisi readonly dan penggantian/penghapusan ditolak backend. Saran hanya untuk Finance/Admin/Purchasing, lintas supplier, unik tanpa membedakan kapital, minimum 2 karakter, debounce 300 ms dan maksimum 20 hasil; respons hanya nomor PR. Pengisian saat edit diaudit di bawah lock PO dalam transaksi yang sama. Tidak ada penggantian PR, backfill otomatis, atau perubahan perhitungan keuangan. Kolom nullable memakai indeks non-unique dan rollback menolak referensi yang sudah terisi. Keberadaan migrasi bukan bukti diterapkan pada database aplikasi/produksi.

Sumber implementasi: [LocalGrReservationService](app/Services/LocalInvoice/LocalGrReservationService.php), [LocalProcurementMasterService](app/Services/LocalInvoice/LocalProcurementMasterService.php), serta model/migrasi Local PO/GR.

- Purchasing dan Finance mengelola **satu** master `local_purchase_orders` / `local_goods_receipts`. PO lokal IDR-only; lifecycle PO `OPEN → CLOSED/CANCELLED`, GR `AVAILABLE → RESERVED → INVOICED`, dengan cancel/release sesuai service.
- Invoice authoritative memilih tepat satu PO dan minimal satu GR utuh milik supplier/PO tersebut. Server mengunci PO/GR, menolak GR duplikat/tidak tersedia, dan mencatat nomor/quantity snapshot. Tidak ada partial GR allocation.
- **Skema terbaru memakai quantity GR, bukan nominal GR.** `qty` positif (maks. tiga desimal), `uom` opsional (maks. 3 karakter, `2026_10_07_000001`), `description`, serta `gr_qty_snapshot` / `gr_uom_snapshot` menggantikan data nominal yang dihapus `2026_09_24_160000`. Jangan menulis query `received_amount`/`gr_amount_snapshot` atau memvalidasi DPP sebagai jumlah nominal GR.
- DPP (`invoice_amount`) divalidasi terhadap financial ceiling `LocalPurchaseOrder::total_amount`. `LocalGrReservationService` menjumlahkan invoice lain pada PO, mengecualikan `REJECTED` dan `CANCELLED`, lalu memakai BCMath untuk memastikan total DPP tidak melampaui PO. Ikuti filter aktual ini; jangan mengubah status yang mengurangi ceiling secara diam-diam.
- Submit mereservasi GR, revision mempertahankan/menyesuaikan reservasi secara atomik, rejection/cancellation/expiry me-release reservasi, dan approval Ready to Pay mengonsumsi GR. PO CLOSED hanya boleh melanjutkan set reservasi existing yang sama.
- Pemulihan akibat kesalahan pembatalan di portal: supplier dapat mengajukan ulang invoice `CANCELLED` atau `EXPIRED` miliknya (`LocalInvoice::RECOVERABLE_STATUSES`) melalui revisi existing; nomor invoice/pengajuan tetap dan pemeriksaan dimulai kembali pada revision baru. Finance/Admin/Purchasing dapat memulihkan PO `CANCELLED → OPEN` dan GR `CANCELLED → AVAILABLE`; PO tidak memulihkan GR otomatis. Alasan maksimal 1.000 karakter dan konfirmasi bahwa dokumen bisnis masih berlaku wajib, beserta histori/audit. GR membutuhkan PO OPEN dan tidak boleh memiliki owner/reservasi/konsumsi aktif; invoice dengan voucher/pembayaran/alokasi aktif ditolak. Nomor tetap unik: impor yang memuat PO/GR cancelled diblokir dengan pesan pemulihan, termasuk saat status berubah setelah preview. Tidak ada pemulihan otomatis, penghapusan histori, atau penggunaan ulang nomor sebagai row baru.
- Import PO dan GR terpisah mendukung XLSX/CSV/XLS melalui preview background → token milik pemohon → confirm background pada queue `imports`, staging private, validasi ulang, transaksi seluruh file, dan audit. CSV memakai susunan kolom Infor yang sama; XLSX/CSV maksimal 70.000 baris data, XLS maksimal 65.535 pada sheet pertama; ukuran maksimal XLSX/XLS 10 MiB dan CSV 25 MiB. Fitur import gabungan PO + GR sudah dihapus. Import create/add-only; jangan overwrite master atau mengirim ulang isi spreadsheet dari client sebagai sumber authoritative saat confirm. Lihat `docs/guides/LOCAL-PROCUREMENT-IMPORTS.md`.
- **Performa import PO/GR (17 Desember 2026, migrasi `2026_12_17_000002`):** satu file diinspeksi isinya tepat satu kali (`isInspected()`), dan tidak ada baris yang dibaca sebelum inspeksi lulus. XLSX besar (`large_file`) hanya diperiksa metadatanya di request web, lalu diinspeksi worker (`PENDING` → `VALIDATED`/`REJECTED`); file kecil tetap dijawab langsung dengan 422. File dibaca di luar kunci `users`. Simpan PO dan simpan GR masing-masing satu per satu lewat `GET_LOCK` (web menunggu 2 detik lalu menyerahkannya ke queue), transaksi seluruh file berjalan READ COMMITTED, operator dikunci shared, dan nomor yang didaftarkan user lain saat simpan (`1062`) menjadi `VALIDATION_FAILED` yang dapat diperiksa ulang. Dua jalur cepat default nonaktif dan diaktifkan satu per satu: `projected_reader` (`LocalProcurementProjectedXlsxReader`, XLSX) dan `set_based_commit` (`LocalGrSetBasedCommit`, GR saja, memakai kolom staging bertipe). Keduanya wajib menghasilkan baris, pesan, GR, dan `after_values` audit yang identik dengan jalur lama; pertahankan jalur lama dan jangan memakai `upsert`/`INSERT IGNORE`. Uji: `LocalGrSetBasedCommitTest`, `LocalImportInspectionTest`, `LocalImportCommitConcurrencyTest` (Serial), `LocalProcurementProjectedReaderTest`.
- **Antrean, progres, dan pemantauan import (17 Desember 2026, migrasi `2026_12_17_000003`):** `queued_at` diisi setiap kali import masuk queue; respons status menambah `queue_position`, `progress.rate_per_second`/`eta_seconds`, dan `previous_import` (peringatan file sama yang sudah COMPLETED, tidak memblokir). Upload/periksa ulang yang perlu worker ditolak 422 bila `max_queue_work` (default 10, seluruh portal, batas lunak) import belum selesai; fast path dan simpan import yang sudah ditinjau tidak pernah ditolak. Setiap tahap worker menulis satu baris JSON `local_import.stage` ke channel `queue` dan `stage_metrics` (`LocalProcurementImportMetrics`, tanpa isi baris), dicatat di luar transaksi simpan. Worker yang menyelesaikan tahap mengirim satu notifikasi per percobaan dan tahap (`LocalProcurementImportNotifier`, domain global). Admin melihat `admin.import-health.index`. CSV error menambah kolom nilai dan saran di ujung. Uji: `LocalImportResilienceTest`, `tests/js/local-import-pace.test.mjs`; kriteria beban: `tests/Support/local-procurement-import-load-criteria.php`.
- Modal import mereset file/token/preview saat dibuka. Panel “Import belum selesai” memuat daftar aktif PO/GR milik user melalui `imports.index?active=1`, tanpa otomatis memilih preview. User dapat melanjutkan import (termasuk pindah modal PO/GR), memuat ulang daftar, atau membatalkan import yang belum IMPORTING. Semua aksi memakai endpoint policy/CSRF existing. READY tetap memakai slot bersama sampai selesai, dibatalkan atau expired.
- Modal import PO/GR mengelompokkan proses menjadi Sedang diproses/Perlu tindak lanjut dengan opt-in `include_recoverable=1`; `active=1` existing tetap kompatibel. Pemilik dapat POST `imports.revalidate` untuk READY/VALIDATION_FAILED/FAILED dengan `expected_attempt`, selama file private masih valid, tidak dibersihkan, dan expiry belum lewat. Recheck memakai berkas asli, membuat job/generation token baru, dan tidak menyimpan master sebelum Simpan. Expiry tetap sejak upload awal (24 jam), tidak diperpanjang. Counter slot hanya status aktif; token legacy diterima sampai revalidation pertama. Hasil lama dibatasi oleh attempt/owner-job key; client menolak respons lama dan menghapus token saat recheck. Ringkasan menghitung data baru valid dan nomor baris error unik; metadata error berisi kode/context plus tautan role-aware, tanpa parsing pesan. Sukses tampil sampai user memilih Lihat hasil impor; Tutup/Perbarui status tidak menjalankan ulang atau membatalkan proses.
- Progres modal import memakai polling ringan `imports.status?progress_only=1` setiap 3 detik. Progres penyimpanan bersifat advisory melalui file cache (`owner_job_key` + execution, TTL 1 jam), karena master/audit tetap satu transaksi; status database COMPLETED saja yang membuktikan sukses. Web dan worker harus berbagi server/path cache yang sama. Teks import dimuat sekali per halaman lewat `JsTranslations::localImportPayload()`, di luar kamus global. Detail PO Finance/Purchasing/Supplier memakai feed GR owner/PO-scoped lewat AG Grid (`*.goods-receipts.grid-data`, `LocalGoodsReceiptTableController::gridData()`, maksimal 100 baris/halaman, SSR `:initial-rows` / `:initial-pagination`, multi-sort hingga 3 kolom, serta modal edit/batal/dokumen/restore untuk operator). Summary PO tetap seluruh data dan memakai Money exact.
- `LocalPoProviderInterface` di-bind ke `DatabaseLocalPoProvider` dalam `AppServiceProvider`. Pertahankan dukungan provider/manual untuk data legacy pada jalur yang memang mendukungnya; referensi authoritative harus lewat ID PO/GR, tanpa GR sintetik.

### Invoice Lokal dan Verifikasi

Services di `app/Services/LocalInvoice/` memiliki state transitions; controller/FormRequest memvalidasi, mengotorisasi, dan mendelegasikan. Filter daftar bersama berada di `InvoiceQuery::filtered()`.

Penolakan aturan bisnis (status salah, sudah direservasi DRP, rekening belum terverifikasi, alasan wajib, dan sejenisnya) dilempar sebagai `App\Exceptions\BusinessRuleException` (turunan `RuntimeException`) atau `BusinessRuleArgumentException` (turunan `InvalidArgumentException`); keduanya mengimplementasikan penanda `BusinessRuleViolation` dengan pesan `__()` yang aman ditampilkan. `bootstrap/app.php` merendernya menjadi redirect back + flash `error` (web) atau 422 `{success:false, message}` (JSON) dan tidak me-report-nya. Jangan melempar `RuntimeException`/`InvalidArgumentException` polos untuk penolakan baru, dan jangan menangkap `RuntimeException` secara lebar di controller: `QueryException` adalah turunannya dan pesannya memuat SQL. Uji: `Finance/BusinessRuleRefusalHttpTest`.

| Tahap | Invariant |
|---|---|
| Submit → `WAITING_PHYSICAL_DOCUMENT` | Nomor invoice unik per supplier; faktur pajak mengikuti eligibility vendor/PKP dan format Coretax 17 digit atau e-Faktur 16 digit pada parser/request; dokumen dikaitkan ke revision |
| Jadwal fisik | Rabu dan tidak di masa lalu, divalidasi backend `DeliveryScheduleValidator` memakai `BusinessTime` |
| Kasir → `UNDER_VERIFICATION` | `cashier_received_at` UTC menjadi trigger due date kalender bisnis + snapshot payment term vendor (1–365 hari) |
| Section A | Pemeriksaan invoice, tax invoice, PO, Surat Jalan, GR; aturan NOT_APPLICABLE mengikuti PKP/kategori vendor |
| Section B | Snapshot PPN verified dan PPh 23 / 4(2) / 21; `netPayableExact()` = DPP + verified PPN − withholding |
| Approval → `READY_TO_PAY` | Receipt fisik dan kedua section wajib valid; verification dikunci, GR dikonsumsi, `ready_to_pay_at` diisi |
| Revisi → `NEED_REVISION` | Resubmit membuat revision/history dan mereset receipt/review/due date sehingga membutuhkan penerimaan fisik baru |
| Expiry / reject / cancel | Dua kali jadwal penyerahan terlewat → `EXPIRED` dan GR dilepas; lihat aturan jadwal terlewat di bawah tabel |

**Jadwal penyerahan terlewat (29 Desember 2026, migrasi `2026_12_29_000001`):** `local-invoices:process-missed-deliveries` (`InvoiceExpiryService::processPastSchedule()`) berjalan tiap jam pukul 17:00–23:00 WIB dan hanya menghitung jadwal **kemarin**, sehingga kasir punya hari Kamis untuk memasukkan berkas Rabu. Terlewat pertama: `missed_delivery_count = 1` dan jadwal pindah ke Rabu buka berikutnya; supplier (hanya setelah terlewat) atau Finance/Admin dapat memilih Rabu lain lewat `*.invoices.reschedule-delivery` (`LocalInvoicePolicy::reschedule`). Terlewat kedua: `EXPIRED`, GR dilepas. Kantor tutup, atau jadwal yang lewat lebih dari sehari (sebelum aturan aktif atau scheduler mati), hanya memindahkan jadwal tanpa dihitung. Invoice tanpa jadwal tidak pernah dihitung. Keputusan otomatis dicatat dengan `local_invoice_status_histories.actor_id = null` (tampil "Sistem"), dan supplier serta Finance diberi tahu. Invoice yang DPP-nya tidak lagi memakai nilai PO memakai satu daftar: `LocalInvoice::RELEASED_STATUSES`. Saklar `BUSINESS_CALENDAR_MISSED_DELIVERY_ENABLED` (default aktif). Uji: `LocalInvoice/MissedDeliveryExpiryTest`.

Gunakan konstanta status model dan helper legacy (`isReadyToPay()`, `isPaid()`) yang sudah ada. Nilai historis seperti `APPROVED`, `PAYMENT_SCHEDULED`, `COMPLETED`, dan `UNDER_REVIEW` masih muncul pada jalur kompatibilitas; jangan menghapusnya tanpa migrasi/rekonsiliasi yang memang diminta. Penulis status legacy itu (`InvoiceWorkflowService` dan ability policy `verifyPhysical`/`startReview`/`requestRevision`/`reject`/`approve`/`schedulePayment`/`completePayment`) sudah dihapus karena tidak punya pemanggil; satu-satunya jalur keputusan Finance adalah `InvoiceVerificationService`, dan race-nya diuji dua koneksi di `LocalInvoice/LocalInvoiceConcurrencyTest`.

### DRP, Voucher, Settlement, Refund, dan GA

- Pertahankan container **`payment_batches → payment_groups → payment_items`**. `PaymentItem::payable()` polymorphic ke `LocalInvoice` atau `GaClaim`; tipe batch `SUPPLIER`/`GA` tidak boleh dicampur.
- `PaymentBatchService` mengunci payable, memeriksa Ready to Pay, rekening verified, dan reservasi DRP existing. Group menyimpan snapshot payee/rekening. Default fee supplier mengikuti tipe transfer (`BankTransferMapping::transferType()`, berbasis **subtotal** group): BCA nol (deteksi BCA hanya lewat `BankTransferMapping::isBca()`), LLG Rp2.500, dan non-BCA di atas `finance.bank_transfer.llg_max_amount` (Rp1 miliar, batas SKNBI) diekspor sebagai `RTG` dengan fee `finance.bank_transfer.rtgs_fee` (`FINANCE_BANK_FEE_RTGS`, default 25.000 belum dikonfirmasi tarif kontrak; harus ≤ `FINANCE_BANK_FEE_MAX_AMOUNT`). `removeItem` menghitung ulang fee default, bukan fee yang di-override. GA selalu nol. Override fee memerlukan alasan audit. PDF voucher menampilkan Bank Fee sebagai baris tabel (selalu tampil, `(0,00)` bila nol) dan Total Voucher Amount setelah fee; fee group dibagi proporsional ke nilai tiap voucher dalam group lewat `Money::allocate()` (sisa sen ke item id terkecil) dan terbilang dihitung ulang saat cetak. Ini hanya tampilan: `local_invoice_vouchers.amount`, settlement, dan halaman detail voucher tetap net invoice tanpa fee. Group kosong/cancelled dikeluarkan dari total; finalize memvalidasi ulang active payable.
- **ONE INVOICE → ONE VOUCHER BAYAR → ONE PAYMENT SETTLEMENT** untuk invoice authoritative. `LocalInvoiceVoucherService` membuat voucher FINAL dari verified net payable dan snapshot dokumen/rekening. Amount voucher adalah net payable invoice; fee/net transfer pada group memiliki makna tersendiri—jangan menyamakan kedua amount tanpa memeriksa service.
- `LocalInvoicePaymentService` mencatat satu PRIMARY transfer. Salah transfer kurang menjadi `CORRECTION_REQUIRED`; tambahan transfer CORRECTION berada pada settlement yang sama dengan alasan wajib, bukan cicilan yang direncanakan atau settlement kedua.
- Settlement difinalkan saat total aktual mencapai expected amount; invoice menjadi `PAID`. Group/batch mengikuti penyelesaian semua active invoice/group. Jalur bulk paid tetap harus memanggil logic voucher/settlement dan guard terkait.
- **Bukti pembayaran (24 Desember 2026):** `LocalInvoicePaymentAdviceController` (`local-supplier|finance.invoices.payment-advice.print`, policy `view` invoice, 404 tanpa settlement) mencetak formulir English `pdf/payment-advice.blade.php`: nilai invoice, daftar transfer, dan invoice lain pada transfer yang sama yang sudah dicatat Finance. Pembagian bank fee satu sumber di `LocalInvoiceVoucher::bankFeeShare()`, dipakai juga PDF voucher; fee hanya informasi dan tidak dikurangkan dari transfer.
- **Baca isi PDF invoice (24 Desember 2026, nonaktif: `INVOICE_PDF_READING_ENABLED=false`):** `resources/js/invoice-pdf-reader.js` dan `invoice-pdf-parse.js` (`pdfjs-dist`, chunk lazy) membaca PDF di browser dan hanya menyarankan nilai dengan tombol pakai; tidak pernah mengisi field sendiri dan tidak mengubah aturan nama berkas. Ukur dulu dengan `tests/js/invoice-pdf-accuracy.mjs` (`INVOICE_PDF_SAMPLE_DIR`, di luar repo) sebelum mengaktifkannya.
- Lebih bayar membuat `SupplierOverpaymentRefund` sebagai piutang terpisah; pengembalian hanya sekali, dengan amount **tepat sebesar lebih bayar**, tanggal pengembalian (`refund_date`), dan proof private. Kolom `refund_reference` sudah dihapus (`2026_10_07_000003`). Pertahankan audit dan konfigurasi rekening resmi di `config/finance.php`; jangan hardcode rekening baru di UI/export.
- `PaymentExecutionService::markGroupPaid()` tetap melayani invoice legacy tanpa authoritative PO link dan GA. Jangan gunakan jalur itu untuk melewati settlement per-invoice authoritative; jangan memutus kompatibilitas DRP historis.
- GA memakai `Employee`, `GaClaim`, dokumen/receipt/history sendiri, basic verification oleh role `ga`, verifikasi Finance, dan DRP GA yang dibuat Finance (`createGaBatch`); role `ga` tidak membuat batch. Tipe klaim kanonik (`GaClaim::CLAIM_TYPES`, label identik en/id): `Entertainment Sales`, `Business Travel`, `Reimburse/Claim`, `UPD Employee`, `UPD Sales`, `Advance Payment`. Bank fee reimbursement selalu nol, termasuk bank non-BCA.
- **Revisi klaim karyawan (2 Desember 2026, rencana [docs/plans/IMPLEMENTATION-PLAN-GA-CLAIM-ADVANCE-ENTERTAINMENT-20261202.md](docs/plans/IMPLEMENTATION-PLAN-GA-CLAIM-ADVANCE-ENTERTAINMENT-20261202.md)) & Persetujuan Dept Head Advance Payment (4 Desember 2026):**
  - Entertainment Sales wajib data nominatif multi-kegiatan (`GaEntertainmentDetailWriter`, 1..25 kegiatan per klaim/settlement, jenis di `config/ga_claims.php`, `amount` & `total_person >= count(relations)` per kegiatan, 1..20 relasi per kegiatan, bukti 1..5; total klaim/realisasi dihitung ulang otoritatif di server lewat BCMath `ClaimRules::sumEntertainmentAmounts()`). Entertainment Sales yang diajukan karyawan menerbitkan voucher saat submit (`GaClaim::issuesVoucherOnSubmit()`); dengan Persetujuan GA aktif (lihat butir berikut) klaim lahir `PENDING_GA` + voucher `PENDING_APPROVAL` dan baru `READY_TO_PAY` + `FINAL` (notifikasi `ga_claim.drp_ready` ke Finance) setelah GA menyetujui; dengan flag nonaktif tetap langsung `READY_TO_PAY` + `FINAL`. Kontrol pembatalan Finance dilakukan lewat `finance.ga-claims.cancel` (`GaClaimCancellationService`, mendukung `PENDING_DEPT_HEAD` dan `READY_TO_PAY` → `CANCELLED`, ditolak bila klaim sudah di batch DRP aktif, voucher GA `PENDING_APPROVAL`/`FINAL` di-void lewat jalur khusus).
  - **Voucher klaim mandiri hanya untuk role `employee` (15 Desember 2026):** role `qc` tidak lagi memiliki halaman, menu, route, export, atau notifikasi klaim (`employee.claims.*` satu-satunya jalur mandiri; `GaClaimPolicy`, `GaClaimDocumentPolicy`, dan `GaClaimService::submitClaim()` menolak QC). Klaim staf QC diajukan GA, Finance, atau Purchasing atas nama karyawan; klaim lama milik user QC yang masih perlu revisi atau pertanggungjawaban diselesaikan Admin lewat `finance.ga-claims.*`. QC yang menjabat Department Head tetap memakai `dept-head.approvals.*`. Uji: `tests/Feature/Qc/QcClaimVoucherRemovalTest.php`.
  - **Pilihan Cabang Kop Surat & PDF Daftar Nominatif SE-27/PJ.22/1986 (`VoucherPdfRenderer`, `EntertainmentNominativePdf`, migrasi `2026_12_05_000003`):** seluruh Payment Voucher & Claim Voucher menyimpan `company_branch` (`deltamas`, `deltasilicon8`, `tangerang` di `config/company.php`; default `deltamas` memakai `public/assets/images/company-header-deltamas.png`, juga dipakai PO/QC/Receipt setelah penghapusan `po-company-header.png`), serta mendukung override cetak cepat lewat `?branch=` (allowlist ketat, 422 bila tidak valid) melalui `<x-payment.branch-header-picker>`. Voucher `Entertainment Sales` dan *shortfall* `Advance Payment (ENTERTAINMENT)` mencetak **Daftar Nominatif Biaya Entertainment dan Sejenisnya (Lampiran SE-27/PJ.22/1986)** berorientasi **A4 Landscape**, monokrom, fixed-Indonesian (locale-invariant `en == id`), dengan kotak kanan atas memuat `No. Voucher` serta tanda tangan basah `Mengetahui,` dan `Jakarta,`. Advance Entertainment yang sudah dipertanggungjawabkan dapat mencetak Daftar Nominatif lewat `?format=nominative` pada endpoint `*.voucher.print` yang sama. Uji: `tests/Feature/PaymentVoucher/EntertainmentNominativePdfTest.php`, `tests/Feature/Ga/EntertainmentMultiItemMigrationTest.php`.
  - **Persetujuan Department Head untuk Advance Payment (`GaDeptHeadApprovalService`, `DeptHeadApprovalController`, migrasi `2026_12_04_000001`):** seluruh **Advance Payment Request** (`GaClaim::isAdvanceRequest()`: `claim_type = 'Advance Payment' && advance_claim_id === null`, baik `PERSONAL` maupun `ENTERTAINMENT`, dari self-service maupun modul Payment Voucher) wajib departemen aktif yang memiliki Department Head valid (`$department->hasValidHead()`, fail-closed 422 bila tidak ada/nonaktif). Saat submit, klaim lahir berstatus `PENDING_DEPT_HEAD` (bank snapshot terkunci di `FROZEN_BANK_STATUSES`, dikecualikan dari DRP) dan `PaymentVoucher` terbit segera dengan status `PENDING_APPROVAL` (PDF monochrome tetap fixed-English, ditandai `PENDING DEPT HEAD APPROVAL` + kotak `NOT VALID FOR DISBURSEMENT`). Menu dinamis `dept-head.approvals.*` (`/dept-head/approvals`) tampil lintas 7 role internal (`employee`, `qc`, `ga`, `purchasing`, `finance`, `accounting`, `admin`) hanya bila user menjabat Head aktif atau `finance`/`admin` (antrean eskalasi). Approve memfinalkan voucher (`PENDING_APPROVAL → FINAL`) + klaim (`PENDING_DEPT_HEAD → READY_TO_PAY`) agar masuk DRP Claim Finance (`PaymentBatchService::createGaBatch()` juga memverifikasi `$voucher->isFinal()`) dan menampilkan baris metadata `Dept Head Approved` di `form-notes` PDF; Reject (alasan wajib) membatalkan klaim (`CANCELLED`), mem-void voucher (`CANCELLED`), dan melepas kunci open-advance. Segregation of Duties melarang self-approval untuk non-Finance dan klaim non-eskalasi serta mengalihkannya ke eskalasi Finance/Admin; sesuai implementasi aktual `GaDeptHeadApprovalService.php:64-73` (keputusan bisnis single-actor Finance), aktor `finance` aktif tetap dapat memutus langsung klaim Dept Head tereskalasi miliknya sendiri tanpa Maker-Checker dua Finance. Advance Shortfall (`isAdvanceShortfall()`) tidak memerlukan persetujuan Dept Head. Uji: `tests/Feature/Ga/GaAdvanceDeptHeadApprovalTest.php`.
  - **Persetujuan GA (4 Desember 2026; `GaApprovalService`, `Ga\GaApprovalController`, migrasi `2026_12_07_000001`, flag `ga_claims.ga_approval.enabled` / `GA_APPROVAL_ENABLED`, default aktif, `phpunit.xml` mematikannya untuk suite umum):** klaim `GaClaim::GA_APPROVAL_CLAIM_TYPES` (`Entertainment Sales`, `Business Travel`, `UPD Employee`, `UPD Sales`; bukan klaim kekurangan dana) lahir `PENDING_GA` (`GaClaim::requiresGaApproval()`), dan pertanggungjawaban Advance Payment `ENTERTAINMENT` lahir `ga_advance_settlements.status = PENDING_GA` (`requiresGaSettlementApproval()`); `Reimburse/Claim`, permintaan Advance Payment (tetap hanya Dept Head) dan pertanggungjawaban `PERSONAL` tidak digate. Klaim bervoucher (Entertainment Sales, serta jalur `directToDrp` modul Payment Voucher) menerbitkan voucher `PENDING_APPROVAL` + snapshot rekening saat submit; Approve GA → `READY_TO_PAY` + voucher `FINAL` (masuk DRP Claim). Klaim tanpa voucher (self-service BT/UPD) → Approve GA → `BASIC_VERIFIED` (mengisi juga `basic_verified_*`) → verifikasi Finance seperti biasa. Reject GA (alasan wajib) → klaim `CANCELLED` + voucher di-void; pada pertanggungjawaban → `NEED_REVISION` (`revision_reason`), submit ulang kembali `PENDING_GA`. Approve pertanggungjawaban: `SHORTFALL` membuat klaim kekurangan + voucher `FINAL` (`AWAITING_PAYMENT`), `REFUND`/`BALANCED` → `SUBMITTED` untuk verifikasi Finance. Pemutus: user `ga` atau `admin` aktif; payee (akun karyawan pemilik klaim) tidak boleh memutus klaimnya sendiri dan klaimnya tidak muncul di antreannya, sedangkan pengaju (GA atas nama karyawan) boleh. Finance dapat membatalkan klaim `PENDING_GA` (`GaClaimCancellationService`), tetapi tidak dapat memverifikasi/memasukkan ke DRP sebelum GA memutus. Revisi Finance yang di-resubmit kembali ke `PENDING_GA`. Antrean `/ga/approvals` (`ga.approvals.*`, `role:ga,admin`, menu sidebar + badge, tab Menunggu/Riwayat, `GaClaimPolicy::viewGaApprovalQueue` / `viewGaApproval` / `decideAsGa`, kunci `employees` → `employee_bank_accounts` → `ga_claims` → `ga_advance_settlements` → `payment_vouchers`), notifikasi `ga_claim.ga_pending` / `ga_claim.ga_settlement_pending` ke GA aktif serta `ga_claim.ga_approved` / `ga_claim.ga_rejected` / `ga_settlement.*` ke pengaju. Status monitoring advance baru `awaiting_ga` (ikut tab "Menunggu verifikasi GA / Finance"). PDF voucher dan Daftar Nominatif mencetak `PENDING GA APPROVAL` + tidak berlaku untuk pencairan selama pending, dan baris `GA Approved` setelah disetujui. Klaim yang sudah berjalan sebelum rilis tidak dimigrasikan (grandfathered). Uji: `tests/Feature/Ga/GaApprovalTest.php`, `AdvanceMonitoringStateTest`.
  - Advance Payment: kategori `PERSONAL`/`ENTERTAINMENT`; pengajuan baru ditolak selama ada advance terbuka (`GaClaim::scopeOpenAdvanceRequestsFor`, di bawah lock `employees`). Dokumen pendukung pada pengajuan awal Advance Payment bersifat opsional di semua jalur (self-service maupun modul Payment Voucher), sedangkan seluruh tipe klaim non-Advance dan Payment Voucher Manual/Supplier wajib bukti saat submit (`FormDraftService::hasOwnedKeptDocument()` memverifikasi kepemilikan dokumen draft pada `kept_document_ids`). Pada Settlement (`GaAdvanceSettlementService`), `settlement_receipt` dan `refund_proof` bersifat opsional (Keputusan #1, sesuai `AdvanceAndEntertainmentClaimTest`), sedangkan `refund_transfer_date` wajib dan `<= BusinessTime::today()` setiap outcome `REFUND`; hasil `REFUND`/`SHORTFALL`/`BALANCED` diturunkan server. Kurang dana membuat klaim kekurangan (`advance_claim_id`) yang lahir `READY_TO_PAY` (Personal: saat Finance memverifikasi; Entertainment: saat submit); `PaymentExecutionService::markGroupPaid` menyelesaikan settlement saat klaim itu PAID. Urutan lock kanonik lintas departemen & GA: `departments` (id naik) → `employees` (id naik) → `employee_bank_accounts` → `ga_claims` (id naik) → `ga_advance_settlements` → `payment_vouchers` → `form_drafts`.
  - Draft (`FormDraftService`, `FormDraftPolicy` hanya pemilik, hashid `{draft}`/`{draftDocument}`) dipakai form klaim, settlement, dan Payment Voucher lewat `intent=draft|submit` pada endpoint store yang sama; berkas draft dipromosikan dengan menyalin `file_path` + `file_inspection_id` (syarat `FileAccessGuard`). Draft tidak kedaluwarsa otomatis.
  - Export daftar nominatif `finance.ga-claims.nominative-export` (`GaEntertainmentNominativeExport`, async, satu baris per relasi). Uji: `tests/Feature/Ga/AdvanceAndEntertainmentClaimTest.php`, `GaClaimCancellationTest.php`, `tests/js/ga-claim-form.test.mjs`.
  - **Monitoring Advance (2 Desember 2026, [rencana](docs/plans/IMPLEMENTATION-PLAN-ADVANCE-MONITORING-20261202.md)):** halaman `finance.ga-claims.advances.index` (`role:finance,admin`, policy `GaClaimPolicy::monitorAdvances`, menu Finance → DRP & Pembayaran) dengan tab antrean per status turunan `GaClaim::advanceState()` (`awaiting_dept_head`, `awaiting_disbursement`, `open`, `awaiting_finance`, `awaiting_shortfall_payment`, `settled`, `cancelled`); padanan SQL-nya `scopeWhereAdvanceState()` wajib diubah bersamaan (tes paritas `AdvanceMonitoringStateTest`). "Sudah settle" = settlement `COMPLETED`, sama dengan blokir advance baru. Tanggal cair = `payment_groups.transfer_date` grup DRP PAID (fallback tanggal bisnis `paid_at`) lewat `disbursedOn()`/`scopeWithDisbursedOn()`; ambang tampilan `ga_claims.advance_settlement_alert_days` (`GA_ADVANCE_SETTLEMENT_ALERT_DAYS`, default 14, belum dikonfirmasi Finance) hanya memberi tanda dan satu pengingat, tanpa blokir (mengubah sebagian A10 rencana 2 Des). Filter bersama `AdvanceMonitoringFilters` dipakai halaman dan export Tier 1 `finance.ga-advances` (`AdvanceMonitoringExport`, tanpa data rekening). Notifikasi `ga_claim.advance_disbursed` (afterCommit di `markGroupPaid`) dan pengingat sekali `ga_claim.advance_settlement_reminder` (aturan `ga_advance_settlement_overdue` di `sla:watchdog`, idempoten lewat `sla_escalation_logs`) bisa dimatikan per user. Daftar Klaim dan Riwayat Klaim Saya menampilkan status advance di bawah status klaim. Hanya advance yang dibuat di portal; advance lama di Infor tidak diimpor. Uji: `tests/Feature/Ga/AdvanceMonitoring*Test.php`.
- `PaymentForecastService` mencatat realisasi invoice siap bayar ("Akumulasi Invoice Siap Dibayar") berbasis tanggal event `ready_to_pay_at` (fallback `approved_at`) pada invoice lokal; invoice dalam review (belum siap-bayar) tidak masuk hitungan. Invoice yang sudah `PAID` tetap tercatat pada periode siap-bayar historisnya untuk melacak velositas operasional; `ga_amount` dan `drp_amount` dipertahankan bernilai 0.0 sebagai kompatibilitas kontrak legacy. Pertahankan snapshot, tanggal bisnis, dan perhitungan decimal melalui `App\Support\Money`/BCMath yang sudah digunakan.

### Master Department

Rencana & keputusan: [docs/plans/IMPLEMENTATION-PLAN-MASTER-DEPARTMENT-20261201.md](docs/plans/IMPLEMENTATION-PLAN-MASTER-DEPARTMENT-20261201.md). Kode: `App\Models\Department`, `App\Policies\DepartmentPolicy`, `App\Services\Employee\DepartmentService`, `App\Http\Controllers\DepartmentController`, view `resources/views/departments/*`, migrasi `2026_12_03_000001`–`000002` (keberadaan file bukan bukti sudah diterapkan pada database aplikasi).

- **Akses & route:** hanya role `admin`, `purchasing`, dan `finance` aktif (`DepartmentPolicy`, route `admin.departments.*`, `purchasing.master-data.departments.*`, `finance.departments.*`, mutasi `throttle:30,1`, modul maintenance `staff.departments`). Role lain (termasuk `ga`, `employee`, `qc`, `supplier`, `accounting`) ditolak 403.
- **Keanggotaan & mutasi karyawan:** `ga` wajib memilih departemen aktif saat membuat karyawan baru di Employee Master dan tidak boleh mengubah departemen karyawan setelah dibuat (422). Pemindahan karyawan hanya oleh `purchasing`/`finance`/`admin` lewat detail departemen (`members.store`), serta `finance`/`admin` lewat form edit Employee Master (`employee_department_changed` di `local_finance_audit_logs`). Aktivasi karyawan tanpa departemen atau berdepartemen nonaktif ditolak.
- **Department Head:** opsional (maks. 1 per departemen), boleh lintas departemen dan menjabat di beberapa departemen sekaligus; wajib `Employee` aktif dengan akun `User` aktif (`is_active = true`, `account_status = ACTIVE`). Penonaktifan atau pelepasan akun (`unlink`/`none`) karyawan yang masih menjabat Head ditolak di Employee Master; penonaktifan akun lewat `Admin -> Users` tidak diblokir dan menampilkan penanda status "Head tidak valid" di halaman departemen.
- **Sinkronisasi mirror & snapshot immutable:** `employees.department` dipertahankan sebagai mirror yang selalu disinkronkan oleh hook `Employee::saving` dan bulk-update satu transaksi saat rename departemen. `ga_claims.department_id`, `payment_vouchers.payee_department_id`, dan `payment_vouchers.payee_department_snapshot` bersifat **snapshot immutable** saat klaim/voucher dibuat dan tidak berubah saat karyawan pindah departemen; `payment_vouchers.source_department` (`PaymentVoucher::DEPARTMENTS`) tetap terpisah. Filter `?department={hash}` (Employee & tab Claims) dan `?payee_department={hash}` (tab Payment Vouchers) wajib hashid (digit mentah → 404).
- **Urutan lock, penonaktifan, hapus permanen, dan impor CLI:** urutan lock mutasi selalu `departments` (id naik) → `employees`. Penonaktifan departemen ditolak selama masih ada karyawan aktif. Hapus permanen menggunakan penghapusan terjaga 2-fase (ditolak + audit `delete_refused` bila masih direferensikan `employees`, `ga_claims`, `payment_vouchers`, atau sebagai `head_employee_id`; sukses + audit `deleted` di `master_data_audit_logs` plus backstop FK 1451). `EmployeeExcelImportService` mencocokkan departemen aktif secara case-insensitive/normalisasi spasi sebelum menulis satu baris pun (tanpa fallback `GENERAL`, gagal atomik bila kosong/tidak dikenal/nonaktif); perubahan departemen karyawan existing hanya dijalankan untuk aktor Admin/system (`null`), sedangkan aktor GA melewatinya (`department_skipped`). Uji: `tests/Feature/Department/` (`DepartmentMigrationTest` di testsuite `Serial`).

### Kontrol keamanan keuangan dan resource (working tree 12 Oktober 2026)

- Migrasi `2026_10_12_000001`–`000003` mengubah default akun menjadi PENDING, menambahkan identitas penulis Section A/B serta marker histori, snapshot/hash rekening GA, marker export transfer, kewajiban mengganti password sementara, dan unique key audit aktif. Keberadaan file belum berarti database aplikasi sudah dimigrasi.
- Satu Finance boleh menjalankan seluruh tahap Finance: menerima fisik, memverifikasi Section A/B, Lock & Approve Ready to Pay, verifikasi klaim GA, membuat dan finalize DRP supplier/GA, membuat voucher, settlement dan koreksi tanpa override admin karena aktor yang sama. Satu GA juga boleh mengajukan dan melakukan basic verification klaim GA tanpa berbeda orang. Flag `ready_to_pay`, `physical_receipt`, `section_verification`, `batch_finalize`, `voucher_settlement`, dan `ga_basic_verify` mengatur pemeriksaan kelengkapan aktor, bukan perbedaan orang. Aktor historis yang tidak diketahui dicatat; baris baru wajib memiliki aktor terkait. Perubahan ini tidak memperluas hak role Finance ke aksi role GA.
- Payment term supplier (`suppliers.payment_term_days`, 1–365) diubah Finance/Admin langsung dari Vendor Master (`finance.vendor-master.payment-term.edit|update`) lewat `VendorMasterService::updatePaymentTerm()` dan `SupplierPolicy::updatePaymentTerm()`: wajib `password.confirm`, alasan, row lock, dan audit `vendor_payment_term_updated`. Jalur Admin → Users tetap ada; supplier tidak bisa mengusulkannya lewat change request. Nilai baru berlaku saat kasir menerima dokumen fisik berikutnya; invoice yang sudah diterima tetap memakai `payment_term_days_snapshot`.
- Rekening employee dibekukan selama klaim aktif yang sudah BASIC_VERIFIED atau tahap verifikasi/pembayaran berikutnya. Perubahan melalui model wajib transaksi dan aktor GA/admin yang aktif agar audit tercatat; import CLI memakai `--actor` bila mengganti rekening existing. Finance menyimpan snapshot/hash rekening GA dan memeriksanya kembali saat membuat/finalisasi DRP. Klaim Ready to Pay historis tanpa snapshot hanya boleh diverifikasi ulang ketika belum ada DRP aktif.
- Batas `FINANCE_GA_CLAIM_MAX_AMOUNT` dan `FINANCE_BANK_FEE_MAX_AMOUNT` wajib berupa decimal positif eksplisit pada produksi. Perubahan bank supplier menyebut dokumen deklarasi rekening tertentu milik supplier yang readable. Export transfer dapat diulang kapan saja setelah DRP supplier divalidasi (FINALIZED/PARTIALLY_PAID/PAID), termasuk group PAID atau settlement sebagian, memakai seluruh item aktif pada group non-cancelled dan nominal/rekening snapshot DRP; draft/cancelled ditolak. Setelah export diminta, membership/fee terkunci. Laporan DRP draft tetap tersedia.
- Admin create/edit/store/update membutuhkan konfirmasi password. Akun dengan password yang ditetapkan admin harus menggantinya setelah autentikasi/MFA sebelum mengakses operasi portal. Hashids produksi wajib salt unik dari env; salt tes eksplisit tidak boleh dipakai di produksi.
- GET export operasional hanya menampilkan konfirmasi; POST melakukan dispatch. `LimitOperationalRequests` memakai limiter per user: upload 15/menit, dispatch 10, PDF 60, search/broadcast 120; limiter route yang lebih ketat tetap berlaku dan polling tidak menggunakan budget dispatch. CSP enforce default aktif (`CSP_ENFORCE=true`, rollback `CSP_ENFORCE=false`, reporting `CSP_REPORT_URI`) tanpa `'unsafe-eval'` dan dengan `script-src-attr 'none'` setelah migrasi `@alpinejs/csp`; resource CDN aktif memakai versi eksak dan SRI.
- Preview spreadsheet biasa dibatasi 1000 baris data × 64 kolom sebelum full load, dengan read filter. Office biasa memakai ceiling expansion 128 MiB; streaming PO/GR 512 MiB tetap mengikuti kontrak baris Infor. CSV record maksimum 1 MiB dan cell 64 KiB, termasuk penghitungan baris kosong. Jawaban audit parsial mempertahankan field yang absen; null eksplisit menghapus, maksimum 150 jawaban per payload.

### Supplier Audit (Purchasing ⇄ Supplier Local)

Rencana & keputusan: [docs/plans/IMPLEMENTATION-PLAN-SUPPLIER-AUDIT-20261008.md](docs/plans/IMPLEMENTATION-PLAN-SUPPLIER-AUDIT-20261008.md). Service di `app/Services/SupplierAudit/`.

- Template checklist berversi dalam satu kode (`SupplierAuditTemplate::CODE_ISO`), satu fixture per versi di `SupplierAuditTemplateSeeder::FIXTURES`: **v1** `supplier_audit_template_v1.json` (ISO 14001/9001/AGC AFC; 16 bagian, 4 sub-bagian, 121 kriteria; Ya/Tidak + Score 1–5) dan **v2** `supplier_audit_template_v2.json` ("Checklist Audit Subcont", teks verbatim dari `Checklist_Audit_Subcont_2026`; 9 bagian, 26 kriteria; Skor 0–4 / N/A). v1 di-seed migrasi `2026_10_09_000002` (hanya `seedVersion(1)`), v2 oleh `2026_12_05_000002` dan menjadi template aktif untuk penugasan baru (2 Desember 2026). Seeder idempoten; versi baru aktif saat pertama dibuat, dan seeder tidak menimpa status aktif yang sudah ada. Rollback ke v1 = nonaktifkan v2 lalu aktifkan v1 (`is_active`), tanpa migrasi. Template yang sudah dipakai tidak diedit; perubahan = versi baru. Keberadaan migrasi bukan bukti sudah diterapkan.
- Penugasan membuat snapshot seluruh kriteria; view/export hanya membaca snapshot, sehingga audit yang ditugaskan dengan v1 tetap v1 sampai selesai. Satu audit aktif per supplier (lock baris `users` di `SupplierAuditAssignmentService`). Hanya `User::localEligible()`.
- Cara menjawab mengikuti `supplier_audit_templates.scoring_scheme` (`2026_12_05_000001`), bukan input browser. **`YES_NO_1_5` (v1, D3):** Ya → Score 1–5 (boleh kosong saat draft, wajib saat submit); Tidak → Score null. **`SCALE_0_4_NA` (v2):** input satu `rating` per kriteria (`'0'`–`'4'` atau `'NA'`), disimpan `answer = SCORED` + `score` 0–4 atau `answer = NA` + score null; skor 0 adalah jawaban lengkap. Format skema lain ditolak 422. Ditegakkan FormRequest + service + CHECK constraint `supplier_audit_answers_score_check`. Rekap skala (`SupplierAuditAnswer::scaleTotals()`) sama dengan rumus Excel: Maks. = 4 × (kriteria − N/A), Pencapaian = Σ skor ÷ Maks. (kosong bila belum ada skor); dipakai rekap per bagian dan ringkasan Purchasing. Kolom Catatan Temuan / Bukti Objektif, Kategori Temuan (OK/Observasi/Minor/Major), Ref. Foto/Dokumen, Tanggal Audit, dan Lead Auditor diisi auditor di file export, tidak di portal.
- Form supplier satu halaman (navigasi bagian + autosave, `resources/js/supplier-audit-form.js`). Autosave memakai `PATCH local-supplier.supplier-audits.autosave` (`throttle:120,1`, JSON, hanya draft; `action=submit` ditolak 422). Submit tetap lewat route `update` (`throttle:30,1`). Daftar Purchasing memakai tab `?queue=review|waiting|late|done|all` dengan progres dari `SupplierAudit::withAnswerProgress()` (tanpa N+1). Rencana UX: [docs/plans/IMPLEMENTATION-PLAN-SUPPLIER-AUDIT-UX-20261009.md](docs/plans/IMPLEMENTATION-PLAN-SUPPLIER-AUDIT-UX-20261009.md).
- **Blok invoice baru (D13):** supplier dengan audit `ASSIGNED/DRAFT/REVISION_REQUESTED` yang `due_date < BusinessTime::today()` tidak bisa mengajukan invoice baru — ditegakkan `SupplierAuditInvoiceGate` di `InvoiceSubmissionService::submit()` dan `InvoiceController@create/searchPurchaseOrders`. Resubmit revisi & cancel invoice **tidak** diblokir; jangan pindahkan blok ke `LocalInvoicePolicy::create()` karena method itu dipakai ulang resubmit/cancel. Purchasing bisa mengubah/menghapus deadline.
- Export detail async (`SupplierAuditExport`, `GeneratesWorkbook`) hanya pada `SUBMITTED`/`RESULT_PUBLISHED`. Isi workbook **selalu berbahasa Indonesia** seperti Excel sumber checklist (`SupplierAuditExport::WORKBOOK_LOCALE`, `Localizable::withLocale`), tidak mengikuti locale pemohon; label riwayat export di UI tetap mengikuti bahasa user. v1: 4 sheet, kolom Point/Temuan kosong, Sub Total `=SUM`. v2: satu sheet meniru `Checklist_Audit_Subcont_2026` (kop Supplier/Tanggal Audit/Lead Auditor/Periode, legenda skala dan temuan, Skor supplier terisi, dropdown Skor `0,1,2,3,4,N/A` dan Kategori Temuan, baris bagian dengan rumus Skor/Maks./Pencapaian yang sama dengan Excel sumber).
- Notifikasi: event supplier memakai domain `LOCAL`, event `supplier_audit.submitted` ke Purchasing memakai `GLOBAL`. Command terjadwal `supplier-audits:notify-invoice-blocked` hanya mengirim notifikasi (idempoten per deadline).

**Drift dokumentasi yang sudah diketahui:** [context.md](context.md) masih memuat aturan bahwa jumlah nominal whole-GR harus sama dengan DPP, dan aturan "Polymorphic Storage Discipline" yang mewajibkan semua upload memakai `attachments`; keduanya sudah tidak berlaku (lihat bagian GR dan Attachment di atas). Selain dua hal itu, `context.md` tetap rujukan state machine dan rumus Local Supplier/GA/payment. *Quick reference* di `CLAUDE.md` hanya meringkas file ini; bila berbeda, perbaiki `CLAUDE.md` agar mengikuti file ini. Untuk implementasi terbaru, verifikasi migrasi/model/service terkait; bagian lama tidak boleh menghidupkan kembali kolom/aturan yang sudah berubah.

---

## Pemeliharaan Portal (Global / Module)

Ditambahkan 6 November 2026 (migrasi `2026_11_06_000002`; keberadaan file bukan bukti sudah diterapkan); 7 November 2026 diperluas dari khusus supplier ke semua role kecuali admin. Kode: `app/Services/Maintenance/`, `app/Support/Maintenance/`, `EnforceMaintenance`, `Admin\MaintenanceController` (`admin.maintenance.*`, `role:admin`), view `admin/maintenance/*` dan `maintenance/*`.

- **Data:** `maintenance_records` (type `global|module`, status tersimpan `draft|scheduled|active|completed`, title, description, `starts_at`, `estimated_end_at`, `completed_at`, `created_by/updated_by`, SoftDeletes, `HasHashids`) dan `maintenance_record_modules` (`module_key`, `deactivated_at` per modul, unique per record+modul, FK restrict). CHECK constraint menjaga akhir > mulai, status non-draft wajib punya jendela, dan `completed_at` hanya untuk `completed`. Rollback migrasi menolak bila ada riwayat. Tanpa subsistem audit terpisah; riwayat = timestamp siklus hidup. Overdue dan Deleted hanya status tampilan (`MaintenanceRecord::displayStatus()`, `StatusHelper::maintenanceTone/Label`).
- **Siklus hidup:** semua penulisan lewat `MaintenanceService` di bawah lock baris record. Simpan sebagai Draf / Simpan & Jadwalkan (mulai wajib di masa depan) / Simpan & Aktifkan dan Aktifkan Sekarang (mulai = jam server `BusinessTime`, input klien diabaikan). Melewati estimasi selesai tidak menonaktifkan otomatis; admin wajib menonaktifkan. Nonaktifkan per modul; record menjadi Completed saat modul terakhir dilepas. Completed tidak dapat diaktifkan lagi. Edit diizinkan di semua tahap: draf/jadwal = rencana penuh (baris modul diganti), aktif = judul/deskripsi/estimasi selesai/modul (melepas modul mengisi `deactivated_at`, bukan menghapus; mulai dan tipe terkunci), selesai = teks saja. Hapus = soft delete di tahap apa pun dan hanya mencabut efek record itu.
- **Penegakan:** `MaintenanceResolver` menghitung cakupan sebagai gabungan semua record efektif (`status IN (scheduled, active) AND starts_at <= now`), sehingga jadwal yang jatuh tempo langsung memblokir walau scheduler terlambat, dan melepas satu record tidak membuka modul yang masih ditahan record lain. Global mengalahkan semua modul. Middleware `EnforceMaintenance` di grup web (setelah `EnforceSupplierDomain`) memeriksa **setiap user terautentikasi kecuali admin** (supplier, purchasing, qc, finance, accounting, ga); admin, tamu, dan proses latar (queue, scheduler) tidak terpengaruh, sehingga admin selalu bisa mengakhiri maintenance. Middleware ini berjalan sebelum `role`/`supplier.scope`, jadi modul hanya memblokir role yang bekerja di inti modul itu (`MaintenanceModuleRegistry::scopesFor()`: supplier = scope yang dipegang; purchasing = import + local; qc = import; finance, accounting, ga = local), dan route bersama seperti `exports.*` tidak salah menghentikan inti lain. Global memblokir fail-closed semua route non-admin selain daftar selalu-lolos. Respons blokir: HTML 503 (`maintenance.global` via `layouts.auth`, `maintenance.module` via `layouts.app`) atau JSON 503 `{success:false, message, maintenance:{scope, notices[]}}` untuk AJAX/JSON, `Cache-Control: no-store, private`. Halaman pemberitahuan hanya menampilkan judul, deskripsi, mulai, dan estimasi selesai untuk setiap record relevan; tanpa helpdesk atau countdown. Biaya: satu query ber-indeks `(status, starts_at)` per request non-admin, tanpa cache karena penegakan harus langsung.
- **Registry modul** (`MaintenanceModuleRegistry`, key stabil, jangan di-rename): Import `quotations, purchase_requests, purchase_orders, shipments, chat, material_claims, price_history, export_history, adasi_information, company_profile`; Local `invoices, purchase_orders, vendor_profile, supplier_audit, adasi_information`; Internal Staff & Master (`staff.*`) `qc_inspections, drp, payment_vouchers, overpayments_forecast, ga_claims, ga_employees, departments, materials, reference_prices, exchange_rates, purchasing_reports, supplier_registrations, export_history`. Modul Import/Local memblokir halaman supplier **dan** halaman staf area yang sama (mis. `import.purchase_orders` = `supplier.purchase-orders.*` + `purchasing.purchase-orders.*`, `local.invoices` = invoice supplier + `finance.invoices.*` + `accounting.invoices.*`); modul `staff.*` memblokir role staf pemiliknya saja (`appliesTo()` / `STAFF_MODULE_ROLES`, tidak pernah memblokir supplier termasuk dual-scope pada endpoint bersama). Pemetaan memakai nama route (exact lalu pola, urutan pola menentukan), fallback controller untuk route tanpa nama, dan `attachable_type` untuk `attachments.show`. Dispatch export memerlukan modulnya dan `export_history` core-nya (`import.export_history` untuk Import, `staff.export_history` untuk Finance & Accounting). `local-supplier.purchase-orders.search` milik Invoice (form invoice); `purchasing.material-masters.search` dan `purchasing.material-calculations.*` milik `import.purchase_requests` (form PR). Dashboard per role (`STAFF_PORTAL_ROUTES`, sengaja sesudah semua pola modul), pemilih konteks, notifikasi, dan preferensi profil hanya diblokir Global. Selalu lolos: login/logout, password, 2FA, SSO/Passport, `profile.security` dan aksi keamanannya, `session.*`, `locale.*`, registrasi publik, verifikasi receipt publik (`receipts.verify-*`), dan `GET /`. `MaintenanceModuleRegistryTest` gagal bila route yang dapat dijangkau role non-admin belum terklasifikasi; route baru wajib dipetakan (atau jatuh ke `STAFF_PORTAL_ROUTES`).
- **Scheduler:** `maintenance:activate-due` setiap menit (business timezone, `withoutOverlapping`) hanya mempersist transisi `scheduled → active` (satu UPDATE kondisional, idempoten). Penegakan tidak bergantung padanya.
- Uji: `tests/Feature/Maintenance/` (`MaintenanceMigrationTest` di testsuite Serial).

---

## Fitur Pencarian & Filter

Semua halaman daftar (tabel) **wajib** memiliki fitur pencarian dan filter.

Seluruh halaman daftar operasional berdiri sendiri dan sub-tabel tanpa batas (mis. anggota `departments/show`) menggunakan **AG Grid Community (`<x-ui.ag-grid>`)** dengan endpoint JSON server-side terstruktur **`*.grid-data`** (wajib middleware `no-store`, diletakkan **sebelum** route wildcard `{id}`/`{param}`, mengembalikan `App\Support\Grid\GridResponse` bebas-HTML mentah, `JSON_HEX_TAG`, allowlist kolom `GridColumnMap`, penolakan kolom sensitif `GridColumn::SENSITIVE_COLUMNS`, binding SQL berparameter dengan `ESCAPE '!'`, dan paginasi maks. 100 baris). Sub-tabel detail terbatas dan satelit MMT menggunakan **`<x-ui.ag-grid variant="detail" mode="local">`** melalui `App\Support\Grid\LocalGridRows` (cap default 500, maks. keras 2000), sementara matriks form input memakai `AdasiMatrixGrid`. Tabel semantik `.ui-table` / `<x-ui.data-table>` hanya digunakan untuk slot tabel data chart, tabel key-value/diff/comparison berpasangan, preview import, form aksi per-baris, dan widget ringkas dashboard. Ikuti pola aktif pada controller terkait; jangan mengubah strategi tabel tanpa mempertahankan filter, selector, SSR `:initial-rows`/`:initial-pagination`, dan endpoint yang ada.

```php
// Contoh: endpoint *.grid-data untuk AG Grid Community (zero raw HTML)
$gridRequest = GridRequest::fromHttpRequest($request);
$page = GridQueryApplier::apply(
    query: $query,
    request: $gridRequest,
    columns: $this->gridColumnMap(),
    defaultOrder: static fn (Builder $q) => $q->orderByDesc('created_at'),
    tieBreaker: static fn (Builder $q) => $q->orderByDesc('id'),
);

return GridResponse::fromPage(
    page: $page,
    rowMapper: fn ($row) => GridResponse::row(
        id: (string) $row->getRouteKey(),
        cells: [
            'status' => GridCells::status($row->status, StatusHelper::label($row->status), StatusHelper::tone($row->status)),
        ],
        actions: [GridAction::make(key: 'detail', label: __('common.actions.details'), url: $detailUrl, primary: true)],
    ),
);
```

Query, kolom, dan baris daftar yang besar ditaruh di `app/Support/Grid/*GridBuilder`; controller hanya mengotorisasi lalu memanggilnya.

Untuk daftar non-AG Grid, filter di query dan **jangan lupa `->paginate()`**.

> Nilai filter berupa hashid (mis. `supplier_id` di query string) harus di-resolve dengan aman — ikuti pola `resolveSupplierFilter()` di `Purchasing/ArrivalScheduleController.php`: tolak digit mentah, `resolveRouteBinding()`, lalu pastikan role-nya sesuai.

**Field yang bisa dicari/difilter per halaman:**

| Halaman | Filter yang tersedia |
|---|---|
| Daftar Permintaan (Requisition) | No. PR, Nama material, HS Code, periode, status |
| Daftar Penawaran | Nama supplier, periode, status, mata uang |
| Daftar PO | No. PO, nama supplier, status, rentang tanggal |
| Riwayat Inspeksi QC | Nama material, status OK/NG, rentang tanggal |

---

## Fitur Upload / Attachment

File upload mengikuti model penyimpanan domain yang sudah aktif. Impor, PDF Local PO, dan proof refund memakai `attachments` polymorphic; invoice lokal, GA, dan vendor master memakai tabel dokumen khusus. Jangan menambah kolom file ad hoc atau menyeragamkan kedua pola tersebut.

**Ketentuan upload:**
- Selalu simpan ke disk `private` (`storage/app/private/`), pada direktori yang ditentukan service domain. **Jangan** ke `public/`.
- Batas ukuran umum: **10 MB** (`max:10240`).
- Tipe file **berbeda per modul** — jangan menyeragamkan aturan mimes tanpa alasan. Ikuti validasi yang sudah ada di controller yang sedang dikerjakan:

| Modul | Aturan yang berlaku sekarang |
|---|---|
| Shipment — MTC | `pdf,jpg,jpeg,png`, 5 MB, profile `mtc`, polymorphic pada `Shipment`; draft: unggah/hapus; submitted: hanya tambah; arrived/cancelled: ditolak (fail-closed); **opsional** (tidak memblokir submit shipment; Commercial Invoice yang wajib di gate E5). Upload MTC baru di quotation ditolak; MTC quotation historis tetap dapat diunduh (read-only). Switch `procurement.shipment_mtc_enabled` |
| QC Inspection | `mimes:jpg,jpeg,png`, `max:10240` — wajib jika status NG; jumlah foto per simpan maksimal `FileInspectionService::maxFilesPerRequest()` |
| Claim Material (Supplier) | `mimes:jpg,jpeg,png,pdf,xlsx,doc,docx`, `max:10240` |
| Conversation Message | `mimes:jpg,jpeg,png,pdf,xlsx,xls,doc,docx`, `max:10240`, maksimal 5 file |
| Shipment Document | `pdf,jpg,jpeg,png,xlsx,doc,docx`, 10 MB; metadata di `shipment_documents`, berkas di polymorphic attachments |
| Purchase Order / PO Document Impor | Tidak ada endpoint upload langsung; status impor juga diagregasi/disinkronkan dari dokumen shipment oleh helper `PurchaseOrder` |
| Local Invoice | Upload baru saat submit/resubmit hanya `pdf`, 5 MiB per file; invoice/faktur pajak/PO maks. 1, GR/surat jalan/pendukung maks. 5 termasuk berkas lama yang dipertahankan. PO dan GR wajib pada submit maupun revisi (termasuk invoice lama); PO baru menggantikan PO pada revisi berikutnya tanpa menghapus histori. Linkage revision wajib. Gambar historis existing tetap dapat diakses dan dipakai ulang melalui ownership/`FileAccessGuard` |
| GA Claim | `pdf,jpg,jpeg,png,xlsx,xls,doc,docx`, 10 MB |
| Vendor Master / Registrasi | Ikuti FormRequest/controller terkait; upload vendor-profile `pdf,jpg,jpeg,png`, 10 MB. Registrasi: NIB/NPWP/SKNR wajib; SPPKP wajib bila PKP dan opsional bila non-PKP, SKD opsional (`pdf,jpg,jpeg,png`, 5 MB). Saat revisi PKP, SPPKP baru atau dokumen existing yang readable dari siklus yang sama wajib tersedia (FormRequest + service, `FileAccessGuard`); dokumen siklus lama tidak memenuhi kewajiban. Company Profile opsional (`COMPANY_PROFILE`, `pdf,jpg,jpeg,png`, 10 MB) |
| Local PO PDF / ZIP | `UploadLocalPoDocumentRequest`: PDF/ZIP maks. 50 MB; nama PDF harus cocok dengan PO milik supplier, PDF magic bytes, batas ZIP, path traversal, dan rollback berkas dijaga `LocalPoDocumentService` |
| Bukti refund | `pdf,jpg,jpeg,png`, 10 MB, wajib; menggunakan private polymorphic attachment |
| Hasil Supplier Audit | `UploadSupplierAuditResultRequest`: `pdf,xlsx,jpg,jpeg,png`, 10 MB; polymorphic attachment append-only pada `SupplierAudit` (penggantian wajib alasan, file lama = riwayat); supplier hanya boleh mengunduh file terbaru (`AttachmentPolicy`) |

```php
// Pola penyimpanan yang dipakai di repo (stream + disk private)
$path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path

$stream = fopen($file->getPathname(), 'r'); // getPathname(), bukan getRealPath() — Windows
try {
    Storage::disk('private')->put($path, $stream);
} finally {
    fclose($stream);
}

$model->attachments()->create([
    'file_path'   => $path,
    'file_name'   => $file->getClientOriginalName(),
    'file_type'   => $file->getMimeType(),
    'uploaded_by' => auth()->id(),
]);
```

### Native File Security dan ZIP PO (working tree 9 Oktober 2026)

- Migrasi native inspection `2026_10_09_000003` dan batch dokumen PO `000004` bersifat additive; keberadaan file bukan bukti migrasi/deployment sudah diterapkan. Panduan: [docs/guides/NATIVE-FILE-SECURITY.md](docs/guides/NATIVE-FILE-SECURITY.md).
- Upload baru memakai `FileInspectionService` dengan profile domain, checked storage, SHA-256 dan `file_inspection_id`. Download dan reuse memakai `FileAccessGuard` setelah policy. `VALIDATED` adalah inspeksi format/resource native, bukan hasil antivirus; berkas historis tetap `HISTORICAL_UNVERIFIED` menurut cutover identity. Jangan memberikan bypass historis pada row baru tanpa inspection. Hanya import XLSX PO/GR besar yang boleh menunda inspeksi isi ke worker (`deferOffice`, status `PENDING`, tidak dapat diunduh); `completeInspection()` menyelesaikannya.
- ZIP PO memakai bounded metadata/streaming dan tracker tersendiri; default tetap 50 MiB / 100 raw entries / 100 MiB actual expanded. Queue `po-documents` dan async admission default nonaktif sampai host/budget terverifikasi. Global queue `after_commit=false` untuk export/import tidak berubah.
- `po-documents:reconcile` memakai lock admission/processing untuk recovery dan cleanup namespace miliknya. Jangan menghapus prepared file aktif, attachment existing, atau tracker batch yang diperlukan histori/download.
- Aturan permanen reassignment supplier/nomor PO setelah ada PDF belum diubah; tetap memerlukan persetujuan bisnis terpisah.

### Berkas tidak boleh hilang saat validasi gagal

Form dengan upload berkas **tidak boleh** mereset atau menghilangkan berkas yang sudah dipilih user ketika submit gagal karena ada data yang salah. POST biasa yang gagal validasi me-redirect dan me-reload halaman, dan browser tidak bisa mengisi ulang `<input type="file">`; `old()` hanya menyelamatkan teks. Pola wajib:

- Tandai `<form>` dengan `data-async-submit`. `resources/js/async-form-submit.js` mengirim form via `fetch` (tanpa reload) setelah handler validasi form-level selesai (submit yang sudah `preventDefault()` diabaikan). Respons 422 menampilkan ringkasan error bertaut ke field, pesan inline, dan event `adasi:form-errors`, `adasi:reveal-field` (wizard pindah ke step field tersebut), dan `adasi:form-settled` (pulihkan tombol/spinner). `<x-ui.file-upload>` menampilkan error-nya sendiri dari event itu. Tanpa `fetch`, form jatuh ke POST biasa.
- Controller tujuan: bila `$request->expectsJson()`, flash data session seperti biasa lalu kembalikan `response()->json(['redirect' => route(...)])`. Respons non-JSON tetap redirect seperti semula. **Jangan pernah** menaruh rahasia (mis. access key registrasi) di body JSON; data sekali-tampil tetap lewat session flash.
- Validasi, otorisasi, throttle, dan service tidak berubah; 422 dari FormRequest maupun `ValidationException` service otomatis menjadi JSON.
- Jangan menyimpan berkas sementara di server atau browser (IndexedDB/localStorage) hanya untuk menyelamatkan berkas; pola async di atas sudah cukup dan tidak membuka celah penyimpanan pada endpoint publik.
- Form yang sudah patuh: registrasi supplier (`auth/supplier-register`), revisi registrasi (`auth/supplier-registration-edit`), invoice supplier baru & revisi (`local-invoices/form`), inspeksi QC dan foto NG susulan (`qc/inspections/create`, `qc/inspections/show`). Form upload lain (GA claim, quotation, shipment, claim, vendor profile, overpayment, upload PO) **wajib** dimigrasikan ke pola ini saat disentuh berikutnya. Form baru dengan upload berkas wajib langsung memakainya.

Akses polymorphic file lewat `AttachmentController`/`AttachmentPolicy`. Dokumen lokal memakai `LocalInvoiceDocumentController`, `GaClaimDocumentController`, atau `SupplierMasterDocumentController` dengan policy masing-masing; dokumen registrasi melalui jalur akses/reviewer khusus. Jangan expose path storage langsung. Pertahankan header respons private/no-store dan cleanup berkas saat transaksi gagal.

---

## Business Time Invariant (#11)

> **Wajib dibaca sebelum menyentuh logika tanggal, nomor dokumen, jadwal, atau kalender apa pun.**

`app.timezone` dan database selalu **UTC** — jangan diubah. `config/database.php` menetapkan timezone koneksi MySQL/MariaDB `+00:00`. Zona kalender bisnis berasal dari `app.business_timezone` / `APP_BUSINESS_TIMEZONE` (default `Asia/Jakarta`).

Semua logika kalender bisnis wajib melalui `App\Support\BusinessTime`:

| Kebutuhan | Gunakan |
|---|---|
| Tanggal hari ini | `BusinessTime::today()` |
| Momen sekarang | `BusinessTime::now()` |
| Parse string tanggal | `BusinessTime::parseDate('Y-m-d')` |
| Konversi timestamp UTC → zona bisnis | `BusinessTime::toBusiness($carbon)` |
| Konversi momen bisnis → UTC untuk disimpan ke DB | `BusinessTime::toStorage($carbon)` |
| Label zona waktu untuk tampilan | `BusinessTime::label()` |
| Format timestamp di view Blade | `@bizdt($model->created_at)` atau helper `bizdt()` |

**Kolom `date` vs `datetime`:**
- Kolom bertipe `date` (`due_date`, `scheduled_physical_delivery_date`, dsb.) adalah tanggal kalender murni tanpa timezone — bandingkan sebagai string, **jangan dikonversi zona**.
- Kolom bertipe `datetime`/`timestamp` disimpan UTC. Tampilkan hanya via `BusinessTime::format()` / `@bizdt`, selalu sertakan label zona waktu.

Carbon batas hari/minggu/bulan pada query kolom timestamp harus melewati `BusinessTime::toStorage()` sebelum dibind. Scheduler memakai `->timezone(config('app.business_timezone', 'Asia/Jakarta'))`.

**Guardrail test:** `tests/Unit/Architecture/BusinessTimeGuardTest.php` menolak `today()`, `Carbon::today()`, dan `now()->year|month|toDateString|format` di `app/` tanpa prefix `BusinessTime::`.
Penggunaan instant-UTC yang sah (nama file export, path storage, cache key) harus diberi anotasi `// biz-time:ignore <alasan>`.

---

## Lokalisasi dan Preferensi Tampilan per User

UI sepenuhnya dwibahasa dan bahasanya adalah **preferensi per user**, bukan konstanta per core. (Kebijakan istilah per core ada di "UI Language Policy" pada akhir file.)

- **Locale:** `user_preferences.locale` (`en` default atau `id`; `config/user_preferences.php`), di-resolve `UserPreferenceService` dan diterapkan pada setiap request web oleh `ApplyUserLocale` (tamu memakai `session('locale')`). Job queue yang merender teks harus membawa locale pemohon dan menyetelnya di worker, seperti `ProcessExportJob` dan `GenerateWorkbookJob`.
- **Quick Switch Language:** `locale-switcher.js` menyiapkan pratinjau locale alternatif untuk halaman yang mendukungnya lewat GET dengan header `X-Adasi-Locale-Preview`. `ApplyUserLocale` membatasi pratinjau pada locale `en`/`id`, role/policy route existing, request pasif, dan respons `private, no-store`. Pratinjau dan perubahan teks yang dapat dibalik hanya dipakai dalam jendela 15 detik pada halaman yang sama. Teks yang siap ditampilkan optimistis saat dipilih, lalu POST `locale.switch` menyimpan preferensi secara berurutan. Kegagalan membatalkan perubahan visual. Workspace memakai payload chrome/config yang sudah disiapkan dan memprioritaskan frame aktif; grid memperbarui label berdasarkan key kolom dan nilai status tanpa mengganti record window atau seleksi. Jalur server-render yang ada tetap menjadi fallback bila pratinjau belum tersedia. Pergantian ini melewati elemen `<script>`, jadi teks untuk modul JS di chrome halaman (chat, notifikasi) ditaruh di atribut `data-*` yang terdaftar di `TRANSLATED_ATTRIBUTES` dan dibaca lewat `localizedCopy()` (`resources/js/localized-copy.js`), bukan di config JSON.
- **Pengecualian dokumen tetap:** PDF PO Impor (`pdf.po-pdf`, `App\Support\PurchaseOrderPdf`) mengikuti formulir PNR261178: label English, tanggal `16 Sep 2026`, angka `633,000.00`, Qty pcs dari `fulfillment_quantity` (offer supplier dengan fallback quantity PR legacy), dan Unit Price tampilan per pcs (`resolved_amount / pcs`, BCMath, maksimum empat desimal; `-` bila pcs nol). Berat kg tetap di Description. Pembulatan Unit Price tidak menghitung ulang total, dan harga/kg quotation tidak berubah. Form tidak mengikuti locale/preferensi regional user. Timestamp PO tetap melalui `BusinessTime`, amount tetap `resolved_amount` dari commercial/award-scoped lines, PPN ditampilkan `-` tanpa kalkulasi pajak baru, dan total serta kotak tanda tangan kosong hanya pada halaman terakhir. Ketentuan ini tidak mengubah dokumen PO Lokal.
- **Export Supplier Audit (2 Desember 2026):** workbook `SupplierAuditExport` selalu berbahasa Indonesia seperti Excel sumber checklist, apa pun locale pemohon; lihat bagian Supplier Audit.
- **Formulir cetak bersama (PNR261178), 7 November 2026:** selain PDF PO, empat dokumen memakai chrome formulir yang sama lewat [resources/views/pdf/layout.blade.php](resources/views/pdf/layout.blade.php) dan `App\Support\Pdf\FormDocument` (font Noto Sans tertanam, geometri mm, border 0.35pt, barcode Code128 atau QR, kotak tanda tangan): **QC Inspection Report** (`pdf.qc-inspection-pdf`), **Voucher Bayar** (`finance.vouchers.print`), **Receipt Invoice Lokal** (`pdf.local-invoice-receipt`), dan **Receipt GA Claim** (`pdf.ga-claim-receipt`). Keempatnya **English tetap** dan tidak mengikuti locale/preferensi regional user — termasuk QC Report, yang sejak tanggal ini tidak lagi locale-aware (`PresentationLayerTimezoneTest` menuntut `assertSame` antar locale). PDF PO tetap memakai blade sendiri dan **tidak** meng-`@extends` layout ini; geometrinya dikunci `PurchaseOrderPdfTest`. Monokrom adalah kontrak: tanpa fill warna, tanpa radius, dan status NG dibawa teks + garis baris, bukan warna (WCAG 1.4.1). Identitas perusahaan diambil dari `config/company.php` (satu sumber; sebelumnya tiga dokumen mencetak tiga alamat berbeda), dengan override kontak per departemen lewat `$letterheadOverrides` seperti pada Voucher. Nomor form code selain PO sengaja kosong sampai dikonfirmasi pemilik dokumen — jangan dikarang. **Aturan chrome (7 November 2026):** nomor dokumen dicetak mengikuti pola PO, yaitu label tebal pada kolom 55mm (`PURCHASE ORDER NO.` / `VOUCHER NO.` / `RECEIPT NO.`, key `documents.*.number_heading`) dengan nilainya tidak tebal; tidak ada garis horizontal penuh di bawah kop, tidak ada baris kontak teks (telepon/email/website sudah tercetak di gambar kop cabang `company-header-deltamas.png` / `company-header-deltasilicon8.png` / `company-header-tangerang.png`), dan tidak ada footer "generated automatically". Pengecualian bahasa tetap juga berlaku untuk PDF Daftar Nominatif Entertainment (`pdf.entertainment-nominative-voucher`, A4 Landscape, monokrom, fixed-Indonesian sesuai `SE-27/PJ.22/1986`, locale-invariant). Caption barcode berada di tengah bawah barcode. Blok tanda tangan QC memakai peran dalam kurung — `( Inspector )` dan `( Production Dept. )` — tanpa baris nama. Kolom Material pada QC menambahkan bentuk di belakang nama material (`S45C · Round`) memakai `PrItem::canonicalShape()` yang hasilnya `Flat`/`Round`/`Hollow`, jadi key `materials.shape.*` harus di-`strtolower()` dan di-`trans(..., 'en')`. Receipt menaruh QR di kaki halaman tanpa caption dan tanpa mencetak signed URL. Uji: `tests/Feature/Pdf/DocumentFormStyleTest.php`.
- **Receipt PDF server-side:** receipt invoice lokal dan GA claim memiliki endpoint PDF `*.receipt.print` (`local-supplier`, `accounting`, `finance` yang juga menerima purchasing, dan `ga.claims.receipt.print`). Nama berakhiran `.print` disengaja agar `LimitOperationalRequests` memberi budget `pdf`. Keduanya **tidak** boleh dipindah ke grup `shared.pdf.*` karena `EnforceSupplierDomain` memberi 403 pada `shared.pdf.*` untuk finance/accounting. Halaman receipt HTML tetap permukaan utama; tombol cetaknya mengunduh PDF. Otorisasi receipt GA memakai `GaClaimPolicy::view` (Finance/admin semua klaim, GA hanya klaim yang ia ajukan), meniru `GaClaimDocumentPolicy`; sebelumnya route itu hanya dijaga role middleware. Nomor rekening karyawan dicetak tersamar empat digit terakhir pada PDF; halaman HTML tidak diubah.
- **Teks UI baru** ditulis sebagai key `__('domain.key')` yang ada di **kedua** `lang/en/<domain>.php` dan `lang/id/<domain>.php`. Teks JS memakai `window.AdasiI18n.t('js.key')` / `.choice()` (`public/assets/js/adasi-i18n.js`), diisi dari `lang/*/js.php` oleh `App\Support\JsTranslations`; kamus JS global wajib di bawah 16 KiB (`LocalizationPerformanceTest`), jadi teks satu halaman dimuat per halaman seperti `localImportPayload()`. Label status berasal dari `lang/*/status.php` lewat `StatusHelper::label()`.
- **Penjaga di CI:** `TranslationParityTest` gagal bila file en/id berbeda domain, key, atau nama `:placeholder`, atau bila key statis `__()` / `AdasiI18n` di `app/`, `resources/views`, `resources/js`, `public/assets/js`, atau `config/` tidak ada di salah satu locale. `UserFacingCopyInventoryTest` dan `tests/Support/user-facing-copy-audit.php` melacak teks yang ditulis langsung; jangan menulis ulang snapshot audit historis di `UI-REDESIGN-RESULT/` sebagai efek samping task lain. `TranslationContentTest` mengunci glosarium status kanonik.
- Jangan menerjemahkan data yang diinput user atau data bisnis (nama supplier/material, catatan, nama file, nomor dokumen) maupun nilai mesin (konstanta `STATUS_*` tetap `UPPER_SNAKE`).
- **Bahasa kode:** kode, komentar, key terjemahan, serta nama route/variabel memakai bahasa Inggris. Sebagian dokumen domain, docblock tes, dan komentar migrasi berbahasa Indonesia; ikuti file di sekitarnya, jangan menyeragamkan.
- **Format regional** juga per user (zona tampilan, format tanggal/jam/angka; `config/regional_display.php`). `RegionalDisplayFormatter` adalah singleton per request yang dibangun dari preferensi user aktif: `date()`, `timestamp()`, `businessTime()`, `number()`. View menerimanya sebagai `$regionalFormatter` **hanya bila** terdaftar di salah satu blok `View::composer` pada `AppServiceProvider`; view baru yang memformat angka/tanggal harus ditambahkan ke sana (atau me-resolve service-nya). Jangan menulis `number_format()` / `->format()` sendiri untuk tampilan. `layouts.app` mendapat `$userPreferences`, `$preferenceFrontendPayload`, dan `$quickAccessItems` dari composer-nya sendiri.
- **Zona waktu Supplier Import:** `user_preferences.country_code` (negara tempat bekerja, allowlist `config/country_timezones.php`) dan `import_timezone` (null = otomatis dari negara, `system`, atau identifier IANA) hanya berlaku pada konteks Import (`QuickAccessService::contextFor() === import`); request dari konteks/role lain yang mengirim field itu ditolak 422. `UserPreferenceService::resolveDisplayTimezone()` adalah satu-satunya aturan (eksplisit → mapping negara → `timezone` global) dan dicerminkan `resolveImportTimezone()` di `resources/js/regional-sample.js` dengan fixture bersama `tests/Fixtures/import-timezone-resolution-cases.json`. Formatter menerima zona hasil resolusi lewat key `display_timezone` (key `timezone` tetap terikat registry); label `WIB` dipertahankan, zona lain `UTC±HH:MM` sesuai instant. Hanya tampilan timestamp yang berubah: `BusinessTime`, `@bizdt`, `businessTime()`, tanggal kalender, jadwal, deadline, dan ekspor tetap. Uji: `ImportTimezonePreferenceTest`.

---

## Panduan UI

Kontrak desain lengkap (nilai token, density, accent, katalog `x-ui.*`, pola halaman, chart, aksesibilitas, dan drift yang diketahui) ada di [DESIGN.md](DESIGN.md). Tabel dan aturan di bawah tetap wajib; bila DESIGN.md berbeda dari file ini atau dari `resources/css/app.css`, file ini dan kode yang menang, lalu perbaiki DESIGN.md.

| Aspek | Ketentuan |
|---|---|
| Warna | Ambil dari design token CSS custom property (`--md-*`, `--ui-*`) di `resources/css/app.css`. Seed: biru `#1F5FA6`, aksen merah `#C0392B`. Jangan tulis hex langsung di Blade. Teks abu-abu paling terang adalah `on-surface-variant` (≥ 4.5:1); jangan pakai `text-outline*` atau modifier opacity untuk teks, dan batas field memakai `--ui-input-border` (≥ 3:1). Lihat DESIGN.md §9 dan `tests/js/text-contrast.test.mjs` |
| Font | Source Sans Pro melalui versi eksak `@fontsource/source-sans-pro`, dibundel Vite dari `resources/css/app.css` (tanpa CDN) untuk semua layout web. Satu token `--ui-font-sans` dipakai Minimal ADASI Document Foundation (`body`), `tw:font-sans`, ADASI Alert, dan Chart.js. Data bisnis (nominal, nomor dokumen) memakai `ui-tabular-nums`, bukan `tw:font-mono`; monospace hanya untuk kode acak 2FA/registrasi dan metadata JSON audit log (`tests/js/typography.test.mjs`). PDF tetap memakai font tertanamnya |
| Utility CSS | Tailwind CSS 4 **berprefix `tw:`** dengan Preflight tidak diimpor — class Tailwind tanpa prefix tidak akan berefek |
| Komponen | Pakai ulang `resources/views/components/ui/` (`x-ui.button`, `x-ui.data-table`, `x-ui.page-header`, `x-ui.status-chip`, dll.) sebelum membuat markup baru |
| Ikon | Lucide melalui `<x-ui.icon>`, yang memetakan nama `bi-*` lama ke Lucide dan jatuh ke `circle-help` bila nama tidak dikenal; jangan gunakan `bi-*` atau `<x-lucide-*>` langsung. Markup yang dibangun di JS (`innerHTML`, template string) juga memakai Lucide: render dengan `App\View\Components\Ui\Icon::html(new ComponentAttributeBag([...]))` dari blade `@php`, lalu teruskan ke script lewat `@json(...)`. Jangan menulis emoji, termasuk sebagai HTML entity (mis. `&#128200;`), di Blade maupun di string JS |
| Date Picker / Kalender | **WAJIB** gunakan custom component `<x-ui.date-picker>` untuk single date dan `<x-ui.date-range-picker>` untuk rentang tanggal. **DILARANG KERAS** menggunakan native browser `<input type="date">` di form/modal/filter mana pun (karena tampilan inkonsisten lintas browser/OS dan merusak visual design system). Jika diletakkan di dalam perulangan atau modal, pastikan atribut `id` diberi suffix unik (mis. `id="estimated_ready_date_{{ $item->id }}"`) agar DOM ID dan controller kalender tidak bentrok |
| Tabel | Standar Infor LN: **Tier 1** `<x-ui.ag-grid>` + `*.grid-data` (`App\Support\Grid\*`, zero-HTML JSON, QBE filter, multi-sort, saved views `UserTableView`, MMT `<x-ui.splitter>`, halaman bertab memakai `x-ui.tab-list` / `x-ui.server-tab-nav` + satu `x-ui.ag-grid` per pane dengan pane non-aktif `hidden`) untuk seluruh daftar berdiri sendiri dan sub-tabel tanpa batas; **Tier 1-local** `<x-ui.ag-grid variant="detail" mode="local">` via `LocalGridRows` (cap 500, maks. keras 2000, filter/sort klien di `adasi-ag-local.js`) untuk sub-tabel detail terbatas dan satelit MMT; **Tier 3** `AdasiMatrixGrid` (`data-adasi-matrix`) untuk matriks input form; serta tabel semantik `.ui-table` / `<x-ui.data-table>` khusus untuk slot tabel chart, tabel berpasangan/key-value/diff/comparison, preview import, dan widget ringkas dashboard. **Salin data (30 Desember 2026):** semua `<x-ui.ag-grid>` memakai `enableCellTextSelection` (teks sel dapat diblok dengan mouse dan disalin native); `Ctrl/Cmd+C` pada sel fokus menyalin teks utama sel (subtitle tidak ikut) selama tidak ada teks terpilih, dan `Ctrl/Cmd+Shift+C` atau menu Actions \"Copy Checked Rows\" menyalin baris tercentang sebagai TSV (header + kolom terlihat, tanpa checkbox/drill/Actions, awalan `'` untuk teks berawalan `=`, `+`, `-`, `@` yang bukan angka) lewat `resources/js/grid/adasi-ag-copy.js`; double-click baris TIDAK lagi membuka detail (memblok kata), detail dibuka lewat panah drill, `Enter`, atau toolbar Record Details. Prop `mode` default `auto`: satu-satunya grid index per pane/halaman menjadi jendela data Infor LN `records` (termasuk grid dengan checkbox persisten berbasis ID, scrollbar vertikal 6 tombol dengan tooltip kiri dan `aria-disabled` yang juga dipasang `adasi-ag-scrollbar.js` ke mode `paginated`/`local` Flush serta dialog zoom `<x-ui.lookup-modal>`, navigasi set, pintasan Infor LN `?`/`g t`/`/`/`f`/`-`/`u`/`c`/`d`/`Del`/`p`/`b`/`j`/`k`, switch pintasan satu tombol WCAG 2.1.4), sedangkan grid `height="auto"`, `variant="detail"`, atau di dalam `<dialog>` tetap `paginated`. Pada permukaan Flush (`Surface::flush()`): seluruh grid menampilkan checkbox di kolom 0 (fixed/pinned kiri tanpa memicu muat satelit MMT), kolom panah `drill-action` di kolom 1 (pinned kiri, sementara kolom data utama tidak di-pin default, mendemosi tautan primer yang identik dengan URL drill sambil mempertahankan tautan dokumen sekunder), tidak menampilkan kolom `Actions` per baris (aksi baris digerakkan toolbar penuh Infor LN dari `row.actions[]` server via `adasi-ag-row-commands.js` + `adasi-ag-toolbar.js`), tombol Filter Row berada di pojok kanan atas di atas scrollbar (`adasi-ag-corner-filter.js`), dan ringkasan seleksi + aksi massal menyatu ke status bar bawah dan slot inline toolbar. Field relasi besar dapat memakai `<x-ui.browse-field>` + `<x-ui.lookup-modal>` (`GET /ui/lookups/{entity}`, `App\Support\Ui\LookupRegistry`). Lihat [DESIGN.md](DESIGN.md) (§3.2, §6.2, dan katalog `x-ui.*`) |
| Pagination | Satu skin untuk view Laravel (`resources/views/vendor/pagination/tailwind.blade.php`, melayani semua `->links()`) dan footer AG Grid (`.ui-ag-pager` di `resources/js/grid/adasi-ag-pager.js` & `app.css`, keduanya merender `ul.pagination > li.page-item > .page-link`). Jangan menulis CSS/markup pager lokal; kontrak lengkap di [DESIGN.md](DESIGN.md) (baris pagination), dijaga `PaginationViewTest` dan `tests/js/adasi-ag-grid.test.mjs` |
| Chart | Bungkus setiap canvas dengan `<x-ui.chart>` (figure, ringkasan, petunjuk keyboard, slot tabel) dan bangun dataset lewat preset `AdasiChart.lineDataset()` / `AdasiChart.barDataset()` (`window.AdasiChart`) setelah modul app siap: warna `AdasiChart.color('series-N'\|'ok'\|'ng')` dari token `--md-chart-series-*`, seri garis dibedakan bentuk titik + dash, satu sumbu Y. Dijaga `tests/js/chart-theme-a11y.test.mjs`, `tests/js/chart-presets.test.mjs`, dan `ChartAccessibilityTest`; kontrak lengkap di DESIGN.md §7 |
| Badge status | Ambil label/kelas dari `App\Support\StatusHelper`; perluas array/`match()` di sana, jangan tulis yang baru di view/controller. Core Impor masih menyimpan return string token lama `'bg-*'` pada `prBadge()`, `poBadge()`, dsb. demi kompatibilitas kontrak domain, dan view/controller merendernya via `StatusHelper::badge()` menjadi `.ui-status-chip`; Core Lokal mengembalikan *tone* design system untuk `x-ui.status-chip` (`localInvoiceTone()`, `localFinanceTone()`) dan label terjemahan dari `lang/*/status.php` (`localInvoiceLabel()`). Pakai pasangan yang dipakai modul Anda |
| Notifikasi | AdasiToast untuk feedback transient; AdasiAlert/SweetAlert hanya untuk konfirmasi, prompt, atau keputusan blocking |
| Loading state | Spinner pada tombol submit saat proses berjalan |

UI 100% bebas jQuery, Bootstrap 5, dan DataTables: primitif interaktif memakai `AdasiModal` (`resources/js/adasi-modal.js`, `<dialog class="ui-native-dialog">`, `data-ui-modal-*`, event `adasi:modal-{show,shown,hide,hidden}` serta Top-Layer Stacking Contract bersama `AdasiAlert`, `AdasiToast`, `#adasiLoader`, dan `AdasiCalendar`), `AdasiDropdown` (`resources/js/adasi-dropdown.js`, Native Popover API + `--adasi-active-dropdown-anchor` + fallback viewport), `AdasiTooltip` (`resources/js/adasi-tooltip.js`, WCAG 1.4.13 via `#adasiTooltipPopover`, juga mengambil alih semua atribut `title` native di portal dan halaman auth; lihat DESIGN.md), `AdasiTabs` (`resources/js/adasi-tabs.js`, `data-ui-tab`, roving `tabindex`, `hidden` pane), `#chatDrawer` (`aside[role="dialog"]` + scrim + modality), panel collapse via Alpine `x-show`, AG Grid Community 36.3.0 (`resources/js/grid/`, lazy dynamic import), serta `AdasiMatrixGrid` (`resources/js/grid/adasi-matrix-grid.js`). Jangan memperkenalkan kembali kelas/atribut Bootstrap, jQuery, atau DataTables di view/script web.

**Loader overlay (`adasi-loader.js`):** setiap layout/view yang memuat `resources/js/app.js` wajib `@include('partials.loader-logo')` sebelum `@vite` (variabel `--adasi-loader-logo` hanya didefinisikan di partial itu; dijaga `FrontendAssetLoadingTest`). `SHOW_DELAY` disetel ke **`2500 ms`** (selaras `config/ui.php` → `navigation.slow_loader_threshold_ms`); loader `#adasiLoader` tidak muncul bila request selesai lebih cepat dari 2,5 detik, sedangkan staging tab workspace memanggil `AdasiLoader.showImmediate()` ketika render melewati ambang tersebut.

**Workspace Tab Shell (`WorkspaceShell`, `WrapWorkspaceShell`, `workspace-shell.js`):** aktif default melalui `WORKSPACE_SHELL_ENABLED=true` di `config/ui.php` dan `.env.example` (`phpunit.xml` memaksanya `false` untuk feature test umum). Request GET HTML top-level pada route shell-eligible (`WorkspaceShell::isShellEligibleRoute()`) merender konten embedded sekali (`isWorkspaceEmbed = true`, atribut `workspace.prerender_embed`) dan menyimpannya pada cache sekali pakai 60 detik (`WorkspaceShell::prerenderCacheKey()`) sebelum merender `layouts.workspace-shell`; permintaan iframe awal `?_embed=1` menarik cache via `Cache::pull()` dan menulis ulang `nonce="..."` ke `CspNonce` barunya sehingga controller/view tidak dirender ulang (`QuickAccessService::selectedFor()` juga dilewati di composer `layouts.app` selama render embed selain halaman exception, dan `MaintenanceResolver` didaftarkan `scoped`). Di browser, perpindahan menu/tab memakai mode *render-first*: iframe tujuan di-stage tersembunyi (`.workspace-panel.is-staging`, `[data-workspace-pending="true"]`) sementara tab aktif sekarang tetap tampil sampai siap lalu berpindah via `commitStagedFrame()` (klik menu ganda saat pending diabaikan, klik menu lain membatalkan staging lama, timeout 15 detik membatalkan staging & memberi toast error, `Ctrl`/`Cmd`+klik mengikuti default browser, dan tab yang sudah terpasang berpindah seketika). State halaman **Shortcuts** (**Frequently Used**, **Favorites**, **Bookmarks**, dan **Shortcuts 3-pane Layout**) disimpan secara hybrid: langsung di `localStorage` per `userId:portalScope` (dipertahankan saat logout) sekaligus disinkronkan secara debounced/keepalive ke `user_preferences` (`dashboard_preferences._workspace_shortcuts`, tanpa migrasi tambahan) melalui `PATCH profile.workspace-shortcuts.update` (`UpdateWorkspaceShortcutsRequest`, `UserPreferenceService::saveWorkspaceShortcuts()`) dan di-hydrate via `workspaceConfig.shortcutsState`. Saat dokumen di dalam tab diganti (mis. setelah simpan), `unsaved-changes.js` mengirim status bersih pada `pagehide`, sehingga tanda perubahan belum tersimpan di tab ikut hilang. Lihat [DESIGN.md](DESIGN.md) §6.1.

**Kolom lead checkbox + panah (10 Desember 2026):** pada grid yang punya checkbox (`selectable`, bukan mode `infinite`) dan `drill-action`, panah drill dirender di sel kolom seleksi AG Grid yang sama (`buildSelectionDrillOverrides()` di `adasi-ag-drill.js` → `selectionColumnDef`, lebar 64px, kelas `ui-ag-cell-select-drill`, checkbox dan panah berdempetan berjarak 0.25rem), sehingga checkbox dan panah menjadi satu kolom dan satu tab stop seperti Infor LN; kolom `__drill` terpisah hanya dibuat untuk grid tanpa checkbox. Uji: `tests/js/adasi-ag-select-drill.test.mjs`.

**Modal dapat digeser (10 Desember 2026, diperluas 17 Desember 2026, 25 Desember 2026):** setiap dialog tengah (bukan drawer `data-ui-drawer`) dapat digeser dengan menarik header-nya pada viewport ≥ 48rem: `dialog.ui-native-dialog` (`.modal-header`), dialog lookup/zoom (`.ui-lookup-modal__header`), Personalize Columns, guard perubahan grid, dan panel `<x-ui.dialog>` (termasuk di halaman auth). Dialog dengan struktur header baru wajib ditambahkan ke `HEADER_SELECTOR` dan CSS `cursor: move`; drawer, penampil gambar, popover, dan modal sesi berakhir sengaja tidak bisa digeser (`resources/js/adasi-dialog-drag.js`, di-boot global dari `app.js` setelah `bootAdasiModals`). Offset disimpan sebagai `--ui-dialog-drag-x/y` dan diterapkan lewat CSS `translate` hanya selama atribut `data-dialog-moved` ada; header selalu tetap di dalam layar, kontrol header (tutup, menu, input) tidak memulai drag, double-click header mengembalikan ke tengah, dan `close` (dialog native) dan `open-ui-dialog` (`x-ui.dialog`) mereset posisi sehingga modal selalu dibuka di tengah. Seluruh floating picker desktop (`x-ui.time-picker`, `x-ui.date-picker`) wajib memakai native Top Layer `popover="manual"` saat terbuka di dalam dialog yang dapat digeser agar posisi tidak meleset terhadap containing block CSS `translate`. Dialog form/utilitas ERP memakai `.ui-infor-dialog` (top command bar + `.ui-infor-dialog__statusbar`), sedangkan konfirmasi singkat boleh memakai `.modal-footer`. Layar jadwal/status operasional di permukaan Flush memakai pola Infor LN 360 (tile KPI/status + `<x-ui.ag-grid>`), bukan papan kartu Kanban. Uji: `tests/js/adasi-dialog-drag.test.mjs`.

**MMT sebagai dialog (10 Desember 2026):** `<x-ui.mmt-workspace>` (PO Purchasing, Local PO Supplier, Local Procurement Finance/Purchasing) tidak lagi memakai split pane/`<x-ui.splitter>`; grid master memakai tinggi halaman penuh dan satelit `*.satellite` dimuat (kontrak `data-server-tabs-container data-mmt-satellite` tetap) ke `<dialog data-mmt-dialog>` bergaya Infor. Pada grid Infor Unified dialog dibuka dari tombol toolbar `Record Details` (`data-adasi-grid-mmt-open`) yang aktif hanya bila tepat satu baris dicentang dan memiliki `meta.mmt_url`; dialog menyediakan Previous/Next (memindahkan centang ke baris tampil tetangga), `Open Detail Page` (aksi drill server) dan menu Actions dari `row.actions[]` (`resources/js/grid/adasi-ag-mmt-dialog.js`). Klik baris/fokus sel tidak lagi memuat satelit, kecuali pada permukaan card (flag Flush mati) di mana klik baris membuka dialog. Prop `resizable`/`initial-split-ratio`/`initial-orientation` tetap diterima tetapi diabaikan; `mmt_split_ratio` di saved view tidak dipakai. Uji: `tests/Feature/Purchasing/MmtWorkspaceTest.php`, `tests/js/adasi-ag-mmt-dialog.test.mjs`.

**Print grid (Infor LN `Print ...`, 10 Desember 2026):** tombol Print toolbar (`data-adasi-grid-print-btn`, pintasan `p`) pada grid Infor Unified nonaktif bila grid kosong atau tidak ada baris dicentang, dan tidak pernah memanggil `window.print()`. Klik membuka `<x-ui.ag-grid-print-dialog>` (tab Device/Options, `Print...`/`Preview`/`Close`, Personalization Save/Clear/Get Defaults) yang dikendalikan `resources/js/grid/adasi-ag-print.js`. Bila setiap baris tercentang punya aksi cetak GET same-origin dari `row.actions[]`, browser mengambil tiap PDF lewat route/policy aslinya lalu menggabungkannya dengan `pdf-lib` (versi eksak, chunk lazy); selain itu baris tercentang (teks `formatted` sel) dikirim ke `POST print-preview.list-report` (`PrintPreviewController`, `PrintListReportRequest`: maks. 500 baris × 40 kolom, bucket limiter `pdf`) yang merender `pdf/list-report.blade.php` (monokrom, A4/Letter, portrait/landscape). Hasil disimpan sebagai Blob di window teratas (`resources/js/print-job-store.js`) dan dibuka sebagai child tab di grup workspace yang sama lewat `AdasiWorkspaceShell.openChildFrame()` ke `print-preview.show` (`/print/preview/{printJob}`, penampil PDF bawaan browser; CSP `frame-src` menyertakan `blob:`), atau diunduh. Default per grid disimpan di `user_preferences.dashboard_preferences._print_defaults[tableKey]` (`App\Support\Grid\PrintDefaults`, `profile.print-defaults.*`) dan dipertahankan oleh semua jalur simpan dashboard. Uji: `tests/Feature/Grid/GridPrintDialogTest.php`, `tests/js/adasi-ag-print.test.mjs`.

**Fade-in transisi halaman (`.ui-page-fade`):** variabel CSS `--ui-page-fade-duration: 500ms` (`config/ui.php` → `navigation.page_fade_ms`) memberi animasi `opacity: 0 → 1` tanpa pergeseran layout pada `.workspace-panel.is-active` (`@keyframes workspace-panel-enter`), `.ui-page-fade` pada `<main id="main-content">` (`layouts/app.blade.php`) dan `.auth-card` (`layouts/auth.blade.php`), serta re-trigger pada swap konten `AdasiServerTabs` (`resources/js/server-tabs.js`). Selama auth splash menahan halaman (`html[data-auth-splash-wait="1"]`), `.ui-page-fade` ditunda hingga splash dilepas; `@media (prefers-reduced-motion: reduce)` menonaktifkan seluruh animasi transisi.

**Dark mode:** elevasi bersifat tonal, bukan bayangan: `--ui-workspace-bg` < card (`--md-surface` / `--ui-card-bg`) < `--ui-menu-bg` (dropdown, popover, `.notification-dropdown`) < `--ui-dialog-bg` (modal, drawer, smart-panel, `.adasi-toast`). Sorotan opsi aktif di dalam dialog memakai `--ui-option-selected-bg` (bukan `--md-surface-container-high` yang kontrasnya 1:1 di atas `--ui-dialog-bg`) dan keycap `<kbd>` memakai `--ui-kbd-border` (`--md-outline-strong`, 3.69:1 pada Dark Mode). Permukaan kanonis ADASI (`x-ui.card`, `dialog.ui-native-dialog > .modal-dialog > .modal-content`, `x-ui.dialog`, `x-ui.drawer`, `x-ui.smart-panel`, `.adasi-toast`, `[data-ui-dropdown-menu][popover]`, `.notification-dropdown`, `.ui-tooltip[popover]`) memetakan elevasi tersebut lewat token `:root[data-theme="dark"]` di `resources/css/app.css` dengan border luar `--md-outline` tanpa `#fff`/`#000` baru. Seri chart di dark memakai `--md-chart-primary` / `--md-chart-warning` (≥ 3:1 terhadap surface); `chart-theme.js` jatuh ke `--md-warning` bila token chart tidak ada. Penjaga: tes "dark overlays form a tonal elevation ladder…" di `tests/js/preferences.test.mjs`. Teks dark diukur terhadap `--md-surface` / `--ui-dialog-bg`, bukan hanya `--md-background`.

**Server tabs:** tab, filter, dan paginasi yang berganti isi tanpa reload memakai `AdasiServerTabs` ([resources/js/server-tabs.js](resources/js/server-tabs.js)). Markup: container ber-`id` dengan `data-server-tabs-container`, area isi `data-server-tabs-content`, form filter `data-server-tabs-form`, tautan tab `data-server-tab` + `data-tab-name`. Controller menjawab fragmen bila `ServerTabsResponse::wants($request)` (header `X-Adasi-Server-Tabs: 1`, bukan XHR generik) lewat `ServerTabsResponse::make($html, $tab, $request, $extra)`. Nav yang dirender server (`data-server-tabs-nav`, payload `nav`) menjaga href yang membawa filter dan hitungan tetap segar; JS hanya memindahkan `aria-current` di dalamnya, jadi gaya aktif ditulis `tw:aria-[current=page]:…`. Pill DRP dan perbandingan harga yang lama masih diganti kelasnya oleh JS. Antrean kerja yang hitungannya diubah orang lain memakai `AdasiServerTabs.init(selector, { cacheTtlMs: 30000 })`. `innerHTML` tidak menjalankan `<script>`: inisialisasi per halaman (termasuk boot ulang `<x-ui.ag-grid>` pada fragmen baru) lewat event `adasi:server-tabs:before-swap` / `adasi:server-tabs:updated`. Fragmen route Purchasing di `PurchasingNavigation::LIST_ROUTES` ikut diingat sebagai URL daftar. Penjaga: `tests/js/server-tabs.test.mjs`, `ServerTabsResponseTest`, `ServerTabsListUrlTest`.

**Editor tata letak dashboard:** registry `config/dashboard_widgets.php` memuat `span` (lebar alami pada grid 12 kolom, salah satu `DashboardWidgetService::SPANS`) dan `kind` (ikon/skeleton wireframe). Lebar yang dirender dihitung aturan *smart span* (baris yang tidak penuh melebarkan card terakhirnya): `DashboardWidgetService::computeEffectiveSpans()` dan `resources/js/dashboard-layout-core.js` wajib identik, dan keduanya menjalankan satu fixture, `tests/Fixtures/dashboard-smart-span-cases.json`. Jangan menulis `tw:lg:col-span-N` pada tag `<x-slot:...>` view dashboard; peta class ditulis literal di `components/ui/dashboard-layout.blade.php`, `dashboard-layout-core.js`, dan `profile/customization.blade.php` supaya terbaca scanner Tailwind (paritasnya dijaga `tests/js/dashboard-layout-core.test.mjs`). Hanya pemilik audience (`DashboardWidgetService::ownsAudience()`, bukan admin yang melihat dashboard Finance) mendapat mode edit di dashboard (`resources/js/dashboard-editor.js`, deep link `?customize=1`, atribut `data-editor-*`). Isi widget hidden tidak dirender; pemilik hanya mendapat placeholder `data-dashboard-placeholder="{key}"` (sengaja bukan `data-dashboard-widget`, agar kontrak "widget hidden tidak punya wrapper" tetap berlaku). Penyimpanan lewat `PATCH profile.dashboard-layout.update` (`UpdateDashboardLayoutRequest` dengan rules bersama `ValidatesDashboardLayout`, `UserPreferenceService::saveDashboardLayout()`), hanya mengubah layout audience milik user dan tidak menyentuh preferensi lain. Halaman Customization menampilkan wireframe grid yang sama (`dashboard-wireframe.js`) dengan kontrak form lama (`data-dashboard-*`, `dashboard[order][]`, `dashboard[hidden][]`) utuh. Penjaga: `DashboardSmartSpanTest`, `UserDashboardLayoutEndpointTest`, `UserDashboardLayoutEditorTest`, `tests/js/dashboard-{layout-core,editor,wireframe}.test.mjs`.

Aset CDN yang dipertahankan di portal hanya 2 dependency ber-SRI, dan hanya saat Pusher aktif (`pusher-js@8.4.0` + `laravel-echo@1.19.0`); Chart.js dibundel Vite dan SweetAlert2 tidak lagi dimuat. CSP (`AddSecurityHeaders`) mengizinkan `https://cdn.jsdelivr.net` dan menolak `https://cdn.datatables.net` serta `https://code.jquery.com`. Vite membundel `resources/css/app.css` dan `resources/js/app.js`, dengan AG Grid Community (`resources/js/grid/`), matriks form (`adasi-matrix-grid.js`), kalender, dan shell dimuat lazy sesuai penanda DOM.

**Modul JS per halaman dimuat lazy (Gate 2 Stage 3 & Infor LN Table Standardization).** Entry `app.js` hanya berisi modul yang dipakai global atau dipanggil sinkron oleh script inline (Alpine, toast/shell, `AdasiServerTabs`, `AdasiChart`, unsaved-changes, async submit, file upload, searchable select). AG Grid Community (`[data-adasi-ag-grid]` → `resources/js/grid/adasi-ag-grid.js`, wajib tetap di lazy chunk terpisah — bukan di entry `app-*.js`), `AdasiMatrixGrid` (`[data-adasi-matrix]`), kalender, advanced export, editor dashboard, form customization/notifikasi/audit supplier, import lokal, tabel GR, dan `po-document-upload` (`[data-po-document-upload]`) di-`import()` hanya bila penanda DOM-nya ada (plus `workspace-shell` saat `documentElement.dataset.workspaceShell === 'true'`). Isi panel chat (`chat-drawer.js`, `chat-drawer/`) dimuat saat chat pertama kali dibuka lewat `chat-drawer-launcher.js`, sedangkan notifikasi navbar (`notification-center.js`, `notification-center/`) ada di entry karena polling dan realtime di `layouts/app` memanggil fungsinya di `window`. Komponen Alpine khusus halaman didaftarkan di `pageComponents` pada `app.js` (selektor `[x-data^="namaKomponen"]`) dan import-nya ditunggu sebelum `Alpine.start()`. `window.AdasiCalendar` adalah stand-in yang memuat `calendar.js` saat `initialize(root)` menemukan date picker (mis. fragmen server tabs). Modul halaman baru mengikuti pola ini, bukan `import` statis; kontraknya dijaga `tests/js/app-lazy-modules.test.mjs`. `<x-ui.icon>` adalah kelas `App\View\Components\Ui\Icon` (alias di `Icon::ALIASES`, output dikunci `tests/Feature/UiIconComponentTest.php`); rilis yang mengubah komponen Blade wajib `view:cache`, termasuk saat rollback.

Source discovery Tailwind 4 ditetapkan di `resources/css/app.css`: Blade, resources JS, `app/` (komponen/presenter PHP seperti `RowAction` dan `StatusHelper`), dan `public/assets/js/`. Gunakan class literal lengkap; dynamic utility yang tidak muncul sebagai literal memakai `@source inline()`. Class aplikasi seperti `ui-data-action` tetap CSS biasa. Jangan memindai compiled views atau laporan historis.

Komponen kalender sendiri merender native `type="date"` sebagai progressive-enhancement base; ini disengaja, bukan pelanggaran larangan menulis native date input langsung pada halaman. Upgrade berada di `resources/js/calendar.js`; helper tanggal murni di `calendar-core.js`, dengan lazy import `cally`. Untuk jadwal fisik lokal, gunakan `allowed-days-of-week`, dan tetap validasi Rabu di backend `DeliveryScheduleValidator`.

Target UI adalah enterprise ERP yang ringkas dan padat, akrab bagi operator ERP. Aturan yang mengikat ada di `ADASI-UI-REDESIGN-PHASE2-MISSIONS/ADASI-UI-REDESIGN-PHASE2-MISSIONS/REDESIGN-PHASE2-GLOBAL-CONTRACT.md`; lampirkan file itu beserta file mission yang relevan untuk pekerjaan UI Phase 2, dan jangan memindahkannya.

- **Jangan menambah:** gradient, glassmorphism atau backdrop blur dekoratif, kartu mengambang beradius besar, bayangan dekoratif yang tebal, dinding KPI di atas tabel operasional, badge/pill tanpa makna semantik, lingkaran ikon dekoratif, hero/marketing yang besar, emoji, animasi spring, palet pastel/pelangi, atau komposisi dashboard SaaS generik.
- **Utamakan:** hierarki tipografi, border sebelum bayangan, radius kecil, densitas desktop-first yang ringkas, filter berfrekuensi tinggi yang terlihat dan filter sekunder di balik "More filters", aksi utama baris yang terlihat dengan aksi sekunder di overflow menu, form bersection dengan sticky action bar, warna semantik hanya untuk state nyata, state fokus/hover/disabled yang aksesibel, dan layout yang tetap layak di tablet dan mobile.
- Jangan menukar fungsi bisnis yang berjalan dengan perbaikan visual. Redesain mempertahankan perilaku, kontrak data, dan keakraban alur kerja.

### Browser Support

Target dukungan browser adalah **Baseline Widely available**. Fitur browser berstatus **Newly available** atau **Limited availability** hanya boleh dipakai bersama deteksi fitur (*feature detection*) dan fallback ringkas (≤ 20 baris) tanpa menambah dependensi eksternal baru.

### Notifikasi, Pusher, dan Polling

- Provider realtime yang digunakan proyek adalah **Pusher Channels**, bukan Reverb. Backend `NotificationService` mengirim `SystemNotification` melalui channel `database` dan `broadcast`.
- Frontend di `resources/views/layouts/app.blade.php` menginisialisasi Laravel Echo hanya jika `broadcasting.default === 'pusher'`, key Pusher terisi, dan cluster Pusher terisi. Client dibuat dengan `broadcaster: 'pusher'`.
- Package dan konfigurasi Reverb masih ada di repository, tetapi **tidak digunakan** oleh jalur frontend maupun intent deployment. Jangan menjalankan, mengaktifkan, atau mendokumentasikan Reverb sebagai provider realtime aktif.
- `.env.example` sekarang menetapkan **`BROADCAST_CONNECTION=pusher`** dengan placeholder `PUSHER_*`. Placeholder bukan credential aktif; konfigurasi runtime/deployment harus diverifikasi terpisah.
- Fallback yang selalu aktif untuk user terautentikasi adalah `updateBadges()` saat halaman dimuat dan polling setiap **30 detik** ke endpoint unread-count notification; polling unread-count chat juga berjalan untuk role Purchasing dan Supplier. Fallback ini memperbarui badge count, tetapi tidak menjalankan callback Echo yang menyisipkan item notifikasi dan menampilkan toast realtime. Polling badge tetap menjadi baseline ketika Pusher tidak aktif atau gagal tersambung.

- Pertahankan deterministic event key/UUID pada `NotificationService` (UUIDv5 dari `User::class:{id}:{eventKey}`; `$replace` membuat notifikasi baru menggantikan yang lama) untuk idempotensi. Kategori memakai `NotificationCategory` (`chat`, `quotation`, `document`, `invoice`, `other`; nilai lain jatuh ke `other`); domain `global/import/local` memakai `NotificationDomain`. Summary, count, list/read-state, dan URL harus mengikuti boundary role/scope/konteks aktif; jangan hanya menyembunyikan link di view. Link berasal dari `NotificationUrlResolver`.
- `ApplyNotificationPreferences` mendengarkan `NotificationSending` (didaftarkan eksplisit di `AppServiceProvider`) dan mengembalikan `false` untuk membuang kiriman `database`/`broadcast` bila user menonaktifkan tipe notifikasi itu, atau hanya `broadcast` bila mode pengiriman user `silent`. Notifikasi yang "tidak terkirim" bisa jadi perilaku preferensi, bukan bug. Mute percakapan disimpan di `notification_mutes`.
- Dropdown navbar memuat `notifications.summary` secara lazy lewat `NotificationSummaryService`; pertahankan invalidasi/cache state frontend saat konteks atau notifikasi berubah.

**Struktur layout Blade:**

```blade
{{-- resources/views/layouts/app.blade.php --}}
<body>
    @include('partials.sidebar')
    <main>
        @include('partials.navbar')
        @include('partials.alerts')  {{-- flash messages --}}
        @yield('content')
    </main>
</body>
```

---

## Export, Scheduler, Auth, dan Database Safety

### Rilis Produksi

Produksi diunggah manual dan Composer/npm tidak dapat dijalankan di server. Rilis dibuat di komputer lokal dengan `php scripts/build-release.php` (ZIP dari commit, lengkap dengan `vendor` tanpa dev dan `public/build`), lalu dipasang di server dengan `apply-release.sh` dari ZIP itu. Aset build lama dipertahankan 30 hari agar tab yang masih terbuka tidak rusak; browser yang tetap gagal memuat potongan JS menampilkan toast Muat Ulang (`resources/js/missing-chunk-notice.js`). Script tidak menyentuh `.env`, `storage`, `index.php`, dan `.htaccess`. Panduan: [MANUAL-RELEASE.md](docs/guides/MANUAL-RELEASE.md). Uji: `tests/Unit/Deployment/ApplyReleaseScriptTest.php`.

### Export dan Scheduler

- Tarikan Transfer DRP Supplier menghasilkan sheet `Data`, `Legend`, `bank code` (hidden), dan `Swift Code`; `Form Responses 1` dihapus hanya dari output, template sumber tetap utuh. Seluruh kolom A–U pada `Data` memakai format Text dan nilai terisi ditulis sebagai string eksplisit, termasuk nominal decimal tanpa konversi float. `Eff. Date` tetap kosong.
- Export operasional memakai `ExportDispatcher::dispatch()` → `ExportJob` → `ProcessExportJob` pada queue `exports`, private disk, status polling `public/assets/js/async-export.js`, dan download berotorisasi. Tambahkan export class baru ke `SUPPORTED_EXPORT_CLASSES`; kirim argumen scalar/filter/ID yang JSON-serializable, bukan Eloquent model.
- Handoff export saat ini **atomik pada database yang sama**: `ExportJob` dan queue database dimasukkan dalam transaksi bersama. `assertAtomicQueueConfiguration()` mensyaratkan database driver, connection yang sama, dan `after_commit=false` (sync diterima untuk tests). Jangan mengubahnya menjadi dispatch setelah commit atau Redis tanpa mendesain ulang jaminan handoff tersebut.
- Template import tetap direct download. Jangan mengubah export operasional menjadi render inline atau meniadakan ownership saat polling/download.
- `composer dev` mendengarkan `exports,default` dan `imports` (dua listener). Queue `default` membawa push notifikasi realtime (`BroadcastNotificationCreated`). Deployment membutuhkan scheduler dan worker `exports`, `imports`, `default` tanpa `--stop-when-empty`, sesuai [CPANEL-PERFORMANCE-RUNTIME.md](docs/guides/CPANEL-PERFORMANCE-RUNTIME.md) §5.
- `routes/console.php`: prune `AuthAuditLog` 02:10, `exports:cleanup` 02:20 (retensi tiga hari), reminder invoice lokal 08:00, `local-invoices:process-missed-deliveries` tiap jam 17:00–23:00, notifikasi blok invoice Supplier Audit 00:10, `maintenance:activate-due` setiap menit, `sla:watchdog` setiap jam (`config/sla_monitors.php`, `SLA_WATCHDOG_ENABLED`, idempotensi di `sla_escalation_logs`), semuanya memakai business timezone dan `withoutOverlapping()`. `AppServiceProvider` membinding `Schedule::class` ke `App\Support\Console\ProcessSafeSchedule` (`ProcessSafeCommandEvent`): host dengan `proc_open` tetap menjalankan subprocess standar, sedangkan shared hosting yang menonaktifkan `proc_open` otomatis mengeksekusi command Artisan terjadwal secara in-process (tetap menjaga mutex `withoutOverlapping()`, isolasi state per command, dan kode keluar/pelaporan error). Produksi membutuhkan cron `schedule:run` selain worker queue.
- Queue memakai driver `database` dengan `DB_QUEUE_RETRY_AFTER=660`; tests memakai `sync`.
- **Keandalan queue dan DLQ (14 Desember 2026):** `failed_jobs` adalah dead letter queue; broker tetap database (tanpa Redis, tanpa queue "dead" terpisah). Job export dan import memakai `RetriesWithBackoff` (eksponensial + jitter, sekitar 30 s lalu 120 s; `config('queue.reliability.backoff')`; jangan menambah properti `$backoff` karena Laravel mendahulukannya), `failOnTimeout = true`, dan middleware `ClassifyJobFailure`. Satu-satunya aturan transient vs permanen ada di `App\Support\Queue\FailureClassifier`: error permanen (validasi, otorisasi, `BusinessRuleViolation`, model hilang, SQL integritas/kontrak, `InvalidArgumentException`, `PermanentJobFailure`) langsung gagal sekali tanpa retry; deadlock/lock wait/koneksi putus selalu transient. Lempar `App\Exceptions\Queue\PermanentJobFailure` untuk pelanggaran kontrak baru di job, dengan **pesan yang sama persis** (`ExportDownloadController::safeFailureMessage()` memetakan pesan export lewat substring). Middleware ini tidak mengubah perilaku driver `sync`. `ClassifyingFailedJobProvider` (decorator `queue.failer`) mengisi kolom metadata `failed_jobs` (migrasi `2026_12_14_000001`), `QueuePayloadMeta` menambah kunci `adasi` (entity, idempotency key) ke setiap payload, dan `LogQueueJobLifecycle` menulis log JSON ke channel `queue` tanpa payload/SQL. Retensi `queue:prune-failed` 14 hari (`QUEUE_FAILED_RETENTION_HOURS`), `dlq:inspect --health` tiap 5 menit. Operasional memakai `dlq:inspect` dan `dlq:replay` (dry-run default; `--execute --reason --operator`; export diulang sebagai ExportJob baru untuk pemiliknya, import hanya re-preview), **bukan** `queue:retry`. Panduan: [CPANEL-PERFORMANCE-RUNTIME.md](docs/guides/CPANEL-PERFORMANCE-RUNTIME.md) §5.4 dan §5.7. Uji: `tests/Unit/Queue/`, `tests/Feature/Queue/`.

### Advanced Export

Lapisan di atas jalur export di atas untuk **export daftar**. Baca [docs/guides/ADVANCED-EXPORT-DEVELOPMENT.md](docs/guides/ADVANCED-EXPORT-DEVELOPMENT.md) (berbahasa Indonesia) sebelum menambah atau mengubah satu export. Poin yang paling sering salah:

- **Tier 1** (pilih/urut kolom, preset, XLSX/CSV): implementasikan `App\Exports\Advanced\ExportDefinition` (katalog kolom via `UsesColumnCatalog`) dan daftarkan di `App\Support\Export\ExportDefinitions`; UI memakai `<x-export.advanced-modal>`. **Tier 2** hanya memilih format (katalog kosong → tanpa kolom/preset). Nama class tidak pernah berasal dari request; *export key* dan audience ditetapkan controller, bukan role atau input browser, dan admin tidak otomatis mendapat semua audience.
- **Dialog bergaya Infor LN (16 Desember 2026):** `<x-export.advanced-modal>` memakai kulit bersama `.ui-infor-dialog`: command bar di atas (Ekspor, Tutup, Muat Ulang Opsi saat gagal, pemilih preset, `?` untuk bantuan), dua tab (`Opsi` = filter, kolom, keluaran dalam satu layar; `Preset` = nama, cakupan, simpan/perbarui/duplikasi/hapus), grid `Label:` rata kanan (`.ui-export-fields` / `.ui-export-field`), dan status bar berisi jumlah baris, kolom, format. Pesan error, peringatan filter grid, dan status wajib tetap di luar `role="tabpanel"` agar terlihat dari kedua tab; field tidak valid di tab tersembunyi dibuka lewat event `invalid`. Hook `data-export-*` / `data-column-*` adalah kontrak dengan `advanced-export.js` dan `export-column-designer.js`; payload dan endpoint tidak berubah. Uji: `AdvancedExportUiTest`, `tests/js/advanced-export-columns.test.mjs`. Filter **Pencarian** (`search`/`q`) dan **Periode** memakai field zoom `<x-ui.browse-field>` + `<x-ui.lookup-modal>`. Zoom Pencarian memuat dokumen dari `GET exports.document-lookup?export_key=` (`ExportDocumentLookup`): otorisasi lewat `ExportDefinitions::authorizeForUser()`, baris lewat kelas filter export yang sama, filter lain di dialog ikut mempersempit (`data-lookup-params-from`), supplier selalu dibatasi ke datanya sendiri, dan teks bebas tetap bisa diketik. Export baru dengan pencarian dokumen didaftarkan di `ExportDocumentLookup::TITLES`; tanpa itu field jatuh ke dropdown saran (`exports.search-suggestions`). Periode untuk role di luar entity `periods` (supplier) dan semua filter Supplier tetap dropdown. Halaman yang memuat dialog ini lewat fragmen server tabs wajib mem-push `<x-ui.lookup-modal>` sendiri di halaman induk. Throttle `exports.document-lookup` (120/menit per user) dan `ui.lookups.index` (120/menit) tidak dilonggarkan; beban dijaga di klien: satu blok = satu request (`LOOKUP_BLOCK_SIZE` 50 = batas `per_page` server, jendela maks 50 baris, jadi satu perubahan filter/operator QBE = satu request, bukan sampai tiga), dan respons 429 ditunggu sesuai `Retry-After` lalu query dijalankan ulang otomatis maksimal 3 kali berturut-turut (`fetchLookupBlock`, `createLookupRateLimitRetry` di `lookup-modal-window.js`; teks `table.lookup.rate_limited`). Uji: `ExportDocumentLookupTest`, `tests/js/lookup-proxy.test.mjs`, `tests/js/lookup-modal-rate-limit.test.mjs`.
- Request advanced masuk lewat `AdvancedExportRequest` sebagai POST pada **URI yang sama** dengan GET legacy, dan GET legacy harus tetap bekerja. Opsi diterapkan lewat `AcceptsExportOptions::applyOptions()` sebelum query pertama; jangan menambah argumen constructor pada class export yang ada. Katalog kolom dilayani `exports.definitions.show` dan preset pribadi oleh `ExportPresetController` (policy `ExportPreset`, anti-IDOR).
- Class dalam `LIST_EXPORT_CLASSES` pada `ExportDispatcher` berbagi batas di `config/exports.php`: **100.000 baris** (diperiksa saat dispatch *dan* di worker) dan **5 job aktif per user**. Export detail, file DRP/transfer, template import, dan PDF berada di luar Advanced Export.
- Job workbook berantai `ProcessExportJob` / `GenerateWorkbookJob` → `FinalizeExportJob`, semuanya di queue `exports` dan membawa locale pemohon. Instance export harus tetap serializable: jangan menyimpan closure, `ExportColumn`, atau definition sebagai properti; callback katalog hidup di cache static.
- Setiap sel teks melewati `SpreadsheetCellSanitizer` (formula injection) pada XLSX dan CSV. CSV memakai delimiter koma, UTF-8 BOM, ekstensi `.csv`, dan `text/csv; charset=UTF-8`.
- Kolom timestamp bisnis tetap lewat `BusinessTime`; kolom date murni tetap date; snapshot harga/kurs tidak dihitung ulang.
- **Payment Voucher (Tier 1, tab Vouchers saja):** key `finance|purchasing|ga.payment-vouchers` (= `routePrefix()` controller, satu `PaymentVoucherDefinition`), route `*.payment-vouchers.export` (GET konfirmasi, POST dispatch) lewat trait `HandlesManualPaymentVouchers::export()`; tanpa `options` (Quick Export) memakai kolom default. Filter satu sumber di `PaymentVoucherExportFilters` dan dipakai juga oleh `index()`, jadi daftar dan export selalu sama. Kolom rekening bank dan NPWP opt-in (bukan default). Audience baru wajib didaftarkan di daftar audience `ExportOptions` (tanpa itu respons 422 "kolom tidak valid" menyesatkan). `ExportDownloadController::SHARED_STAFF_EXPORT_CLASSES` membuat job export ini dapat dipantau dan diunduh Finance, Purchasing, dan GA, melampaui pemisahan Local/Import. Uji: `PaymentVoucher/PaymentVoucherExportTest`.

### Auth dan Konfigurasi

- Logout lintas tab & siklus hidup sesi ERP: `config/portal_session.php` mengatur `PORTAL_CROSS_TAB_LOGOUT_ENABLED=true` (BroadcastChannel + fallback storage; sesi berakhir — idle timeout via `AUTH_IDLE_TIMEOUT` yang jatuh ke `SESSION_LIFETIME` dan di-clamp `<= min(SESSION_LIFETIME, AUTH_ABSOLUTE_TIMEOUT)`, absolute timeout `AUTH_ABSOLUTE_TIMEOUT`, revokasi, deaktivasi, atau 401/419 — membuka `<x-ui.session-expired-modal>` dengan `role="alertdialog"`). `StartPortalSession` (dibind pada `StartSession::class` di `AuthSecurityServiceProvider::register()`) melewati `saveSession()` dan penyegaran cookie pada passive polling (`SessionLifecycle::PASSIVE_POLL_ROUTES` & `session.status?passive=1`) agar `sessions.last_activity` tidak terus bergeser. Aktivitas nyata (top shell & iframe Workspace Shell, sinkron lintas tab + throttled `POST session.heartbeat`) memperpanjang `auth_last_activity_at` dibatasi `AUTH_ABSOLUTE_TIMEOUT`. Tombol utama **Sambungkan Kembali** mengirim `POST session.reconnect` (`SessionReconnectController` + `SessionReconnectService`, Same-Origin Custom-Header CSRF guard `X-Adasi-Reconnect: 1` + cookie `HttpOnly` terenkripsi `adasi_reconnect_grant`) untuk memulihkan sesi server-side di tempat **tanpa reload halaman** dan tanpa meminta password/OTP ulang selama masih dalam batas `AUTH_ABSOLUTE_TIMEOUT` (8 jam) dan sesi/perangkat belum di-revoke, sambil merotasi session ID & CSRF token dan menyinkronkannya ke top shell serta seluruh iframe Workspace Shell. Tombol sekunder **Masuk Ulang** mengarahkan ke halaman `/login` (`?reauth=1`) dengan `url.intended` terjaga. Halaman bersih terkunci keras (tanpa tombol tutup/Escape); halaman atau iframe Workspace Shell dengan perubahan belum tersimpan menampilkan daftar tab dirty dan opsi **Tetap di Halaman (Salin Data)** menuju bilah pengingat atas permanen (`role="status"`). Kebijakan Remember Me ketat: passive poll, `session.status`, dan request JSON tidak pernah membangkitkan sesi via Remember Me, dan `EnforceAuthSessionSecurity::terminateSession()` ikut mencabut token `auth_remember_tokens` milik sesi tersebut; kunjungan HTML top-level normal tetap mendukung Remember Me selama token belum dicabut. `PORTAL_STORAGE_CLEANUP_ENABLED=true` dan `PORTAL_LOGOUT_ALL_DEVICES_ENABLED=true` tetap berlaku; cleanup menghapus `adasi:pending-export-jobs:v1`, draf penawaran `^quotation_draft_\d+(?:_[A-Za-z0-9]+)?$`, draf chat `^adasi_chat_draft_`, `^adasi:workspace:recently-closed:`, dan `^adasi:workspace:[^:]+:guest(?::|$)` dari `localStorage`/`sessionStorage` (sedangkan data Shortcuts per-user `usage`, `favorites`, `bookmarks`, `shortcuts-layout`, `shortcuts-meta`, dan `pinned` dipertahankan). Panduan deploy/rollback dan batas verifikasi: [LOGOUT-CROSS-TAB.md](docs/guides/LOGOUT-CROSS-TAB.md).

- **Tujuan setelah login (15 Desember 2026):** URL halaman terakhir (`url.intended`, `intended` transaksi SSO, dan `intended` pending 2FA) hanya dibuka bila akun yang login berhak membukanya. `CompleteLoginService::resolvePostLoginDestination()` adalah satu-satunya penentu untuk login biasa, 2FA, dan callback SSO: tujuan dibuang ke beranda akun tanpa pesan bila pemiliknya (`url.intended_user_id` / `sso.intended_user_id`) adalah user lain, atau bila route/URL konteksnya ditolak `PortalSessionAuthorizer` (role, scope supplier, atau menu access). Jangan me-redirect langsung ke `url.intended`; jalur baru yang menyimpannya wajib menyimpan pemiliknya bila diketahui. Kunjungan langsung lintas role ke URL konteks tetap 404 tanpa `Location`. Uji: `Auth/StaleSessionCrossRoleLoginTest`, `Auth/CrossRoleIntendedDestinationTest` (URL konteks, prefix, hashid panjang, dan SSO aktif bersamaan), `tests/js/session-sync.test.mjs`.
- Login OAuth + PKCE in-app bersifat opt-in (`SSO_LOGIN_ENABLED=false`, `SSO_CLIENT_ID`, `SSO_STATE_PREFIX`; `config/sso.php`). `/login` dan `login.store` tetap ada; flag aktif merender form existing di `/oauth/authorize`, lalu callback `/sso/callback` menukar code secara in-process melalui Passport. Ini OAuth, bukan implementasi OIDC/ID Token. Panduan: [docs/guides/SSO-OAUTH-LOGIN.md](docs/guides/SSO-OAUTH-LOGIN.md).
- Passport membuat lima tabel `oauth_*` di database portal yang sama; keberadaan migrasi bukan bukti diterapkan. Client public dibuat/dipakai ulang melalui `sso:install-client`; hanya ID client terkonfigurasi yang melewati consent. State/verifier acak disimpan per transaksi sesi, sekali pakai, TTL 600 detik, maksimum lima pending. Callback memverifikasi JWT/sub/aud lalu mencabut access dan refresh token dalam transaksi database sebelum menandai sesi SSO. Tidak ada token operasional baru atau guard API.
- Middleware SSO mengikuti `EnforceAuthSessionSecurity`; sesi existing memulai authorization langsung agar tidak loop melalui guest `/login`. MFA, forced password change dan isolasi role/supplier tetap berlaku. Route authorize/callback memakai session locks; cache deployment harus mendukung atomic locks. `passport:purge` berjalan 02:40 zona bisnis dengan `withoutOverlapping` ketika flag aktif.
- Jangan log code, state, verifier, token, JWT, URL/query OAuth penuh, atau exception OAuth mentah. Audit SSO memakai event tetap, client ID dan reason code saja. Kunci Passport tidak di-commit (`storage/*.key` diabaikan); deployment wajib menyensor query/body OAuth pada access log/APM. Callback aplikasi tidak meneruskan token ke JSON/browser; endpoint protokol `/oauth/token` adalah stateless dan berada di luar web group.
- **Email login (`users.email`) tetap setelah akun dibuat**, termasuk pada edit user oleh admin. Profile hanya mengubah Nama Tampilan. Request update boleh tidak menyertakan email atau menyertakan email tersimpan yang identik untuk kompatibilitas; email berbeda ditolak sebelum perubahan lain disimpan. Guard `User::updating` juga menolak perubahan email melalui save model. Jangan menambahkan bulk/query-builder update email yang melewati guard tersebut. SQL langsung dan operasi yang menonaktifkan model events berada di luar perlindungan ini. Pembuatan akun tetap menetapkan email; `suppliers.pic_email` adalah kontak terpisah yang tetap mengikuti workflow Vendor Master. Perubahan nama tidak mereset `email_verified_at` atau mengubah password/sesi/master perusahaan.
- Auth security di `app/Services/Auth/`, `AuthSecurityServiceProvider`, dan `config/auth_security.php`: 2FA/recovery codes, Turnstile, identity rate limiter, session revocation, password confirmation, known devices, dan audit. Pertahankan respons 429 HTML/AJAX melalui pola `RateLimitResponse` yang aktif.
- **Pertahanan login tanpa Turnstile (30 Desember 2026):** `LoginRateLimiter` menjawab 429 untuk `combination` (email+IP), `ip`, `subnet`, dan IP yang gagal pada 15 email berbeda dalam 5 menit (`AUTH_DISTINCT_EMAIL_BLOCK_THRESHOLD`, `0` = mati, audit `password_spraying_blocked`). Percobaan untuk satu email dihitung bergiliran di bawah kunci cache; yang tidak mendapat giliran dalam 3 detik dijawab 429, jangan pernah meneruskannya tanpa dihitung. Hanya limiter `email` lintas IP yang boleh dilewati, dan hanya oleh browser yang cookie HttpOnly `adasi_known_device`-nya terdaftar untuk akun tujuan yang eligible (`KnownDeviceService::isKnownForEligibleAccount()`), maksimal 5 percobaan per 15 menit; password dan 2FA tetap diperiksa, dan pelacakan registrasi supplier tidak mendapat pengecualian ini. `global` tidak pernah menjadi 429. Tarpit aktif default (maks. 2 detik per jawaban, tiap jawaban menahan satu proses PHP). Kolom jebakan `LoginRequest::HONEYPOT_FIELD` yang terisi dijawab `auth.failed` biasa dan diaudit `login_failed` dengan `reason: honeypot`. Jangan membedakan pesan atau status untuk email terdaftar, perangkat dikenal, atau jebakan.
- **Remember Me dan reconnect (30 Desember 2026):** `auth_security.remember` mengatur masa berlaku (30 hari, `AUTH_REMEMBER_LIFETIME_MINUTES`, dibatasi 60 menit–400 hari) dan `disallowed_roles` (`admin`, `finance`): token tidak pernah diterbitkan untuk role itu dan seluruh token lamanya dihapus saat dipakai. Recall wajib cocok dengan `device_hash` dari cookie perangkat; cookie hilang, berbeda, atau `device_hash` null ditolak dan diaudit `remember_token_rejected`. `POST session.reconnect` menolak (403) `Sec-Fetch-Site` selain `same-origin` dan permintaan tanpa `Origin` maupun `Referer` yang tidak membawa `Sec-Fetch-Site: same-origin`; tes yang memanggilnya wajib mengirim header itu. Uji: `Auth/{AuthHardeningDefaults,LoginAbuseDefense,KnownDeviceLockoutExemption,RememberMePolicy,SessionReconnectOriginGuard}Test`. Panduan: [AUTH-SECURITY-DEPLOYMENT.md](docs/guides/AUTH-SECURITY-DEPLOYMENT.md), [AUTH-RATE-LIMIT-NGINX-FAIL2BAN.md](docs/guides/AUTH-RATE-LIMIT-NGINX-FAIL2BAN.md).
- **Auth Splash pasca-login (`config/ui.php` → `auth_splash`, `ShareAuthSplashState`, `partials/auth-splash-bootstrap.blade.php`):** aktif default (`AUTH_SPLASH_ENABLED=true`, `min_visible_ms=600`, `max_visible_ms=8000`, `hard_timeout_ms=8000`, `fade_ms=500`, `cleanup_ms=600`, `media_fallback_ms=500`; `phpunit.xml` memaksanya `false` untuk feature suite umum). Form login & 2FA bertanda `data-login-splash-form` (`resources/js/app.js`) mengirim `fetch` JSON dengan header `X-Auth-Splash-Client: 1`: kredensial invalid mengembalikan `422` JSON tanpa menampilkan splash, sedangkan login sukses langsung meresolusi dashboard role via `CompleteLoginService::resolvePostLoginDestination()` (menghindari hop 302 `/dashboard`), mengikat marker sesi `ui.auth_splash` melalui `ShareAuthSplashState::bindNewMarker()` (membaca fallback `redirect_url` pada `JsonResponse` karena `FormRequest` mengkloning `$attributes`), lalu `AdasiAuthSplash.activateClientPostLoginSplash()` langsung menampilkan `logo-adasi.gif` (sudah di-preload via `<link rel="preload" as="image">`) sembari menyimpan timestamp `sessionStorage['adasi.auth_splash.client_start']`. Halaman tujuan mengurangi sisa `min_visible_ms` dengan waktu yang sudah berjalan (`bootClock`/`bootEpoch`), menahan `.ui-page-fade` lewat `html[data-auth-splash-wait="1"]`, menunggu kesiapan DOM/Alpine serta frame awal workspace (`bootWorkspaceShell()?.whenInitialFrameReady()`), lalu melepas splash sebelum fade-in `500 ms`. Request non-JS atau tanpa header `X-Auth-Splash-Client` mempertahankan redirect `/dashboard` klasik.
- Middleware web mencakup `ApplyUserLocale`, `ShareAuthSplashState`, `DecodeHashids`, `EnforceAuthSessionSecurity`, `EnsureSsoSession`, `EnforcePasswordChange`, `AddSecurityHeaders`, `EnforceSupplierDomain`, `EnforceMaintenance`, `LimitOperationalRequests`, dan `WrapWorkspaceShell`; middleware alias/exception handling di `bootstrap/app.php`. `NoStoreResponse` dipakai pada route yang mendeklarasikan `no-store`, bukan diasumsikan global.
- Event auto-discovery dimatikan (`withEvents(discover: false)`); listener baru harus diregistrasikan eksplisit. Providers berada di `bootstrap/providers.php`.
- Cache Blade (`storage/framework/views`) ditulis lewat `App\Support\View\CompiledViewFilesystem`, yang dipasang pada binding `blade.compiler` di `AppServiceProvider::register()`. Di Windows, `Filesystem::replace()` bawaan Laravel gagal dengan `rename(...): Access is denied (code: 5)` (500, plus `*.tmp` tertinggal) bila proses lain sedang membuka view hasil compile: request paralel, queue worker, test suite (memakai folder compiled yang sama dengan dev server), atau antivirus. Kelas ini mencoba ulang rename, menganggap selesai bila isi tujuan sudah identik, dan selalu membersihkan file sementara. Jangan menghapus binding itu; samakan argumennya dengan `ViewServiceProvider::registerBladeCompiler()` saat upgrade Laravel. Uji: `tests/Unit/Support/CompiledViewFilesystemTest.php`. Penyebabnya bukan session.
- `.env.example` adalah template konfigurasi, bukan bukti setup produksi. Session encryption/secure cookie, trusted proxy, Pusher, rekening Finance, queue, dan kredensial eksternal harus mengikuti lingkungan deployment. Jangan menyalin secret dari `.env` ke dokumen, browser, log, atau response.

### Database dan Migrasi

- Jangan menjalankan `migrate`, `migrate:fresh`, rollback, `db:wipe`, truncate, atau bulk write terhadap database aplikasi hanya untuk memverifikasi task dokumentasi/audit. Perubahan database memerlukan scope/instruksi eksplisit; gunakan `migrate:status` untuk inspeksi ledger ketika relevan.
- File migrasi, ledger `migrations`, dan physical schema adalah tiga bukti berbeda. SQL catch-up dan PHP migrations adalah jalur alternatif; jangan menerapkan keduanya tanpa pemeriksaan. Back up dan uji pada restored staging sebelum DDL produksi; jangan mengganti data produksi dengan dump lokal.
- Produksi memakai MariaDB 11.4 (lihat [CPANEL-PERFORMANCE-RUNTIME.md](docs/guides/CPANEL-PERFORMANCE-RUNTIME.md)), sedangkan lokal memakai MySQL 8.0. SQL mentah di migrasi harus valid di keduanya: hapus CHECK dengan `DROP CONSTRAINT`, bukan `DROP CHECK` (MariaDB hanya mendokumentasikan `DROP CONSTRAINT`; MySQL menerimanya sejak 8.0.19). Job CI `deep` menjalankan full suite di kedua engine.
- Kolom enum (`users.role`, mata uang, status Core 2, `ga_claims.claim_type`) diubah dengan `DB::statement` mentah dan harus punya `down()` yang bekerja. Beberapa `down()` sengaja melempar exception bila data akan hilang (mis. `2026_09_08_000001`, `2026_10_07_000002`); pertahankan guard itu, jangan menggantinya dengan drop diam-diam.
- Kolom non-nullable baru memerlukan default atau backfill, mengikuti migrasi backfill yang sudah ada di repo. Jangan membuat migrasi bila misi tidak memerlukan perubahan skema.
- Pertahankan composite FK, uniqueness invoice/revision/payment, primary transfer guard, dan rollback guards. Constraint ini adalah invarian bisnis (mis. `local_invoice_documents` berkunci `[revision_id, invoice_id]`; `2026_09_14_000001`); jangan menghapus satu pun agar sebuah insert lolos. Validasi aplikasi tidak menggantikan constraint/row lock. Pertimbangkan existing rows, nullable/default/backfill, lock ordering, transaksi, retry/idempotensi, dan cleanup berkas saat gagal.
- Untuk perhitungan keuangan exact, gunakan helper `Money`/BCMath yang aktif, bukan round-trip float baru. Query daftar tetap paginated/server-side, agregasi dilakukan di database bila sesuai; eager-load hanya relasi yang dipakai.

---

## Larangan

| # | Jangan |
|---|---|
| 1 | Taruh query SQL mentah di View |
| 2 | Return data supplier lain ke pengguna yang login sebagai supplier |
| 3 | Hardcode nilai kurs — selalu ambil dari tabel `exchange_rates` |
| 4 | Buat satu Controller raksasa untuk semua role — pisahkan per role |
| 5 | Lupa `->paginate()` kalau data bisa banyak |
| 6 | Simpan file upload ke `public/` atau expose path storage langsung — gunakan disk `private` dan akses melalui controller/policy |
| 7 | Taruh logika bisnis di View — taruh di Controller atau Service class |
| 8 | Buat kolom file ad hoc atau mengganti tabel dokumen domain yang sudah ada; ikuti pola polymorphic/dedicated yang berlaku |
| 9 | Percaya total dari browser, melewati row lock/constraint, atau membuat settlement kedua untuk satu invoice authoritative |
| 10 | Menyatukan core/scope supplier, melewati review akun, atau membocorkan metadata/dokumen lewat shared endpoints |

---

## Checklist Sebelum Buat Fitur Baru

- [ ] Route sudah diproteksi middleware role yang sesuai
- [ ] Query supplier memakai `supplier_id` ownership atau scope/policy visibility yang sesuai model
- [ ] Validasi menggunakan FormRequest atau `$request->validate([...])` sesuai pola aktif modul
- [ ] Feedback transient session/AJAX ditampilkan melalui AdasiToast; konfirmasi blocking tetap memakai AdasiAlert/SweetAlert
- [ ] Nama route sesuai format `role.resource.action`
- [ ] Tabel daftar memiliki filter dan endpoint AG Grid `*.grid-data` (`App\Support\Grid\*`, zero-HTML, `no-store`) atau pagination server-rendered sesuai volume/pola aktif
- [ ] Upload memakai private disk dan tabel dokumen/policy yang sesuai domain
- [ ] Transaksi, constraint, snapshot, audit, dan boundary core/role/scope dipertahankan
- [ ] Teks UI baru ada di `lang/en` dan `lang/id`; angka/tanggal diformat lewat `$regionalFormatter` atau `BusinessTime`
- [ ] Verifikasi sesuai risiko telah dijalankan; keterbatasan disebutkan

---

## Workflow Verifikasi

Jalankan pemeriksaan terkecil yang relevan, lalu perluas sesuai risiko. Jangan memakai hasil log lama sebagai baseline terbaru atau menganggap failure pre-existing tanpa bukti perbandingan.

```powershell
# Targeted tests dan suite; database test harus aman sebelum feature tests.
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
php artisan test --filter=<TestName>
php artisan test tests/Feature/LocalInvoice --compact
composer test           # testsuite Unit+Feature, serial
composer test:parallel  # seperti CI deep: testsuite Parallel (4 proses) lalu Serial

# Verifikasi perubahan kode/view/assets yang relevan.
php -l path/to/changed-file.php
php vendor/bin/pint --test path/to/changed-file.php
composer analyse        # Larastan level 5; hanya error baru yang gagal
php artisan view:cache
php artisan route:list --no-ansi
npm.cmd run build
# Beri FILE eksplisit; glob direktori gagal di Windows. Isi tests/js/ mencakup kalender,
# lokalisasi, preferensi, regional, dan SDK Advanced Export.
node --test tests/js/calendar.test.mjs
node --test tests/js/unsaved-changes.test.mjs

git diff --check

# Inspeksi database / integrity read-only jika task menyentuh domain terkait.
php artisan migrate:status
php artisan local-invoices:reconcile --json

# Operasional lokal/deployment, bukan quality check untuk dijalankan sembarang.
composer dev            # serve + queue:listen + pail + vite
npm run dev             # vite saja
php artisan queue:work database --queue=exports,default --tries=3 --timeout=600
php artisan queue:work database --queue=imports --tries=3 --timeout=300 --memory=384
php artisan schedule:run
php artisan optimize:clear
```

- PHPUnit memakai **MySQL `adasi_portal_test`**, bukan SQLite (`phpunit.xml`, `.env.testing.example`). `AppServiceProvider` memiliki guard testing untuk database aplikasi/nama non-test. Pastikan konfigurasi/cached config/DB_URL tidak mengarahkan test ke database aplikasi. Jangan menjalankan suite `RefreshDatabase` secara paralel pada database test yang sama.
- Test concurrency menggunakan subprocess pada `tests/Support/` (`local-gr-reservation-worker.php`, `local-invoice-concurrency-worker.php`, `advanced-export-concurrency-worker.php`) dan `tests/Feature/_user-preference-concurrency-worker.php`; pertahankan pengujian MySQL row locks yang nyata, jangan menggantinya dengan simulasi single-process.
- Hanya `UserFactory` yang ada di `database/factories/`. Tes membuat record lain secara eksplisit lewat `Model::create([...])`; ikuti itu dan jangan menambah factory kecuali misi memerlukannya.
- `phpunit-results.log` dan `test-results.log` di root adalah snapshot dari tree lama; bukan baseline. Full suite berjalan serial terhadap MySQL dan memakan beberapa menit. Bandingkan dengan checkout bersih sebelum menyebut sebuah kegagalan pre-existing.
- `php artisan local-invoices:reconcile` bersifat read-only dan aman dijalankan pada data dev; jalankan setelah menyentuh Local PO/GR, settlement, voucher, atau refund untuk memastikan invarian pembayaran utuh.
- `composer setup` menjalankan migrasi dan setup environment; jangan memakainya untuk quality check pada existing database.
- Build diperlukan untuk perubahan Blade classes/CSS/JS/Tailwind; `npm.cmd` menghindari shim PowerShell yang dapat diblokir execution policy. Kalender memakai file test eksplisit pada Windows.

| Area perubahan | Coverage utama (pilih sesuai scope) |
|---|---|
| Auth / registrasi | `tests/Feature/Auth/`, `tests/Feature/SupplierRegistration/` |
| Auth Splash & Loader | `tests/Feature/Auth/AuthSplashTest.php`, `FrontendAssetLoadingTest`, `tests/js/auth-splash.test.mjs`, `tests/js/adasi-loader.test.mjs` |
| Workspace Shell & transisi UI | `WorkspaceShellSecurityTest`, `WorkspaceShellRouteClassificationTest`, `tests/js/workspace-shell.test.mjs` |
| Perbandingan harga & performa query | `PriceComparisonPerformanceRegressionTest`, `ReferencePriceTest`, `ReferencePriceVersionResolutionTest`, `php artisan performance:profile-critical --runs=3` |
| Logout lintas tab / semua perangkat | `tests/Feature/Auth/LogoutAllDevicesTest.php`, `tests/js/session-sync.test.mjs` (transport/storage mock), `UserAccountNavigationTest`, `KnownDeviceSecurityTest` |
| Login OAuth / PKCE | `tests/Unit/Auth/SsoTransactionStoreTest.php`, `tests/Feature/Auth/SsoAuthorizationFlowTest.php` (RSA sementara, flag aktif; replay/expiry/MFA/gate/revocation/consent) |
| Supplier isolation / hashids | `SupplierDataIsolationTest`, `LocalInvoice/LocalInvoiceScopeIsolationTest`, `HashidUrlSecurityTest` |
| URL gaya Infor / transisi | `PortalPathTest`, `HashidCodecTest`, `PortalPathPrefixTest`, `LongHashidTransitionTest`, `PageRegistryTest`, `NotificationLegacyUrlTest`, `tests/js/async-export-prefix.test.mjs`; route/config cache diuji saat flag on/off |
| Materials / offer / awards | `tests/Unit/Materials/`, `MaterialCalculationTest`, `PurchaseRequisitionMaterialAutomationTest`, `ItemLevelAwardTest`, `PriceComparisonItemAwardTest`, `Purchasing/SplitAwardPoGenerationTest` |
| Shipment / QC / dokumen | `tests/Feature/Qc/`, `Architecture/GridDrillActionContractTest`, `tests/js/qc-inspection-form.test.mjs`, `ShipmentAndPartialDeliveryTest`, `ShipmentDocumentsAndQcIntegrationTest`, `PoCustomsDocumentationShipmentSyncTest`, `ShipmentUiAndExportTest` |
| Gate 2 procurement (ordered line, logistics, overdue, sinkronisasi dokumen PO) | `tests/Feature/Procurement/` (`OrderedLineContractTest`, `OrderedQuantity*Test`, `PoLogisticsGuardTest`, `PrLogisticsSubmissionTest`, `PurchaseOrderOverduePredicateTest`, `PoShipmentDocument*Test`, `ProcurementMigrationRollbackTest`) |
| Local PO/GR / invoice | `tests/Feature/LocalInvoice/`, `LocalInvoiceSubmissionV2Test`, `FinanceVerificationV2Test`, `CashierReceiptAndExpiryTest` |
| Pembayaran / forecast | `UnifiedPaymentEngineTest`, `FinanceDrpPaidTest`, `PaymentForecastAndReportingTest`, `tests/Feature/Finance/` |
| Vendor / GA | `VendorMasterV2Test`, `VendorMasterViewsTest`, `SupplierVendorProfileTest`, `GaClaimWorkflowTest`, `tests/Feature/Ga/` (termasuk `GaApprovalTest` untuk Persetujuan GA) |
| Supplier Audit | `tests/Feature/SupplierAudit/` (plus `tests/Feature/LocalInvoice/` bila menyentuh blok invoice) |
| Import Supplier Scorecard v2 & Legalitas | `tests/Unit/Scorecard/`, `tests/Feature/Scorecard/` (`ImportScorecardMigrationRollbackTest` di Serial), `tests/Feature/Procurement/PurchaseOrderShortCloseTest.php`, `tests/Feature/VendorMaster/SupplierScorecardComponentTest.php` |
| Maintenance Portal / route baru untuk role non-admin | `tests/Feature/Maintenance/` (`MaintenanceModuleRegistryTest` untuk klasifikasi route, `MaintenanceAccessTest` untuk supplier dan `StaffMaintenanceAccessTest` untuk role staf) |
| Timezone / kalender | `tests/Feature/Timezone/`, `BusinessTimeTest`, `Architecture/BusinessTimeGuardTest`, `CalendarComponentTest`, tests JS kalender |
| Export / asset loading | `AsyncExportQueueTest`, `DetailExportSecurityTest`, `MissionFourExportTest`, `FrontendAssetLoadingTest` |
| Advanced Export | `AdvancedExport*Test`, `AdvancedPurchaseOrderExportTest`, `ExportPresetTest`, `tests/Unit/OperationalWorkbookPresentationTest.php`, `tests/js/advanced-export-*.test.mjs` |
| Teks UI baru / terjemahan | `tests/Unit/TranslationParityTest.php`, `TranslationContentTest`, `UserFacingCopyInventoryTest`, `Localization*Test`, `tests/js/localization*.test.mjs` |
| AG Grid, saved views & kontrak tabel | `tests/Unit/Support/Grid/GridResponseContractTest.php`, `Security/GridQuerySecurityTest`, `Feature/Grid/TableSecurityAndQueryBudgetTest`, `Architecture/GridSingleSearchContractTest`, `Architecture/InforTableNameStripingContractTest`, `Architecture/TableCoreUiContractTest`, `PaginationViewTest`, `tests/js/adasi-ag-*.test.mjs`, `tests/js/adasi-matrix-grid.test.mjs`, `tests/js/table-invariants-static.test.mjs` |
| Format regional / preferensi user | `Regional*Test`, `tests/Unit/RegionalDisplayFormatterTest.php`, `UserLocalePreferencesTest`, `UserRegionalPreferencesTest`, `tests/js/regional-*.test.mjs` |

**Analisis statis (Larastan level 5, 29 Desember 2026):** `phpstan.neon` memeriksa `app` dan `routes`; error lama tercatat di `phpstan-baseline.neon`, jadi `composer analyse` dan CI hanya gagal untuk error baru. Perbaiki error baru, jangan menambahkannya ke baseline. Bila kode lama dihapus atau diperbaiki dan baseline tidak cocok lagi, jalankan `vendor/bin/phpstan analyse --memory-limit=2G --generate-baseline` lalu pastikan jumlahnya turun. Kolom enum yang diperluas lewat SQL mentah tidak terbaca Larastan; beri `@property string` di model. Method relasi wajib punya tipe kembalian (`BelongsTo`, `HasMany`, dst.).

CI GitHub Actions (`.github/workflows/tests.yml`) berlapis. Pada setiap PR dan push ke `master`, job `php` menjalankan subset regresi cepat (didahului Larastan; isolasi/otorisasi, auth, registrasi, import PO/GR, Finance, notifikasi, chat, aset, terjemahan, ledger copy) lalu "Core workflow suites" (review quotation, award, PO, shipment, QC, claim, akses dokumen; submit invoice, kasir, Section A/B, Ready to Pay termasuk race dua koneksi, DRP, voucher, settlement, GA) di MySQL 8.0; job `node` menjalankan test JS dan build; pint hanya untuk file PHP yang berubah di PR. Job `deep` (push `master`, malam 02:00 WIB, `workflow_dispatch`) menjalankan full suite (Parallel lalu Serial) di MySQL 8.0 dan MariaDB 11.4. Env CI dibuat dari `.env.testing.example` sebelum `composer install`, karena `package:discover` mem-boot aplikasi dan guard produksi menolak salt kosong. Tambahkan test baru ke lapisan yang sesuai bila menjaga boundary di atas. Hasil lokal bukan bukti CI hijau; lihat hasil run GitHub Actions.

Dependency npm (semuanya `devDependencies`, toolchain build): Tailwind CSS dan plugin Vite memakai versi eksak 4.3.3, forms 0.5.11 tetap `strategy: class`. Prefix ditulis di awal seluruh variant (`tw:lg:hover:bg-primary`). `app.css` mengimpor theme/utilities tanpa Preflight dan memuat konfigurasi token JS lewat `@config`. PostCSS compatibility di `vite.config.js` mempertahankan semantik v3 untuk border width tanpa reset, sibling spacing/divider, dan prioritas hidden sebelum responsive overrides. Jalankan `tests/js/tailwind-build.test.mjs` saat mengubah pipeline ini. Jalur dependency `braces` dan `postcss-selector-parser` serta override lama sudah hilang; security audit tetap wajib dan tidak dikecualikan. Test impor PO/GR tetap memakai ekspor Infor sintetis (`tests/Support/InforExportFixtures.php`); ekspor asli hanya lewat grup opsional `infor-real-samples` (`INFOR_SAMPLE_DIR`).

Untuk perubahan dokumentasi saja, inspeksi sumber, pemeriksaan path/tautan, review diff, dan `git diff --check` memadai; tidak perlu menjalankan feature suite/build tanpa perubahan runtime.

Sebelum menyatakan selesai, cek requirement, authorization/validation, snapshot/data integrity, race/duplicate/partial failure, compatibility, query/memory cost, dan hasil verifikasi yang benar-benar dieksekusi. Laporkan terpisah automated/static, browser/cross-role, staging/migration, PDF/print, dan produksi yang belum diverifikasi. Passing tests tidak otomatis berarti production-ready.

## UI Language Policy

The portal has two functional cores with different language conventions:

- Import Core: English-first / full English UI.
- Local Core: Indonesian-first UI.
- Local Core may retain English terminology only when it is an established business,
  domain, technical, product, or system term, or when an existing project convention
  explicitly requires it.

Do not treat mixed Indonesian/English text as a defect by itself.

Because every string now exists in both locales (see "Lokalisasi dan Preferensi Tampilan per User"), this policy is applied *inside* the lang files: it decides which canonical domain terms stay untranslated in a given locale (e.g. `DRP`, `NSFP`, `Purchase Order (PO)` are kept as-is in `lang/id`). Pinned glossary values are asserted in `TranslationContentTest`.

Supplier/Vendor glossary (applies to `lang/id`): `Supplier`, `supplier`, `Supplier Portal`, `Supplier Registration`, `Import Supplier`, `Local Supplier`, `Local Vendor`, and `Vendor Master` stay in English. Do not write `Pemasok` or `Rekanan` in Indonesian copy; `TranslationContentTest` fails if they reappear.

Before changing UI terminology:
1. Identify which core the view belongs to.
2. Search for the same terminology in equivalent views.
3. Determine whether the term is an established canonical term.
4. Change only unintended or inconsistent usage.
5. Do not translate domain terminology merely for stylistic consistency.

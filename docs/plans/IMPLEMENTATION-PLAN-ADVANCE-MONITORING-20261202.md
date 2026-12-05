# Rencana: Monitoring Advance Payment (Finance)

> Status: DIIMPLEMENTASIKAN (Gate 1 disetujui 2 Des 2026; belum di-commit). Bahasa: Indonesia; identifier kode tetap Inggris.
>
> Penyimpangan dari rencana: (1) hitungan tab memakai satu query `count()` per tab lewat scope yang sama dengan daftar, bukan satu query CASE, supaya aturan status hanya punya satu definisi SQL; (2) filter departemen tidak masuk preset export (hashid bukan data preset), tetap ikut saat export dari halaman; (3) `claim-extras.blade.php` sempat ditimpa sesi lain lalu perbaikan §7 diterapkan ulang di atas versi terbaru.
> Dasar: commit `8b1de3a5` (fitur Advance Payment) dan working tree saat ini. Tidak ada migrasi.
> Rencana induk fitur Advance Payment: [IMPLEMENTATION-PLAN-GA-CLAIM-ADVANCE-ENTERTAINMENT-20261202.md](IMPLEMENTATION-PLAN-GA-CLAIM-ADVANCE-ENTERTAINMENT-20261202.md) ("rencana 2 Des" di dokumen ini).

## 1. Konteks

Permintaan Finance (2 Des 2026): Advance Payment harus bisa dimonitor. Di Infor, Finance membuka detail advance satu per satu untuk tahu mana yang sudah dan belum diselesaikan pertanggungjawabannya.

Kondisi portal saat ini (diverifikasi di kode):

- Status advance hanya dihitung oleh `GaClaim::advanceState()` ([GaClaim.php:381](../../app/Models/GaClaim.php#L381)) dan hanya tampil di kartu detail klaim ([claim-extras.blade.php:61](../../resources/views/ga/claims/partials/claim-extras.blade.php#L61)).
- Daftar klaim (tab Klaim Karyawan di Payment Voucher, Riwayat Klaim Saya) hanya menampilkan status klaim. Advance yang sudah cair berlabel "Lunas" ([lang/id/status.php:103](../../lang/id/status.php#L103)), padahal pertanggungjawabannya belum masuk.
- Belum ada export daftar advance, widget dashboard, notifikasi saat dana cair ([PaymentExecutionService.php:145](../../app/Services/Payment/PaymentExecutionService.php#L145)), atau pengingat pertanggungjawaban (keputusan A10 rencana 2 Des).

Cakupan fitur: satu halaman Finance, perbaikan daftar dan detail yang ada, dua notifikasi, dan export Tier 1.

## 2. Keputusan (sesi tanya-jawab 2 Des 2026)

| # | Topik | Keputusan |
|---|---|---|
| M1 | Pengguna | Finance dan Admin memakai halaman monitoring (semua advance, semua departemen). Karyawan/QC melihat status advance miliknya di Riwayat Klaim Saya. Dept Head: tahap berikutnya. Purchasing dan GA tidak mendapat halaman ini. Peminta: Finance. |
| M2 | Definisi "sudah settle" | Settlement berstatus `COMPLETED`. Sama dengan aturan blokir advance baru (`scopeOpenAdvanceRequestsFor`, [GaClaim.php:436](../../app/Models/GaClaim.php#L436)). |
| M3 | Cakupan data | Hanya advance yang dibuat di portal sejak go-live. Advance lama diselesaikan di Infor. |
| M4 | Batas waktu | Ambang tampilan N hari kalender sejak cair, disimpan di config dan bisa diubah lewat `.env`. Chip "Lewat N hari" dan filter, hanya di tab Perlu pertanggungjawaban. Tanpa blokir. N = 14 sebagai nilai sementara. |
| M5 | Notifikasi | (1) Saat dana advance cair. (2) Pengingat satu kali saat melewati N hari. Tanpa eskalasi Dept Head, tombol pengingat manual, atau ringkasan harian. |
| M6 | Kolom dan total | Lihat §6.3. Kolom No. Voucher ditambahkan tepat setelah No. advance. Total = jumlah advance dan total uang muka sesuai tab dan filter aktif. |
| M7 | Export | Tier 1 (pilih/urut kolom, preset, XLSX/CSV), mengikuti tab dan filter aktif, hanya Finance/Admin. |
| M8 | Menu | Item "Monitoring Advance" di Finance → DRP & Pembayaran, tepat di bawah Payment Voucher. Admin tidak mendapat item menu, akses tetap lewat URL. |

## 3. Perubahan terhadap keputusan lama

- **A10 (rencana 2 Des)** menyatakan tanpa batas waktu, scheduler, atau pengingat. Bagian itu diubah: ada ambang tampilan (M4) dan dua notifikasi (M5). Tetap tanpa blokir dan tanpa jurnal.
- **Rencana 2 Des §8** ("status pertanggungjawaban ikut tampil di daftar") belum dikerjakan. Dikerjakan di sini (§7).

## 4. Butir terbuka (tidak memblokir implementasi)

- Nilai N final dari Finance (default 14).
- Tahap Dept Head: tampilan per departemen dan eskalasi.
- Impor saldo awal advance Infor, bila backlog ternyata besar.
- Event GA yang sudah ada tidak punya entri di `config/notification_preferences.php`, sehingga tidak bisa dimatikan user (K14 rencana 2 Des belum terimplementasi). Rencana ini hanya menambah entri untuk dua event baru; event lama di luar cakupan kecuali disetujui.

## 5. Status advance dan tanggal cair (tanpa migrasi)

### 5.1 Status advance: satu sumber

`GaClaim::advanceState()` diperhalus. State `processing` dipecah menjadi dua karena pihak yang harus bertindak berbeda.

| State | Kondisi | Tab monitoring |
|---|---|---|
| `awaiting_dept_head` | status `PENDING_DEPT_HEAD` | Belum cair |
| `awaiting_disbursement` | status selain `PAID`, `CANCELLED`, `PENDING_DEPT_HEAD` | Belum cair |
| `open` | `PAID`, settlement belum ada atau `NEED_REVISION` | Perlu pertanggungjawaban |
| `awaiting_finance` | `PAID`, settlement `SUBMITTED` | Menunggu verifikasi Finance |
| `awaiting_shortfall_payment` | `PAID`, settlement `AWAITING_PAYMENT` | Menunggu bayar kekurangan |
| `settled` | `PAID`, settlement `COMPLETED` | Selesai |
| `cancelled` | status `CANCELLED` | Hanya di tab Semua |

- Scope SQL `GaClaim::scopeWhereAdvanceState()` adalah padanan persis method PHP, mengikuti pola pasangan `PurchaseOrder::whereOverdue()` dan accessor-nya. Tes paritas data-driven untuk setiap state.
- `GaClaim::scopeAdvanceRequests()`: `claim_type = 'Advance Payment'` dan `advance_claim_id IS NULL`. Klaim kekurangan dana tidak menjadi baris sendiri, supaya tidak terhitung dua kali.
- Key `ga.advance.state.processing` diganti dua key baru (en/id). `claim-extras` menyesuaikan tone dan label. Tidak ada tes yang bergantung pada nilai `processing` (sudah dicek).
- Label tab memakai istilah yang sudah ada di UI ("pertanggungjawaban"); istilah "LPJ" tidak dipakai di copy.

### 5.2 Tanggal cair, lama, dan lewat batas

- **Tanggal cair** = `payment_groups.transfer_date` dari grup berstatus `PAID` yang memuat item klaim (`payment_items.payable_type = GaClaim`). Tanggal ini wajib diisi saat DRP ditandai lunas ([PaymentExecutionService.php:57](../../app/Services/Payment/PaymentExecutionService.php#L57)), jadi setiap advance yang cair punya nilai. Fallback ke tanggal bisnis dari `paid_at` hanya untuk data tanpa `transfer_date`.
- Diambil lewat subquery terkorelasi `scopeWithDisbursedOn()` (kolom turunan `disbursed_on`), sehingga bisa dipakai untuk urut dan filter tanpa N+1.
- **Lama** = selisih hari kalender antara `BusinessTime::today()` dan tanggal cair. `transfer_date` bertipe date, jadi dibandingkan sebagai tanggal tanpa konversi zona.
- **Lewat batas**: state `open` dan lama > N. N dibaca dari `config('ga_claims.advance_settlement_alert_days')` (`GA_ADVANCE_SETTLEMENT_ALERT_DAYS`, default 14, minimal 1).
- Satu helper dipakai monitoring, daftar, detail, dan form pertanggungjawaban. Ini sekaligus memperbaiki drift: detail dan form sekarang memakai `paid_at` dan `now()` langsung di Blade ([claim-extras.blade.php:66](../../resources/views/ga/claims/partials/claim-extras.blade.php#L66), [settlements/form.blade.php:79](../../resources/views/ga/settlements/form.blade.php#L79)).

## 6. Halaman Monitoring Advance

### 6.1 Rute dan registry

| Item | Nilai |
|---|---|
| Halaman | GET `/finance/ga-claims/advances` → `finance.ga-claims.advances.index` |
| Export | GET (konfirmasi) dan POST (dispatch) `/finance/ga-claims/advances/export` → `finance.ga-claims.advances.export` |
| Grup | `role:finance,admin` ([web.php:220](../../routes/web.php#L220)); dideklarasikan sebelum `/ga-claims/{claim}` agar segmen statis tidak dibaca sebagai hashid |
| Controller | `App\Http\Controllers\Finance\AdvanceMonitoringController` (`index`, `export`) |
| Maintenance | Otomatis modul `staff.ga_claims` lewat pola `finance.ga-claims.*` ([MaintenanceModuleRegistry.php:217](../../app/Support/Maintenance/MaintenanceModuleRegistry.php#L217)) |
| Registry | UUID v4 baru di `config/page_registry.php`; kode sesi dan `query_allowlist` di `config/portal_sessions.php`; judul tab di `WorkspaceShell` ([WorkspaceShell.php:561](../../app/Support/WorkspaceShell.php#L561)); item sidebar baru, dan pola aktif item Payment Voucher ([sidebar.blade.php:453](../../resources/views/partials/sidebar.blade.php#L453)) mengecualikan `finance.ga-claims.advances.*` |

### 6.2 Query dan filter

- Kelas filter bersama `AdvanceMonitoringFilters` (pola `PaymentVoucherExportFilters`: `rules`, `validated`, `apply`, `schema`), dipakai index dan export sehingga isi file selalu sama dengan tabel.
- Parameter: `queue` (tab), `q` (no. advance, no. voucher, nama karyawan), `department` (hashid; digit mentah 404, pola `resolveDepartmentFilterParam`), `category`, `disbursed_from`/`disbursed_to`, `overdue=1`.
- Preset export menyimpan filter tanpa ID integer.
- Hitungan tab: satu query agregat (CASE) di atas filter selain tab.
- Total: COUNT dan SUM(`amount`) dari filter aktif, string decimal, diformat lewat `$regionalFormatter->money()`.
- Eager load: `employee`, `department:id,name`, `paymentVoucher`, `advanceSettlement`. Paginate 20, server-rendered.
- Urutan default:
  - Perlu pertanggungjawaban: tanggal cair terlama.
  - Menunggu verifikasi Finance: `submitted_at` settlement terlama.
  - Menunggu bayar kekurangan: `COALESCE(verified_at, submitted_at)` terlama.
  - Belum cair: `submitted_at` klaim terlama.
  - Selesai: `completed_at` terbaru.
  - Semua: id terbaru.

### 6.3 Tampilan

**Design Read:** halaman operasional ERP yang padat untuk Finance, dengan bahasa visual ADASI (DESIGN.md, komponen `x-ui.*`). Dial: ENERGY 1, RHYTHM 1, MOTION 1.
- ENERGY 1: antrean operasional di atas, tanpa dinding KPI (DESIGN.md:20, :207).
- RHYTHM 1: satu pola daftar yang sama dengan tab Klaim dan antrean Supplier Audit.
- MOTION 1: hanya fade bawaan `AdasiServerTabs`.

Struktur:
1. `x-ui.page-header` "Monitoring Advance" dengan deskripsi singkat dan aksi Export (`x-export.advanced-modal`).
2. Tab server (`AdasiServerTabs`; tautan dengan `aria-current`, hitungan dengan teks sr-only; pola `dept-head/approvals/_tabs`): Perlu pertanggungjawaban (default) | Menunggu verifikasi Finance | Menunggu bayar kekurangan | Belum cair | Selesai | Semua.
3. `x-ui.data-table` dengan `x-ui.filter-bar` embedded. Tiga kontrol utama: cari, departemen, kategori. Filter Lanjutan: rentang tanggal cair (`x-ui.date-range-picker`) dan "Hanya yang lewat batas". Chip filter aktif di bawahnya.
4. Deskripsi tabel: "[n] advance, total uang muka Rp [x]".
5. Kolom:

| Kolom | Isi |
|---|---|
| No. advance | Nomor klaim, tautan ke `finance.ga-claims.show` |
| No. Voucher | `paymentVoucher.voucher_number`, tautan ke detail voucher; label key `payment_voucher.labels.voucher_number` (bukan "reference", agar tidak tertukar dengan `reference_number`) |
| Karyawan | Nama, dan di bawahnya departemen snapshot (`ga_claims.department_id`) |
| Kategori | Personal / Entertainment |
| Nominal | `ga_claims.amount` |
| Tgl cair | Tanggal cair (§5.2) |
| Lama | Hari sejak cair; chip "Lewat N hari" (ikon dan teks) hanya pada state `open` |
| Status | Chip status advance (tone baru di `StatusHelper`), dengan teks kecil: "Revisi diminta", "Diajukan {tgl}", atau "Selesai {tgl}" |
| Realisasi | `realization_amount`; "-" sebelum pertanggungjawaban diajukan |
| Selisih | `difference_amount` dan arahnya: "Dikembalikan karyawan", "Dibayar ke karyawan", atau "Pas" |
| Aksi | `x-ui.row-action` ke detail, dengan konteks nomor advance |

6. Kartu mobile (slot `cards`): nomor advance dan status; karyawan dan departemen; nominal dan lama; nomor voucher.

State:

| State | Pemicu | Tampilan | Langkah lanjut |
|---|---|---|---|
| Memuat | Ganti tab atau filter | Perilaku busy `AdasiServerTabs` yang ada | - |
| Kosong | Tab tanpa baris | `x-ui.empty-state` dengan pesan per tab, misalnya "Tidak ada advance yang menunggu pertanggungjawaban." | Tautan ke tab Semua |
| Error | Fragmen gagal dimuat | Penanganan error `AdasiServerTabs` yang ada; fallback navigasi penuh | Muat ulang |
| Parsial | Advance tanpa tanggal cair | "-" di Tgl cair dan Lama, tanpa chip | Buka detail |
| Sukses | Export diantrikan | Umpan balik SDK export yang ada | Riwayat export |
| Izin | Role selain Finance/Admin | 403 dari middleware `role:finance,admin` | - |

Aksesibilitas (WCAG 2.2 AA):
- `<th scope="col">` dan caption sr-only.
- Angka rata kanan dengan `ui-tabular-nums`.
- Chip status dan "Lewat N hari" membawa ikon dan teks, bukan warna saja.
- Setiap kontrol filter punya label (sr-only bila perlu).
- Target sentuh minimal 24×24 px; seluruh halaman bisa dipakai dengan keyboard dan fokus terlihat (komponen yang ada).

Copy: tanpa em dash, tanpa emoji. String baru berpasangan di `lang/en` dan `lang/id`. Teks per halaman tidak masuk kamus JS global (batas 16 KiB).

## 7. Perubahan pada halaman yang ada

- **Tab Klaim Karyawan** (`payment-vouchers/_content.blade.php`) dan **Riwayat Klaim Saya** (`employee/claims/index.blade.php`, dipakai juga oleh QC): baris advance mendapat teks kecil di bawah chip status klaim, berisi label state dan "[n] hari sejak cair" saat `open` (ditambah "Lewat N hari" bila lewat batas). Status klaim dan filter status yang ada tidak berubah. Eager load `advanceSettlement` dan `disbursed_on` ditambahkan pada query daftar.
- **Detail** (`claim-extras`): tanggal cair dan lama dari helper §5.2; tone dan label state baru.
- **Form pertanggungjawaban** (`ga/settlements/form.blade.php`): tanggal cair dari helper §5.2.
- **Sidebar Finance**: item baru, dan pengecualian pola aktif Payment Voucher (§6.1).

## 8. Notifikasi

| Event | Pemicu | Penerima | Idempotensi |
|---|---|---|---|
| `ga_claim.advance_disbursed` | Advance request berubah ke `PAID` di `PaymentExecutionService::markGroupPaid`, satu-satunya jalur GA ke PAID (`markEntireBatchPaid` memanggilnya, [baris 236](../../app/Services/Payment/PaymentExecutionService.php#L236)). Dikirim lewat `DB::afterCommit`. | `GaClaimService::notifyClaimantEvent()`: akun karyawan yang aktif dan pengaju | Event key `ga-claim:advance-disbursed:{claim}` + id penerima |
| `ga_claim.advance_settlement_reminder` | Aturan baru `ga_advance_settlement_overdue` di `SlaWatchdogService` (jadwal per jam yang sudah ada): state `open` dan lama > N | Sama | Unik di `sla_escalation_logs` (`rule_key, subject_type, subject_id, stage`) dan event key `ga-claim:advance-reminder:{claim}` + id penerima |

- Prefix `ga_claim.` masuk domain GLOBAL ([NotificationDomain.php:41](../../app/Support/NotificationDomain.php#L41)); URL dibuat lewat kategori `ga_claim` ([NotificationUrlResolver.php:446](../../app/Services/NotificationUrlResolver.php#L446)).
- Entri baru di `config/notification_preferences.php` (roles: employee, qc, finance, purchasing, ga, admin) dengan label dan deskripsi en/id, sehingga bisa dimatikan per user lewat `ApplyNotificationPreferences`.
- Hanya in-app ([SystemNotification.php:73](../../app/Notifications/SystemNotification.php#L73)). Untuk karyawan tanpa akun, notifikasi diterima pengaju (Finance/Purchasing).
- Pengingat dikirim satu kali per advance dan tidak diulang setelah pertanggungjawaban dikembalikan untuk revisi.
- Saklar: `config/sla_monitors.php` → `rules.ga_advance_settlement_overdue.enabled`. Ambangnya memakai N yang sama (§5.2), bukan jam terpisah.

## 9. Export Tier 1

Mengikuti [ADVANCED-EXPORT-DEVELOPMENT.md](../guides/ADVANCED-EXPORT-DEVELOPMENT.md).

- Definisi `AdvanceMonitoringDefinition` (key `finance.ga-advances`, audience `finance`; `authorize()` hanya Finance/Admin aktif), didaftarkan di `ExportDefinitions`. Kelas export `AdvanceMonitoringExport` memakai `AcceptsExportOptions` dan `UsesColumnCatalog`; callback hanya di cache static.
- Didaftarkan di allowlist `ExportDispatcher` dan `LIST_EXPORT_CLASSES` (100.000 baris, 5 job aktif per user).
- Kolom default: No. advance, No. Voucher, Karyawan, Departemen, Kategori, Nominal, Tgl cair, Lama (hari), Lewat batas (Ya/Tidak), Status, Realisasi, Selisih, Arah selisih.
- Kolom opsional: tujuan penggunaan, tanggal pengajuan, tanggal disetujui Dept Head, tanggal pertanggungjawaban diajukan, tanggal selesai, nomor klaim kekurangan dana, tanggal transfer pengembalian.
- Tanpa data rekening bank.
- Timestamp lewat `BusinessTime` dengan suffix zona; kolom date tetap date; nominal bertipe Money; teks melewati `SpreadsheetCellSanitizer`.
- Filter memakai `AdvanceMonitoringFilters`, termasuk tab aktif. UI: `x-export.advanced-modal`; GET menampilkan konfirmasi, POST melakukan dispatch lewat `AdvancedExportRequest`.

## 10. Langkah eksekusi (TDD: tes gagal dulu, lalu implementasi)

**Langkah 0. Baseline (tanpa mengubah kode)**
- Pastikan tidak ada proses `artisan test`/phpunit lain yang memakai `adasi_portal_test`.
- Jalankan `TestingEnvironmentDatabaseSafetyTest`, lalu `tests/Feature/Ga`, `tests/Feature/PaymentVoucher`, `FinanceDrpPaidTest`, `UnifiedPaymentEngineTest`, tes SLA watchdog, registry (`MaintenanceModuleRegistryTest`, `PortalSessionRegistryCompletenessTest`, `WorkspaceShellRouteClassificationTest`, `PageRegistryTest`, `RouteContractTest`, `HashidUrlSecurityTest`), i18n (`TranslationParityTest`, `TranslationContentTest`, `LocalizationPerformanceTest`), dan Advanced Export (`AdvancedExport*Test`, `ExportPresetTest`).
- Selesai bila: daftar kegagalan yang sudah ada tercatat sebagai pembanding.

**Langkah 1. Status dan tanggal cair**
- Tes: paritas `advanceState()` dengan `scopeWhereAdvanceState()` untuk 7 state; `disbursed_on` diambil dari grup PAID (bukan grup CANCELLED, bukan item yang dikeluarkan dari batch); fallback; lama dalam hari kalender WIB; ambang dari config.
- Implementasi: scope dan helper di `GaClaim`, config `ga_claims.advance_settlement_alert_days`, key lang baru.

**Langkah 2. Halaman monitoring**
- Tes:
  - Akses: Finance dan Admin 200; Purchasing, GA, karyawan, QC, dan supplier 403.
  - Hitungan tab dan pemetaan state.
  - Filter: departemen hashid (digit mentah 404), kategori, cari, tanggal cair, lewat batas.
  - Total, urutan per tab, chip, kolom voucher.
  - Respons fragmen server tabs dan paginasi.
  - Jumlah query tetap saat jumlah baris bertambah (tanpa N+1).
- Implementasi: rute, controller, `AdvanceMonitoringFilters`, view, sidebar, semua registry §6.1, lang en/id.

**Langkah 3. Daftar dan detail yang ada**
- Tes: teks state advance di tab Klaim dan Riwayat Klaim Saya (hanya baris advance request); detail dan form memakai tanggal transfer DRP.
- Implementasi: §7.

**Langkah 4. Notifikasi**
- Tes:
  - Notifikasi cair hanya untuk advance request (bukan klaim kekurangan dana atau tipe lain), satu kali per penerima, tidak terkirim bila transaksi rollback, dan menghormati preferensi user.
  - Pengingat: terkirim satu kali setelah lewat N; tidak terkirim untuk state selain `open`; idempoten pada run berikutnya; bisa dimatikan lewat saklar.
- Implementasi: hook `markGroupPaid`, evaluator baru di `SlaWatchdogService`, entri `notification_preferences`, lang en/id.

**Langkah 5. Export Tier 1**
- Tes sesuai gerbang §5 panduan export: heading en/id, default/subset/required, paritas filter dengan tabel, otorisasi dan audience palsu, preset anti-IDOR, sanitizer formula XLSX/CSV, batas baris dan slot job.
- Implementasi: §9.

**Langkah 6. Dokumentasi dan verifikasi akhir**
- AGENTS.md (bagian GA: monitoring, dua notifikasi, aturan SLA, perubahan A10, tautan ke rencana ini), baris quick reference di CLAUDE.md bila perlu.
- `graphify update .`
- Verifikasi akhir (§11).

## 11. Verifikasi

- **Per langkah:** `php artisan test --filter=<Test>`, `php -l`, `vendor/bin/pint --test <file>`, `git diff --check`. Untuk perubahan Blade/CSS/JS: `npm.cmd run build`, `php artisan view:cache`, `php artisan route:list --no-ansi`.
- **UI:** `modern-web-guidance` dijalankan sebelum menulis markup tabel, tab, dan filter.
- **Akhir:** `composer test:parallel` (Parallel lalu Serial) di `adasi_portal_test`. Tidak pernah `migrate` pada DB aplikasi.
- **Browser** (DB seed terpisah dan `artisan serve`), hanya keyboard, tema terang dan gelap, lebar mobile dan desktop. Bukti per elemen:
  - Setiap tab dan hitungannya.
  - Setiap filter dan chip, termasuk reset.
  - Tautan nomor advance dan nomor voucher.
  - Export: dialog, pilihan kolom, dan unduhan.
  - Empty state per tab.
  - Notifikasi cair setelah DRP ditandai lunas.
  - Pengingat setelah `sla:watchdog` dijalankan dengan tanggal cair yang dimundurkan.
- **Belum terverifikasi sampai benar-benar dijalankan:** MariaDB 11.4 (CI `deep`), staging, Excel desktop, screen reader nyata.

## 12. Risiko dan mitigasi

| Risiko | Mitigasi |
|---|---|
| Aturan state PHP dan SQL berbeda | Tes paritas data-driven untuk setiap state; satu tempat definisi di `GaClaim` |
| Tanggal cair salah karena klaim keluar-masuk batch | Ambil hanya dari grup PAID; tes untuk grup CANCELLED dan item yang dikeluarkan |
| Pengingat terkirim berulang | Kunci unik `sla_escalation_logs` dan event key deterministik |
| Karyawan tanpa akun tidak menerima notifikasi | Notifikasi jatuh ke pengaju (Finance/Purchasing); Finance tetap punya tab Perlu pertanggungjawaban |
| N = 14 bukan kebijakan resmi | Nilai di config/.env; butir terbuka §4 |
| Diff bercampur dengan perubahan working tree lain yang belum di-commit | Baseline Langkah 0 dan daftar file per langkah |
| Selama transisi advance lama masih di Infor, dan blokir advance baru tidak melihatnya | Dicatat di M3; Finance mengecek manual selama transisi |

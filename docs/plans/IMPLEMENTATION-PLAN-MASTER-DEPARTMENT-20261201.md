# Implementation Plan: Master Department

Tanggal: 1 Desember 2026. Status: **siap dieksekusi**. Ditujukan untuk agent coding yang tidak mengikuti diskusi requirement.

## 0. Sebelum mulai

1. Baca penuh `AGENTS.md`, `claudes-cognitive-framework-for-laravel-development.md`, `DESIGN.md` (untuk bagian UI), dan `context.md` (bagian GA/payment). `CLAUDE.md` memuat aturan graphify: jalankan `graphify query "<pertanyaan>"` sebelum grep pertama.
2. Working tree sedang berisi perubahan besar yang belum di-commit di area Employee/GA/Payment Voucher. Ini termasuk migrasi untracked `2026_11_30_000001`, `2026_12_01_000001`, `2026_12_02_000001`–`000003`, `EmployeeBankAccount`, dan `resources/views/employee/`. **Jangan revert, reset, atau merapikan perubahan itu.** Migrasi baru harus bertimestamp setelah `2026_12_02_000003`.
3. Tes memakai MySQL `adasi_portal_test` (nama DB dijaga keras). Jangan menjalankan dua suite bersamaan. Jangan `migrate`/`migrate:fresh`/`db:wipe` pada DB aplikasi `adasi_portal` tanpa izin eksplisit user.
4. Bila menemukan fakta kode yang bertentangan dengan dokumen ini, kode yang menang. Laporkan perbedaannya; jangan memaksakan dokumen.

## 1. Konteks

Requirement user:
1. Hak akses penuh hanya untuk Purchasing, Finance, dan Admin.
2. Menjadi tempat data nama departemen.
3. Tiap employee terhubung langsung ke departemennya.
4. Tiap departemen bisa memiliki 1 Department Head.

Kondisi saat ini (sudah diverifikasi):
- `employees.department` adalah teks bebas `varchar(100)` wajib (`database/migrations/2026_09_11_000005_create_employee_and_ga_claim_tables.php:15`, index `(is_active, department)`).
- Employee Master dikelola GA/Admin lewat `ga.employees.*` (`routes/web.php` grup `role:ga,admin`) dan Finance lewat `finance.employees.*`, keduanya oleh `app/Http/Controllers/Ga/EmployeeController.php` (validasi `department` string di `store`/`update`). Purchasing tidak punya akses ke Employee Master.
- Import CLI `app/Console/Commands/ImportEmployeesFromExcel.php` → `app/Services/Employee/EmployeeExcelImportService.php` membaca kolom D, default `GENERAL` bila kosong, dan menimpa departemen employee yang sudah ada.
- DB lokal: 100 employee, 5 nilai: PRODUCTION (51), SALES (23), LOGISTIC & WAREHOUSE (12), FINANCE, ACC & HRGA (8), INV, PROC & IT (6).
- Sekitar 20 tempat membaca `$employee->department` sebagai string: view klaim GA (`employee/claims/*`, `finance/ga-claims/*`, `finance/drp/ga.blade.php`), `ga/dashboard`, `ga/employees/*`, `payment-vouchers/index`, `pdf/ga-claim-receipt`, `receipts/verify-ga`, `ga/claims/receipt`, serta pencarian di `HandlesManualPaymentVouchers` dan `FinanceDrpController`.
- `payment_vouchers.payee_department_snapshot` (string) sudah menyimpan snapshot departemen penerima.
- `PaymentVoucher::DEPARTMENTS` (FINANCE/PURCHASING/GA/ADMIN, `source_department`) adalah departemen **penerbit** voucher berbasis role. Ini konsep lain dan **tidak boleh diubah atau digabung**.
- Employee bisa punya akun login (`employees.user_id`, unique; role yang bisa ditautkan: `employee`, `purchasing`, `qc`, `ga`, `finance`, `admin`; lihat `EmployeeAccountService::LINKABLE_ROLES`).
- 51 fixture test di 24 file membuat Employee dengan `'department' => '<string>'`.

## 2. Keputusan

### 2.1 Dikonfirmasi user

| Topik | Keputusan |
|---|---|
| Akses penuh | Admin, Purchasing, Finance. Role lain 403 |
| GA | Wajib memilih departemen aktif saat **membuat** employee; **tidak bisa mengubah** departemen setelahnya |
| Pemindahan employee | Purchasing/Finance/Admin lewat halaman detail departemen (kelola anggota); Finance/Admin juga lewat form employee |
| Head | Opsional, maks. 1 per departemen, boleh rangkap beberapa departemen, **tidak harus anggota** departemen yang dipimpin |
| Syarat head | Employee aktif dengan akun login terhubung yang aktif (`users.is_active` dan `account_status = ACTIVE`), karena head akan menjadi approver di fase berikutnya |
| Data lama | Migrasi membuat departemen otomatis dari nilai unik (trim, spasi dirapikan, tanpa beda kapital), lalu menautkan employee |
| Histori | Klaim GA dan voucher menyimpan snapshot departemen saat transaksi; pindah departemen tidak mengubah histori |
| Siklus hidup | Nonaktif ditolak selama ada anggota aktif; departemen nonaktif tidak bisa dipilih; hapus permanen hanya bila tidak pernah direferensikan; semua perubahan diaudit |
| Field | Nama (unik, case-insensitive), Head, Status aktif. Tanpa kode, deskripsi, atau cost center |
| Cakupan fase | Master, relasi employee, head, dan **filter departemen** di daftar Employee, Klaim GA (Finance), dan Payment Voucher |

### 2.2 Default dari agent perencana (belum dikonfirmasi eksplisit; terapkan kecuali user mengoreksi)

1. **`employees.department` (string) dipertahankan sebagai mirror** nama departemen. Ditulis oleh hook model saat `department_id` berubah, dan oleh bulk update saat departemen di-rename (dalam transaksi yang sama). `payee_department_snapshot` voucher tidak ikut berubah.
2. **`employees.department_id` nullable di DB, wajib di semua jalur tulis aplikasi** (form, pindah anggota, import). Alasan: fixture lama dan keamanan rollback. NOT NULL bisa menyusul di fase lain.
3. **Penonaktifan akun user oleh Admin (Admin → Users) tidak diblokir** walau user tersebut head, karena itu kontrol keamanan. Yang diblokir: menonaktifkan *employee* head dan melepas tautan akunnya (mode `unlink`/`none`) di Employee Master. Head yang akun atau employee-nya tidak aktif ditandai "Head tidak valid". Approval di fase berikutnya wajib memvalidasi ulang head.
4. **Import CLI:** departemen dicocokkan ke departemen **aktif** (case-insensitive, sudah dinormalisasi). Nama tidak dikenal atau kosong menggagalkan seluruh file sebelum ada penulisan, dan default `GENERAL` dihapus. Untuk employee yang sudah ada dengan departemen berbeda: actor Admin atau tanpa actor (sistem) memindahkan; actor GA tidak memindahkan dan dihitung sebagai `department_skipped`.
5. Label id: "Departemen" dan "Department Head" (istilah bisnis dipertahankan, sesuai UI Language Policy di AGENTS.md).

### 2.3 Di luar cakupan

Approval klaim oleh head, nama head di dokumen cetak, laporan per departemen, hierarki/sub-departemen, field kode/deskripsi/cost center, penggabungan (merge) departemen otomatis, perubahan `PaymentVoucher::DEPARTMENTS`, dan NOT NULL pada `employees.department_id`.

## 3. Desain data

**Migrasi 1: `2026_12_03_000001_create_departments_and_link_employees`**
- Tabel `departments`: `id`; `name varchar(100)` unique (`departments_name_unique`; collation default case-insensitive); `head_employee_id` nullable FK → `employees` `restrictOnDelete`; `is_active` bool default true; `created_by`/`updated_by` nullable FK → `users` `nullOnDelete`; timestamps; index `(is_active, name)`.
- `employees.department_id` nullable FK → `departments` `restrictOnDelete`, index `(department_id, is_active)`.
- Backfill: kelompokkan `employees.department` setelah normalisasi (trim, spasi ganda jadi satu, case-insensitive). Nama tampilan diambil dari varian terbanyak. Insert departemen, set `department_id`, dan seragamkan mirror ke nama kanonik.
- `down()` melempar exception bila ada `master_data_audit_logs.entity_type = 'department'` atau ada departemen yang `head_employee_id`-nya terisi. Selain itu drop bersih (FK, kolom, tabel).

**Migrasi 2: `2026_12_03_000002_add_department_snapshots`**
- `ga_claims.department_id` nullable FK → `departments` restrict, index `(department_id, status)`. Backfill dari departemen employee saat ini.
- `payment_vouchers.payee_department_id` nullable FK → `departments` restrict, index `(payee_department_id, status)`. Backfill: cocokkan `payee_department_snapshot` ke `departments.name` (case-insensitive, sudah dinormalisasi); bila `payee_type = employee` dan tidak cocok, pakai departemen employee.
- `down()` melempar exception bila ada klaim yang `department_id`-nya berbeda dari departemen employee saat ini (histori sudah divergen).

SQL mentah harus valid di MySQL 8.0 dan MariaDB 11.4 (gunakan `DROP CONSTRAINT`, bukan `DROP CHECK`).

## 4. Implementasi

### 4.1 Model
- `app/Models/Department.php` baru, memakai `App\Traits\HasHashids`: relasi `head()` (BelongsTo Employee), `employees()`, `activeEmployees()`; `scopeActive()`; `hasValidHead()` (employee aktif, user terhubung aktif dengan status `ACTIVE`); `static normalizeName(string)`.
- `app/Models/Employee.php`: `department_id` di `$fillable` dan casts. Nama relasi `department` bentrok dengan atribut string mirror, jadi pakai nama lain (mis. `departmentRef()`) dan pastikan tidak bentrok di seluruh pemanggil. Tambah `headedDepartments()` dan hook `saving` untuk mirror. Jangan mengganggu hook bank yang sudah ada di `booted()`.
- `app/Models/GaClaim.php`: `department_id` + relasi. `app/Models/PaymentVoucher.php`: `payee_department_id` + relasi.
- `app/Models/MasterDataAuditLog.php`: tambah `ENTITY_DEPARTMENT = 'department'` dan cabang `match` di `record()`.

### 4.2 Service
`app/Services/Employee/DepartmentService.php` menjadi satu-satunya penulis state departemen. Setiap method berjalan dalam `DB::transaction` dengan `lockForUpdate`, dan penolakan aturan bisnis memakai `App\Exceptions\BusinessRuleException` (bukan `RuntimeException` polos).
- `create(name, ?headEmployeeId, actor)`
- `update(department, name, ?headEmployeeId, actor)`: rename melakukan bulk update mirror `employees.department` di transaksi yang sama.
- `setActive(department, bool, actor)`: nonaktif ditolak bila ada anggota aktif.
- `delete(department, actor)`: pola dua fase seperti `app/Services/Materials/MasterDataDeletionService.php`. Hapus + audit `deleted` di dalam transaksi; penolakan diaudit `delete_refused` setelah transaksi. Ditolak bila direferensikan `employees`, `ga_claims`, `payment_vouchers`, atau sebagai head. FK restrict menjadi backstop.
- `moveEmployee(employee, targetDepartment, actor)`: target wajib aktif.
- `assertEligibleHead(employee)` dan `assertNotHead(employee)`.
- **Urutan lock: `departments` (id naik) → `employees`.** Aktivasi employee membaca `department_id`, mengunci departemen, mengunci employee, lalu memverifikasi ulang `department_id`. Penonaktifan employee mengunci employee lalu membaca head tanpa lock. Ini aman karena penetapan head juga mengunci baris employee yang sama sehingga keduanya berjalan serial.
- Audit: perubahan departemen ke `MasterDataAuditLog::record()`. Perpindahan employee ke `LocalFinanceAuditService` dengan action `employee_department_changed` (konsisten dengan `employee_created` / `employee_activated`).

### 4.3 Otorisasi, controller, route
- `app/Policies/DepartmentPolicy.php` (auto-discovery, tanpa registrasi manual): semua ability hanya untuk user aktif dengan role admin, purchasing, atau finance. Route tetap memakai middleware `role:`.
- `app/Http/Controllers/DepartmentController.php` (controller bersama, resolver prefix route seperti `EmployeeController::routePrefix()`). FormRequest di `app/Http/Requests/Department/`.
- Route di `routes/web.php`, parameter `{department}` implicit binding, mutasi diberi `throttle:30,1`:
  - `admin.departments.*` di grup admin
  - `purchasing.master-data.departments.*` di grup `purchasing/master-data`
  - `finance.departments.*` di grup finance
  - Aksi: `index`, `show`, `store`, `update`, `destroy`, `status` (PATCH aktif/nonaktif), `members.store` (POST, pindahkan employee ke departemen ini)

### 4.4 Registry dan navigasi (dijaga test)
- `app/Http/Middleware/DecodeHashids.php`: tambah `'department'` ke `HASHED_PARAM_KEYS` (seperti `'employee'`).
- `config/page_registry.php`: 3 UUID v4 literal baru untuk ketiga route index. `config/portal_sessions.php`: 3 entri dengan format kunci dan struktur yang sama (`route`, `logical_id`, `params`, `query_allowlist`, `description`). Pertimbangkan entri `config/quick_access.php` bila test paritas mensyaratkannya.
- `app/Support/WorkspaceShell.php`: judul tab untuk ketiga route index.
- `app/Support/Maintenance/MaintenanceModuleRegistry.php`: modul `staff.departments` (`SCOPE_STAFF`, `STAFF_MODULE_ROLES` = `purchasing`, `finance`), pola `purchasing.master-data.departments.*` dan `finance.departments.*`, beserta label modul en/id. Route `admin.*` tidak perlu (admin tidak pernah diblokir).
- `resources/views/partials/sidebar.blade.php`: Admin → grup Master Data (level 3, dekat Exchange Rates); Purchasing → grup Master Data (level 2); Finance → di samping Employee Master (level 2). Perbarui array state aktif grup (`$admMasterActive`, `$purMasterActive`).

### 4.5 UI
Baca `DESIGN.md` dulu. Hanya `x-ui.*`, token, utilitas `tw:`, dan ikon `<x-ui.icon>`. Tanpa hex, emoji, Bootstrap/jQuery, atau native date.
- `resources/views/departments/index.blade.php`: `x-ui.page-header` dengan aksi utama "Tambah Departemen". Filter: cari (nama departemen/nama head) dan status. `x-ui.data-table` server-rendered `paginate(20)` dengan filter dipertahankan. Kolom: Nama; Department Head (dengan chip "Head tidak valid" bila tidak memenuhi syarat); Anggota aktif (`withCount`); Status (`x-ui.status-chip`); Aksi (Detail terlihat; Ubah, Nonaktifkan/Aktifkan, Hapus di overflow).
- Modal tambah/ubah (`AdasiModal` `<dialog>`): Nama, Department Head (`x-ui.searchable-select`, hanya kandidat valid, label "Nama · Departemen asal"). Error validasi membuka ulang modal yang sama dengan nilai lama (pola `_employee_modal` di `resources/views/ga/employees/index.blade.php`). Konfirmasi nonaktif/hapus lewat AdasiAlert, feedback lewat AdasiToast.
- `resources/views/departments/show.blade.php`: ringkasan + head, tabel anggota (cari, paginate). Aksi "Tambah anggota" memakai searchable-select employee dari departemen lain, dan aksi "Pindahkan" per baris membuka modal pilih departemen aktif tujuan. Sediakan empty state.
- Aksesibilitas (WCAG 2.2 AA): label terasosiasi, error terhubung ke field (`aria-describedby`), penanda wajib dengan `sr-only` seperti pola yang ada, status tidak hanya lewat warna, fokus kembali ke pemicu saat dialog ditutup, target ≥ 24px, kontras teks memakai `on-surface-variant` atau lebih gelap.
- Terjemahan: `lang/en/departments.php` + `lang/id/departments.php`, serta key navigation/maintenance/ga baru di kedua locale (`TranslationParityTest`).

### 4.6 Employee Master
File: `app/Http/Controllers/Ga/EmployeeController.php`, `resources/views/ga/employees/index.blade.php`, `resources/views/ga/employees/show.blade.php`, `app/Services/Ga/EmployeeAccountService.php`.
- Input teks departemen diganti `x-ui.searchable-select` berisi departemen aktif. Nilai berupa hash, dan nama field berubah dari `department` ke `department_id`.
- `store`: departemen aktif wajib (shared lock pada baris departemen).
- `update`: bila actor GA (bukan admin) mengirim departemen berbeda, kembalikan 422 pada `department_id`; di UI select tampil disabled dengan petunjuk. Finance/Admin memindahkan lewat `DepartmentService::moveEmployee`, dengan transaksi diurutkan ulang (departemen dulu, lalu employee).
- `toggleStatus` (menonaktifkan) dan mode akun `unlink`/`none`: tolak bila employee adalah head. Aktivasi ditolak bila departemennya nonaktif.
- Filter `department` di daftar employee.

### 4.7 Snapshot dan filter
- `app/Services/Ga/GaClaimService.php` (sekitar baris 99) dan `app/Services/Ga/GaAdvanceSettlementService.php` (sekitar baris 347) adalah satu-satunya tempat `GaClaim::create`. Isi `department_id` dari baris employee yang sudah dikunci.
- `GaVerificationService::issueApprovedClaimVoucher` mengisi `payee_department_id` dari departemen klaim (fallback: departemen employee). `ManualPaymentVoucherService` mengisi untuk payee employee; untuk supplier/manual biarkan null. Grep semua `PaymentVoucher::create` agar tidak ada jalur yang terlewat.
- Filter departemen di `app/Http/Controllers/Finance/FinanceGaClaimController.php@index` (`ga_claims.department_id`) dan di `app/Http/Controllers/Concerns/HandlesManualPaymentVouchers.php@index`. Untuk voucher pakai parameter baru `payee_department`, karena `department` sudah berarti departemen penerbit. Terapkan juga ke tab klaim bila relevan.
- Nilai filter berupa hash, di-resolve dengan pola `resolveSupplierFilter()` di `app/Http/Controllers/Purchasing/ExportController.php` (tolak digit mentah). Tampilkan chip filter aktif. Bila export daftar terkait memakai filter yang sama, teruskan filter baru ke export.

### 4.8 Import CLI
Terapkan default 2.2 butir 4 di `EmployeeExcelImportService` (validasi seluruh baris dulu, baru menulis; tetap satu transaksi) dan tampilkan `department_skipped` di output `ImportEmployeesFromExcel`.

### 4.9 Dokumentasi
Perbarui `AGENTS.md`: bagian baru "Master Department", peta skema, daftar dan jumlah policy, daftar model hashid, dan modul maintenance. Lalu tambahkan satu baris penunjuk di `CLAUDE.md`. Setelah kode berubah, jalankan `graphify update .`.

## 5. Urutan kerja

1. Migrasi, model, entity audit
2. Service, policy, request, controller, route, hashid key
3. Registry, sidebar, terjemahan
4. View index/show
5. Employee Master: form, guard GA, guard head, filter
6. Snapshot klaim/voucher dan filternya
7. Import CLI
8. Test, dokumentasi, graphify

## 6. Test

Test baru di `tests/Feature/Department/`. Buat record dengan `Model::create([...])`, karena hanya `UserFactory` yang tersedia. Catatan: `UserFactory` menambahkan scope `import` ke setiap supplier.
- `DepartmentAccessTest`: matriks role untuk ketiga set route (admin/purchasing/finance boleh; ga/qc/employee/accounting/supplier 403); raw integer pada `{department}` → 404.
- `DepartmentMasterTest`: create; rename (mirror ikut, snapshot voucher tetap); unique case-insensitive termasuk variasi spasi; nonaktif ditolak bila ada anggota aktif; hapus ditolak bila direferensikan employee/klaim/voucher/head (audit `delete_refused`); hapus berhasil bila tidak dipakai; audit tercatat.
- `DepartmentHeadTest`: kandidat tidak valid ditolak (employee nonaktif, tanpa akun, user nonaktif atau `PENDING`); rangkap dan head non-anggota diterima; menonaktifkan employee head dan unlink akunnya ditolak; mengosongkan head berhasil; nonaktif user via Admin tidak diblokir dan head tampil tidak valid.
- `DepartmentMembershipTest`: Purchasing memindahkan lewat halaman departemen; pindah ke departemen nonaktif ditolak; GA store wajib departemen; GA update yang mengubah departemen → 422, sedangkan field lain tetap bisa diubah; Finance dan Admin bisa memindahkan; aktivasi employee di departemen nonaktif ditolak.
- `DepartmentSnapshotFilterTest`: snapshot klaim (kedua jalur create) dan voucher; pindah departemen tidak mengubah klaim lama; filter di ketiga daftar; filter berupa digit mentah ditolak.
- `DepartmentMigrationTest` (masuk testsuite Serial, ikuti pola `tests/Feature/Maintenance/MaintenanceMigrationTest`): pengelompokan varian kapital/spasi, tautan employee, backfill klaim/voucher, guard rollback.
- Perbarui fixture yang mem-POST `department` string: `tests/Feature/Ga/EmployeeAccountProvisioningTest.php`, `tests/Feature/Ga/EmployeeMultiBankAccountTest.php`, dan `tests/Feature/Employee/EmployeeExcelImportTest.php` (perilaku import baru).
- Daftarkan test baru ke lapisan CI yang sesuai di `.github/workflows/tests.yml` bila menjaga boundary otorisasi.

## 7. Verifikasi

Jalankan serial, satu suite pada satu waktu:
```
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
php artisan test tests/Feature/Department
php artisan test tests/Feature/Ga tests/Feature/Employee tests/Feature/PaymentVoucher
php artisan test --filter="GaClaimWorkflowTest|UnifiedPaymentEngineTest|FinanceDrpPaidTest|FinanceDrpCandidatesTest|MaintenanceModuleRegistryTest|PageRegistryTest|WorkspaceShellRouteClassificationTest|HashidUrlSecurityTest|TranslationParityTest|TranslationContentTest"
php -l <file berubah>
php vendor/bin/pint --test <file berubah>
php artisan view:cache
php artisan route:list --name=departments --no-ansi
npm.cmd run build
git diff --check
```
- `UserFacingCopyInventoryTest` sudah merah di baseline (ledger usang). Bandingkan dengan baseline sebelum menyimpulkan kegagalan baru.
- Cek browser memakai akun admin, purchasing, finance, dan ga (lihat skill `/verify`) pada DB seed terpisah + `php artisan serve`: CRUD, kelola anggota, select departemen GA yang disabled, filter, dark mode, navigasi keyboard, dan fokus dialog.
- Sebelum deploy: jalankan query read-only `SELECT department, COUNT(*) FROM employees GROUP BY department` di produksi (MariaDB 11.4). Nilai typo akan menjadi departemen terpisah; rapikan dengan memindahkan anggota, lalu nonaktifkan atau hapus departemen typo tersebut.

## 8. Definisi selesai

- Ketiga menu tampil hanya untuk Admin, Purchasing, dan Finance; role lain 403 di semua endpoint.
- Semua employee hasil migrasi tertaut ke departemen; tidak ada jalur aplikasi yang bisa membuat atau mengubah employee tanpa departemen aktif.
- GA tidak bisa mengubah departemen employee, baik lewat UI maupun request langsung.
- Head memenuhi syarat saat ditetapkan; employee head tidak bisa dinonaktifkan atau di-unlink sebelum head diganti.
- Klaim dan voucher baru menyimpan snapshot departemen; filter bekerja di ketiga daftar.
- Semua test di bagian 6 lulus. Hasil verifikasi dilaporkan terpisah: dijalankan, gagal, terblokir, atau tidak dijalankan.
- `AGENTS.md` dan `CLAUDE.md` diperbarui; tidak ada perubahan pengguna di working tree yang hilang.

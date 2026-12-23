# Ruang Negosiasi Wave 1: handoff jalur Claude

Status per 18 Desember 2026: NEG-12, NEG-14, NEG-15, dan NEG-18 sudah diimplementasi dan tes domainnya hijau di MySQL privat. Sisa pekerjaan ada di pihak lain:

- **Codex** perlu mendaftarkan route, scheduler, dan menu dari manifest §6.1 di bawah.
- **Gemini** perlu menyiapkan relay sebelum enqueue dipasang di titik hook.
- **Build Vite** terblokir oleh `resources/css/app.css` yang terpotong. File itu bukan milik Claude; lihat "Yang belum diverifikasi".

Wave 2 belum dimulai.

Rencana: [IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md](../plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md), [NEGOTIATION-WORKSPACE-TWO-WAVES.md](../plans/NEGOTIATION-WORKSPACE-TWO-WAVES.md).

## Pengumuman

**ID migrasi pivot (NEG-18):** `database/migrations/2026_12_18_000020_add_negotiation_offer_version_id_to_po_quotations.php`. ID ini diumumkan sebelum DDL ditulis.

- Migrasi menambah kolom nullable `po_quotations.negotiation_offer_version_id` dengan FK `po_quotations_offer_version_foreign` (RESTRICT) ke `negotiation_offer_versions.id`.
- Tidak ada backfill. PO lama tetap `NULL`, artinya versi tidak tercatat.
- `down()` menolak rollback selama masih ada baris pivot yang tertaut.
- Migrasi ini **tidak** dijalankan pada database aplikasi.

## Ringkasan per ID

Lingkungan tes: MySQL 8 privat di port 9341, database `adasi_portal_test`. Setiap file dijalankan sendiri-sendiri (`DB_PORT=9341 php vendor/bin/phpunit <file>`).

Baseline sebelum pekerjaan, untuk seluruh `tests/Feature/Negotiation`: 96 tes dengan 1 kegagalan pre-existing di area Codex, yaitu `MessageAttachmentVisibilityTest::test_attachment_access_matches_the_message_channel_and_active_membership`. `TestingEnvironmentDatabaseSafetyTest` PASS.

| ID | Status | File utama | RED → GREEN | Pint / build / diff | Penyimpangan | Belum diverifikasi |
|---|---|---|---|---|---|---|
| NEG-12 | Selesai (domain) | `app/Services/Negotiation/NegotiationOfferService.php` (baru), `OfferVersionRecorder.php` (`recordSupplierResponse`, `RESPONSE_KINDS`), `app/Http/Controllers/NegotiationOfferController.php` (baru, kemudian diedit Codex ke `NegotiationPresenter`), `tests/Feature/Negotiation/CounterOfferTest.php` | RED: route tidak ada / 500. GREEN: `CounterOfferTest` OK (12 tes, 102 asersi). Regresi: `OfferVersionCaptureTest` OK (4/41); filter `NegotiationDecision\|AuditChain\|Idempotency\|StateEngine` OK (32/200) | Pint diterapkan; `php -l` OK; `git diff --check` OK | Lihat P-1, P-2, P-3 | Browser; konkurensi dua proses (NEG-28) |
| NEG-14 | Selesai (domain) | `app/Services/Negotiation/NegotiationExpiryService.php`, `app/Console/Commands/ExpireDueNegotiations.php` (`negotiations:expire-due`), `app/Services/Procurement/SlaWatchdogService.php` (aturan `negotiation_turn_overdue`), `config/sla_monitors.php`, `tests/Feature/Negotiation/NegotiationExpiryTest.php` | GREEN: `NegotiationExpiryTest` OK (7 tes, 53 asersi). **RED tidak dijalankan terpisah:** tesnya ditulis lebih dulu, tetapi service sudah ada sebelum run pertama | Pint diterapkan; `php -l` OK | P-4 | Scheduler belum terdaftar (milik Codex); race `expire-due` vs `hold_offer` antar-proses (NEG-28 e) |
| NEG-15 | Selesai (domain + setting Admin) | `app/Models/NegotiationSetting.php`, `app/Services/Negotiation/NegotiationApprovalPolicyService.php`, `NegotiationApprovalService.php`, hook T05 di `NegotiationDecisionService::decide()`, `app/Http/Controllers/NegotiationApprovalController.php`, `app/Http/Controllers/Admin/NegotiationSettingController.php`, `resources/views/admin/negotiation-settings/edit.blade.php`, `tests/Feature/Negotiation/NegotiationApprovalTest.php` | RED: 12 tes (11 error, 1 failure). GREEN: `NegotiationApprovalTest` OK (12 tes, 81 asersi) | Pint diterapkan; `php -l` OK; **build terblokir** (B-1) | P-5, P-6 | Tampilan setting di browser; route/menu belum didaftarkan Codex |
| NEG-18 | Selesai | `app/Services/Negotiation/NegotiationAwardGuard.php` (baru), `app/Services/PrItemAwardService.php`, `app/Services/PurchaseOrderGenerationService.php`, `app/Models/PurchaseOrder.php` (`withPivot`), migrasi `2026_12_18_000020`, `resources/views/purchasing/po/show.blade.php`, `tests/Feature/Negotiation/NegotiationAwardGuardTest.php`, `NegotiationMigrationTest.php` (pivot down sebelum core down + tes migrasi pivot) | RED dibuktikan dengan memasang kembali kedua service versi HEAD: 7/9 gagal. Tes legacy dan agreed memang lolos di kode lama. File dipulihkan, `cmp` identik. GREEN: `NegotiationAwardGuardTest` OK (9 tes, 46 asersi). Regresi: `ItemLevelAwardTest` OK (8/36), `PriceComparisonItemAwardTest` OK (11/75), `Purchasing/SplitAwardPoGenerationTest` OK (1/12). `NegotiationMigrationTest` OK (12/222) | Pint diterapkan (`PrItemAwardService`); `php -l` OK; `git diff --check` OK; **build terblokir** (B-1) | P-7 | Tampilan tautan PO di browser |

## Kontrak untuk Codex dan Gemini

### Transisi (§5.1) yang dijalankan domain Claude

| Aksi | Transisi | Versi | Pesan | Audit |
|---|---|---|---|---|
| Counter pembeli | SUBMITTED/EXPIRED/COUNTERED → COUNTERED (T03/T04/T16) | versi `BUYER` `counter`, basis = versi saat ini | `counter` (external, `negotiation_offer_version_id`) | `counter_sent` atau `counter_replaced` |
| Supplier terima counter | COUNTERED → SUBMITTED (T06) | `SUPPLIER` `counter_accepted` | `counter_accepted` | `counter_accepted` |
| Supplier tahan penawaran | COUNTERED/EXPIRED → SUBMITTED (T15) | `SUPPLIER` `offer_held` | `offer_held` | `offer_held` |
| Expiry | SUBMITTED/COUNTERED/PENDING_APPROVAL → EXPIRED (T09–T11) | – | `system`, pengirim teknis = `purchasing_user_id` percakapan | `offer_expired` (actor null, `SYSTEM`) |
| Setujui di atas threshold | SUBMITTED → PENDING_APPROVAL (T05) | – | `approval` (internal) | `approval_requested` (berisi snapshot daftar approver) |
| Approve | PENDING_APPROVAL → AGREED (T07) | – | `approval` internal + `decision` external | **dua event:** `approval_granted` lalu `deal_agreed` (`source: approval`) |
| Return / withdraw | PENDING_APPROVAL → SUBMITTED (T12/T13) | – | `approval` internal | `approval_returned` / `approval_withdrawn` |

Urutan lock untuk semua aksi mengikuti §5.7: PR → pr_items → quotation → thread → conversation. Award/PO juga mengikutinya: thread dikunci setelah quotation, berurutan menurut id quotation.

### Izin aksi

Codex membacanya lewat `NegotiationPresenter::state`.

- `counter`: purchasing peserta (Gate `decide` pada percakapan).
- `respond`: supplier pemilik (Gate `respond`).
- `approve` / `return`: purchasing yang ada di snapshot `approval_requested`, bukan pengaju (maker-checker), dan lolos Gate `approve`.
- `withdraw`: hanya pengaju.
- Supplier tidak pernah menerima nama approver, threshold, maupun izin `approve`/`note_internal`. Hal ini sudah diuji (`test_the_supplier_state_hides_the_approver_and_the_threshold`).

### Kode error

Semua error domain dikembalikan sebagai 422 `{code}`. Pengecualian:

- `OfferVersionConflictException` → 409.
- Header idempotensi tidak ada → 400 `idempotency_key_required`.
- Kunci dipakai ulang dengan isi berbeda → 422 `idempotency_key_reused`.
- Flag mati → 404.

Kode 422: `invalid_counter`, `counter_unchanged`, `counter_due_passed`, `no_open_counter`, `response_validity_past`, `rate_missing`, `negotiation_locked`, `invalid_transition`, `approval_no_approver`, `approval_reason_required`, `approval_not_allowed`, `approval_expired`.

Award/PO memakai `BusinessRuleArgumentException`, yang dirender sebagai flash error atau 422, dengan teks dari `negotiation_flow.errors.award_counter_open`, `award_pending_approval`, dan `award_needs_approval`.

### Manifest §6.1 (didaftarkan Codex; tes Claude memakai trait `RegistersWave1NegotiationRoutes` selama route belum ada)

| Route | Method + URI | Middleware | Controller |
|---|---|---|---|
| `negotiations.counter-offers.store` | sudah didaftarkan Codex | – | `NegotiationOfferController@counter` |
| `negotiations.counter-responses.store` | sudah didaftarkan Codex | – | `NegotiationOfferController@respond` |
| `negotiations.approvals.store` | `POST /negotiations/{negotiation}/approvals` | grup purchasing, `role:purchasing`, `throttle:20,1`, `RequireIdempotencyKey` | `NegotiationApprovalController@store` (field `decision` = `approve\|return\|withdraw`, `reason` wajib kecuali `approve`, `expected_offer_version`) |
| `admin.negotiation-settings.edit` | `GET /admin/negotiation-settings` | `auth`, `role:admin`, `password.confirm` | `Admin\NegotiationSettingController@edit` |
| `admin.negotiation-settings.update` | `PUT /admin/negotiation-settings` | `auth`, `role:admin`, `password.confirm`, `throttle:30,1` | `Admin\NegotiationSettingController@update` |

Tambahan yang perlu dipasang Codex:

- menu Admin di `config/menu_registry.php`, lalu `menu:sync`;
- entri `config/portal_sessions.php` untuk route `SHELL_PAGE` `admin.negotiation-settings.edit`;
- klasifikasi `MaintenanceModuleRegistry` untuk `negotiations.approvals.store` (modul chat/quotations Impor); `admin.*` dikecualikan maintenance.

### Jadwal expiry dan SLA

- `Schedule::command('negotiations:expire-due')->everyFifteenMinutes()->timezone(config('app.business_timezone', 'Asia/Jakarta'))->withoutOverlapping();` di `routes/console.php`.
- Penegakan tetap sinkron lewat `effectiveStatus()`, sehingga jadwal ini hanya mempersist status EXPIRED dan menulis audit/pesan.
- Aturan SLA `negotiation_turn_overdue` berjalan di dalam `sla:watchdog` yang sudah terjadwal tiap jam. Tidak perlu jadwal baru.
- **Kontrak presenter SLA:** `ConversationPresenter::slaMeta()` baris ~250 masih memakai angka tetap `24`. Ganti dengan `config('sla_monitors.rules.negotiation_turn_overdue.reminder_hours', 24)` dan `escalation_hours` agar tampilan sama dengan watchdog.
- Stage idempotensi berbentuk `reminder@{turn_started_at}` / `escalation@{turn_started_at}`, sehingga satu pengingat dikirim per giliran.
- Thread yang `lockReason()`-nya tidak null, atau yang statusnya selesai, dilewati.

### Relay (Gemini)

Belum ada API enqueue di repo: tidak ada `RelayNegotiationEvent` di `app/Jobs`. Akibatnya bukti rollback **Blocked**.

Komentar `// Relay hook (Gemini)` sudah dipasang di dalam transaksi pada titik berikut. Tiap titik menghasilkan satu relay per aksi bisnis, termasuk T07 yang menulis dua audit:

- `NegotiationOfferService::counter()`;
- `OfferVersionRecorder::recordSupplierResponse()`, yang dipakai submit supplier dan juga `NegotiationOfferService::respond()` (respond tidak meng-enqueue sendiri);
- `NegotiationExpiryService::expireThread()`;
- `NegotiationApprovalService::requestApproval()`, `grant()`, dan `sendBack()`.

Setelah API tersedia, enqueue dipasang di titik-titik itu. Bukti rollback dijalankan dengan driver `database`: rollback harus menghasilkan 0 baris `jobs`, commit harus menghasilkan 1 baris.

### Key locale

Semua teks domain Claude ada di domain terpisah `lang/{en,id}/negotiation_flow.php` dan berpasangan en/id. Key inti `negotiation.*` tetap dipasang Codex.

## Penyimpangan dan keputusan

- **P-1:** Counter qty pada baris legacy (berat null) ditolak dengan `invalid_counter`, karena amount legacy dihitung dari berat PR dan tidak bisa mengikuti qty baru.
- **P-2:** Saat menerima counter, lampiran MTC dipindahkan ke baris item pengganti dengan update `attachable_id`, tanpa membaca isi berkas lewat `FileAccessGuard`.
- **P-3:** Teks domain ditaruh di `negotiation_flow`, bukan `negotiation`, supaya tidak bentrok dengan file milik Codex.
- **P-4:** Thread yang terkunci (award/PO/PR batal) tidak dipersist sebagai EXPIRED dan tidak diberi pengingat.
- **P-5:** Audit perubahan setting approval memakai `LocalFinanceAuditService` (`local_finance_audit_logs`, action `negotiation_approval_settings_updated`, alasan wajib). Tidak ada tabel audit baru.
- **P-6 (edge):** Pemilik percakapan yang juga terdaftar sebagai approver tidak diturunkan dari OWNER. Ia tetap bisa approve bila bukan pengaju.
- **P-7:** Tautan "Berdasarkan penawaran vN" di halaman PO mengarah ke `purchasing.quotations.show`, karena halaman ruang negosiasi baru datang di Wave 2. Versi diambil dari pivot, nilai PO tetap dari `orderedLines()`.
- **Edit bersamaan:** Codex mengedit `NegotiationDecisionService` (Gate `decide`) dan `NegotiationOfferController` (respons `NegotiationPresenter`) selama sesi ini. File dibaca ulang sebelum setiap edit.

## Verifikasi

- Semua tes PHP dijalankan satu per satu di 9341.
- `php -l` OK pada semua file PHP yang disentuh.
- Pint dijalankan pada file baru dan file yang diubah. `pint --test` lulus untuk service award, PO, dan SLA.
- `git diff --check` OK untuk path yang disentuh.
- `NegotiationMigrationTest` (termasuk tes migrasi pivot baru): OK (12 tes, 222 asersi).
- Regresi akhir setelah semua perubahan: seluruh `tests/Feature/Negotiation` OK (141 tes, 1585 asersi). Kegagalan baseline `MessageAttachmentVisibilityTest` ikut lolos di run ini (area Codex). `Procurement/SlaWatchdogCommandTest` OK (1/10).
- `graphify update .` selesai.

## Yang belum diverifikasi / terblokir

- **B-1 build:** `npm.cmd run build` gagal dengan `Missing closing } at .ui-pr-preview-dialog__summary`.
  - Penyebabnya, `resources/css/app.css` di working tree terpotong: 15.373 baris (HEAD 15.792) dan diakhiri teks literal `... [truncated for diff preview]`.
  - File ditulis pukul 09:20 oleh proses lain. Claude tidak menyentuh file itu dan tidak memulihkannya, karena memulihkan dari HEAD bisa membuang pekerjaan pihak lain yang belum di-commit.
  - Pemilik file perlu memperbaikinya, lalu build dijalankan ulang.
- Browser (DB demo terpisah) belum dijalankan untuk setting Admin dan tautan PO.
- Bukti rollback relay terblokir karena API Gemini belum ada.
- Suite konkurensi dua proses (NEG-28) di luar Wave 1.
- `pint --test app/Services/Negotiation/` gagal pada tiga file R2 yang tidak disentuh di Wave 1 (`AuditContext.php`, `NegotiationAuditRecorder.php`, `NegotiationReplayGuard.php`: spasi operator `!`, kurung kurawal, baris kosong di EOF). Tidak diperbaiki karena di luar scope Wave 1.
- Full suite tidak dijalankan.
- MariaDB tidak diuji secara lokal.

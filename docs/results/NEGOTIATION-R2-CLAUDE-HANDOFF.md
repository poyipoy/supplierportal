# Serah terima Claude · R2 (NEG-05, NEG-06)

Untuk Codex (NEG-07, NEG-08, NEG-11) dan Gemini (NEG-09, NEG-10). Status resmi tetap dicatat di [file progres](NEGOTIATION-WORKSPACE-PROGRESS.md).

## NEG-05: lulus, sudah ada di working tree

File:

- [2026_12_17_000004_create_negotiation_core_tables.php](../../database/migrations/2026_12_17_000004_create_negotiation_core_tables.php)
- [NegotiationMigrationTest.php](../../tests/Feature/Negotiation/NegotiationMigrationTest.php), terdaftar di testsuite `Serial` pada `phpunit.xml`

Bukti: RED 6 gagal (tabel dan file migrasi belum ada), lalu GREEN `OK (6 tests, 126 assertions)` di MySQL 8.0.30. Hasil akhir setelah NEG-06 digabung ada di bagian Bukti di bawah.

### Kontrak kolom

Semua tabel memakai `id` bigint. `?` berarti nullable.

| Tabel | Kolom |
|---|---|
| `negotiation_threads` | `quotation_id` (unik), `pr_id`, `supplier_id`, `conversation_id?` (unik), `status`, `turn`, `turn_started_at` (timestamp, default sekarang), `current_offer_version` (default 0), `validity_until?`, `response_due_date?`, `approval_requested_by?`, `approval_requested_at?`, `agreed_offer_version?`, `agreed_by?`, `agreed_at?`, `audit_seq` (default 0), `audit_head_hash?`, `created_at`, `updated_at` |
| `negotiation_offer_versions` | `negotiation_thread_id`, `offer_version`, `party`, `kind`, `basis_offer_version?`, `currency`, `exchange_rate_id?`, `rate_to_idr?`, `payment_terms?`, `note?`, `estimated_delivery?`, `validity_period?`, `response_due_date?`, `total_amount`, `total_amount_idr?`, `content_hash`, `created_by?`, `created_by_name?`, `created_at` (tanpa `updated_at`) |
| `negotiation_offer_version_lines` | `negotiation_offer_version_id`, `pr_item_id`, `material_name`, `shape?`, `requested_qty`, `is_available` (default true), `qty?`, `price_per_kg?`, `weight_per_unit?`, `total_weight_kg?`, `amount`, `dimensions?` (JSON), `notes?` (tanpa timestamp) |
| `negotiation_audit_events` | `negotiation_thread_id`, `seq`, `event` (maks. 40), `offer_version?`, `actor_id?` (tanpa FK), `actor_name?`, `actor_side`, `actor_role?` (maks. 20), `session_ref?` (64), `device_hash?` (64), `ip_address?`, `user_agent?` (255), `idempotency_key?` (36), `request_fingerprint?` (64), `payload?` (JSON), `prev_hash?`, `event_hash`, `hash_key_id` (maks. 32), `occurred_at` (DATETIME, wajib diisi pemanggil) |
| `negotiation_settings` | `setting_key` (unik, maks. 64), `is_enabled` (default false), `payload?` (JSON), `updated_by?`, `created_at`, `updated_at` |

### Yang ditegakkan database

- Nilai `status`, `turn`, `party`, `kind`, dan `actor_side` dibandingkan secara biner, sehingga `'submitted'` ditolak.
- `turn = NONE` jika dan hanya jika `status` `AGREED` atau `REJECTED`.
- `agreed_offer_version` terisi jika dan hanya jika `status = AGREED`.
- `approval_requested_by` dan `approval_requested_at` terisi bersama atau null bersama.
- `created_by` hanya boleh null bila `kind = baseline`.
- Unik: thread per quotation, `offer_version` per thread, `pr_item_id` per versi, `seq` per thread, `idempotency_key` per `actor_id`.
- Semua FK restrict, kecuali `negotiation_settings.updated_by` (set null). `pr_item_id` dan `actor_id` sengaja tanpa FK.

### Hal yang perlu diperhatikan pemanggil

- `NegotiationThread::$attributes` memakai status `DRAFT`. Database menolak menyimpan `DRAFT`, sesuai §5.1.
- Quotation, PR, percakapan, dan user yang dirujuk thread tidak bisa di-hard-delete.
- `down()` menolak bila sudah ada versi atau audit.

## NEG-06: lulus, sudah ada di working tree

File:

- [2026_12_17_000005_add_conversation_participants_and_message_channels.php](../../database/migrations/2026_12_17_000005_add_conversation_participants_and_message_channels.php)
- [2026_12_17_000006_backfill_conversation_participants.php](../../database/migrations/2026_12_17_000006_backfill_conversation_participants.php)
- [UserController.php](../../app/Http/Controllers/Admin/UserController.php) (`destroy`, `hasNegotiationHistory`) dan key `admin.copy.user_has_negotiation_history` di `lang/en` dan `lang/id`

### Kontrak

- `conversation_participants`: `conversation_id`, `user_id` (unik berpasangan), `side` (`BUYER`, `SUPPLIER`), `role` (`OWNER`, `COLLABORATOR`, `APPROVER`, `AUDITOR`), `can_decide` (default false), `last_read_message_id?`, `added_by?`, `joined_at`, `removed_at?`. Tanpa `created_at`/`updated_at`, jadi model perlu `$timestamps = false`.
- `can_decide` ditolak database untuk sisi `SUPPLIER` dan role `AUDITOR`.
- `messages` baru: `type` (default `text`), `visibility` (default `external`, CHECK biner), `client_message_id?` (unik per percakapan dan pengirim), `payload?`, `negotiation_offer_version_id?` (FK restrict). Indeks `messages_channel_idx (conversation_id, visibility, id)`.
- FK chat pada `conversations` dan `messages` kini restrict.
- Model `Message` belum diubah: `$fillable` dan cast untuk kolom baru ditambahkan oleh task yang menulisnya (NEG-10, NEG-11, NEG-13).

### Penyimpangan dari rencana

- Backfill dipisah ke `000006` supaya bisa diulang tanpa DDL.
- Posisi baca berhenti sebelum pesan lawan pertama yang belum dibaca. Bila ada celah (pesan lebih baru sudah dibaca), sebagian pesan terbaca terhitung lagi, bukan pesan belum dibaca yang hilang.
- `down()` `000005` menolak bila ada catatan internal atau pesan yang merujuk versi.
- CHECK `created_by` (null hanya untuk `baseline`) ditambahkan di `000004`; rencana menyebut aturannya tanpa CHECK.

## Bukti

| Pemeriksaan | Hasil |
|---|---|
| `NegotiationMigrationTest`, RED NEG-06 | 6 gagal (migrasi belum ada, pesan hapus akun masih generik) |
| `NegotiationMigrationTest`, MySQL 8.0.30 | OK, 11 tes, 215 asersi |
| `NegotiationMigrationTest`, MariaDB 11.4.13 | OK, 11 tes, 215 asersi |
| `tests/Feature/Negotiation` + `tests/Unit/Negotiation` dengan kode NEG-07 yang ada di working tree | OK, 55 tes, 918 asersi |
| Regresi chat, hapus user, departemen, paritas terjemahan | 462 tes, 1 error dan 8 failure; 9 yang sama muncul tanpa perubahan NEG-05/06 |
| Pint pada file task | lulus |

Tes berjalan pada instans MySQL dan MariaDB privat dengan database `adasi_portal_test`.

Sembilan kegagalan yang sudah ada sebelumnya (diuji pada salinan working tree 17 Desember pukul 20.56, penyebabnya belum diselidiki): `PurchaseRequisitionCancellationTest` (2), `LocalizationLocalRenderingTest`, `MaintenanceModuleRegistryTest`, `RenderedComponentTest`, `SharedLocalizationRenderingTest`, `UserCustomizationTest`, `DepartmentAccessTest`, `DepartmentHeadTest`.

## Catatan untuk task berikutnya

- **NEG-13:** percakapan yang lahir setelah `000006` belum punya peserta, dan `last_read_message_id` tidak bergerak selama kode masih menulis `read_at`. Jalankan ulang `up()` milik `000006` saat beralih; ia hanya menambah peserta dan memajukan pointer.
- **NEG-18:** setelah `po_quotations` merujuk `negotiation_offer_versions`, tambahkan `down()` migrasinya ke `test_core_migration_reverses_and_reapplies_on_empty_tables`.
- **NEG-33:** CHECK dan FK baru pada `messages` membangun ulang tabel, jadi jalankan saat lalu lintas rendah.

## Perbaikan `2026_10_12_000003` untuk MariaDB (17 Desember 2026)

Migrasi itu dulu menolak semua MariaDB. Sekarang menerima MariaDB 11.4 ke atas dan tetap menerima MySQL 8.0.16 ke atas; skema yang dihasilkan sama. File: [migrasi](../../database/migrations/2026_10_12_000003_guard_active_supplier_audit_uniqueness.php) dan [SupplierAuditMigrationPreflightTest.php](../../tests/Unit/SupplierAuditMigrationPreflightTest.php).

| Pemeriksaan | Hasil |
|---|---|
| RED | 2 kasus MariaDB 11.4 ditolak di tes unit; 4 tes keunikan gagal saat migrasi di MariaDB asli |
| Preflight unit | OK, 10 tes |
| `tests/Feature/SupplierAudit` | OK, 93 tes, di MariaDB 11.4.13 dan MySQL 8.0.30 |
| `down()` lalu `up()`, preflight duplikat, audit aktif kedua | sesuai di kedua engine |
| `NegotiationMigrationTest` di MariaDB tanpa guard dilewati | OK, 11 tes |

Produksi tidak terblokir oleh migrasi ini: dump 8 Desember 2026 menunjukkan kolom `active_supplier_id` dan indeks uniknya sudah ada, dan ledger sudah mencatat `000003`. Yang terblokir sebelumnya hanya database baru di MariaDB (instalasi baru, database tes, job CI `deep`). Full suite di MariaDB belum dijalankan.

# Handoff Wave 2: Claude (NEG-28, NEG-31, NEG-33 bagian panduan)

Tanggal 21 Desember 2026. Semua pekerjaan lokal di working tree tanpa commit. Tidak ada migrasi atau seed pada database aplikasi, `.env`/kunci tidak diubah, dan flag produksi tidak disentuh. Integrasi AGENTS.md, CLAUDE.md, DESIGN.md, serta penutupan rilis tetap milik Codex. Baseline Wave 1 ada di [NEGOTIATION-WORKSPACE-PROGRESS.md](NEGOTIATION-WORKSPACE-PROGRESS.md): 160 tes / 1.699 asersi. Kegagalan klasifikasi `grid-record-detail.show` pada `MaintenanceModuleRegistryTest` adalah masalah lama di luar perubahan negosiasi.

## Status per ID

| ID | Status | Ringkasan |
|---|---|---|
| NEG-28 | selesai (lokal, dua engine ×10) | Enam skenario §NEG-28 + T07 + regresi read receipt. Ditemukan dan diperbaiki deadlock MariaDB pada `Conversation::markVisibleRead()` |
| NEG-31 | selesai (lokal) | `NegotiationMetricsService`, `negotiations:metrics`, 5 metrik `negotiation_*` di `procurement:reconcile`, log JSON 409 dan durasi relay |
| NEG-33 (Claude) | selesai | [docs/guides/NEGOTIATION-WORKSPACE.md](../guides/NEGOTIATION-WORKSPACE.md). Integrasi dokumen inti dan penutupan rilis: Codex |

## File

Baru (milik Claude):

- `tests/Feature/Negotiation/NegotiationConcurrencyTest.php`, `tests/Support/negotiation-concurrency-worker.php`
- `app/Services/Negotiation/NegotiationMetricsService.php`, `app/Console/Commands/NegotiationMetricsCommand.php`
- `app/Support/Negotiation/NegotiationOpsLog.php`, `app/Listeners/LogNegotiationRelayDuration.php`
- `tests/Feature/Negotiation/{NegotiationMetricsTest,NegotiationReconcileTest,NegotiationOpsLogTest}.php`
- `docs/guides/NEGOTIATION-WORKSPACE.md`, file handoff ini

Diubah (backup sebelum edit ada di scratchpad lokal `…\scratchpad\backup\`):

- `phpunit.xml`: `NegotiationConcurrencyTest` dikeluarkan dari `Parallel` dan ditambahkan ke `Serial`.
- `app/Console/Commands/ReconcileProcurement.php`: `negotiationMetrics()` + konstanta. Key lama tidak berubah.
- `app/Exceptions/Negotiation/OfferVersionConflictException.php` (kontrak error Claude Wave 1): `render()` mencatat log lalu mengembalikan respons yang sama. Bentuk 409 tidak berubah.
- **File bersama, hunk untuk dikoordinasikan:**
  - `app/Models/Conversation.php` (pemilik NEG-13, Codex): hanya statement terakhir `markVisibleRead()` (lihat Temuan 1).
  - `app/Providers/AppServiceProvider.php` (manifest hook log): 2 import (`LogNegotiationRelayDuration`, `JobProcessed`) dan 3 baris `Event::listen` untuk `JobProcessing`/`JobProcessed`/`JobExceptionOccurred` setelah registrasi `LogQueueJobLifecycle`.

Tidak ada route, menu, atau scheduler baru. `negotiations:metrics` di-auto-discover dan tidak dijadwalkan, jadi tidak ada perubahan di `routes/console.php`.

## NEG-28: uji konkurensi

**Metode.** Setiap aktor adalah proses PHP terpisah (`Symfony\Process`) dengan koneksi DB sendiri, yang melewati kernel HTTP asli (route, middleware, policy) atau service asli (`awardBatch`, `negotiations:expire-due`). Holder ditahan tepat sebelum COMMIT (`TransactionCommitting`) atau sebelum INSERT pertama ke tabel tertentu (`hold_before`). Parent menunggu sampai `information_schema.innodb_trx` menunjukkan penantang `LOCK WAIT`, baru melepas holder. Peran holder bergantian antar ronde. Invariant setiap ronde:

- tidak ada status ≥ 500;
- urutan lock PR → PR items → quotation → thread → conversation per transaksi;
- versi 1..N kontigu dan `current_offer_version = N`;
- seq audit kontigu dan `verify-audit` exit 0;
- delta job relay dan pesan persis;
- state akhir dan ekor audit sesuai skenario.

| Tes | Skenario |
|---|---|
| (a) `test_a_accept_and_a_parallel_counter_from_another_buyer_never_both_succeed` | accept vs counter buyer lain: satu menang. Counter sesudah accept 422 `invalid_transition`, accept sesudah counter 409 |
| (b) `test_a_supplier_accepting_a_counter_races_the_buyer_replacing_it` | supplier menerima counter vs buyer mengganti counter: yang kalah selalu 409, ekor audit `counter_accepted` / `counter_replaced` |
| (c) `test_two_accept_clicks_with_the_same_key_record_one_decision` | dua klik accept dengan Idempotency-Key sama: satu keputusan, satu replay |
| T07 `test_two_approve_clicks_with_the_same_key_grant_once_with_one_relay` | approve ganda: satu grant, 2 pesan, **1 relay** |
| (d) `test_a_revision_request_and_an_award_never_both_succeed` | permintaan revisi vs award: tidak pernah keduanya berhasil (422 `negotiation_locked` saat award menang) |
| (e) `test_expiry_and_a_supplier_hold_always_end_submitted` | `expire-due` vs supplier hold: selalu berakhir SUBMITTED dengan riwayat audit sah |
| (f) `test_a_cursor_reader_receives_every_message_written_in_parallel` | 4 writer × 5 pesan + pembaca cursor `after_id`: 20 id diterima lengkap, tanpa duplikat, sesuai urutan |
| (f-regresi) `test_a_read_receipt_inside_a_writer_critical_section_never_deadlocks` | read receipt saat writer memegang lock percakapan: tidak boleh mengantre di belakang writer |

**Hasil aktual** (instans privat, database `adasi_portal_test`, satu suite per instans, `TestingEnvironmentDatabaseSafetyTest` lulus 2 tes):

| Engine | Perintah | Hasil |
|---|---|---|
| MySQL 8.0.30 (port 9351) | `DB_PORT=9351 NEGOTIATION_CONCURRENCY_ROUNDS=10 php vendor/bin/phpunit tests/Feature/Negotiation/NegotiationConcurrencyTest.php` | Run awal 7 tes (sebelum tes regresi): **OK, 2309 asersi**. Run akhir 03:02:43Z–03:05:55Z: **OK, 8 tes, 2431 asersi** |
| MariaDB 11.4.13 (port 9352) | sama dengan `DB_PORT=9352` | Run awal: 7 tes, **1 gagal**, yaitu (f) ronde 9: writer 500 `SQLSTATE[40001] 1213 Deadlock … insert into messages`. Sesudah perbaikan: regresi + (f) ×10 OK (2 tes, 804 asersi). Run akhir 02:59:11Z–03:02:28Z: **OK, 8 tes, 2431 asersi** |

**RED/GREEN.**

- Bukti mutasi: `lockForUpdate()` dihapus sementara dari `NegotiationOfferService::lock()`, lalu dipulihkan (cmp identik). Skenario (b) menjadi merah dengan `Duplicate entry … neg_versions_thread_version_unique`, jadi suite memang mendeteksi hilangnya lock.
- Regresi read receipt: RED di MariaDB dengan `queued: true`, yaitu reader menunggu lock `conversations` sambil memegang lock `messages`. Sesudah perbaikan GREEN ×10.

**Cara menjalankan:** [panduan §12](../guides/NEGOTIATION-WORKSPACE.md#12-uji-konkurensi-neg-28). Satu putaran penuh memakan waktu kira-kira 3 menit 15 detik per engine.

## NEG-31: metrik, rekonsiliasi, dan log

- `NegotiationMetricsService::report($from, $to)` dan `negotiations:metrics {--from=} {--to=} {--json}` (default: bulan bisnis berjalan dan dua bulan sebelumnya).
  - Isi per bulan bisnis: median/p90 siklus (interpolasi linear, jam); putaran (versi SUPPLIER non-baseline); lama giliran BUYER/SUPPLIER/APPROVER dari audit; selisih nominal per mata uang (BCMath skala 4 sesuai `decimal(20,4)`; mata uang berbeda dikeluarkan dan dihitung); jumlah kedaluwarsa.
  - Thread baseline dikeluarkan dari siklus (`baseline_threads_excluded`). Award/PO tanpa AGREED dihitung terpisah (`awarded_without_agreed`).
- `procurement:reconcile` menambah key berikut. Sebelum migrasi negosiasi, hanya `negotiation_tables_present=false` yang muncul.
  - `negotiation_thread_status_mismatch_count`
  - `negotiation_quotation_without_thread_count`
  - `negotiation_offer_version_drift_count`
  - `negotiation_supplier_hash_mismatch_count` (dibandingkan dengan `OfferVersionSnapshot::fromQuotation`)
  - `negotiation_relay_jobs_stale_count` (job lebih dari 15 menit)
- Log JSON pada channel `queue`:
  - `negotiation.offer_version_conflict`: route, thread, expected/current version, actor id/role, status.
  - `negotiation.relay_finished`: uuid, outcome, `duration_ms`, `wait_seconds`, attempt, queue, connection, entity.
  - Tanpa isi pesan, catatan, atau harga; tes memastikan teks rahasia tidak muncul di log.

| Tes | RED | GREEN |
|---|---|---|
| `NegotiationMetricsTest` (3: angka hitung tangan nov/des termasuk batas bulan WIB, periode kosong, command JSON tanpa statement tulis, from > to exit 1) | kelas belum ada (3 error). Sesudahnya fixture diperbaiki untuk CHECK `neg_versions_author_chk` / `neg_threads_turn_chk`, dan skala Money 2 → 4 | MariaDB 9352: OK. MySQL 9351 run akhir: lulus |
| `NegotiationReconcileTest` (6: konsisten = 0; tiap jenis mismatch disuntikkan → hanya key itu = 1, tanpa statement tulis, fingerprint tabel sama) | **tidak direkam**: tes ditulis setelah implementasi (penyimpangan TDD) | MariaDB 9352: OK (9 tes / 84 asersi bersama metrik). MySQL run akhir: lulus |
| `NegotiationOpsLogTest` (2) | 2 gagal, log tidak ditulis | OK 2 tes / 19 asersi (MariaDB). MySQL run akhir: lulus |

**Data yang belum dapat diperoleh dan batas ukur.**

- Belum ada data produksi atau staging karena flag belum menyala, jadi angka bisnis baru tersedia setelah pemakaian nyata.
- Waktu dihitung kalender penuh (bukan jam kerja).
- Thread pra-audit hanya punya baseline, sehingga lama giliran sebelum rilis tidak terukur.
- Durasi relay hanya terukur pada worker yang memuat listener ini.
- `wait_seconds` beresolusi detik (`createdAt` payload).

## Regresi akhir (MySQL 9351)

`DB_PORT=9351 NEGOTIATION_CONCURRENCY_ROUNDS=1 php vendor/bin/phpunit tests/Feature/Negotiation tests/Unit/Negotiation tests/Feature/Procurement/ProcurementFeaturesAndReconcileTest.php tests/Feature/Procurement/QuotationReviewInvariantTest.php` menghasilkan **203 tes, 2237 asersi, 199 lulus, 1 error, 3 gagal**. Keempatnya ada di tes Wave 2 Codex yang sedang dikerjakan, dan juga gagal di baseline awal sesi ini sebelum perubahan Claude:

- `NegotiationEvidenceExportTest`: route `negotiations.evidence.store` belum terdaftar.
- `ConversationGridTest` ×2: 500, `Column 'response_due_date' in field list is ambiguous` pada subquery grid (`ConversationGridBuilder`).
- `NegotiationSecurityTest`: ekspektasi `ValidateCsrfToken` pada registry route.

Regresi chat `--filter='Conversation|ChatDrawer|InternalNote|ParticipantAccess|Unread'`: 78 tes, 76 lulus. Dua yang gagal adalah `ConversationGridTest` yang sama. `ConversationUnreadCountTest`, `ParticipantAccessTest`, dan isolasi catatan internal lulus dengan hunk `markVisibleRead` baru.

Pemeriksaan lain: `php -l` semua file PHP yang disentuh lulus; Pint `--test` lulus (dua file baru milik Claude diformat Pint); `git diff --check` tanpa error dari file Claude; `graphify update .` exit 0.

## Temuan integrasi

1. **Race, sudah diperbaiki di file Codex (perlu ditinjau Codex).**
   - Gejala: `Conversation::markVisibleRead()` menjalankan `UPDATE messages … WHERE EXISTS (conversations … forUser)`. Pernyataan itu mengambil next-key lock di `messages`, lalu shared lock di baris `conversations`. Urutannya kebalikan dari writer (`ConversationMessageIdempotency`: lock conversation, lalu INSERT messages), sehingga writer terkena deadlock di MariaDB 11.4 (MySQL tidak terkena pada 10 ronde).
   - Perbaikan: id dipilih lewat SELECT biasa, lalu UPDATE berdasarkan primary key dalam chunk 500. Semantik (pesan terlihat, bukan milik pembaca, `read_at` null, sampai `through`) tidak berubah.
   - Codex dipersilakan meninjau hunk ini sebagai pemilik NEG-13.
2. **Kegagalan Wave 2 Codex** di atas (`ConversationGridBuilder` ambigu, route evidence, ekspektasi CSRF) belum selesai di working tree. Bukan dari perubahan Claude.
3. **Manifest `AppServiceProvider`**: tiga `Event::listen` + dua import (lihat bagian File). Tidak ada hunk lain untuk route, console, atau menu.
4. **`dlq:replay` dan relay**: `ReplayPolicy` belum mengenal `RelayNegotiationEvent`, jadi replay perlu `--force-raw`. Panduan menjelaskan ini. Bila ingin replay tanpa force, tambahkan kebijakan khusus di `ReplayPolicy` (pemilik Queue/DLQ).
5. **Observasi, belum diverifikasi**: `NegotiationExpiryService::expireThread()` dan `NegotiationThread::lockReason()` membaca baris sebelum mengambil lock (snapshot REPEATABLE READ). Kasus tepi award vs expire di luar enam skenario belum diuji. Skenario (d) dan (e) lulus.
6. `.env.example` menyalakan `NEGOTIATION_WORKSPACE_ENABLED` dan `COUNTER_OFFER_ENABLED`, sedangkan default config adalah `false`. Panduan menegaskan bahwa ini template lokal, bukan keputusan produksi.
7. **Inbox percakapan timeout setelah baseline, sudah diperbaiki di file Codex (perlu ditinjau Codex).**
   - Gejala: sesudah `negotiations:baseline --execute` di DB lokal (4.520 thread baru, hanya 8 yang punya percakapan), `purchasing.conversations.grid-data` membutuhkan 88 detik, dan browser memutusnya pada 25 detik (`net::ERR_ABORTED`).
   - Penyebab: subquery `neg` di `ConversationGridBuilder::response()` mengevaluasi flag terkunci dan approver untuk seluruh `negotiation_threads`, baik di query count maupun query data. Kondisi `a.quotation_id = X OR a.quotation_item_id IN (…)` juga membuat indeks `pr_item_awards` tidak terpakai.
   - Perbaikan: subquery dibatasi ke thread milik percakapan yang terlihat oleh user (`forUser`), karena thread lain memang tidak pernah ter-join. `OR` dipecah menjadi dua `EXISTS` yang memakai indeks. Hasilnya 0,08 detik pada data yang sama.
   - Regresi: `ConversationGridTest` menambah tes bahwa award menurunkan prioritas dan thread tanpa percakapan diabaikan. Hasil: 5/5 lulus. `InternalNoteIsolationTest` dan `GridFirstFlushW1PagesTest` juga lulus.
   - Produksi: baseline wajib dijalankan sebelum flag menyala, jadi tanpa perbaikan ini inbox akan timeout segera setelah rilis.

## Penyimpangan

- Polling `innodb_trx` sengaja 150 ms karena InnoDB hanya menyegarkan cache I_S bila tidak dibaca selama 100 ms. Polling lebih cepat membekukan snapshot sehingga penantang yang menunggu tidak pernah terlihat.
- Ekspektasi ekor audit (b) diperbaiki di tes: counter v4 sesudah hold v3 adalah `counter_sent`, bukan `counter_replaced`. Perilaku produk benar.
- Log 409 dan relay memakai channel JSON `queue` yang sudah ada (tanpa perubahan `config/logging.php`).
- RED `NegotiationReconcileTest` tidak direkam (lihat tabel).

## Verifikasi yang tertunda

- Staging: `migrate:status`, `menu:sync`, `negotiations:baseline` dry-run lalu `--execute`, `procurement:reconcile` tanpa temuan, `verify-audit`, uji rollback flag (langkah di panduan §10). Belum ada akses, jadi dicatat untuk operator.
- CI `deep` di MySQL 8.0 dan MariaDB 11.4 untuk working tree terintegrasi.
- Hosting: TLS, enkripsi disk/backup, worker `default` terpisah yang mendengarkan `NEGOTIATION_QUEUE`, dan penyimpanan kunci audit terpisah dari backup.
- Full suite repository belum dijalankan. Yang dijalankan hanya suite Negotiation, chat, dan reconcile di atas.

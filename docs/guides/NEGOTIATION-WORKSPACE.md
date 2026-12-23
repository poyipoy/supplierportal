# Panduan Operasi Ruang Negosiasi Penawaran Impor

Panduan ini untuk operator rilis, admin portal, dan penyedia hosting. Isinya pengaturan dan pemeliharaan Ruang Negosiasi (thread negosiasi per quotation Impor, versi penawaran, counter-offer, approval, audit HMAC, dan relay notifikasi). Rencana dan keputusan desain ada di [IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md](../plans/IMPLEMENTATION-PLAN-NEGOTIATION-CHAT-WORKSPACE-20261217.md), terutama §8 (rilis dan rollback). Keberadaan migrasi atau langkah di panduan ini tidak membuktikan bahwa langkah itu sudah dijalankan di staging atau produksi.

## 1. Komponen yang perlu diketahui operator

| Komponen | Letak | Catatan |
|---|---|---|
| Flag dan konfigurasi | `config/negotiation.php`, env `NEGOTIATION_*` | Lihat §2 |
| Pengaturan approval | Admin → `admin.negotiation-settings.edit` (`/admin/negotiation-settings`) | Hanya role `admin`, wajib konfirmasi password, setiap perubahan wajib alasan |
| Kunci audit | env `NEGOTIATION_AUDIT_KEY`, `NEGOTIATION_AUDIT_KEY_ID`, `NEGOTIATION_AUDIT_PREVIOUS_KEYS` | Lihat §3 |
| Snapshot awal | `php artisan negotiations:baseline` | Dry-run dulu, lalu `--execute` (§5) |
| Verifikasi rantai audit | `php artisan negotiations:verify-audit` | Terjadwal 02:45 WIB (§6) |
| Kedaluwarsa | `php artisan negotiations:expire-due` | Terjadwal setiap 15 menit. Penegakan tidak bergantung padanya (dihitung saat dibaca) |
| Relay notifikasi | job `App\Jobs\RelayNegotiationEvent` di antrean `NEGOTIATION_QUEUE` (default `default`) | Tabel `jobs` adalah outbox (ADR-06). Lihat §7 |
| Metrik | `php artisan negotiations:metrics` | Read-only (§8) |
| Rekonsiliasi | `php artisan procurement:reconcile` | Key `negotiation_*` (§8) |

## 2. Flag dan konfigurasi

| Env | Default di `config/negotiation.php` | Arti |
|---|---|---|
| `NEGOTIATION_WORKSPACE_ENABLED` | `false` | Ruang negosiasi (tampilan baru). Mati = tampilan lama |
| `NEGOTIATION_COUNTER_OFFER_ENABLED` | `false` | Counter-offer terstruktur. Mati = counter yang sedang berjalan tetap dapat dijawab lewat formulir revisi karena quotation sudah `revision_requested` |
| `NEGOTIATION_REALTIME_SIGNAL_ENABLED` | `true` | Sinyal Pusher (tanpa isi). Mati = klien jatuh ke polling |
| `NEGOTIATION_DEFAULT_RESPONSE_DAYS` | `3` | Batas jawab counter bawaan (hari kalender, minimal 1) |
| `NEGOTIATION_QUEUE` | `default` | Antrean relay. **Harus didengarkan worker** (§7) |
| `NEGOTIATION_AUDIT_KEY`, `NEGOTIATION_AUDIT_KEY_ID`, `NEGOTIATION_AUDIT_PREVIOUS_KEYS` | kosong | Kunci HMAC audit (§3) |

`.env.example` menyalakan workspace dan counter agar lingkungan lokal langsung dapat dipakai. Itu template, bukan keputusan produksi. Di produksi, flag baru dinyalakan **setelah** NEG-28 (uji konkurensi), NEG-29 (keamanan), dan NEG-32 (browser) lolos dan setelah uji rollback flag di staging (§10).

Setiap perubahan env diikuti `php artisan config:cache` dan restart worker (`php artisan queue:restart`, atau tunggu siklus `--max-time` worker Cron selesai).

## 3. Kunci audit HMAC dan rotasinya

Setiap event negosiasi ditulis ke `negotiation_audit_events` sebagai rantai HMAC per thread, dengan kolom `hash_key_id` yang menyebut kunci yang dipakai. Tanpa kunci yang sah, aksi mengikat di produksi **gagal tertutup**, dan saat boot muncul peringatan `NEGOTIATION_AUDIT_KEY and NEGOTIATION_AUDIT_KEY_ID must be configured in production`.

**Membuat kunci pertama**

1. Buat rahasia acak 32 byte di mesin operator, misalnya `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
2. Isi `NEGOTIATION_AUDIT_KEY=<rahasia>` dan `NEGOTIATION_AUDIT_KEY_ID=<id pendek tetap>`, misalnya `prod-2026-12`. ID tidak rahasia dan tercatat pada setiap event.
3. Simpan rahasia di password manager atau secret store perusahaan, **terpisah** dari backup database. Jangan menaruhnya di repo, tiket, chat, atau log.
4. `php artisan config:cache`, lalu jalankan `php artisan negotiations:verify-audit`.

**Rotasi** (berkala atau saat kunci diduga bocor)

1. Pindahkan pasangan lama ke `NEGOTIATION_AUDIT_PREVIOUS_KEYS`, dalam format JSON `{"prod-2026-12":"<rahasia lama>"}` atau `prod-2026-12:<rahasia lama>`. Beberapa kunci lama dipisahkan koma.
2. Isi `NEGOTIATION_AUDIT_KEY` / `_KEY_ID` dengan kunci dan ID baru. **ID baru wajib berbeda.**
3. `php artisan config:cache`, restart worker, lalu `php artisan negotiations:verify-audit`. Event lama diverifikasi dengan kunci lama melalui `hash_key_id`, event baru dengan kunci baru.
4. **Jangan pernah menghapus kunci lama dari `PREVIOUS_KEYS`** selama event bertanda ID itu masih ada. Tanpa kunci itu, verifikasi melaporkan `missing_audit_key` dan rantai lama tidak dapat dibuktikan lagi.

Bila kunci bocor: rotasi seperti di atas, catat waktu rotasi, dan perlakukan event yang ditandatangani kunci lama setelah waktu dugaan bocor sebagai butuh pemeriksaan manual. Kebocoran kunci memungkinkan pemalsuan rantai, tetapi tidak memberi akses ke data.

## 4. Pengaturan approval (K-01, K-05, K-06)

Default sementara sampai pemilik bisnis memutuskan: approval **nonaktif** (K-01), persetujuan mengikat **tidak** meminta password ulang (K-05), dan **tidak ada** persetujuan otomatis dalam toleransi (K-06).

Bila approval akan dipakai, isian di halaman Admin → Pengaturan Negosiasi adalah:

- **Aktif** (`is_enabled`).
- **Batas IDR** (`threshold_idr`): penawaran yang disepakati di atas batas ini masuk `PENDING_APPROVAL`.
- **Approver** (`approver_user_ids`, maksimal 50): user Purchasing aktif yang didaftarkan Admin. Pengaju tidak dapat menyetujui pengajuannya sendiri (ADR-10).
- **Alasan** (wajib, maksimal 1.000 karakter), dicatat bersama perubahan.

Mematikan approval tidak menghapus pengajuan yang sedang `PENDING_APPROVAL`. Pengajuan itu tetap diputus atau dikembalikan lewat alurnya sendiri.

## 5. Baseline quotation lama

Quotation non-draft yang sudah ada sebelum rilis R2 belum punya thread. `negotiations:baseline` membuat thread dengan versi v1 berjenis `baseline` dari isi quotation saat ini. Prosesnya per quotation, dalam transaksi dengan urutan lock PR → PR item → quotation, maksimal tiga percobaan saat deadlock. Quotation yang sudah punya thread dilewati, sehingga perintah aman diulang.

```powershell
php artisan negotiations:baseline            # dry-run: "Dry run: N quotation(s) need an initial snapshot."
php artisan negotiations:baseline --execute  # membuat snapshot
php artisan procurement:reconcile            # negotiation_quotation_without_thread_count harus 0
php artisan negotiations:verify-audit
```

Thread baseline dikeluarkan dari metrik siklus (tidak ada waktu mulai nyata) dan dihitung terpisah sebagai `baseline_threads_excluded`.

## 6. Verifikasi rantai audit

```powershell
php artisan negotiations:verify-audit                 # semua thread
php artisan negotiations:verify-audit --thread=<id atau hashid>
php artisan negotiations:verify-audit --json
```

Perintah ini read-only. Exit code `0` berarti tidak ada rantai rusak, `1` berarti ada thread `broken` (seq pertama yang rusak atau versi penawaran yang hash-nya tidak cocok disebut di output). Jadwal 02:45 WIB menjalankannya setiap malam.

Bila ada yang rusak: jangan mengedit `negotiation_audit_events` atau `negotiation_offer_versions` (keduanya append-only). Amankan backup terakhir, bandingkan baris yang disebut dengan backup itu, periksa apakah ada perubahan SQL langsung atau kunci yang hilang dari `PREVIOUS_KEYS`, lalu eskalasikan sebagai insiden integritas.

## 7. Worker antrean, relay, dan DLQ

Relay mengirim notifikasi dan sinyal setelah setiap aksi negosiasi atau pesan. Satu aksi menghasilkan tepat satu job relay, termasuk approval yang menulis dua pesan (T07). Job masuk tabel `jobs` dalam transaksi yang sama dengan aksinya, jadi aksi yang di-rollback tidak meninggalkan relay.

**Worker.** Worker cadangan di `routes/console.php` hanya mendengarkan `default,imports,exports`. Bila `NEGOTIATION_QUEUE` diganti ke nama lain tanpa worker baru, notifikasi negosiasi berhenti **tanpa error**. Ekspor panjang pada worker yang sama juga menunda notifikasi. Pakai topologi tiga worker di [CPANEL-PERFORMANCE-RUNTIME.md](CPANEL-PERFORMANCE-RUNTIME.md) §5.2 dengan worker `default` terpisah, dan biarkan `NEGOTIATION_QUEUE=default`.

**Memantau.**

- `php artisan procurement:reconcile` → `negotiation_relay_jobs_stale_count` menghitung job relay yang masih di `jobs` lebih dari 15 menit. Nilai di atas 0 berarti worker tidak berjalan atau tidak mendengarkan antrean itu.
- `php artisan dlq:inspect --class=RelayNegotiationEvent` (atau `--stats`) untuk relay yang gagal permanen.
- Log JSON `storage/logs/queue-*.log`: baris `negotiation.relay_finished` (§9).

**Relay gagal.** Relay memakai backoff bawaan dan tiga percobaan. Yang tetap gagal masuk `failed_jobs`. Kebijakan `dlq:replay` (`ReplayPolicy`) belum mengenal kelas relay, jadi replay memerlukan `--force-raw`. Notifikasi relay memakai event key deterministik, sehingga pengiriman ulang menggantikan notifikasi yang sama dan tidak menggandakannya.

```powershell
php artisan dlq:inspect --class=RelayNegotiationEvent
php artisan dlq:replay --class=RelayNegotiationEvent --force-raw                                   # dry-run
php artisan dlq:replay --class=RelayNegotiationEvent --force-raw --execute --reason="<alasan>" --operator="<nama>"
```

Jangan memakai `queue:retry`. Pesan dan versi penawaran sudah tersimpan saat relay gagal. Yang hilang hanya notifikasi/sinyal, dan klien tetap mendapatkannya lewat polling.

## 8. Metrik dan rekonsiliasi (NEG-31)

```powershell
php artisan negotiations:metrics                                    # bulan berjalan + dua bulan sebelumnya
php artisan negotiations:metrics --from=2026-11-01 --to=2026-12-31 --json
php artisan procurement:reconcile --json
```

Keduanya hanya menjalankan SELECT, dan tes memastikan tidak ada statement tulis.

**`negotiations:metrics`** per bulan bisnis (Asia/Jakarta):

| Field | Arti |
|---|---|
| `agreed_threads`, `baseline_threads_excluded` | Thread yang mencapai `deal_agreed` pada bulan itu. Thread baseline dihitung terpisah dan tidak masuk siklus, putaran, atau selisih |
| `cycle_hours` | Median dan p90 (interpolasi linear) dari versi pertama sampai `deal_agreed` |
| `rounds` | Jumlah versi `SUPPLIER` selain `baseline` per thread yang disepakati: median, p90, total |
| `turn_hours.BUYER/SUPPLIER/APPROVER` | Lama giliran per sisi dari rantai audit. Giliran dihitung pada bulan berakhirnya, giliran yang masih terbuka tidak dihitung |
| `amount_change.<mata uang>` | Total versi pertama vs versi yang disepakati, hanya bila keduanya bermata uang sama. Tidak pernah dijumlahkan lintas mata uang. `amount_change_excluded_currency` menghitung yang dikeluarkan |
| `expired` | Jumlah event `offer_expired` |
| `awarded_without_agreed` | Thread yang belum `AGREED` tetapi quotation-nya sudah punya award atau PO, dihitung sekali pada bulan award/PO pertama. Dilaporkan terpisah, bukan dianggap belum selesai |

**Batas pengukuran.** Waktu berasal dari `created_at` versi dan `occurred_at` audit, bukan jam kerja. Akhir pekan dan libur ikut terhitung. Thread yang dibuat sebelum audit aktif hanya punya baseline, sehingga lama giliran sebelum rilis tidak dapat dihitung. Data produksi belum ada sebelum flag dinyalakan, jadi baseline angka bisnis baru tersedia setelah beberapa minggu pemakaian.

**`procurement:reconcile`**, key negosiasi (harus 0 setelah baseline):

| Key | Arti |
|---|---|
| `negotiation_tables_present` | `false` sebelum migrasi negosiasi dijalankan. Key lain tidak muncul |
| `negotiation_thread_status_mismatch_count` | Status thread tidak cocok dengan status quotation |
| `negotiation_quotation_without_thread_count` | Quotation non-draft tanpa thread (jalankan baseline) |
| `negotiation_offer_version_drift_count` | `current_offer_version` ≠ versi terbesar |
| `negotiation_supplier_hash_mismatch_count` | `content_hash` versi supplier terakhir ≠ isi quotation saat ini, artinya quotation diubah di luar jalur negosiasi |
| `negotiation_relay_jobs_stale_count` | Job relay lebih dari 15 menit di `jobs` |

Temuan bukan nol diperiksa per kasus. Reconcile tidak memperbaiki apa pun.

## 9. Log JSON operasional

Kedua baris berikut ditulis ke channel `queue` (`storage/logs/queue-*.log`, JSON, retensi `QUEUE_LOG_DAYS`). Isinya hanya ID, versi, role, nama route, dan durasi. Isi pesan, catatan, harga, dan payload request tidak pernah ditulis.

- `negotiation.offer_version_conflict`: setiap 409. Field: `route`, `thread_id`, `expected_offer_version`, `current_offer_version`, `actor_id`, `actor_role`, `status`. Lonjakan 409 berarti banyak pengguna bertindak atas versi yang sudah usang. Itu perilaku yang disengaja (ADR-03), tetapi patut dilihat bila terus naik.
- `negotiation.relay_finished`: setiap eksekusi relay. Field: `uuid`, `outcome` (`processed`/`exception`), `duration_ms`, `wait_seconds` (antre sejak dibuat), `attempt`, `queue`, `connection`, `entity_type`, `entity_id`.

## 10. Backup, rilis, staging, dan rollback

**Backup.** Tabel negosiasi (`negotiation_threads`, `negotiation_offer_versions`, `negotiation_offer_version_lines`, `negotiation_audit_events`, `negotiation_settings`, `quotation_revision_drafts`, `conversation_participants`, `messages`) ikut backup database biasa. Kunci audit **tidak** ada di database: backup tanpa kunci (atau tanpa `PREVIOUS_KEYS`) masih dapat dipulihkan, tetapi rantainya tidak dapat diverifikasi. Simpan kunci dan backup secara terpisah. Enkripsi disk dan backup serta TLS diverifikasi bersama penyedia hosting.

**Langkah setiap rilis yang memuat migrasi** (§8 rencana), mula-mula di staging hasil restore backup produksi:

1. Backup database dan file.
2. `php artisan migrate:status`, lalu `php artisan migrate --force` (hanya di staging atau produksi pada jendela rilis, bukan di database lokal aplikasi).
3. `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache`, `php artisan menu:sync`.
4. Restart worker.
5. `php artisan negotiations:baseline`, lalu `--execute` (rilis R2 dan yang memuat quotation baru tanpa thread).
6. `php artisan procurement:reconcile` tanpa temuan baru, dan `php artisan negotiations:verify-audit` lulus.
7. CI `deep` hijau di MySQL 8.0 dan MariaDB 11.4.
8. Uji rollback flag di staging: matikan `NEGOTIATION_WORKSPACE_ENABLED` dan `NEGOTIATION_COUNTER_OFFER_ENABLED`, `config:cache`, pastikan tampilan lama bekerja dan counter yang sedang berjalan masih dapat dijawab lewat formulir, lalu nyalakan kembali.

**Rollback** (ringkasan §8 rencana):

| Rilis | Rollback |
|---|---|
| R1 (NEG-01–04) | Kembalikan kode. Tabel draf boleh tetap ada |
| R2 (NEG-05–11 + baseline) | Kembalikan kode. Tabel versi dan audit dibiarkan. Setelah maju lagi, jalankan `procurement:reconcile` karena versi yang lahir saat kode lama berjalan tidak tercatat |
| R3 (NEG-12–21) | Matikan `NEGOTIATION_COUNTER_OFFER_ENABLED`. Approval tetap nonaktif |
| R4 (NEG-22–27) | Matikan `NEGOTIATION_WORKSPACE_ENABLED` |
| R5 (NEG-28–33) | Seperti R3 dan R4 |

## 11. Insiden: catatan internal bocor ke supplier

Mematikan `NEGOTIATION_WORKSPACE_ENABLED` **tidak cukup**, karena visibilitas ditegakkan di query yang dipakai tampilan lama maupun baru. Langkahnya:

1. Admin → Pemeliharaan Portal: aktifkan pemeliharaan modul `import.chat` (memblokir `conversations.*` dan `supplier.conversations.*` untuk semua role non-admin).
2. Perbaiki penyebabnya, lalu uji `InternalNoteIsolationTest` dan `ParticipantAccessTest`.
3. Nonaktifkan pemeliharaan modul.

## 12. Uji konkurensi (NEG-28)

`tests/Feature/Negotiation/NegotiationConcurrencyTest.php` (testsuite `Serial`) menjalankan dua sampai lima proses PHP nyata dengan koneksi database masing-masing melalui `tests/Support/negotiation-concurrency-worker.php`. Pemegang lock ditahan tepat sebelum COMMIT, atau sebelum INSERT pertama ke tabel tertentu (`hold_before`), sampai `information_schema.innodb_trx` menunjukkan penantang sedang menunggu lock. Dengan cara ini urutan kejadian deterministik, bukan bergantung pada timing.

Jalankan pada instans MySQL dan MariaDB **privat** yang berisi database `adasi_portal_test` hasil migrasi. Jangan memakai database aplikasi, dan jangan menjalankan dua suite pada instans yang sama secara bersamaan:

```powershell
$env:DB_PORT = "<port instans privat>"; $env:NEGOTIATION_CONCURRENCY_ROUNDS = "10"
php vendor/bin/phpunit tests/Feature/Negotiation/NegotiationConcurrencyTest.php
```

`NEGOTIATION_CONCURRENCY_ROUNDS` default 10. Nilai 1 cukup untuk pemeriksaan cepat. Satu putaran penuh delapan tes memakan waktu kira-kira 3 menit per engine.

## 13. Daftar perintah operator

| Kapan | Perintah |
|---|---|
| Sekali sebelum flag nyala | Buat dan simpan kunci audit (§3), isi env, `config:cache` |
| Setiap rilis | Langkah §10 |
| Setelah R2 / quotation lama | `negotiations:baseline`, lalu `--execute` |
| Harian (terjadwal) | `negotiations:verify-audit` 02:45 WIB. Periksa exit code dan log scheduler |
| Setiap 15 menit (terjadwal) | `negotiations:expire-due` |
| Mingguan / saat ada keluhan notifikasi | `procurement:reconcile`, `dlq:inspect --class=RelayNegotiationEvent` |
| Bulanan | `negotiations:metrics --json`, arsipkan hasilnya |
| Rotasi kunci | §3 |
| Kebocoran catatan internal | §11 |

# Handoff Gemini Wave 1: Ruang Negosiasi ADASI (NEG-19 sampai NEG-22)

Status jalur implementasi Gemini Wave 1 selesai di working tree lokal pada `c:\laragon\www\adasi_portal_supplier`. Bagian milik Codex (`ConversationMessageService`, controller, presenter, policy, registry, switch view ber-flag di controller, dan locale inti `negotiation.php`) serta bagian milik Claude (`OfferVersionRecorder` / aksi domain keputusan / counter / expiry / approval / award) belum diubah oleh Gemini dan siap menerima pemasangan hook dan mount kontrak di bawah ini.

## Ringkasan Status per ID

| ID | Status | File Gemini | Baseline / RED / GREEN | Build / Lint / JS / Browser Aktual | Kontrak Hook & Mount | Penyimpangan | Verifikasi Tertunda |
|---|---|---|---|---|---|---|---|
| **NEG-19** | Selesai bagian Gemini (siap integrasi hook Codex & Claude) | `app/Jobs/RelayNegotiationEvent.php`, `app/Contracts/Queue/IdentifiesQueueEntity.php`, `app/Support/NotificationDomain.php`, `config/notification_preferences.php`, `lang/en/notifications.php`, `lang/id/notifications.php`, `tests/Feature/Negotiation/NegotiationOutboxTest.php` | Baseline: `NotificationDeliveryTest` + `NotificationConversationMuteTest` 27 lulus (155 asersi). RED: `NegotiationOutboxTest` gagal `Class "App\Jobs\RelayNegotiationEvent" not found`. GREEN: `NegotiationOutboxTest` 7 lulus, bersama `NotificationDeliveryTest` (10), `NotificationConversationMuteTest` (17), `TranslationParityTest` (3) pada total 49 lulus (67.782 asersi). | Pint `--test` lulus pada semua file PHP Gemini setelah `pint` fix akhir. `git diff --check` lulus (exit 0). Browser: tidak berlaku langsung untuk job antrean. | Enqueue statis `RelayNegotiationEvent::enqueueForAudit`, `enqueueForMessage`, `enqueueLegacyQuotationAction`; T07 memakai satu relay dengan `$secondaryAuditEvent` (rincian di bagian Kontrak Hook). | Driver `sync` diizinkan khusus `app()->environment('testing')` kecuali `$strictDatabase = true` agar suite lama `phpunit.xml` (`QUEUE_CONNECTION=sync`) tidak gagal sebelum switch koneksi per test; konfigurasi non-database (`redis`), `after_commit !== false`, atau beda koneksi DB tetap ditolak dengan `RuntimeException`. | Pemasangan hook di writer Codex & service Claude; uji integrasi HTTP endpoint riil lintas-agen sesudah integrasi; sinkronisasi hitungan tetap di test lama `NotificationCategoryOrderTest` (`48`) & `UserNotificationPreferencesTest` (`51`) sesuai penutupan Wave 1. |
| **NEG-20** | Selesai bagian Gemini | `app/Events/NegotiationSignal.php`, `app/Jobs/RelayNegotiationEvent.php`, `resources/views/layouts/app.blade.php`, `resources/js/workspace-shell.js`, `resources/js/workspace-shell-core.js`, `tests/Feature/Negotiation/NegotiationSignalTest.php`, `tests/js/workspace-shell.test.mjs` | RED: `NegotiationSignalTest` gagal pada rendering `.negotiation.signal` & kelas belum ada; `workspace-shell.test.mjs` gagal `forwardSignalToFrames` belum diekspor. GREEN: `NegotiationSignalTest` 4 lulus (termasuk Pusher aktif, mati, kunci kosong, dan `BroadcastException` fallback); JS `forwardSignalToFrames` 1 lulus (baseline `workspace-shell.test.mjs` penuh mencatat 1 kegagalan pra-ada pada baris 738 aturan pane shortcuts di luar perubahan ini). | Pint lulus; `git diff --check` lulus; `npm.cmd run build` & `view:cache` lulus; pengecekan `app.blade.php` terverifikasi untuk kondisi Pusher nonaktif (`null`), salah konfigurasi (kunci kosong), dan aktif (`pusher` + `@auth`). Eksekusi Pusher server cloud asli tidak dijalankan di lokal. | Channel privat tetap `App.Models.User.{id}` tanpa tambahan `routes/channels.php`; event `.negotiation.signal` memicu `adasi:negotiation-signal` & `adasi:negotiation-signal-state` di `window` serta meneruskan ke iframe hidup via `AdasiWorkspaceShell.broadcastNegotiationSignal`. | Tidak ada penambahan channel baru. Ditambahkan event DOM `adasi:negotiation-signal-state` pada `state_change`/`error` Pusher agar client `sync.js` langsung menurunkan interval polling saat koneksi terputus. | Uji integrasi end-to-end dengan worker Echo & endpoint Pusher sungguhan pada QA terisolasi / NEG-32. |
| **NEG-21** | Selesai bagian Gemini (lazy modules siap Wave 2) | `resources/js/negotiation/state.js`, `resources/js/negotiation/send-queue.js`, `resources/js/negotiation/sync.js`, `resources/js/negotiation/workspace.js`, `resources/js/app.js`, `tests/js/negotiation-sync.test.mjs`, `tests/js/negotiation-send-queue.test.mjs`, `tests/js/app-lazy-modules.test.mjs` | Baseline `app-lazy-modules.test.mjs` 6 lulus. RED: 2 file JS baru `ERR_MODULE_NOT_FOUND`. GREEN: `negotiation-sync.test.mjs` + `negotiation-send-queue.test.mjs` 10 lulus (`state`, cursor 130 pesan `50+50+30`, interval `60s`/`5s`/`30s`, jitter backoff `<=60s`, `AbortController`, outbox `adasi_chat_draft_outbox_{user}_{conv}`, penolakan internal/lampiran/aksi mengikat, reconnect, swap teardown); `app-lazy-modules.test.mjs` 6 lulus. | `npm.cmd run build` lulus (`6.18s`); `public/build/manifest.json` membuktikan `resources/js/negotiation/workspace.js` berada di `dynamicImports` sebagai `assets/workspace-D7ER8wo0.js` (`16.55 kB`) dan tidak ada pada `imports` statis `app-Bfuv78ej.js`. | `window.AdasiNegotiationWorkspace` (`mount`, `unmount`, `boot`, `getController`, `getOfferVersion`) dan teardown otomatis pada event `adasi:server-tabs:before-swap` (rincian di bagian Kontrak Mount Wave 2). | CSS workspace diimpor dari `resources/css/app.css` alih-alih diimpor langsung di `workspace.js` agar pengujian Node ESM (`node --test`) dapat mengeksekusi modul JS secara langsung tanpa loader CSS; chunk JS tetap terpisah penuh sebagai modul lazy. | Integrasi langsung dengan controller Wave 1/Wave 2 (endpoint search, comparison, composer, drawer) setelah Codex mengaktifkan view ber-flag. |
| **NEG-22** | Selesai bagian Gemini (view siap dipasang Codex di controller) | `resources/views/conversations/workspace.blade.php`, `resources/css/negotiation-workspace.css`, `resources/css/app.css`, `app/Providers/AppServiceProvider.php`, `lang/en/negotiation_workspace.php`, `lang/id/negotiation_workspace.php`, `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php` | RED: 5 test render gagal `View [conversations.workspace] not found.`, sementara `flag_off` 1 lulus. GREEN: `NegotiationWorkspaceRenderTest` 6 lulus (`en`/`id` buyer, isolasi HTML supplier, PO tanpa thread, flag-off view lama, 77 asersi), bersama `TranslationParityTest` & `BusinessTimeGuardTest` dalam run 49 lulus. | `npm.cmd run build` lulus; `php artisan view:cache` lulus; `text-contrast.test.mjs` (9/9) & `flush-surface-css.test.mjs` (9/9) & `app-lazy-modules.test.mjs` (6/6) lulus semua (33/33 suite JS terkait + 1/1 `forwardSignalToFrames`). Pada `button-governance.test.mjs` & `modern-web-guidance-guardrails.test.mjs` global terdapat 6 kegagalan pra-ada pada file di luar ruang lingkup (`purchasing/comparison`, `purchasing/quotations/show`, `profile/notifications`, `admin/menu-access`, `ga/claims`, `purchasing/po/show`) dan 0 pelanggaran pada file Gemini. Browser live route belum dijalankan. | Mount DOM: `[data-negotiation-workspace]`, `[data-negotiation-actions-mount]`, `[data-negotiation-search-mount]`, `[data-negotiation-composer-mount]`, `[data-negotiation-comparison-mount]`, `[data-negotiation-attachments-mount]`, `[data-negotiation-participants-mount]` (buyer-only), `[data-negotiation-drawer-mount]`, serta JSON `[data-negotiation-workspace-config]`. | Kunci terjemahan workspace ditempatkan pada domain terpisah `lang/{en,id}/negotiation_workspace.php` (bukan `lang/{en,id}/negotiation.php` milik Codex) agar terhindar dari konflik edit paralel sambil menjaga `TranslationParityTest` 100% hijau. | Pemasangan switch `NegotiationFeatures::workspaceEnabled()` di `Purchasing\ConversationController` dan `Supplier\ConversationController` oleh Codex; QA browser demo, aksesibilitas pembaca layar, dan uji beban pada NEG-32. |

## Kontrak Enqueue Atomik NEG-19 (Untuk Codex & Claude)

Semua pemanggilan dilakukan **di dalam transaksi `DB::transaction(...)` yang sama tepat sebelum commit** dan menghapus pemanggilan `NotificationService::send(...)` / `DB::afterCommit(...)` ganda di service produsen.

### 1. API Publik `App\Jobs\RelayNegotiationEvent`

- `RelayNegotiationEvent::enqueueForAudit(NegotiationAuditEvent $auditEvent, ?NegotiationAuditEvent $secondaryAuditEvent = null, ?Message $message = null, ?Conversation $conversation = null, ?User $actor = null, ?string $locale = null): self`
  - **Aturan T07 (wajib satu relay):** kirim `auditEvent: $dealAgreedAudit`, `secondaryAuditEvent: $approvalGrantedAudit`, beserta `$decisionMessage` dan `$actor` dalam satu panggilan `enqueueForAudit(...)`. Hanya satu row `jobs` yang masuk transaksi.
  - Resolusi event preferensi otomatis:
    - `counter_sent`, `revision_requested` -> `negotiation.counter`
    - `approval_requested` -> `negotiation.approval` (buyer `OWNER`/`APPROVER`/`can_decide` aktif saja, tidak pernah ke supplier)
    - `offer_expired` -> `negotiation.expired`
    - `offer_submitted`, `deal_agreed`, `deal_rejected`, `award_released`, `approval_granted` -> `negotiation.response`
  - `eventKey` deterministik: `negotiation:audit:{$auditEvent->id}` (dedup UUIDv5 per penerima pada `NotificationService`).

- `RelayNegotiationEvent::enqueueForMessage(Message $message, ?NegotiationAuditEvent $auditEvent = null, ?User $actor = null, ?string $locale = null): self`
  - Untuk `ConversationMessageService` saat mengirim pesan `external` atau catatan `internal`.
  - Jika `$message->visibility === 'internal'`, job otomatis membatasi penerima hanya pada peserta `BUYER` yang lolos `$conversation->activeParticipant($user)`, membuang isi/preview pesan sepenuhnya dari payload notifikasi maupun sinyal, dan tidak pernah mengirim `SystemNotification` atau `NegotiationSignal` ke supplier.
  - Jika `$auditEvent` tidak dikirim, `eventKey` deterministik memakai `conversation.message_created:{$message->id}` dan mempertahankan event `conversation.message_created` yang sudah mendukung `mutable_subject => 'conversation'`.

- `RelayNegotiationEvent::enqueueLegacyQuotationAction(Quotation $quotation, string $action, ?User $actor = null, ?Conversation $conversation = null, ?NegotiationAuditEvent $auditEvent = null, ?NegotiationAuditEvent $secondaryAuditEvent = null, ?Message $message = null, ?string $locale = null): self`
  - Untuk wrapper legacy review penawaran / quick-action yang belum selalu memiliki `NegotiationAuditEvent` (misalnya `revision_requested`, `accepted`, `rejected`, `negotiation_message`).

### 2. Bentuk Referensi Serialisasi Job & DLQ

Job hanya menyimpan ID skalar (tanpa model Eloquent di payload antrean) pada queue `NegotiationFeatures::queue()` dengan `after_commit = false`, `tries = 3`, `failOnTimeout = true`, trait `RetriesWithBackoff`, dan middleware `[new ClassifyJobFailure]`:

- Properti konstruktor: `?int $conversationId`, `?int $auditEventId`, `?int $messageId`, `?int $secondaryAuditEventId`, `?int $actorId`, `string $locale`, `?string $legacyQuotationAction`, `?int $quotationId`.
- Implementasi `IdentifiesQueueEntity::queueEntity()` menandai `entity_type = 'conversation'` (`$conversationId`) atau `'negotiation_thread'` (`$auditEventId`) dan `entity_key` (`audit:{id}` / `message:{id}` / `legacy:{action}:{quotationId}`) ke `QueuePayloadMeta` & `failed_jobs`.

### 3. Lokasi Pemasangan yang Diminta ke Pemilik

- **Codex:**
  - `ConversationMessageService`: ganti pengiriman notifikasi langsung pada penulis pesan eksternal, catatan internal, quick action, serta wrapper review quotation lama menjadi panggilan `RelayNegotiationEvent::enqueueForMessage(...)` / `enqueueForAudit(...)` / `enqueueLegacyQuotationAction(...)` di dalam transaksi DB.
  - `Purchasing\ConversationController` & `Supplier\ConversationController`: pasang branch view `conversations.workspace` saat `NegotiationFeatures::workspaceEnabled()` aktif, kirim variabel opsional `$negotiationThread`, `$negotiationState`, `$messages`, `$participants`, `$offerVersions` (atau `$conversation` saja karena view memiliki fallback pembacaan relasi dan tetap menyaring `visibility !== 'internal'` untuk supplier).
- **Claude:**
  - `OfferVersionRecorder` / alur submit quotation supplier & service domain keputusan / counter / expiry / approval / award: pasang `RelayNegotiationEvent::enqueueForAudit(...)` di dalam transaksi DB dan hapus `DB::afterCommit(fn () => $this->notify(...))` langsung agar tidak terjadi notifikasi ganda.

## Kontrak Signal & Mount Wave 2 (`NEG-20`, `NEG-21`, `NEG-22`)

### 1. Payload Signal §5.4 (`App\Events\NegotiationSignal`)

Disiarkan immediate (`ShouldBroadcastNow`) melalui `PrivateChannel("App.Models.User.{$recipientUserId}")` dengan nama event `.negotiation.signal`. Kegagalan broadcaster ditangkap di `RelayNegotiationEvent::broadcastSignals()` (log warning saja, job tetap sukses). Payload JSON persis:

```json
{
  "v": 1,
  "conversation": "<conversation_hashid>",
  "negotiation": "<thread_hashid_or_null>",
  "last_message_id": 123,
  "offer_version": 2,
  "status": "COUNTERED",
  "occurred_at": "2026-12-18T02:00:00Z"
}
```

### 2. Kontrak Mount JS Workspace (`window.AdasiNegotiationWorkspace`)

Modul dimuat lazy oleh `resources/js/app.js` hanya jika elemen `[data-negotiation-workspace]` hadir di DOM. Konfigurasi dibaca dari tag `<script type="application/json" data-negotiation-workspace-config>` di dalam root workspace.

API controller yang dikembalikan oleh `mount(rootEl, overrides)` dan `getController(rootEl)`:

- Identitas & peran:
  - `root`: elemen root `[data-negotiation-workspace]`
  - `role`: `'purchasing'` atau `'supplier'`
  - `conversationId`: string hashid percakapan
  - `negotiationId`: string hashid thread atau `null`
- `endpoints` (object beku; endpoint internal pembeli tidak pernah dicetak ke HTML supplier):
  - `latestUrl`, `olderUrl`, `messagesUrl`, `stateUrl`, `versionsUrl`, `compareUrl`, `searchUrl`, `attachmentsUrl`, `decisionsUrl`, `revisionRequestsUrl`, `participantsUrl`
- `mounts` (target DOM per subkomponen Wave 2):
  - `actionsMount` (`[data-negotiation-actions-mount]`)
  - `comparisonMount` (`[data-negotiation-comparison-mount]`, tidak dirender pada thread PO tanpa negosiasi)
  - `composerMount` (`[data-negotiation-composer-mount]`, switcher kanal `[data-negotiation-channel-switch]` hanya dirender jika buyer berwenang `noteInternal`)
  - `searchMount` (`[data-negotiation-search-mount]`)
  - `attachmentsMount` (`[data-negotiation-attachments-mount]`)
  - `participantsMount` (`[data-negotiation-participants-mount]`, hanya dirender pada buyer)
  - `drawerMount` (`[data-negotiation-drawer-mount]`)
  - `timeline`, `scrollContainer`, `scrollAnchor`, `newIndicator`, `newIndicatorCount`, `syncStatus`
- Method sinkronisasi, antrean kirim, callback, dan versi:
  - `getOfferVersion(): number|null` (juga tersedia via `window.AdasiNegotiationWorkspace.getOfferVersion(rootEl)`)
  - `getState(): object` (snapshot state terkloning beserta guard monoton `offer_version`)
  - `syncNow({ includeState?: boolean }): Promise<{ ok: boolean }>`
  - `queueExternalMessage(body: string, clientMessageId?: string): Promise<object>` (menyimpan teks eksternal saja di key `adasi_chat_draft_outbox_{userId}_{conversationId}`, otomatis dibersihkan regex `/^adasi_chat_draft_/` saat logout; melempar Error untuk pesan `internal`, lampiran, dan aksi mengikat)
  - `onMessagesUpdated(callback: (messages, snapshot) => void): () => void`
  - `onStateUpdated(callback: (snapshot) => void): () => void`
  - `destroy(): void` dan `unmount(rootEl): boolean` (terpanggil otomatis saat `adasi:server-tabs:before-swap` pada container induk)

## Log Verifikasi Pasca Edit Terakhir

Semua pemeriksaan di bawah dijalankan setelah edit akhir:

1. **Pint:** `php vendor/bin/pint --test ...` pada seluruh 13 file PHP Gemini lulus (`{"tool":"pint","result":"passed"}`).
2. **Whitespace & Diff:** `git diff --check` pada seluruh file Gemini lulus (exit `0`); seluruh file teredit diverifikasi hanya membawa penambahan/perubahan milik Wave 1 terhadap salinan `.orig` di scratchpad.
3. **PHPUnit Serial (adasi_portal_test):**
   `php artisan test tests/Feature/Negotiation/NegotiationOutboxTest.php tests/Feature/Negotiation/NegotiationSignalTest.php tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php tests/Feature/NotificationDeliveryTest.php tests/Feature/NotificationConversationMuteTest.php tests/Unit/TranslationParityTest.php tests/Unit/Architecture/BusinessTimeGuardTest.php --compact --no-ansi`
   -> **49 passed (67782 assertions)**, Duration `88.83s`.
4. **JavaScript & Build:**
   - `node --test tests/js/negotiation-sync.test.mjs tests/js/negotiation-send-queue.test.mjs tests/js/app-lazy-modules.test.mjs tests/js/text-contrast.test.mjs tests/js/flush-surface-css.test.mjs` -> **33 passed, 0 failed**.
   - `node --test --test-name-pattern="forwardSignalToFrames" tests/js/workspace-shell.test.mjs` -> **1 passed, 0 failed**.
   - `npm.cmd run build` -> lulus (`6.18s`), menghasilkan chunk lazy `public/build/assets/workspace-D7ER8wo0.js` (`16.55 kB`).
   - `php artisan view:cache` -> `Blade templates cached successfully.`

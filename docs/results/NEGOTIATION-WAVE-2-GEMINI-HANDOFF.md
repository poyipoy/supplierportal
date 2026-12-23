# Handoff Gemini Wave 2: Ruang Negosiasi ADASI (NEG-23 sampai NEG-26 dan NEG-32)

Status jalur implementasi Gemini Wave 2 (`NEG-23`, `NEG-24`, `NEG-25`, `NEG-26`, dan `NEG-32`) selesai di working tree lokal pada `c:\laragon\www\adasi_portal_supplier`. Kontrak mount Wave 1, integrasi timeline Codex, serta isolasi file antar-agen dipertahankan tanpa menyentuh file milik Codex (`app/Http/Controllers/*`, `NegotiationPresenter`, `routes/web.php`, `lang/*/negotiation.php`, `resources/views/partials/chat-drawer.blade.php`) maupun Claude (`app/Services/Negotiation/*`), tanpa mengubah `resources/css/app.css`, `.env`, atau database aplikasi.

## 1. Ringkasan Status per ID

| ID | Status | File Gemini | RED -> GREEN | Build / Lint / JS / PHP / Browser Aktual | Kontrak & Integrasi | Penyimpangan | Verifikasi Tertunda |
|---|---|---|---|---|---|---|---|
| **NEG-23** | Selesai | `resources/js/negotiation/format.js`, `resources/js/negotiation/compare.js`, `resources/js/negotiation/workspace.js`, `resources/views/conversations/workspace.blade.php`, `resources/css/negotiation-workspace.css`, `lang/{en,id}/negotiation_workspace.php`, `tests/js/negotiation-compare.test.mjs`, `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php` | RED: `negotiation-compare.test.mjs` gagal `ERR_MODULE_NOT_FOUND`. GREEN: 4/4 tes `negotiation-compare.test.mjs` lulus (delta BCMath non-warna, null vs unavailable, offer card + jump, pagination + only-changed default + abort stale request + structural add/remove); `NegotiationWorkspaceRenderTest` 8/8 lulus (`en`/`id`). | `npm.cmd run build` lulus (`workspace-r-LQXqAW.js` 90.18 kB lazy chunk); `php artisan view:cache` lulus; Pint lulus; browser Chromium memverifikasi offer card v2, tabel compare v1..v2 & v1..v20 di dalam `.neg-table-scroll[tabindex="0"]`, `onlyChangedDefaultChecked=true`, `pageOverflowPx=0`. | `createOfferCardElement`, `mountNegotiationComparison`, SSR offer card jump `[data-negotiation-compare-jump]`. | `NegotiationPresenter::version()` belum menyertakan `id` primary key (hanya `offer_version`), sehingga `workspace.blade.php` menyertakan `id` pada payload SSR versi dan `workspace.js` memakai pemetaan `offer_version` -> `version.id === negotiation_offer_version_id` -> fallback pola `vN` (lihat Manifest ke Codex). `number_format` pada total versi SSR Wave 1 diganti `$regionalFormatter->number(...)` dan namespace kelas diperbaiki ke `App\Services\RegionalDisplayFormatter`. | Opsional: penambahan `'id' => $version->id` di `NegotiationPresenter::version()` oleh Codex untuk pemetaan tepat pada versi yang baru tiba via polling tanpa fallback teks. |
| **NEG-24** | Selesai | `resources/js/negotiation/dialogs.js`, `resources/views/conversations/partials/_negotiation_dialogs.blade.php`, `resources/views/conversations/workspace.blade.php`, `resources/css/negotiation-workspace.css`, `lang/{en,id}/negotiation_workspace.php`, `tests/js/negotiation-dialogs.test.mjs`, `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php` | RED: `negotiation-dialogs.test.mjs` gagal `ERR_MODULE_NOT_FOUND`. GREEN: 4/4 tes `negotiation-dialogs.test.mjs` lulus (UUID v4 stabil untuk retry isi sama, regenerasi saat payload berubah/dibuka ulang, pencegahan submit ganda, fokus awal Cancel + Escape, 409 mengganti tombol utama ke pembanding sambil mempertahankan draf, jaringan putus cek `/state` dahulu tanpa antre offline, kunci qty legacy tanpa `weight_per_unit`). | `adasi-modal.test.mjs` 7/7 lulus; `NegotiationWorkspaceRenderTest` memastikan `<dialog data-neg-dialog>` bebas `role="dialog"`/`aria-modal` dan buyer-only dialog tidak pernah dirender ke supplier; browser Chromium memverifikasi counter v2, respond `accept_counter` v3, autofocus Cancel + Escape restore focus pada Accept, lalu konfirmasi Accept -> `AGREED`. | Memakai `AdasiModal`, `<dialog class="ui-native-dialog">`, `<x-ui.date-picker>`, izin server `permissions.*`, dan header `Idempotency-Key`. | File `dialogs.js` (820 baris) sedikit melampaui ambang lunak 800 baris karena menyatukan seluruh state machine dialog negosiasi (counter, revision, respond, accept, reject, approval) beserta tabel baris counter dan guard 409/jaringan dalam satu modul kohesif. | Pengujian alur approval (`approve`/`return`/`withdraw`) di browser dengan pengaturan threshold Admin aktif belum dijalankan dalam skenario demo E2E (cakupan backend lulus 12/12 di `NegotiationApprovalTest`, frontend diuji di `negotiation-dialogs.test.mjs`). |
| **NEG-25** | Selesai (kontrak siap dipakai Codex di NEG-27) | `resources/js/negotiation/composer.js`, `resources/js/negotiation/participants.js`, `resources/js/negotiation/workspace.js`, `resources/views/conversations/workspace.blade.php`, `resources/css/negotiation-workspace.css`, `lang/{en,id}/negotiation_workspace.php`, `tests/js/negotiation-composer.test.mjs`, `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php` | RED: `negotiation-composer.test.mjs` gagal `ERR_MODULE_NOT_FOUND`. GREEN: 4/4 tes `negotiation-composer.test.mjs` lulus (draf teks & file terpisah per kanal, catatan internal tidak masuk `localStorage`, integrasi `AdasiUnsaved`, IME guard `isComposing`/`keyCode===229`/`compositionend`, isolasi dua root workspace+drawer, peserta last `OWNER` terlindungi, supplier bebas markup radio kanal). | `NegotiationWorkspaceRenderTest` memastikan HTML supplier tidak memuat `[data-channel-option="internal"]` maupun `[data-negotiation-participants-mount]`; browser Chromium memverifikasi pengiriman eksternal & internal, `localStorage_leak=false`, `enabledRemoveButtonsForSingleOwner=0`, dan isolasi supplier 100%. | `mountNegotiationComposer`, `unmountNegotiationComposer`, `getNegotiationComposer`, `window.AdasiNegotiationComposer`, dan `window.AdasiNegotiationWorkspace.mountComposer` (rincian di Bagian 2). | Saat NEG-32 live QA, ditemukan `createNegotiationSendQueue` belum meneruskan `onAuthExpired`/`onPermanentFailure` ke status composer dan `AdasiSessionSync`; keduanya telah disambungkan di `workspace.js` dan `composer.js` (`showStatus`). | Integrasi `mountNegotiationComposer` ke `resources/views/partials/chat-drawer.blade.php` oleh Codex (`NEG-27`). |
| **NEG-26** | Selesai | `resources/js/negotiation/search.js`, `resources/js/negotiation/workspace.js`, `resources/views/conversations/workspace.blade.php`, `resources/css/negotiation-workspace.css`, `lang/{en,id}/negotiation_workspace.php`, `tests/js/negotiation-search.test.mjs`, `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php` | RED: `negotiation-search.test.mjs` gagal `ERR_MODULE_NOT_FOUND`. GREEN: 3/3 tes `negotiation-search.test.mjs` lulus (`TreeWalker` `<mark>` bebas XSS/innerHTML, debounce 300ms, `AbortController`, navigasi cursor, `429 Retry-After`, keyword tidak masuk URL, tab lampiran tautan same-origin + label format diperiksa + lompat ke pesan); `NegotiationWorkspaceRenderTest` memverifikasi search supplier mengembalikan `total = 0` untuk kata kunci catatan internal. | Browser Chromium memverifikasi pencarian `LOAD-NEEDLE-OLD-0042` pada thread 2.000 pesan: memuat halaman lama otomatis (`1301` pesan), 1 `<mark class="neg-search-mark">`, keyword tidak ada di URL frame maupun top shell (`false`), dan pencarian `LOAD-INTERNAL-SECRET` oleh supplier mengembalikan `No matching messages` (`markCount = 0`). | `mountNegotiationSearch`, `mountNegotiationAttachments`, `highlightElementText`, `clearTextHighlights`, filter tanggal lampiran memakai `<x-ui.date-picker>`. | Filter lampiran tidak menulis kata kunci pencarian ke URL; hanya query pencarian disimpan di state memori komponen sesuai guardrail §NEG-26. | Uji unduh file biner nyata di tab Lampiran pada server demo tidak disertakan dalam seeder 2.000 pesan (endpoint dan policy lulus di `MessageAttachmentVisibilityTest`, UI teruji di `negotiation-search.test.mjs`). |
| **NEG-32** | Selesai bagian lokal terisolasi (tercatat batas staging/Pusher/NEG-27) | `UI-REDESIGN-RESULT/NEGOTIATION-WORKSPACE-QA-RESULT.md`, perbaikan bug temuan QA di `resources/js/negotiation/sync.js`, `resources/js/negotiation/workspace.js`, `resources/js/negotiation/composer.js`, `tests/js/negotiation-sync.test.mjs` | QA live menemukan bug nyata pada `sync.js` mode polling (pesan `counter_accepted` tidak memicu refresh `/state`); diperbaiki + ditambah tes regresi di `negotiation-sync.test.mjs` (lulus). | Chromium 149 Playwright (2 konteks terpisah Buyer `127.0.0.1:8099` & Supplier `localhost:8098` pada DB demo terisolasi `adasi_neg_w2_demo_77d7`, dihapus usai QA): alur penuh `v1 -> counter v2 -> accept_counter v3 -> accept -> AGREED -> PO/12/2026/001` + `2` Award + audit HMAC valid; **0 console error** dan **0 page error** pada alur normal; polling latency Pusher mati `3,728.4 ms`; `axe-core` WCAG 2.2 AA **0 pelanggaran** (Buyer & Supplier); `content-visibility: auto` Tab focus lolos; `prefers-reduced-motion` `0s`; overflow `0px` pada `1366x768`, `390x844` (light/dark), dan `320x568` (zoom 400%); offline/reconnect `1` kirim tanpa duplikat; 419 membuka modal sesi & menjaga outbox. | Laporan lengkap di `UI-REDESIGN-RESULT/NEGOTIATION-WORKSPACE-QA-RESULT.md`. | Subagent MCP Chrome DevTools terblokir (`Could not find DevToolsActivePort` dan daftar tool MCP tidak mengekspos navigasi/klik), sehingga QA browser dijalankan langsung memakai Chromium 149 Playwright + `axe-core` yang sudah terpasang lokal tanpa menambah package. | Target p95 `< 300 ms` di staging (lokal PHP built-in server: `state` p95 `346.2 ms`, `latest` p95 `250.0 ms`); latensi sinyal Pusher aktif `< 2 s`; integrasi browser drawer `NEG-27` setelah Codex menyambungkan composer ke drawer; pembaca layar fisik (NVDA/JAWS/VoiceOver). |

## 2. Kontrak Mount & Teardown Composer untuk Codex (`NEG-27` Drawer)

Modul `resources/js/negotiation/composer.js` dirancang terisolasi per elemen root (`WeakMap`) sehingga workspace penuh dan chat drawer dapat hidup bersamaan di halaman yang sama tanpa saling menimpa draf, file, radio button ID, atau dirty guard.

### Akses API

- ESM import (untuk modul bundle):
  ```js
  import {
      mountNegotiationComposer,
      unmountNegotiationComposer,
      getNegotiationComposer,
  } from './negotiation/composer.js';
  ```
- Global bridge (tersedia setelah chunk `workspace.js` dimuat, atau lewat dynamic import):
  - `window.AdasiNegotiationComposer.mount(rootEl, options)`
  - `window.AdasiNegotiationComposer.unmount(rootEl)`
  - `window.AdasiNegotiationComposer.getController(rootEl)`
  - `window.AdasiNegotiationWorkspace.mountComposer(rootEl, options)` / `unmountComposer(rootEl)`

### Opsi `mountNegotiationComposer(rootEl, options)`

| Opsi | Tipe | Wajib | Keterangan |
|---|---|---|---|
| `role` | `'purchasing' \| 'supplier'` | Ya | Supplier tidak pernah menerima markup radio kanal internal atau banner internal. |
| `userId` | `number \| string` | Ya | Digunakan untuk namespace key draf eksternal `adasi_chat_draft_text_{userId}_{conversationId}`. |
| `conversationId` | `string` | Ya | Hashid percakapan aktif; mengganti percakapan via `setConversation(...)` otomatis mereset kanal ke `'external'`. |
| `partnerName` | `string` | Opsional | Nama mitra untuk label radio `"To :name"` dan tombol `"Send to :name"`. |
| `sendUrl` | `string` | Ya | Endpoint POST `conversations.messages.store`. |
| `canMessage` | `boolean` | Opsional | Default `true`; jika `false` menampilkan status read-only dan menonaktifkan kirim. |
| `canNoteInternal` | `boolean` | Opsional | Hanya aktif jika `role === 'purchasing' && canNoteInternal === true`. |
| `sendQueue` | `SendQueueController \| null` | Opsional | Instans `createNegotiationSendQueue(...)` untuk teks eksternal tanpa lampiran. Catatan internal dan lampiran tidak pernah masuk `sendQueue` / `localStorage`. |
| `labels` | `Record<string, string>` | Opsional | Override label terjemahan (`lang/{en,id}/negotiation_workspace.php` kunci `composer.*`). |
| `unsavedGuard` | `AdasiUnsaved \| null` | Opsional | Default `window.AdasiUnsaved`; mendaftarkan sumber dirty untuk draf eksternal dan internal, otomatis dibersihkan pada `destroy()`. |
| `onMessageSent` | `(payload) => void` | Opsional | Dipanggil sesudah pesan terkirim atau masuk antrean. |
| `onAuthExpired` | `(response) => void` | Opsional | Dipanggil pada HTTP `401`/`419` (sesudah `notifySessionExpired`). |
| `onDraftStateChange` | `(isDirty: boolean) => void` | Opsional | Dipanggil saat status draf/lampiran berubah. |

### Metode Controller yang Dikembalikan

- `getChannel()` / `setChannel('external' | 'internal')`
- `getDraft(channel?)` / `setDraft(channel, text)` / `clearDraft(channel?)`
- `getFiles(channel?)` / `setFiles(channel, files)`
- `hasUnsavedDraft()`
- `showStatus(message, { showRetry = false })`
- `submit()`
- `setConversation({ role, userId, conversationId, partnerName, sendUrl, canMessage, canNoteInternal, sendQueue })` (untuk drawer yang berpindah antar percakapan tanpa remount DOM; selalu mereset kanal ke `'external'` dan menyimpan draf terpisah per percakapan)
- `destroy()` (melepas semua event listener, dirty source, dan entri `WeakMap`)

## 3. Manifest Permintaan Kecil ke Codex (Jika Diperlukan)

1. **`NegotiationPresenter::version()` (`app/Support/Negotiation/NegotiationPresenter.php`):** Opsional namun disarankan menambahkan `'id' => $version->id` pada array versi agar `workspace.js` dapat mencocokkan `message.negotiation_offer_version_id` secara eksak untuk versi baru hasil polling tanpa fallback pencocokan string `vN`.
2. **Drawer `NEG-27` (`resources/views/partials/chat-drawer.blade.php`):** Saat menyambungkan composer bersama, pastikan tombol aksi mengikat (counter/accept/reject/respond/approval) di drawer tetap berupa tautan membuka ruang negosiasi penuh (tidak mengeksekusi aksi mengikat di dalam drawer sesuai §NEG-27).

## 4. Hasil Pengujian, Build, dan Lint Aktual

### Pengujian JS (`node --test`)
- Suite negosiasi + guardrail terkait (57 tes): **57 lulus, 0 gagal** (`1.60 s`):
  - `tests/js/negotiation-compare.test.mjs` (4/4)
  - `tests/js/negotiation-dialogs.test.mjs` (4/4)
  - `tests/js/negotiation-composer.test.mjs` (4/4)
  - `tests/js/negotiation-search.test.mjs` (3/3)
  - `tests/js/negotiation-sync.test.mjs` (7/7, termasuk tes regresi polling state refresh baru)
  - `tests/js/negotiation-send-queue.test.mjs` (4/4)
  - `tests/js/negotiation-timeline-render.test.mjs` (1/1)
  - `tests/js/app-lazy-modules.test.mjs` (6/6)
  - `tests/js/text-contrast.test.mjs` (8/8)
  - `tests/js/flush-surface-css.test.mjs` (9/9)
  - `tests/js/adasi-modal.test.mjs` (7/7)
- Suite governance & shell global (`button-governance.test.mjs`, `modern-web-guidance-guardrails.test.mjs`, `workspace-shell.test.mjs`): **74 lulus, 7 gagal**; seluruh 7 kegagalan berada di file pra-ada di luar lingkup Gemini (**0 pelanggaran pada file Gemini**):
  - `button-governance.test.mjs`: `purchasing/comparison/_price_indicators.blade.php:57`, `purchasing/quotations/show.blade.php:78`, `profile/notifications.blade.php:535`.
  - `modern-web-guidance-guardrails.test.mjs`: `admin/menu-access/{_audit_dialog,_left_pane,_tree_pane}.blade.php` (`10px`/`11px`, `tw:font-medium`), `ga/claims/partials/claim-extras.blade.php` (`tw:font-medium`), `purchasing/po/show.blade.php` (`<progress>`).
  - `workspace-shell.test.mjs:740`: aturan CSS hover pane shortcut pra-ada pada HEAD (tercatat di baseline Wave 1).

### Pengujian PHP (`adasi_portal_test`, serial)
- `TestingEnvironmentDatabaseSafetyTest` (2) + `NegotiationWorkspaceRenderTest` (8, `en`/`id`, flag-off, flag-on, PO tanpa thread, Wave 2 offer cards/dialogs/isolasi supplier + isolasi search supplier) + `TranslationParityTest` (3) + `BusinessTimeGuardTest` (2): **15 lulus (68.489 asersi), 0 gagal** (`57.55 s`).
- Kontrak backend terkait (`NegotiationReadContractTest`, `CounterOfferTest`, `NegotiationDecisionTest`, `NegotiationApprovalTest`, `MessageAttachmentVisibilityTest`, `ParticipantAccessTest`, `InternalNoteIsolationTest`, `ConversationReadPathTest`): run pertama menghasilkan 45 lulus dan 1 gagal (`CounterOfferTest:162` saat proses PHPUnit agen lain sempat berjalan); pengulangan terisolasi `CounterOfferTest --filter=accepting_the_counter` **1 lulus (17 asersi)** sehingga total kontrak terkait 46/46 lulus.
- Kegagalan pra-ada baseline Wave 1 (`MaintenanceModuleRegistryTest` pada `grid-record-detail.show`) tidak disembunyikan dan tetap tercatat sebagai baseline lama di luar lingkup file Gemini.

### Build, Lint, Diff, dan Scratchpad
- `npm.cmd run build`: lulus (`8.62 s`, peringatan ukuran chunk Vite untuk `adasi-ag-grid` yang sudah ada). `public/build/manifest.json` membuktikan `resources/js/negotiation/workspace.js` hanya berada pada `dynamicImports` (`assets/workspace-r-LQXqAW.js`, `90.18 kB` / gzip `27.58 kB`) dan tidak masuk `imports` statis `app.js`.
- `php artisan view:cache`: lulus.
- `php vendor/bin/pint --test` pada `tests/Feature/Negotiation/NegotiationWorkspaceRenderTest.php`, `lang/en/negotiation_workspace.php`, `lang/id/negotiation_workspace.php`: `passed`.
- `git diff --check` pada seluruh file Gemini: lulus (exit 0).
- `resources/css/app.css`: tidak diubah pada Wave 2 (tetap utuh `542,008` byte dengan `@import "./negotiation-workspace.css";`).
- Salinan awal ketujuh file yang dimodifikasi dicadangkan di scratchpad sebelum pengeditan dan dibandingkan terhadap hasil akhir.
- Flag produksi tetap nonaktif sesuai §5.5 dan §8.

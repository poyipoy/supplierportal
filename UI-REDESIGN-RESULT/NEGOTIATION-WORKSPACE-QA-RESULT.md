# NEG-32 Browser, Accessibility, Resilience, and Load QA Result

Date: `2026-12-21`
Scope: ADASI Negotiation Chat Workspace Wave 2 (`NEG-23`, `NEG-24`, `NEG-25`, `NEG-26`, `NEG-32`)

## 1. Execution Summary and Environment

- **Isolated demo database:** Temporary MySQL 8.0.30 schema `adasi_neg_w2_demo_77d7` (migrated via `php artisan migrate --force`, synced via `php artisan menu:sync`, seeded with synthetic demo actors and threads, then dropped immediately after QA). Neither `adasi_portal` nor `adasi_portal_test` was modified, and `.env` was not edited.
- **Process-scoped feature flags:** `NEGOTIATION_WORKSPACE_ENABLED=true`, `NEGOTIATION_COUNTER_OFFER_ENABLED=true`, `BROADCAST_CONNECTION=null` (Pusher off), `QUEUE_CONNECTION=database`, `SSO_LOGIN_ENABLED=false`, synthetic `NEGOTIATION_AUDIT_HMAC_KEY`.
- **Two isolated browser origins and contexts:**
  - Buyer context: `http://127.0.0.1:8099` (`buyer.demo@adasi.test`)
  - Supplier context: `http://localhost:8098` (`supplier.demo@adasi.test`)
- **Browser engine:** `Chromium 149.0.7827.55` via pre-installed local Playwright (`C:\laragon\bin\python\python-3.10\python.exe`) with local `node_modules/axe-core/axe.min.js`. Workspace rendered inside the live Infor-style shell (`iframe[name="workspace-frame-initial"]`).
- **Chrome DevTools MCP note:** Initial delegation to the Chrome DevTools MCP browser subagent returned `BLOCKED` (`Could not find DevToolsActivePort for chrome at C:\Users\BAHRIALGI\AppData\Local\Google\Chrome\User Data\DevToolsActivePort`, and the subagent's registered MCP tool list did not expose navigation/click tools). Full real-browser execution therefore ran on pre-installed local Chromium 149 Playwright with zero new packages added.

## 2. Click-by-Click Interaction Log

| # | Actor | Selector / Action | Verified Outcome |
|---|---|---|---|
| 1 | Buyer | `button[type="submit"]` on `http://127.0.0.1:8099/` | Logged in as `buyer.demo@adasi.test`, redirected to workspace shell `/v1/ADSI_DEV/934f47ee-06a4-4f2d-a619-e7cf35e9d91b` |
| 2 | Supplier | `button[type="submit"]` on `http://localhost:8098/` | Logged in as `supplier.demo@adasi.test`, redirected to workspace shell `/v1/ADSI_DEV/934f47ee-06a4-4f2d-a619-e7cf35e9d91b` |
| 3 | Buyer | `[role="tab"][aria-controls*="participants"]` | Participants panel visible; `Demo Buyer` listed; `enabledRemoveButtonsForSingleOwner = 0` (last OWNER protected) |
| 4 | Buyer | `[data-neg-composer-submit]` (external) | Sent `E2E-PING-BUYER-TO-SUPPLIER`; rendered in Buyer timeline |
| 5 | Buyer | `input[data-channel-option="internal"]` -> `[data-neg-composer-submit]` | Sent internal note `E2E-INTERNAL-SECRET-BUYER`; rendered with internal badge; `localStorage_leak = false` |
| 6 | Buyer | `[data-neg-action="counter"]` | Opened native `<dialog data-neg-dialog="counter">` (`open = true`, zero `role="dialog"`/`aria-modal`) |
| 7 | Buyer | `dialog[data-neg-dialog="counter"] [data-neg-submit]` | Updated line 1 to USD `2.20/kg` and terms `TT 45 Days`; version badge updated to `v2`; `[data-negotiation-offer-card="2"]` rendered |
| 8 | Supplier | Opened Supplier E2E workspace (`localhost:8098`) | Saw `E2E-PING-BUYER-TO-SUPPLIER` and `v2` card; zero occurrences of `DEMO-INTERNAL-MARGIN-ONLY-ADASI`, `E2E-INTERNAL-SECRET-BUYER`, `[data-channel-option="internal"]`, `[data-negotiation-participants-mount]`, `dialog[data-neg-dialog="counter"]`, or `dialog[data-neg-dialog="accept"]` |
| 9 | Supplier | `[role="tab"][aria-controls*="comparison"]` | Compared `v1` vs `v2`: `onlyChangedDefaultChecked = true`, `.neg-table-scroll[tabindex="0"]` present, `rowCount = 5`, `pageOverflowPx = 0` |
| 10 | Buyer -> Supplier | `[data-neg-composer-submit]` (`POLL-LATENCY-PROBE-1`, Pusher off) | Appeared automatically in Supplier Chromium context without reload in `3,728.4 ms` (`3.73 s`) |
| 11 | Supplier | `[data-neg-action="accept_counter"]` -> `dialog[data-neg-dialog="respond"] [data-neg-submit]` | Accepted counter `v2`; version advanced to `v3` (`SUBMITTED`, Buyer's turn) |
| 12 | Buyer | `[data-neg-action="accept"]` -> `Escape` | Buyer received `v3` automatically via polling (`sync.js` state refresh); Accept dialog focused `BUTTON[data-neg-cancel]` (`activeIsCancel = true`, zero forbidden ARIA); `Escape` closed dialog without committing and restored focus to `[data-neg-action="accept"]` |
| 13 | Buyer | `[data-neg-action="accept"]` -> `dialog[data-neg-dialog="accept"] [data-neg-submit]` | Confirmed acceptance of `v3`; status badge updated to `Agreed`, `versionBadge = v3`, `[data-negotiation-completed-banner]` visible |
| 14 | Buyer | `[data-ui-modal-open="#generatePoModal"]` -> `#directConfirmPortOfDischarge` -> `#generatePoSubmit` | Created `PurchaseOrder` `PO/12/2026/001` (`POs = 1`), `2` `PrItemAward` rows, `59` atomic outbox `jobs`, and valid HMAC audit chain on E2E thread (`php artisan negotiations:verify-audit` reported E2E thread valid) |
| 15 | Buyer | `[data-neg-search-input]` (`LOAD-NEEDLE-OLD-0042` on 2,000-msg thread) | Found `1 / 1`, loaded older pages (`renderedMessagesAfterJump = 1301`), rendered 1 `<mark class="neg-search-mark">` (`LOAD-NEEDLE-OLD-0042`), `keywordInFrameUrl = false`, `keywordInTopUrl = false`, elapsed `6,280.6 ms` |
| 16 | Buyer | `[data-compare-from-select]=1`, `[data-compare-to-select]=20` | Both selects populated with 20 versions (`v1`..`v20`); rendered 6 changed rows in `992.0 ms` |
| 17 | Supplier | `[data-neg-search-input]` (`LOAD-INTERNAL-SECRET` on 2,000-msg thread with 40 internal notes) | Returned `No matching messages`, `markCount = 0`, `htmlLeaksInternal = false` |
| 18 | Buyer | `[data-neg-composer-submit]` (`offline = true` -> `offline = false`) | External `OFFLINE-QUEUE-TEST-MSG` persisted in `adasi_chat_draft_outbox_1_avMzGbXE5PZlYjpLm1yNA3BK7d9kWxV6noD42NeO`; on reconnect flushed once (`deliveredCount = 1`, `stillQueuedInOutbox = false`) |
| 19 | Buyer | `[data-neg-composer-submit]` with expired CSRF token (`419`) | Opened `<dialog open data-session-expired-modal>`, kept `DRAFT-SURVIVES-419-EXT` in outbox, kept internal note out of `localStorage` (`false`), displayed `Your session has expired. Please sign in again.` with Retry visible |

## 3. Console and Page Errors

- **Normal E2E, load, comparison, search, and accessibility flows:**
  - `console_errors_normal`: **0**
  - `page_errors_normal`: **0**
- **Intentional fault-injection phase (offline emulation and forced CSRF 419):**
  - 3 expected browser network error logs captured strictly while `offline = true` or CSRF meta token was intentionally invalidated:
    1. `Failed to load resource: net::ERR_INTERNET_DISCONNECTED` (`.../messages/latest?after_id=2002`)
    2. `Failed to load resource: the server responded with a status of 429 (Too Many Requests)` (`.../session/status?passive=1` during rapid reconnect probe)
    3. `Failed to load resource: the server responded with a status of 419 (unknown status)` (`POST .../messages` with synthetic invalid CSRF token)

## 4. Measured Performance and Load Results (2,000 Messages, 20 Versions)

All timings below were measured locally on Windows Laragon PHP 8.2.30 built-in server + MySQL 8.0.30 against isolated DB `adasi_neg_w2_demo_77d7`. **Staging targets are NOT claimed as verified.**

| Metric | Measurement Method | Measured Value (Local Demo) | Reference Target (Staging / Plan) | Status |
|---|---|---|---|---|
| Initial load (2,000-msg / 20-ver thread) | Navigation Timing inside workspace iframe | `domContentLoaded = 546 ms`, `loadEventEnd = 562 ms`, initial rendered DOM messages = `50` | Paginated initial render | Verified (local) |
| Search + older-page jump to msg #42 | `time.perf_counter()` from typing `LOAD-NEEDLE-OLD-0042` until `<mark class="neg-search-mark">` rendered (`1301` msgs loaded) | `6,280.6 ms` | Debounce + multi-page older jump without URL leak | Verified (local) |
| Compare `v1` vs `v20` | `time.perf_counter()` from opening Comparison tab through `v1`/`v20` table render (`6` rows) | `992.0 ms` | Server-paginated versions + BCMath compare | Verified (local) |
| Live message appearance (Pusher OFF / polling) | Wall-clock `perf_counter` delta from Buyer click submit (`127.0.0.1:8099`) until DOM text rendered in separate Supplier Chromium context (`localhost:8098`) without reload | `3,728.4 ms` (`3.73 s`) | Proposed guideline `< 7 s` without signal | Measured (local) |
| `negotiations.state` (20 sequential samples) | 20 sequential authenticated `fetch()` calls via `performance.now()` inside Chromium on 2,000-msg / 20-ver thread (HTTP 200) | min `139.5 ms`, p50 `209.1 ms`, p95 `346.2 ms`, max `449.4 ms` | Staging target p95 `< 300 ms` | Measured locally (above 300 ms on single-thread PHP built-in server; **staging unverified**) |
| `conversations.messages.latest?after_id=1950` (20 sequential samples) | 20 sequential authenticated `fetch()` calls via `performance.now()` inside Chromium on 2,000-msg / 20-ver thread (HTTP 200) | min `150.2 ms`, p50 `174.2 ms`, p95 `250.0 ms`, max `297.8 ms` | Staging target p95 `< 300 ms` | Measured locally (**staging unverified**) |
| Live message appearance (Pusher ON / signal) | Not executed (no live Pusher credentials in local environment) | Not measured | Proposed guideline `< 2 s` with signal | **Unverified** |

## 5. Accessibility, Reduced Motion, and Responsive / 400% Zoom Reflow

- **`axe-core` WCAG 2.2 AA (`wcag2a`, `wcag2aa`, `wcag21aa`, `wcag22aa`):**
  - Buyer workspace: **0 violations**, 31 passed rules.
  - Supplier workspace: **0 violations**, 31 passed rules.
- **ARIA and native dialog semantics:**
  - `h1Count = 1`, `roleLogCount = 1`, `ariaLiveCount = 15`.
  - All 5 buyer native `<dialog data-neg-dialog>` elements have **zero** `role="dialog"` and **zero** `aria-modal`.
  - Accept dialog receives initial focus on Cancel (`autofocus`) and returns focus to `[data-neg-action="accept"]` on `Escape`.
- **`content-visibility: auto` Tab reachability:**
  - `deferredGroupCount = 1` (`.neg-timeline-group--deferred` on older day groups; latest day group eager).
  - Off-screen focusable control (`"Compare with v18"`) inside `.neg-timeline-group--deferred` received focus cleanly (`deferredControlFocusable = true`) and real keyboard `Tab` advanced to the next `BUTTON`.
- **`prefers-reduced-motion: reduce`:**
  - Media query matched (`true`); computed `transitionDuration = "0s"`, `animationDuration = "0s"`.
- **Viewport and 400% zoom reflow matrix (iframe viewport inside workspace shell):**

| Scenario | Frame `innerWidth` | `scrollWidth` | `overflowPx` |
|---|---|---|---|
| `1366x768` Light | `1110` | `1095` | `0` |
| `1366x768` Dark | `1110` | `1095` | `0` |
| `390x844` Light | `382` | `367` | `0` |
| `390x844` Dark | `390` | `375` | `0` |
| `320x568` (400% zoom WCAG 1.4.10 reflow) Light | `320` | `305` | `0` |

## 6. Defects Found and Fixed During NEG-32 Live QA

1. **Polling mode did not refresh `/state` when counterparty performed a commercial version transition (`resources/js/negotiation/sync.js`):**
   - Observed live: When Supplier accepted Counter `v2` as `v3` while Pusher was disabled, Buyer's 5-second `/messages/latest` poll received the `counter_accepted` message, but did not trigger `syncStateEndpoint()` because `ConversationMessageController::latest()` does not inline `negotiation` state. Buyer's version badge and `Accept` action remained on `v2` until reload.
   - Fix: When `/messages/latest` returns any message carrying `negotiation_offer_version_id != null` or `type !== 'text'` without an inline `negotiation` payload, `sync.js` now invokes `syncStateEndpoint()` automatically (zero extra queries during idle or plain text polls). Regression test added in `tests/js/negotiation-sync.test.mjs`.
2. **External send-queue `419` / permanent failure feedback (`resources/js/negotiation/workspace.js` and `composer.js`):**
   - Observed live: `createNegotiationSendQueue()` did not pass `onAuthExpired` or `onPermanentFailure`, so `419` / `500` responses during queued external send left `[data-neg-composer-status]` blank and did not trigger `AdasiSessionSync`.
   - Fix: Wired `onAuthExpired` (invoking `notifySessionExpired` and composer status notice) and `onPermanentFailure` in `workspace.js`, and added `showStatus()` preservation in `composer.js`.

## 7. Unverified / Pending Items

1. **Staging performance targets:** Staging p95 `< 300 ms` for `negotiations.state` and `conversations.messages.latest` is **unverified** (only local PHP built-in server measurements exist above).
2. **Live Pusher cloud signal latency (`< 2 s`):** **Unverified** because no live Pusher credentials or staging broker are configured locally (`BROADCAST_CONNECTION=null` was used).
3. **NEG-27 drawer integration in browser:** **Unverified** because Codex has not yet wired `mountNegotiationComposer` / `sync.js` / `send-queue.js` into `resources/views/partials/chat-drawer.blade.php` at the time of this run.
4. **Assistive technology speech output (NVDA / JAWS / VoiceOver):** Automated `axe-core` WCAG 2.2 AA (`0` violations) and ARIA/keyboard checks passed, but physical screen-reader speech testing requires manual desktop AT verification.
5. **Internal draft in-memory probe in 419 browser script:** The Python 419 probe read `ctrl.composer.getText('internal')` instead of the actual `ctrl.composer.getDraft('internal')` API, so in-memory internal draft survival across 419 was verified via unit tests (`tests/js/negotiation-composer.test.mjs`) and `localStorage` non-leak was verified in Chromium (`internalLeakedToLocalStorage = false`).

# Local PO/GR background imports

Operational PO and GR imports use `LocalProcurementImportService`: OpenSpout 4.28.5 for XLSX, streaming `fgetcsv` for CSV, and the installed PhpSpreadsheet XLS reader with 2,000-row read filters for BIFF XLS. Existing XLSX template downloads and other import domains are unchanged. Import PO + GR and its six routes/template/parser/service/UI have been removed. Upload PO first, then GR referencing registered POs. The old separate collection preview parsers remain for compatibility tests; do not use them for large operational imports.

## Limits and workflow

### Optional PR reference on local PO

PO files may append column Q, titled `PR`, after the existing A–P Infor columns. Each row contains at most one PR number; one PO has at most one PR, while the same PR may appear on several POs. XLSX/CSV/XLS files without Q remain accepted. Keep PR cells as text to preserve leading zeros; numeric conversion cannot recover zeros already lost in Excel.

Repeated PO rows must keep supplier, date, and total consistent. Empty PR cells can merge with one filled value; case-equivalent trimmed references are identical. Different references for the same PO reject the whole file. PR never causes amounts to be summed or changes invoice/GR/payment eligibility.

An existing matching PO with an empty PR may be filled during explicit Save. A different registered PR is rejected; blank imports never erase it. Preview uses `FILL_PR` and `po_pr_filled`, while completed summaries use the actual `filledPoPr` count. PR-only changes are actionable; entirely identical files remain no-ops. Parent locks, parameterized metadata-only writes, and audits share the existing whole-file transaction.

Deploy `2026_10_14_000001_add_pr_number_to_local_purchase_orders.php` before updated web/worker code, after reviewing the ledger and backing up the target database. This migration is additive, nullable and has a non-unique index; no backfill is performed. Its rollback refuses to remove populated references. Coordinate draining/restarting the imports worker and deploy the complete build with PHP/views/translations. Applying migrations to application/production databases requires separate authorization. Legacy staged previews without PR continue to work.

Master and supplier PO lists/details, invoice options and PO search expose only the PR on each visible PO. Supplier searches remain owner/status/GR-scoped; no cross-supplier PR catalogue exists. PR reassignment, Import Core PR linkage and financial-document PR snapshots remain outside this revision.

Manual PO creation and editing a PO with an empty PR use the opt-in editable mode of `x-ui.searchable-select`. Operators can choose an existing number or type a new one. Authorized Finance/Admin/Purchasing suggestions return only up to 20 case-insensitive unique PR numbers across suppliers after two characters, with 300 ms debounce; network failure never disables manual typing. Existing PR values remain readonly and are checked again under the PO lock. Omitted fields preserve them; replacement and erasure are rejected. Filling an empty PR records `po_pr_filled` in the same transaction as the PO edit. The endpoints are `finance.local-procurement.pr-suggestions` and `purchasing.local-procurement.pr-suggestions`; there is no supplier suggestion endpoint.

- XLSX and XLS at most 10 MiB, CSV at most 25 MiB (a 70,000-row CSV is larger than 10 MiB). XLSX/CSV support 70,000 meaningful data rows; binary XLS supports 65,535 data rows plus a header. Formatting and empty rows do not count. XLSX ZIP expansion remains bounded at 512 MiB/1,000 entries. Reject corrupt/encrypted files and renamed HTML/ZIP files presented as XLS.
- CSV keeps the Infor positions, including empty columns. Comma/semicolon/tab are detected from up to 20 logical records; ambiguous delimiters fail. UTF-8 BOM/no-BOM and UTF-16LE/BE BOM are supported, with Windows-1252 fallback warning. Quoted multiline cells count as one CSV record for source-row labels. Numbers use decimal points without thousands separators; no ambiguous regional conversion is performed.
- First worksheet only, with additional-sheet/header warnings. Infor GR unit remains column Q/index 16, whose sample heading is blank.
- Files are private polymorphic attachments of `LocalProcurementImport`. Queued job payloads contain IDs, stage and a run key, never worksheets/callbacks or spreadsheet rows.
- Each file gets one content inspection, and no spreadsheet row is read before it passes:
  - Small files are inspected in the upload request. A broken or dangerous file is answered with HTTP 422, as before.
  - An XLSX that expands beyond `large_file.expanded_xlsx_bytes` (2 MiB, about 4,000 GR rows) is checked in the request only for type, size, ZIP metadata and entry limits. Its `file_inspections` row starts as `PENDING`, the file cannot be downloaded, and the request returns HTTP 202. The worker inspects the content first: the verdict becomes `VALIDATED`, or `REJECTED` and the import becomes `VALIDATION_FAILED` a few seconds later. A rejected file cannot be rechecked. An inspection that ran out of time, or could not read the disk, stays `PENDING` and can be rechecked.
  - The worker verifies the SHA-256 of the stored file before every read. It repeats the content inspection only when the inspection policy version changed.
- Files above `large_file.bytes` (2 MiB) or `large_file.expanded_xlsx_bytes` cannot fit the fast path, so the request does not probe their rows. The same applies when the cheap row estimate (the XLSX `<dimension>` element, or the CSV size) is more than 1.2 times the fast-path limit; a wrong estimate only moves a small file to the worker, or falls back to reading. The fast path reads the file before it takes the operator's `users` lock.
- XLSX shared strings (the table Excel and Infor use for text) are kept in memory up to a bounded size and go to a temporary file above it.
- XLS formulas are read as formula text and rejected, never calculated or executed. Date-calendar state is restored after each read window.
- Preview, recheck (`revalidate`), and confirm POST endpoints retain their existing URIs with **Mode 1A adaptive sync fast-path + lightweight single-pass worker fallback**:
  - `LOCAL_PROCUREMENT_FAST_PATH_MAX_ROWS` (default `2000`, `config('local_procurement_imports.fast_path_max_rows')`): `start()` and `revalidate()` stream up to `fast_path_max_rows + 1` data rows. Workbooks at or below the threshold run synchronous 1-pass consolidation and a single master-DB validation round inside the request transaction, persist error-only source rows into `local_procurement_import_rows` plus consolidated rows into `local_procurement_import_records`, compute the summary in memory, and return **HTTP 200** with the full terminal `status()` payload (`READY` or `VALIDATION_FAILED`) without dispatching to the `imports` queue or polling. Workbooks exceeding `fast_path_max_rows` discard the bounded preview buffer, assert the database queue, and dispatch `ProcessLocalProcurementImport('preview')` with **HTTP 202** (`QUEUED`) + `status_url`.
  - Worker `preview()` runs field-only/intra-batch validation during `stage()` (`checkDatabase: false` for PO, `fieldsOnly: true` for GR), executes a single master-DB validation round per consolidated batch during `consolidate()`, and accumulates the 12 summary counters incrementally without post-hoc JSON-path table scans.
  - `LOCAL_PROCUREMENT_FAST_PATH_COMMIT_MAX_RECORDS` (default `1500`, `config('local_procurement_imports.fast_path_commit_max_records')`): `confirm()` commits consolidated batches at or below this record threshold synchronously inside one lock-ordered transaction (`User` → `LocalPurchaseOrder` → `LocalGoodsReceipt` → `createImportBatch()`) and returns **HTTP 200** with the full terminal payload (`COMPLETED` or `VALIDATION_FAILED`). Larger imports dispatch `ProcessLocalProcurementImport('confirm')` with **HTTP 202** (`IMPORTING`). Setting either threshold to `0` forces worker execution.
  - Pure PHP parsing (`OpenSpout` XLSX, streaming `fgetcsv` CSV, `PhpSpreadsheet` XLS with read filters) is the single parser pipeline for PO and GR; Rust/WASM modules are retired, while Pure PHP server-side PDF compression (`PdfCompressionService` using `ext-gd` and `ext-zlib`) handles single PO, GR, and local invoice PDF uploads and `storage:inode-guard` runs hourly via the Laravel Scheduler for temporary directory cleanup. The frontend must reload after deployment; old session preview tokens must be replaced with a new preview.
- Preview requires explicit confirmation. Its 40-character token is owned, kind-bound and expires after 24 hours. JSON status/pagination is owner-only and private/no-store; raw integer URLs are rejected.
- Two active imports per operator, shared across PO and GR. Preview/errors show at most 100 source/document groups per page. Each opening clears file selection, preview, errors and confirmation state. A separate Unfinished imports panel lists the current user's active PO/GR imports through `imports.index?active=1`, excluding expired queued/ready previews. It never automatically selects or confirms a previous import. Continue explicitly restores the chosen preview/token; a PO/GR link switches to the matching modal. Cancel releases the chosen slot through the existing owner-only POST endpoint; IMPORTING cannot be cancelled. Refresh imports retrieves current state. Closing a modal stops its polling and discards its UI state without cancelling backend work. READY keeps a slot until confirmed/completed, cancelled, or expired.
- All rows are staged before global PO/GR conflict checks. GR groups spanning batches preserve ordered descriptions and exact quantity; mixed units fail without a meaningful consolidated quantity.
- Confirm rechecks current authorization, eligible suppliers, parent state and duplicates under row locks. Master and per-record audits commit atomically with COMPLETED. No upsert/ignore is used on financial masters. Existing invoice snapshots are untouched.
- Identical registered PO/GR records are skipped; conflicting values block the entire file. A preview with no new records becomes VALIDATION_FAILED with its existing counters and details retained, releasing its active slot. Legacy READY previews with zero new records receive HTTP 422 before confirm dispatch; incomplete new-record counters receive HTTP 409. If all records become existing after preview, the worker rejects the no-op transaction instead of publishing COMPLETED. Mixed imports create only new records, and completed counters/messages report the actual created and skipped totals.
- Only PO/GR kinds can be started/confirmed. Unsupported historical kinds remain owner-readable without token/confirm URL. Queued unsupported kinds are cancelled by a generic guard; completed master/audit history remains. Cleanup retires unsupported active previews with normal retention, without deleting business records.

## Saving (confirm)

- One GR save and one PO save run at a time (`GET_LOCK`, one name per kind and database). The web request waits 2 seconds for its turn and then leaves the save to the queue (HTTP 202); the worker waits up to 75 seconds and then uses the normal job retry.
- The save runs at READ COMMITTED, so it does not lock the gaps between document numbers. Registering an unrelated GR by hand no longer waits for the import. Documents on a PO that is part of the file still wait until the save commits. If the server uses `binlog_format=STATEMENT`, the save keeps the default isolation level.
- If another user registers one of the numbers while the file is being saved, the unique key stops the save. Nothing is stored, the import becomes `VALIDATION_FAILED` with a message to recheck, and the stored file can be rechecked.
- A deadlock restarts the whole save, at most three times.

## Queue, progress and monitoring (17 December 2026)

- **Queue limit.** New uploads and rechecks that need the worker are refused with HTTP 422 while `LOCAL_PROCUREMENT_MAX_QUEUE_WORK` (default 10, `0` = off) imports are unfinished in the queue, portal-wide. The count includes the running import. It is a soft limit: two uploads at the same moment can both pass. Small files on the fast path and saving an import that was already reviewed are never refused.
- **Queue place.** `queued_at` is set whenever an import enters the queue. Status responses (`imports.status`, `progress_only=1` and `imports.index`) add `queue_position` while the import waits: 1 + the queued work that entered earlier and has not finished. The modal shows it with the waiting text.
- **Remaining time.** The worker reports READING (rows read; the total is an estimate from the XLSX `<dimension>` element or the CSV size, none for XLS), VALIDATING (rows consolidated out of rows read) and SAVING. `progress` adds `rate_per_second` and `eta_seconds`, computed from the work done since the phase started. They stay `null` until the phase has run 2 seconds, and while the report is stale. The bar stays indeterminate while reading, because that total is only an estimate.
- **Repeated file.** For READY and VALIDATION_FAILED, `previous_import` names the latest COMPLETED import of the same kind and SHA-256 (date, and whether it was the same user). It is only a warning; saving the file again skips its registered documents.
- **Error CSV.** Two columns are added at the end: the value in the file and a suggested fix (the same hints as the modal). The first six columns are unchanged.
- **Notification.** When the worker finishes a stage the operator may have left, the owner receives one notification: ready to review, needs attention, saved, or not saved. It is keyed per attempt and stage, so a retried delivery does not repeat it. Requests answered in the browser send none.
- **Stage log.** Each worker stage (`inspect`, `read`, `consolidate`, `commit`) writes one JSON line `local_import.stage` to the `queue` log channel (`storage/logs/queue-*.log`) with seconds, CPU seconds and percent, rows, rows per second, peak memory, GC runs, queue wait and the shared string cache used. No row contents, file names or supplier data. The same figures are kept in `local_procurement_imports.stage_metrics`.
- **Admin panel.** `admin.import-health.index` (Admin → Import Health) shows the queue now, jobs and failed jobs of the `imports` queue, outcomes of the last 7 days, the switches, and the last 50 measured imports. Rows are flagged with the starting thresholds in `local_procurement_imports.health` (CPU above 90% for over 120 s, peak memory above 256 MB, reading slower than 1,000 rows/s for files over 20,000 rows, a save over 30 s). Tune them after a staging baseline.
- **Load criteria.** `php tests/Support/local-procurement-import-load-criteria.php 5` runs the benchmark five times per scenario (20,000/70,000 GR, CSV, all-invalid, PO) and reports PASS/FAIL per criterion of the plan §4.6 with median and worst values. `--quick` checks the script itself with small files. Run it on the test database or a restored staging copy, never on production.

Deploy: run `2026_12_17_000003_add_queue_and_stage_metrics_to_local_procurement_imports.php` (additive, nullable, two indexes) with `--path`, together with the release, then `menu:sync` for the new admin menu item, `config:cache`, `route:cache`, `view:cache` and `queue:restart`. Without the migration the new code fails, so do not deploy one without the other. Rollback: the previous release ignores the new columns; `down()` removes them.

## Activation switches

| Setting | Default | Effect |
|---|---|---|
| `LOCAL_PROCUREMENT_PROJECTED_READER` | `false` | Reads XLSX with `XMLReader` and only the columns the import uses. Same rows, warnings and errors as OpenSpout |
| `LOCAL_PROCUREMENT_SET_BASED_COMMIT` | `false` | Saves a GR file with `INSERT ... SELECT` from typed staging columns. Same GR rows and audit values. PO files always use the row path |
| `LOCAL_PROCUREMENT_COMMIT_READ_COMMITTED` | `true` | Isolation level of the save. `false` restores the database default |

First release with these switches:

1. Check the server: `upload_max_filesize` at least 26M and `post_max_size` at least 30M in the **web** PHP, `SHOW VARIABLES LIKE 'binlog_format'`, and the CLI `memory_limit`.
2. Pause admission (`local_procurement_imports.paused=true` in the cache) and wait until no import is active.
3. Back up, then run `php artisan migrate --path=database/migrations/2026_12_17_000002_add_typed_columns_to_local_procurement_import_records.php`. `--path` keeps any other pending migration out of this step. This migration adds nullable columns to the staging table only. With both switches off, the new code also runs without it.
4. Deploy PHP, views, translations and `public/build/` together, run `config:cache`, then `queue:restart`. Resume admission.
5. Enable `LOCAL_PROCUREMENT_PROJECTED_READER`, run `config:cache` and `queue:restart`, and import one real GR file and one real PO file. Compare the counts with a previous import.
6. After that, enable `LOCAL_PROCUREMENT_SET_BASED_COMMIT` the same way. An import that was previewed before the switch has no typed values and is saved by the row path.

Rollback: set the switch back to `false`, then `config:cache` and `queue:restart`. No data has to change. Keep the migration; its `down()` only removes the staging columns. Keep both old paths for at least one release.

## Deployment

The formats/removal revision adds no package or schema migration. Existing staging migration must already be applied; inspect its ledger/schema before applying it on a new installation:

```powershell
php artisan migrate --path=database/migrations/2026_10_08_000001_create_local_procurement_import_staging.php
```

Imports require the same database queue connection as their state, with `after_commit=false`, and `DB_QUEUE_RETRY_AFTER=660`. Keep the `exports` and `default` workers described in [CPANEL-PERFORMANCE-RUNTIME.md](CPANEL-PERFORMANCE-RUNTIME.md) §5, and add **one separate** imports worker (never with `--stop-when-empty`):

```text
php artisan queue:work database --queue=imports --sleep=1 --tries=3 --timeout=300 --memory=384
```

On cPanel, use a separate `flock` file and log, never the export worker lock:

```cron
* * * * * /usr/bin/flock -n <APP>/storage/framework/import-worker.lock /usr/bin/nice -n 10 <PHP> -d memory_limit=512M <APP>/artisan queue:work database --queue=imports --sleep=1 --max-time=50 --tries=3 --timeout=300 --memory=384 >> <APP>/storage/logs/import-worker.log 2>&1
```

`--max-time` is checked between jobs; it does not interrupt an active import. `nice -n 10` lets web requests use the CPU first. `-d memory_limit=512M` sets the limit of this process; `--memory=384` is only checked between jobs.

Confirm holds its row locks for the whole file transaction (measured locally for 70,000 rows: about 16–30 s on the row path for PO and GR; for GR, about 5–8 s with `LOCAL_PROCUREMENT_SET_BASED_COMMIT`). While it runs, a supplier who submits an invoice on a PO in a GR file, or whose registered PO appears in a PO file, waits until the import commits. A PO import takes the supplier `users` locks before the PO locks, the same order invoice submission uses, so the two wait for each other instead of deadlocking. Run imports of tens of thousands of rows outside the hours when suppliers submit invoices. If confirm exceeds the 60 s budget, it is rolled back, marked FAILED once (`large_import.budget_exceeded`) and not retried; recheck the stored file and save again. Keep the scheduler running. `imports:cleanup` runs at 02:30 business time: it expires unused previews, recovers abandoned reading attempts, and removes terminal staging/uploads after three days while retaining summary/audit history. Never delete an active import or manually copy queue payloads. Fencing prevents older deliveries from publishing/failing a newer live attempt.

For this revision, pause only import admission via the internal cache key `local_procurement_imports.paused=true` while deploying. Existing preview/confirm jobs continue draining. Wait for active processing to finish, run `imports:cleanup` to retire unsupported previews, gracefully reload existing queue workers through their current supervision, rebuild assets/views, then forget the pause key. The key affects start/confirm only; other application modules remain available. Do not kill a busy worker or start a duplicate.

Verify web-SAPI `upload_max_filesize` >=26 MB (CSV imports may be 25 MiB) and `post_max_size`/proxy body limits above the multipart payload. Inspect PHP extensions DOM, fileinfo, filter, libxml, XMLReader and ZIP. Queue code deployment needs a graceful restart after current jobs finish. Windows lacks PCNTL here; enforce an external watchdog in deployment rather than relying on `--timeout` alone.

## Verification and monitoring

Run database safety first, MySQL suites serially on `adasi_portal_test`. Do not benchmark production. The isolated helper verifies its database before creating fixtures and removes only its own rows/files:

```powershell
php artisan test --filter=TestingEnvironmentDatabaseSafetyTest
php artisan test tests/Feature/LocalInvoice --compact --do-not-cache-result
php artisan test tests/Unit/LocalProcurementStreamingReaderTest.php --compact --do-not-cache-result
php tests/Support/local-procurement-import-benchmark.php GR 70000 500000
php tests/Support/local-procurement-import-benchmark.php PO 70000 500000
php tests/Support/local-procurement-import-benchmark.php GR 70000 0 60 new csv
php tests/Support/local-procurement-import-benchmark.php PO 65535 0 60 new xls
php tests/Support/local-procurement-import-benchmark.php GR 70000 100000 60 shared
php tests/Support/local-procurement-import-benchmark.php GR 70000 0 60 invalid
```

Arguments are kind, row count, existing GR count, transaction budget, scenario, and format (`xlsx`/`csv`/`xls`). Scenarios: `new` (one line per document), `existing` (nothing new to save), `shared` (as `new`, with every text in the XLSX shared string table, which is how Excel and Infor write it) and `invalid` (every row has an error). Set the activation switches as environment variables to measure the new paths; the output names the active ones and reports PHP CPU seconds per stage. The fourth argument overrides the **test profiling** transaction budget only; never count a run above 60 seconds as an acceptance pass. Large XLS fixtures are generated by an isolated writer subprocess; its larger fixture-only heap is not the import worker's memory. The worker retains application limits. Measure process RSS/working set as well as PHP peak, preview/confirm duration and terminal retry deliveries, SQL count/time, queue age, failures, lock contention and disk quota. Targets: <=3 minutes at 20k, <=10 minutes at 70k excluding upload/queue wait, <=384 MiB process peak, <10 KiB payload, <=60 second master transaction. Never raise limits or introduce partial commits to hide failure.

Reserve exclusive use of the test schema while running these commands. If another task uses the shared test database, the benchmark also permits `LOCAL_IMPORT_BENCH_DB=adasi_import_formats_test`; prepare that isolated schema first and keep its tests serial. All other database names are rejected. Tests whose safety guard explicitly requires `adasi_portal_test` must run separately on that reserved database; do not weaken those guards to use another schema.

Benchmarks are local synthetic capacity evidence, not staging/production SLAs. Recheck realistic shared-string files, hosting limits, multi-operator contention and browser behavior on restored staging before release. Existing dependency advisories are tracked separately from this new reader dependency.

For rollback, stop admission, drain the imports queue, finish/cancel pending previews and remove retained staging/attachments through the retention workflow before removing the import code/schema. Do not roll back unrelated migrations or delete master/audit data.


## Live progress and GR detail pagination (12 October 2026)

The import modal polls `imports.status?progress_only=1` every three seconds while visible. This read-only response avoids preview/error pagination queries. A full response is fetched when review or a terminal outcome is reached. The active-import list reports the same advisory progress. Browser tab visibility pauses display polling; the existing background completion watcher continues to protect work after a modal is closed.

QUEUED and reading/validation without a known total use an indeterminate bar. Confirm dispatch starts IMPORTING, but the worker may still be waiting to execute. WAITING_SAVE distinguishes that state when telemetry is available. SAVING uses processed consolidated PO/GR record groups, including checked existing groups, rather than source worksheet rows. After the final batch, FINALIZING remains indeterminate until the transaction commits. COMPLETED is the only source of success/100%; rolled-back writes never become a successful import. Retry changes the execution identity and starts its counter at zero.

Advisory snapshots use the existing Laravel **file** cache store, even when the default application cache is database. Keys are bound to import and owner job key, TTL is one hour, terminal processing forgets the current snapshot, and existing import cleanup also forgets retained terminal snapshots. Missing/expired telemetry falls back to unknown progress. A snapshot unchanged for 60 seconds shows a last-update explanation; it does not mark the import failed or assert that the worker is alive. Cache/log failures cannot abort domain writes. No new package, migration, queue, cron, environment variable, or Pusher configuration is needed.

This configuration assumes one cPanel host: PHP web requests and the imports worker must use the same application release and file-cache path, with read/write permissions for both processes. Do not use world-writable permissions. If hosting moves to multiple nodes, this local file telemetry requires a deliberately shared store outside the financial transaction before use.

Deploy all changed PHP/views/translations and the entire `public/build/` directory together. Drain currently running imports before switching code, then gracefully restart the imports worker through the existing operational mechanism so new jobs load the new code. Preserve the scheduler and dedicated imports worker. This revision does not authorize running deployment, migration, cleanup, or queue restart against production automatically.

The GR list in Local PO details now has a role-protected `goods-receipts.data` GET feed for Finance, Purchasing and Supplier. DataTables pages/filter/order/search in SQL; page sizes are 10/25/50/100, numbering starts at the server offset plus one, and ordering includes an ID tie-breaker. Supplier feeds exclude cancelled GR and do not return edit metadata/actions. Totals remain for the full PO. The initial Blade response renders at most 25 GR as a bounded fallback; subsequent pages require JavaScript/DataTables. Operator edit/cancel forms retain their existing state/authorization/CSRF rules.

Browser QA fixtures can be regenerated serially on the test database:

```powershell
$env:LOCAL_IMPORT_UI_FIXTURES='1'
php artisan test tests/Feature/LocalInvoice/LocalImportUiFixtureTest.php --compact --do-not-cache-result
Remove-Item Env:LOCAL_IMPORT_UI_FIXTURES
node tests/Support/local-import-browser-check.mjs
```

The browser checker uses a temporary Chrome/Edge headless profile, real test-rendered Blade and built assets, and controlled read-only feeds. It verifies the pinned DataTables core SHA-384 before serving it to the test browser. Screenshots/results are under `storage/framework/testing/import-ui/browser/`. HTTP authorization, persistence, and live worker transaction visibility are verified separately by `LocalPoGrTableTest` and `LocalImportProgressTest`; browser fixtures are not production or end-to-end deployment evidence.

## Recheck a stored import file

The PO/GR modal shows In progress and Needs your attention. Failed validation remains discoverable while its original preview has not expired. Failed files do not consume an active slot until rechecked; READY files do consume one. Update status reads server state only. Closing the modal does not cancel an import.

After fixing or restoring referenced master data, open the original file and choose Recheck stored file. This runs an adaptive Mode 1A review of the private uploaded copy without uploading again (`200` terminal payload at or below `fast_path_max_rows`, or `202` queued review above it). If the spreadsheet on the computer changed, choose another file instead. Expiry remains 24 hours from upload; rechecks never extend it. Cancelled/completed/expired/cleaned imports cannot be rechecked. Missing or invalid stored files require a new upload.

Revalidation uses POST `finance.local-procurement.imports.revalidate` or the Purchasing equivalent, with CSRF, ownership/policy, throttle and `expected_attempt`. It checks eligibility, available capacity, stored-file readability/integrity and expiry, then atomically revalidates synchronously (`<= fast_path_max_rows`) or inserts its preview job into the same database queue (`> fast_path_max_rows`). A new generation invalidates old confirmation tokens. Existing legacy tokens remain valid until the first revalidation; never copy tokens into deployment logs or tickets. Master PO/GR records remain untouched until explicit Save; commit rechecks live domain state and rolls the entire file back on conflict.

Messages separate queue/processing failures from input errors, and error links use the operator's route domain. Completed imports keep their saved-count summary visible until View import results is chosen. Browser visibility and three-second light polling remain unchanged. Polling failures do not prove that a worker stopped.

Deploy PHP/routes/views/EN-ID/build together, drain running imports and use the existing worker restart process; no new migrations, packages, cron entries or environment fields are required. Verify a new production upload, missing-reference correction, recheck and save after deployment. Local fixtures alone do not prove production operation.

For focused local UI QA after regenerating fixtures, use `node tests/Support/local-import-ux-browser-check.mjs`. It uses pinned official CDN assets and controlled HTTP feeds; persistence and race tests are separate. Results/screenshots are under `storage/framework/testing/import-ui/ux-browser/`.

# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

@AGENTS.md

## Maintenance rule

[AGENTS.md](AGENTS.md), imported above, is the single source of project facts and wins on any conflict. The quick reference below is an English pointer summary for fast orientation: no new facts, no counts or test baselines, links instead of copies. When a fact changes, edit `AGENTS.md` first, then fix the matching line here. Code, migrations, and tests beat both; report discrepancies rather than copying them forward.

## Quick reference

### Stack & commands
- PHP 8.2, Laravel 12, MySQL (Laragon). Blade + Tailwind 4 with the `tw:` prefix + ADASI `x-ui.*` / `.ui-*` design system, `@alpinejs/csp` 3.17.6, Vite 7, AG Grid Community 36.3.0 (lazy ES module chunk; zero DataTables, zero Yajra, zero jQuery, zero Bootstrap). Server-rendered; no API layer.
- Install: `composer install` and `npm.cmd install`. Do not use `composer setup` on an existing DB (it runs `migrate --force`).
- Run: `composer dev` (serve + `queue:listen --queue=exports,default` + `queue:listen --queue=imports` + pail + vite).
- Test: `composer test` (Unit+Feature, serial, several minutes), `composer test:parallel` (Parallel suite in 4 processes, then Serial, as CI `deep` does), `php artisan test --filter=Name`, `node --test tests/js/<file>.test.mjs`. CI (`.github/workflows/tests.yml`) runs a regression subset, the core workflow suites, JS tests and the build on PRs and pushes to `master`, and the full suite on MySQL 8.0 and MariaDB 11.4 on `master`, nightly and on demand (AGENTS.md, Workflow Verifikasi).
- Lint: `vendor/bin/pint --test <files>` (Laravel preset). Static analysis: `composer analyse` (Larastan level 5 with a baseline; AGENTS.md, Workflow Verifikasi).
- Build: `npm.cmd run build` after Blade class, CSS, or JS changes. Page-specific JS modules are dynamic imports gated by DOM markers in `resources/js/app.js`, not static imports (AGENTS.md, Panduan UI).
- Seed: `DatabaseSeeder` (calls `LocalInvoiceSampleSeeder`). Accounts and the full check flow are in the `/verify` skill.

### Architecture map
- `routes/web.php`: all HTTP routes, grouped by `role:` and `supplier.scope:`; names are `role.resource.action`.
- `app/Http/Controllers/<Role>/`: Purchasing, Supplier, Qc, Admin, Finance, LocalSupplier, Ga, Accounting, plus `Auth/`; shared document controllers at the root.
- `app/Http/Middleware/`: RBAC, scope, hashids, domain guards, auth splash (`ShareAuthSplashState`, `ServePreparedPortalPage`), workspace shell (`WrapWorkspaceShell`) ([CLAUDE.md](app/Http/Middleware/CLAUDE.md)).
- `app/Services/`: state transitions and transactions (Materials, Pricing, LocalInvoice, Payment, Ga, VendorMaster, SupplierAudit, FileSecurity, Auth, Dashboard), plus root services such as `PrItemAwardService`, `PurchaseOrderGenerationService`, `ShipmentService`, `PoShipmentDocumentStatusService`.
- `app/Support/`: `BusinessTime`, `Money`, `PortalContext`, `StatusHelper`, `ExportDispatcher`, `JsTranslations`, `HashidCodec`, `PortalPath`, `PageRegistry`, `PortalContextCodec`, `PortalSessionAuthorizer`, `WorkspaceShell`, `Ui\Surface`, `Ui\ServerTabNav`; `Grid/` holds the typed zero-HTML AG Grid contract (`GridRequest`, `GridColumn`, `GridColumnMap`, `GridQueryApplier`, `GridResponse`, `GridCells`, `GridAction`, `LocalGridRows`, `TableViewRegistry`, plus local detail/MMT builders); `Procurement/` holds `OrderedLine`, `LogisticsTerms`, `ProcurementFeatures`.
- `app/Policies/`: auto-discovered `<Model>Policy` (including `UserTableViewPolicy`); there is no `$policies` array.
- `app/Exports/`, `app/Jobs/`: async export pipeline ([CLAUDE.md](app/Exports/CLAUDE.md)).
- `resources/js/grid/`: modular lazy AG Grid Community runtime (`adasi-ag-*.js`, including `adasi-ag-local.js`, `adasi-ag-local-match.js`, `adasi-ag-drill.js`, `adasi-ag-corner-filter.js`, `adasi-ag-row-commands.js`, `adasi-ag-scrollbar.js`, `adasi-ag-toolbar.js`, strictly outside entry `app.js`, with `STACKED_ROW_HEIGHTS` `[52, 48, 44, 40, 36]px` for Class A stacked cells and zero-deadlock `InfiniteRowModel` abort settlement); `resources/js/grid/adasi-matrix-grid.js` handles Tier 3 form matrices; `resources/js/workbench-360.js`, `resources/js/pr-infor-form.js`, and `resources/js/lookup-modal.js` are lazily imported for Finance Invoice Register 360, PR `tdpur2600m000`, and Browse/Zoom lookup dialogs.
- `resources/views/components/ui/`: `x-ui.*` design system including `<x-ui.ag-grid>` (`mode="auto|paginated|infinite|records|local"`, `drill-action`, Flush universal clickable checkboxes pinned left with drill arrow, unpinned data columns, corner filter toggle, universal 6-button vertical scrollbar, full Infor LN toolbar without per-row Actions column), `<x-ui.browse-field>` + `<x-ui.lookup-modal>` (`app/Support/Ui/LookupRegistry.php`), `<x-ui.workbench-360>`, `<x-ui.page-header>` (`<x-slot:menu>`), `<x-ui.server-tab-nav>`, and `<x-ui.splitter>` ([CLAUDE.md](resources/views/components/ui/CLAUDE.md)). `layouts/workspace-shell.blade.php` and `partials/auth-splash-bootstrap.blade.php` host the multi-tab workspace shell and inline post-login splash bootstrap (`config/ui.php`).
- `lang/{en,id}/`: paired translations. `resources/css/app.css`: `--md-*` / `--ui-*` tokens; `resources/css/flush/`: `@media screen` flush session workspace surface styles (`UI_FLUSH_LAYOUT_ENABLED`, `Surface::flush()`).
- `tests/Feature`, `tests/Unit` (PHPUnit on MySQL `adasi_portal_test`), `tests/js` (Node test runner).

### Domain flow (Import core, English-first)
1. Period and PR: `Purchasing\PeriodController`, `PurchaseRequisitionController` → `PurchaseRequisition`, `PrItem`.
2. Quotation: `Supplier\QuotationController` (server recomputes amounts) → `Quotation`, `QuotationItem`; reviewed in `Purchasing\QuotationListController` and `InterSupplierComparisonController`.
3. Award and PO: `PriceComparisonAwardController`, `AwardConsolidationController`, `PurchaseOrderController` → `PrItemAward`, `PurchaseOrder` (pivot `po_quotations`) through `PrItemAwardService` and `PurchaseOrderGenerationService`. Read PO qty/KG/amount from `PurchaseOrder::orderedLines()`; PR logistics terms (port of discharge, incoterm) are copied to the PO (AGENTS.md, Item Award dan Shipment Impor).
4. Shipment: `Purchasing\ShipmentController`, `Supplier\SupplierShipmentController` → `Shipment` through `ShipmentService`.
5. QC: `Qc\QcInspectionController` → `QcInspection` (OK/NG). The queue predicate, the one-row-per-material entry form, the defect types of NG materials and the dashboard rules are in AGENTS.md (Modul QC).
6. Claims: `Purchasing\MaterialClaimController`, `Supplier\ClaimController` → `MaterialClaim`.
- Dashboards: `PurchasingController@dashboard`, `SupplierController@dashboard`, `Qc\DashboardController`, `Finance\FinanceDashboardController`.
- Local core (Indonesian-first): Local PO/GR → invoice → verification → DRP → voucher → settlement; GA claims share the payment engine; Entertainment Sales supports multi-event nominative items (1..25 events with per-event amount and `total_person`, server BCMath total), issues a FINAL voucher at submission rendered as fixed-Indonesian A4 Landscape `SE-27/PJ.22/1986` Daftar Nominatif (`VoucherPdfRenderer`, `EntertainmentNominativePdf`), while all Payment Vouchers and Claim Vouchers support branch letterhead selection (`deltamas`, `deltasilicon8`, `tangerang` via `config/company.php` and `?branch=` print override); Advance Payment requests issue a PENDING_APPROVAL voucher (`PENDING_DEPT_HEAD`) gated by Department Head approval (`GaDeptHeadApprovalService`, `/dept-head/approvals`, fail-closed + SoD escalation) before entering Finance DRP; Entertainment Sales, Business Travel, UPD Employee/Sales claims and Entertainment advance settlements first wait in `PENDING_GA` for GA approval (`GaApprovalService`, `/ga/approvals`, flag `GA_APPROVAL_ENABLED`; AGENTS.md, Persetujuan GA), advances are closed by a settlement (settled Entertainment advances support `?format=nominative`), and claim/settlement/voucher forms support drafts; employees link to Master Department (`Department` + `DepartmentService`, immutable snapshots on GA claims/vouchers). See AGENTS.md (Local Supplier, GA, Master Department) and [context.md](context.md).

- Business calendar, quotation deadlines, sealed offers, document timeline, arrival schedule and document search (Ctrl+K): see AGENTS.md (Kalender Bisnis, Tenggat dan Segel Penawaran, Linimasa, Jadwal Kedatangan, Pencarian). Code that reads `quotations` must respect sealed offers, and new status writes must reach `DocumentTimelineRecorder`.
- Import negotiation workspace: see [AGENTS.md](AGENTS.md#ruang-negosiasi-penawaran-impor) for immutable offer versions, membership, approval, audit, grid/drawer, evidence export and release flags, and [operations guide](docs/guides/NEGOTIATION-WORKSPACE.md) for rollout.

### Critical conventions
- Supplier ownership: `supplier_id` is `users.id`, not `suppliers.id`. Scope supplier-facing queries with `->where('supplier_id', auth()->id())` or the model's scope/policy.
- Dual scope: `supplier_scopes` grants `import` and/or `local`. `supplier.scope:<scope>` (`SupplierScopeMiddleware`) returns 403 without the scope and writes `session('supplier_context')`. `PortalContext` picks the landing dashboard and menu; dual-scope users choose at `supplier-context.index`.
- Hashids: models using `App\Traits\HasHashids` route by hash. In views pass the model or `$model->hash`, never `->id`. `DecodeHashids` decodes only keys in `HASHED_PARAM_KEYS` and returns 404 for raw integers, so register new parameter names there.
- `EnforceSupplierDomain` (web group) blocks cross-core shared endpoints. Local operators get 403 on `attachments.*`, `conversations.*`, and `shared.pdf.*`. Suppliers without `import` scope get 403 there and on `supplier.*` and `exports.*`.
- `RoleMiddleware` checks an explicit role list; admin is not a superuser.
- UI: read [DESIGN.md](DESIGN.md) before UI work (tokens, density, accent, `x-ui.*` contracts, page patterns, motion/splash/workspace shell, known drift). Browser support targets Baseline Widely available with lightweight feature-detected fallbacks (AGENTS.md, Panduan UI — Browser Support). M3-style tokens (`--md-*`, `--ui-*`) mapped to `tw:*` colors in `tailwind.config.js`; no raw hex. Icons only through `<x-ui.icon>` (Lucide; legacy `bi-*` names are aliased, so never write `bi bi-*` classes). Charts go in `<x-ui.chart>` and take colors from `window.AdasiChart` (AGENTS.md, Panduan UI; DESIGN.md §7). Page transitions use `--ui-page-fade-duration` (500ms opacity-only `.ui-page-fade` / `workspace-panel-enter`), and `#adasiLoader` uses `SHOW_DELAY = 2500ms` (`adasi-loader.js`).
- Auth splash & workspace shell: `config/ui.php` defaults `auth_splash` and `workspace_shell` to enabled (`phpunit.xml` forces both `false` for general feature suites). Login/2FA forms send `X-Auth-Splash-Client` so valid logins resolve straight to role dashboards (`ShareAuthSplashState` + `CompleteLoginService`); the login page then shows the logo and prepares the portal page with background requests, so the browser's own loading sign stays short (`PostLoginHandoff`, `ServePreparedPortalPage`, `resources/js/login-portal-handoff.js`, `AUTH_SPLASH_PREPARE_ENABLED`; AGENTS.md, Auth dan Konfigurasi); `WrapWorkspaceShell` serves initial iframe loads from a 60s single-use prerender cache with fresh `CspNonce` substitution, while tab clicks stage hidden frames before switching. Opt-in Infor-style context URLs (`PORTAL_CONTEXT_URLS_ENABLED=false` in `.env.example`/`phpunit.xml`, `config/portal_sessions.php`) project/resolve `/v2/ADASI_PRD/{appUuid}?favoriteContext=...&LogicalId=...` across `PortalContextCodec`, `PortalSessionAuthorizer`, `PortalPageController`, and `resources/js/portal-context-url.js` while keeping 72 `page_registry` UUIDs and legacy hashes compatible (`AGENTS.md`, Navigasi, Panduan UI, Auth dan Konfigurasi).
- Comparison performance: `ReferencePriceResolver` is request-scoped with `preload()`, `InterSupplierComparisonController` memoizes per-item history summaries, and `VsBestPriceComparisonController` caches filtered summaries for 60s (`AGENTS.md`, Modul Perbandingan Harga).
- Language: locale is per user (`en`/`id`), and every new string needs a key in both `lang/en` and `lang/id` (`TranslationParityTest`). There is no LANGUAGE.md; the policy is "UI Language Policy" at the end of AGENTS.md.
- Exports are async: `ExportDispatcher::dispatch()` creates an `ExportJob`, and `ProcessExportJob` runs it on queue `exports`, so a worker must run. Import templates download directly.
- `failed_jobs` is the dead letter queue. Permanent vs transient errors are decided only in `App\Support\Queue\FailureClassifier`; inspect and replay with `dlq:inspect` / `dlq:replay`, never `queue:retry` (AGENTS.md, Export dan Scheduler; runbook §5.7).
- Dates go through `App\Support\BusinessTime` (UTC storage, Asia/Jakarta business tz). Money goes through `App\Support\Money` / BCMath.
- Purchasing Historical alone uses annual rates by each transaction year; see AGENTS.md, Konversi Kurs. Other comparison pages and document snapshots retain their existing rate contracts.

### Where docs live
- [DESIGN.md](DESIGN.md) (root): the UI design contract. It sits under AGENTS.md; `resources/css/app.css` holds the token values.
- `docs/plans/` (plans, prompts), `docs/guides/` (ops guides such as `ADVANCED-EXPORT-DEVELOPMENT.md`, `LOCAL-PROCUREMENT-IMPORTS.md`, `NATIVE-FILE-SECURITY.md`), `docs/audits/`, `docs/results/`.
- UI Phase 2 contract: `ADASI-UI-REDESIGN-PHASE2-MISSIONS/ADASI-UI-REDESIGN-PHASE2-MISSIONS/`; UI results go in `UI-REDESIGN-RESULT/`.
- Root `*PLAN*.md` and `MISSION-*.md` files are historical inputs, not the current contract. Don't move them.

### Gotchas
- Tests use the real MySQL DB `adasi_portal_test`. Never run two suites at once. `AppServiceProvider` refuses a testing DB whose name doesn't end in `_test` or `_testing`.
- `phpunit-results.log` and `test-results.log` at the root are stale; they are not a baseline.
- After a fresh seed, `LocalInvoiceSampleSeeder` users (finance, ga, supplier.local*) have no `account_status`, and the column default is `PENDING` (migration `2026_10_12_000001`). They can't log in until set to `ACTIVE`.
- Windows: use `npm.cmd`. `node --test tests/js/` (a directory) fails; pass files or the bash glob `tests/js/*.test.mjs`.
- Never `migrate`, `migrate:fresh`, `db:wipe`, or truncate the app DB to verify something; `migrate:status` is read-only.
- Event auto-discovery is off (`withEvents(discover: false)`), so register listeners explicitly in `AppServiceProvider`.
- `.claude/` is gitignored. Files under it that should be tracked need `git add -f`.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.

"""
ADASI Portal Supplier — Mechanical Playwright Verification Harness (Phases 1–4).

Read-only verification against live Laragon (`http://adasi_portal_supplier.test/v1/ADSI_DEV`).
Never mutates application database records (uses read-only GETs, route interception for simulated
network concurrency/error/timeout/XSS proofs, and client-side DOM density attribute toggles).

Run:
    python tests/Support/table-forensic-gates.py
"""
from __future__ import annotations

import json
import os
import sys
import time
from dataclasses import dataclass, field
from typing import Any

from playwright.sync_api import Browser, BrowserContext, Frame, Page, Route, sync_playwright

ROOT_URL = os.environ.get("ADASI_ROOT_URL", "http://adasi_portal_supplier.test").rstrip("/")
BASE_URL = os.environ.get("ADASI_BASE_URL", f"{ROOT_URL}/v1/ADSI_DEV").rstrip("/")


@dataclass
class GateResult:
    name: str
    passed: bool
    detail: str
    metrics: dict[str, Any] = field(default_factory=dict)


def login_role(browser: Browser, email: str, password: str = "password", viewport: tuple[int, int] = (1920, 1080)) -> tuple[BrowserContext, Page]:
    ctx = browser.new_context(viewport={"width": viewport[0], "height": viewport[1]}, ignore_https_errors=True)
    page = ctx.new_page()
    page.goto(f"{ROOT_URL}/login", wait_until="domcontentloaded", timeout=30000)
    page.fill('input[name="email"]', email)
    page.fill('input[name="password"]', password)
    with page.expect_navigation(wait_until="domcontentloaded", timeout=30000):
        page.click('button[type="submit"]')
    if "/login" in page.url:
        raise RuntimeError(f"Login failed for {email}; still at {page.url}")
    return ctx, page


def navigate_and_frame(page: Page, url: str, timeout_ms: int = 30000) -> tuple[Frame, Any]:
    resp = page.goto(url, wait_until="domcontentloaded", timeout=timeout_ms)
    page.wait_for_timeout(250)
    is_shell = page.evaluate("() => document.documentElement?.dataset?.workspaceShell === 'true'")
    if is_shell:
        page.wait_for_selector("iframe.workspace-frame, iframe[data-workspace-frame], iframe", timeout=timeout_ms)
        iframe_handle = page.query_selector("iframe.workspace-frame.is-active") or page.query_selector("iframe.workspace-frame") or page.query_selector("iframe")
        if iframe_handle:
            frame = iframe_handle.content_frame()
            if frame:
                frame.wait_for_load_state("domcontentloaded", timeout=timeout_ms)
                return frame, resp
    return page.main_frame, resp


def wait_grid_loaded(target: Frame | Page, timeout_ms: int = 20000) -> None:
    target.wait_for_selector("[data-adasi-ag-grid] .ag-root-wrapper", timeout=timeout_ms)
    target.wait_for_function(
        """() => {
            const g = document.querySelector('[data-adasi-ag-grid]');
            if (!g) return false;
            return g.getAttribute('aria-busy') === 'false'
                && (g.querySelectorAll('.ag-row').length > 0 || !g.querySelector('[data-adasi-grid-empty]')?.hidden);
        }""",
        timeout=timeout_ms,
    )
    target.wait_for_timeout(180)


def measure_ag_grid_geometry(target: Frame | Page, density: str) -> dict[str, Any]:
    target.evaluate(
        """(d) => {
            document.documentElement.dataset.density = d;
            window.dispatchEvent(new CustomEvent('adasi:density-change', { detail: { density: d } }));
        }""",
        density,
    )
    target.wait_for_timeout(200)
    return target.evaluate(
        """() => {
            const grid = document.querySelector('[data-adasi-ag-grid]');
            if (!grid) return { missing: true };
            const rootWrapper = grid.querySelector('.ag-root-wrapper');
            const agSpacing = rootWrapper ? getComputedStyle(rootWrapper).getPropertyValue('--ag-spacing').trim() : '';

            // 1. Stacked cell clip count
            let stackedClips = 0;
            let stackedCount = 0;
            for (const cell of grid.querySelectorAll('.ag-row .ag-cell')) {
                const stacked = cell.querySelector('.ui-ag-cell--stacked');
                if (!stacked) continue;
                stackedCount++;
                const cellRect = cell.getBoundingClientRect();
                const stackedRect = stacked.getBoundingClientRect();
                if (stacked.scrollHeight > cellRect.height + 1.5 || stackedRect.height > cellRect.height + 1.5) {
                    stackedClips++;
                }
            }

            // 2. Action / kebab / chip clip & height variance
            let actionClips = 0;
            let kebabClips = 0;
            let chipClips = 0;
            let minTargetHeight = 999;
            const inlineActionHeights = [];
            for (const row of grid.querySelectorAll('.ag-row')) {
                const rowRect = row.getBoundingClientRect();
                if (rowRect.height <= 0) continue;
                for (const btn of row.querySelectorAll('.ui-data-action, .ui-ag-kebab-btn')) {
                    const r = btn.getBoundingClientRect();
                    if (r.height <= 0) continue;
                    minTargetHeight = Math.min(minTargetHeight, r.height);
                    inlineActionHeights.push(Math.round(r.height * 10) / 10);
                    if (r.height > rowRect.height + 1 || r.bottom > rowRect.bottom + 1.5 || r.top < rowRect.top - 1.5) {
                        if (btn.classList.contains('ui-ag-kebab-btn')) kebabClips++;
                        else actionClips++;
                    }
                }
                for (const chip of row.querySelectorAll('.ui-status-chip')) {
                    const r = chip.getBoundingClientRect();
                    if (r.height <= 0) continue;
                    if (r.height > rowRect.height + 1 || r.bottom > rowRect.bottom + 1.5 || r.top < rowRect.top - 1.5) {
                        chipClips++;
                    }
                }
            }

            // 3. Toolbar button parity
            const toolbarHeights = [...grid.querySelectorAll('.ui-ag-grid__toolbar-controls > button, .ui-ag-grid__toolbar-controls > a')]
                .filter((el) => el.getBoundingClientRect().height > 0)
                .map((el) => Math.round(el.getBoundingClientRect().height * 10) / 10);
            const toolbarVariance = toolbarHeights.length ? Math.max(...toolbarHeights) - Math.min(...toolbarHeights) : 0;
            const inlineVariance = inlineActionHeights.length ? Math.max(...inlineActionHeights) - Math.min(...inlineActionHeights) : 0;

            // 4. Dead-gap between center columns right edge and right pinned/viewport edge
            const centerViewport = grid.querySelector('.ag-center-cols-viewport');
            const centerContainer = grid.querySelector('.ag-center-cols-container');
            let deadGapPx = 0;
            if (centerViewport && centerContainer) {
                const vpW = centerViewport.clientWidth;
                const ccW = centerContainer.getBoundingClientRect().width;
                deadGapPx = Math.max(0, Math.round((vpW - ccW) * 10) / 10);
            }

            const firstRow = grid.querySelector('.ag-row');
            const rowHeight = firstRow ? Math.round(firstRow.getBoundingClientRect().height * 10) / 10 : 0;
            const firstCell = grid.querySelector('.ag-row .ag-cell');
            const cellPaddingLeft = firstCell ? Math.round(parseFloat(getComputedStyle(firstCell).paddingLeft) * 10) / 10 : null;
            const firstChip = grid.querySelector('.ag-row .ui-status-chip');
            const chipHeight = firstChip ? Math.round(firstChip.getBoundingClientRect().height * 10) / 10 : null;
            const firstQbeInput = grid.querySelector('.ag-floating-filter input, .ag-floating-filter select');
            const qbeInputHeight = firstQbeInput ? Math.round(firstQbeInput.getBoundingClientRect().height * 10) / 10 : null;

            return {
                density: document.documentElement.dataset.density,
                rowHeight,
                agSpacing,
                cellPaddingLeft,
                chipHeight,
                qbeInputHeight,
                stackedCount,
                stackedClips,
                actionClips,
                kebabClips,
                chipClips,
                minTargetHeight: minTargetHeight === 999 ? null : Math.round(minTargetHeight * 10) / 10,
                inlineVariance: Math.round(inlineVariance * 10) / 10,
                toolbarHeights,
                toolbarVariance: Math.round(toolbarVariance * 10) / 10,
                deadGapPx,
            };
        }"""
    )


def run_all() -> int:
    results: list[GateResult] = []
    console_errors: list[str] = []

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        try:
            # --- 1. PURCHASING ROLE GATES ---
            ctx_p, page_p = login_role(browser, "purchasing@adasi.com", viewport=(1920, 1080))
            page_p.on("pageerror", lambda err: console_errors.append(f"purchasing pageerror: {err}"))

            # Gate 1A: PO Queue Mount CLS + Geometry (1920 + 1366) + QBE INP + Resize/Reset + Concurrency + HTTP 500 Stale
            page_p.add_init_script(
                """() => {
                    window.__adasiCls = 0;
                    window.__adasiClsEntries = [];
                    if (typeof PerformanceObserver === 'function') {
                        new PerformanceObserver((list) => {
                            for (const entry of list.getEntries()) {
                                if (!entry.hadRecentInput) {
                                    window.__adasiCls += entry.value;
                                    window.__adasiClsEntries.push({ value: entry.value, startTime: Math.round(entry.startTime) });
                                }
                            }
                        }).observe({ type: 'layout-shift', buffered: true });
                    }
                }"""
            )
            t0 = time.perf_counter()
            po_grid_ms = None

            def track_po_grid(resp):
                nonlocal po_grid_ms
                if "purchase-orders/grid-data" in resp.url and po_grid_ms is None:
                    po_grid_ms = round((time.perf_counter() - t0) * 1000, 1)

            page_p.on("response", track_po_grid)
            f_po, _ = navigate_and_frame(page_p, f"{BASE_URL}/purchasing/purchase-orders")
            wait_grid_loaded(f_po)
            f_po.wait_for_timeout(400)
            cls_val = f_po.evaluate("() => Math.round((window.__adasiCls || 0) * 10000) / 10000")
            results.append(GateResult(
                "PO Queue Mount CLS <= 0.002",
                cls_val <= 0.002,
                f"CLS={cls_val}, initial_grid_ms={po_grid_ms}",
                {"cls": cls_val, "initial_grid_ms": po_grid_ms},
            ))

            # Geometry across all 5 density tiers at 1920x1080
            po_geom = {d: measure_ag_grid_geometry(f_po, d) for d in ("spacious", "comfortable", "balanced", "compact", "dense")}
            po_clips_ok = all(
                g["stackedClips"] == 0 and g["actionClips"] == 0 and g["kebabClips"] == 0 and g["chipClips"] == 0
                and g["toolbarVariance"] <= 0.5 and g["inlineVariance"] <= 0.5
                and (g["minTargetHeight"] is None or g["minTargetHeight"] >= 24.0)
                and g["deadGapPx"] <= 2.0
                for g in po_geom.values()
            )
            po_scaling_ok = (
                po_geom["spacious"]["agSpacing"] == "7px"
                and po_geom["comfortable"]["agSpacing"] == "6px"
                and po_geom["balanced"]["agSpacing"] == "5px"
                and po_geom["compact"]["agSpacing"] == "4px"
                and po_geom["dense"]["agSpacing"] == "3px"
                and po_geom["dense"]["rowHeight"] < po_geom["compact"]["rowHeight"]
                and (po_geom["dense"]["cellPaddingLeft"] or 0) < (po_geom["compact"]["cellPaddingLeft"] or 999)
                and (po_geom["dense"]["chipHeight"] is None or po_geom["compact"]["chipHeight"] is None or po_geom["dense"]["chipHeight"] <= po_geom["compact"]["chipHeight"])
            )
            results.append(GateResult(
                "PO Queue Geometry & Live 5-Tier Density Scaling (1920x1080)",
                po_clips_ok and po_scaling_ok,
                json.dumps({k: {"rowHeight": v["rowHeight"], "agSpacing": v["agSpacing"], "cellPadL": v["cellPaddingLeft"], "chipH": v["chipHeight"], "deadGap": v["deadGapPx"], "minTarget": v["minTargetHeight"]} for k, v in po_geom.items()}),
                po_geom,
            ))

            # Also verify 1366x768
            page_p.set_viewport_size({"width": 1366, "height": 768})
            f_po.wait_for_timeout(250)
            po_1366 = measure_ag_grid_geometry(f_po, "dense")
            results.append(GateResult(
                "PO Queue Dense Geometry (1366x768)",
                po_1366["actionClips"] == 0 and po_1366["kebabClips"] == 0 and po_1366["stackedClips"] == 0,
                json.dumps(po_1366),
                po_1366,
            ))
            page_p.set_viewport_size({"width": 1920, "height": 1080})
            f_po.wait_for_timeout(300)

            # QBE Toggle latency (< 80ms) + compact vs dense QBE input height scaling
            qbe_ms = f_po.evaluate(
                """() => new Promise((resolve) => {
                    const btn = document.querySelector('[data-adasi-grid-qbe-toggle]');
                    const t0 = performance.now();
                    btn.click();
                    requestAnimationFrame(() => requestAnimationFrame(() => resolve(Math.round((performance.now() - t0) * 10) / 10)));
                })"""
            )
            qbe_visible_after = f_po.evaluate("() => document.querySelectorAll('[data-adasi-ag-grid] .ag-floating-filter').length > 0")
            qbe_compact = measure_ag_grid_geometry(f_po, "compact")
            qbe_dense = measure_ag_grid_geometry(f_po, "dense")
            qbe_height_scales = (
                qbe_compact["qbeInputHeight"] is not None
                and qbe_dense["qbeInputHeight"] is not None
                and qbe_dense["qbeInputHeight"] <= qbe_compact["qbeInputHeight"]
            )
            results.append(GateResult(
                "PO Queue QBE Toggle INP < 80ms & Density Height Scaling",
                qbe_ms < 80.0 and qbe_visible_after and qbe_height_scales,
                f"qbe_ms={qbe_ms}ms, floatingFilterCellsRendered={qbe_visible_after}, qbeInputH_compact={qbe_compact['qbeInputHeight']}, qbeInputH_dense={qbe_dense['qbeInputHeight']}",
                {"qbe_ms": qbe_ms, "floatingFilterCellsRendered": qbe_visible_after, "qbeInputH_compact": qbe_compact["qbeInputHeight"], "qbeInputH_dense": qbe_dense["qbeInputHeight"]},
            ))

            # Tooltip zero forced layout on virtual scroll inside .ag-cell
            tooltip_reads = f_po.evaluate(
                """() => {
                    let reads = 0;
                    const desc = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollWidth');
                    Object.defineProperty(Element.prototype, 'scrollWidth', {
                        configurable: true,
                        get() {
                            if (this.closest?.('.ui-ag-grid .ag-cell')) reads++;
                            return desc.get.call(this);
                        },
                    });
                    const vp = document.querySelector('.ui-ag-grid .ag-body-viewport');
                    if (vp) {
                        vp.scrollTop = 240;
                        vp.scrollTop = 0;
                    }
                    window.AdasiTooltip?.refresh?.(document.querySelector('.ui-ag-grid'));
                    Object.defineProperty(Element.prototype, 'scrollWidth', desc);
                    return reads;
                }"""
            )
            results.append(GateResult(
                "PO Queue Zero Tooltip scrollWidth Reflows inside .ag-cell",
                tooltip_reads == 0,
                f"scrollWidth_reads_in_ag_cell={tooltip_reads}",
                {"scrollWidth_reads_in_ag_cell": tooltip_reads},
            ))

            # Gate 2: qbeTimer cancellation + 5x reversed-delay burst + HTTP 500 stale + retry on PO Queue
            burst_requests = []
            mode_state = {"mode": "normal", "burst_idx": 0}

            def intercept_po(route: Route):
                url = route.request.url
                if mode_state["mode"] == "qbe_sort_cancel":
                    burst_requests.append(url)
                    route.continue_()
                    return
                if mode_state["mode"] == "http500":
                    route.fulfill(status=500, content_type="application/json", body='{"message":"Simulated 500"}')
                    return
                if mode_state["mode"] == "burst":
                    mode_state["burst_idx"] += 1
                    idx = mode_state["burst_idx"]
                    delay_map = {1: 0.7, 2: 0.5, 3: 0.3, 4: 0.15, 5: 0.02}
                    time.sleep(delay_map.get(idx, 0.02))
                    route.fulfill(
                        status=200,
                        content_type="application/json",
                        body=json.dumps({
                            "data": [{
                                "id": f"burst-{idx}",
                                "cells": {
                                    "po_number": {"raw": f"BURST-{idx}", "formatted": f"BURST-{idx}", "href": "#"},
                                    "supplier_name": {"raw": f"Supplier #{idx}", "formatted": f"Supplier #{idx}"},
                                    "period_name": {"raw": "Oct 2026", "formatted": "Oct 2026"},
                                    "pr_reference": {"raw": "PR-1", "formatted": "PR-1"},
                                    "remark": {"raw": "", "formatted": "—"},
                                    "total_idr": {"raw": "1000.00", "formatted": "Rp 1.000"},
                                    "status": {"raw": "active", "label": "Active", "tone": "info"},
                                    "estimated_arrival": {"raw": "2026-10-10", "formatted": "10 Oct 2026"},
                                },
                                "actions": [],
                                "meta": {},
                            }],
                            "pagination": {"page": 1, "per_page": 25, "total": 1, "last_page": 1, "from": 1, "to": 1},
                            "totals": {},
                        }),
                    )
                    return
                route.continue_()

            page_p.route("**/purchasing/purchase-orders/grid-data*", intercept_po)

            # 2A-0. Live QBE edit -> Sort at +80ms AND QBE edit -> Page 2 at +80ms (qbeTimer cancellation)
            mode_state["mode"] = "qbe_sort_cancel"
            burst_requests.clear()
            qbe_input = f_po.locator('#poGrid .ag-pinned-left-header .ag-floating-filter input, #poGrid .ag-floating-filter input').first
            qbe_input.fill("PO")
            f_po.wait_for_timeout(80)
            f_po.locator('.ag-header-cell[col-id="po_number"] .ag-header-cell-label').first.click()
            f_po.wait_for_timeout(500)
            qbe_sort_reqs = list(burst_requests)

            # Reset QBE filter cleanly, then test QBE edit -> Page 2 click at +80ms
            qbe_input.fill("")
            f_po.wait_for_timeout(500)
            wait_grid_loaded(f_po)
            burst_requests.clear()
            qbe_input.fill("PO")
            f_po.wait_for_timeout(80)
            page2_btn = f_po.locator('#poGrid button[data-ag-page="2"]').first
            if page2_btn.count() > 0:
                page2_btn.click()
            f_po.wait_for_timeout(600)
            qbe_pager_reqs = list(burst_requests)
            final_page_after_qbe = f_po.evaluate("() => window.AdasiAgGrid.get('poGrid')?.getQueryState?.().page")
            qbe_input.fill("")
            f_po.wait_for_timeout(450)
            wait_grid_loaded(f_po)
            results.append(GateResult(
                "PO Queue Live QBE-vs-Sort & QBE-vs-Pager Timer Cancellation",
                len(qbe_sort_reqs) == 1 and len(qbe_pager_reqs) == 1 and final_page_after_qbe == 2,
                f"qbe_sort_reqs={len(qbe_sort_reqs)}, qbe_pager_reqs={len(qbe_pager_reqs)}, final_page={final_page_after_qbe}",
            ))

            # 2A. 5x rapid burst with reversed delays
            mode_state["mode"] = "burst"
            mode_state["burst_idx"] = 0
            f_po.evaluate(
                """() => {
                    const g = window.AdasiAgGrid.get('poGrid');
                    for (let i = 1; i <= 5; i++) {
                        g.setSearch('BURST' + i, { reload: true });
                    }
                }"""
            )
            f_po.wait_for_timeout(1100)
            burst_winner = f_po.evaluate("() => document.querySelector('#poGrid .ag-row')?.textContent || ''")
            burst_busy = f_po.get_attribute("#poGrid", "aria-busy")
            results.append(GateResult(
                "PO Queue 5x Rapid Burst Reversed Delays",
                "BURST-5" in burst_winner and burst_busy == "false",
                f"winner={burst_winner[:60]!r}, aria-busy={burst_busy}",
            ))

            # 2B. HTTP 500 sets data-grid-stale="true", retry recovers
            mode_state["mode"] = "http500"
            f_po.evaluate("() => window.AdasiAgGrid.get('poGrid').reload({ resetPage: false })")
            f_po.wait_for_timeout(300)
            stale_on_err = f_po.get_attribute("#poGrid", "data-grid-stale")
            err_visible = f_po.evaluate("() => !document.querySelector('#poGrid [data-adasi-grid-error]').hidden")
            mode_state["mode"] = "normal"
            f_po.click("#poGrid [data-adasi-grid-retry]")
            wait_grid_loaded(f_po)
            stale_after_retry = f_po.get_attribute("#poGrid", "data-grid-stale")
            results.append(GateResult(
                "PO Queue HTTP 500 Stale Guard & Retry Recovery",
                stale_on_err == "true" and err_visible and stale_after_retry is None,
                f"stale_on_err={stale_on_err}, err_visible={err_visible}, stale_after_retry={stale_after_retry}",
            ))
            page_p.unroute("**/purchasing/purchase-orders/grid-data*", intercept_po)

            # 2C. Drag-resize flex column -> reload preserves width -> Reset to Default restores flex (deadGapPx <= 2)
            # Clear BURST5 search left by 2A so the grid renders real rows and header resizer cleanly
            f_po.evaluate("() => window.AdasiAgGrid.get('poGrid')?.setSearch('', { reload: true })")
            wait_grid_loaded(f_po)
            resizer = f_po.locator('.ag-header-cell[col-id="supplier_name"] .ag-header-cell-resize').first
            resizer.wait_for(state="visible", timeout=10000)
            rbox = resizer.bounding_box()
            drag_persisted_w = None
            reset_flex_val = None
            reset_dead_gap = 999
            if rbox:
                page_p.mouse.move(rbox["x"] + rbox["width"] / 2, rbox["y"] + rbox["height"] / 2)
                page_p.mouse.down()
                page_p.mouse.move(rbox["x"] - 140, rbox["y"] + rbox["height"] / 2, steps=5)
                page_p.mouse.up()
                f_po.wait_for_timeout(300)
                f_po_reload, _ = navigate_and_frame(page_p, f"{BASE_URL}/purchasing/purchase-orders")
                wait_grid_loaded(f_po_reload)
                drag_persisted_w = f_po_reload.evaluate(
                    "() => window.AdasiAgGrid.get('poGrid')?.getColumnState?.().find(c => c.colId === 'supplier_name')?.width"
                )
                f_po_reload.locator("[data-adasi-grid-views-trigger]").click()
                f_po_reload.wait_for_timeout(200)
                f_po_reload.locator("[data-views-reset-default]").click()
                f_po_reload.wait_for_timeout(450)
                wait_grid_loaded(f_po_reload)
                reset_state = f_po_reload.evaluate(
                    "() => window.AdasiAgGrid.get('poGrid')?.getColumnState?.().find(c => c.colId === 'supplier_name')"
                )
                reset_flex_val = reset_state.get("flex") if isinstance(reset_state, dict) else None
                reset_geom = measure_ag_grid_geometry(f_po_reload, "dense")
                reset_dead_gap = reset_geom["deadGapPx"]
                f_po_reload.evaluate("() => localStorage.clear()")
            results.append(GateResult(
                "PO Queue Drag-Resize Persist & Reset to Default Restores Auto-Flex",
                (drag_persisted_w is not None and drag_persisted_w < 230) and (reset_flex_val is not None and reset_flex_val > 0) and reset_dead_gap <= 2.0,
                f"reloaded_width={drag_persisted_w}, reset_flex={reset_flex_val}, reset_deadGapPx={reset_dead_gap}",
            ))

            # Gate 1B: Vs Best (Class B columns + InfiniteRowModel 5x burst zero deadlock + Geometry)
            f_vs, _ = navigate_and_frame(page_p, f"{BASE_URL}/purchasing/comparison/vs-best")
            wait_grid_loaded(f_vs)
            vs_geom = {d: measure_ag_grid_geometry(f_vs, d) for d in ("comfortable", "compact", "dense")}
            vs_cols_present = f_vs.evaluate(
                """() => {
                    const headers = [...document.querySelectorAll('[data-adasi-ag-grid] .ag-header-cell[col-id]')].map(el => el.getAttribute('col-id'));
                    return headers;
                }"""
            )
            vs_ok = all(
                g["stackedClips"] == 0 and g["actionClips"] == 0 and g["kebabClips"] == 0 and g["chipClips"] == 0
                and g["deadGapPx"] <= 2.0
                for g in vs_geom.values()
            ) and "current_supplier" in vs_cols_present and "best_supplier" in vs_cols_present
            results.append(GateResult(
                "Vs Best Class B Columns & Stacked Row Geometry (1920x1080)",
                vs_ok,
                f"cols={vs_cols_present}, geom={json.dumps(vs_geom)}",
                {"cols": vs_cols_present, "geom": vs_geom},
            ))

            # InfiniteRowModel 5x rapid burst zero-deadlock on Vs Best
            inf_burst = {"idx": 0}

            def intercept_vs_best(route: Route):
                inf_burst["idx"] += 1
                idx = inf_burst["idx"]
                if idx <= 4:
                    time.sleep(0.35)
                route.continue_()

            page_p.route("**/comparison/vs-best/grid-data*", intercept_vs_best)
            f_vs.evaluate(
                """() => {
                    const g = window.AdasiAgGrid.getAll()[0];
                    for (let i = 1; i <= 5; i++) {
                        g.setSearch(i === 5 ? '' : 'NONEXISTENT_' + i, { reload: true });
                    }
                }"""
            )
            wait_grid_loaded(f_vs, timeout_ms=20000)
            vs_busy = f_vs.evaluate("() => document.querySelector('[data-adasi-ag-grid]')?.getAttribute('aria-busy')")
            vs_rows = f_vs.evaluate("() => document.querySelectorAll('[data-adasi-ag-grid] .ag-row').length")
            page_p.unroute("**/comparison/vs-best/grid-data*", intercept_vs_best)
            results.append(GateResult(
                "Vs Best InfiniteRowModel 5x Burst Zero Deadlock",
                vs_busy == "false" and vs_rows > 0,
                f"aria-busy={vs_busy}, rendered_rows={vs_rows}",
            ))

            # Gate 1C: Multi-Page Purchasing AG Grid Dense Geometry Sweep (1920x1080)
            for label, route_path in [
                ("Quotations", "/purchasing/quotations"),
                ("Purchasing Local Vendors", "/purchasing/local-vendors"),
                ("Purchase Requisitions", "/purchasing/requisitions"),
                ("Shipments", "/purchasing/shipments"),
                ("Material Claims", "/purchasing/claims"),
            ]:
                f_pg, _ = navigate_and_frame(page_p, f"{BASE_URL}{route_path}")
                wait_grid_loaded(f_pg)
                pg_geom = measure_ag_grid_geometry(f_pg, "dense")
                results.append(GateResult(
                    f"{label} Dense Geometry (1920x1080)",
                    pg_geom["stackedClips"] == 0 and pg_geom["actionClips"] == 0 and pg_geom["kebabClips"] == 0 and pg_geom["deadGapPx"] <= 2.0,
                    json.dumps(pg_geom),
                    pg_geom,
                ))

            # Gate 1D: Inter-Supplier HTML Payload, Real Matrix (?pr_id=...) Render & Async Combobox Search
            inter_embed_bytes = {"embed": 0, "shell": 0}

            def track_inter_html(resp):
                if "comparison/inter-supplier" in resp.url and "eligible-prs" not in resp.url:
                    try:
                        b = len(resp.body())
                        if "_embed=1" in resp.url:
                            inter_embed_bytes["embed"] = b
                        else:
                            inter_embed_bytes["shell"] = b
                    except Exception:
                        pass

            page_p.on("response", track_inter_html)
            t_inter = time.perf_counter()
            f_inter, resp_inter = navigate_and_frame(page_p, f"{BASE_URL}/purchasing/comparison/inter-supplier")
            f_inter.wait_for_selector("#interSupplierConfig", state="attached", timeout=15000)
            inter_ms = round((time.perf_counter() - t_inter) * 1000, 1)
            inter_bytes = inter_embed_bytes["embed"] or inter_embed_bytes["shell"] or (len(resp_inter.body()) if resp_inter else 0)
            inter_cfg = f_inter.evaluate(
                """() => {
                    const el = document.getElementById('interSupplierConfig');
                    if (!el) return { count: -1, firstId: null, searchUrl: null };
                    const cfg = JSON.parse(el.textContent || '{}');
                    const opts = Array.isArray(cfg.eligiblePrOptions) ? cfg.eligiblePrOptions : [];
                    return { count: opts.length, firstId: opts[0]?.id || null, hasMore: Boolean(cfg.eligiblePrHasMore), searchUrl: cfg.eligiblePrSearchUrl || null };
                }"""
            )
            inline_opts_count = inter_cfg["count"]
            matrix_rows_count = 0
            async_search_ok = False
            if inter_cfg["firstId"]:
                f_mat, _ = navigate_and_frame(page_p, f"{BASE_URL}/purchasing/comparison/inter-supplier?pr_id={inter_cfg['firstId']}")
                f_mat.wait_for_selector("table", timeout=15000)
                matrix_rows_count = f_mat.evaluate("() => document.querySelectorAll('table tbody tr').length")
                if inter_cfg["searchUrl"]:
                    async_res = f_mat.evaluate(
                        """async (url) => {
                            const r = await fetch(url + '?q=PR', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                            if (!r.ok) return { ok: false, count: 0 };
                            const j = await r.json();
                            return { ok: true, count: Array.isArray(j.data) ? j.data.length : 0 };
                        }""",
                        inter_cfg["searchUrl"],
                    )
                    async_search_ok = bool(async_res.get("ok")) and async_res.get("count", 0) > 0
            results.append(GateResult(
                "Inter-Supplier HTML Payload < 450 KB, Real Matrix Render & Async Combobox",
                inter_bytes < 450_000 and 0 <= inline_opts_count <= 26 and matrix_rows_count > 0 and async_search_ok,
                f"operational_html_bytes={inter_bytes} ({round(inter_bytes/1024, 1)} KB), inlinePrOptions={inline_opts_count}, hasMore={inter_cfg.get('hasMore')}, matrixRows={matrix_rows_count}, asyncSearchOk={async_search_ok}, load_ms={inter_ms}",
                {"html_bytes": inter_bytes, "inline_opts_count": inline_opts_count, "matrix_rows": matrix_rows_count, "async_search_ok": async_search_ok, "load_ms": inter_ms},
            ))

            # Gate 1E & 2C: Exports Native Table Hardening (Geometry + 3x Race + 401 Handoff + XSS URL Guard)
            f_exp, _ = navigate_and_frame(page_p, f"{BASE_URL}/exports")
            f_exp.wait_for_selector("#exportJobsTableBody", timeout=15000)
            export_ui = f_exp.evaluate(
                """() => {
                    const rawH8 = document.querySelectorAll('#exportJobsTableBody .tw\\\\:h-8').length;
                    const hasApi = Boolean(window.AdasiExportCenter && typeof window.AdasiExportCenter.refresh === 'function');
                    const blocksJs = hasApi && !window.AdasiExportCenter.isSafeUrl('javascript:alert(1)');
                    const blocksProtoRel = hasApi && !window.AdasiExportCenter.isSafeUrl('//evil.example/x');
                    const allowsSameOrigin = hasApi && window.AdasiExportCenter.isSafeUrl('/v1/ADSI_DEV/exports/abc/download');
                    return { rawH8, hasApi, blocksJs, blocksProtoRel, allowsSameOrigin };
                }"""
            )
            # Test 3x overlapping refresh race + XSS URL omission in live DOM
            exp_seq = {"n": 0}

            def intercept_exports(route: Route):
                if route.request.headers.get("accept", "").startswith("application/json"):
                    exp_seq["n"] += 1
                    n = exp_seq["n"]
                    if n == 1:
                        time.sleep(0.5)
                    elif n == 2:
                        time.sleep(0.25)
                    route.fulfill(
                        status=200,
                        content_type="application/json",
                        body=json.dumps({
                            "has_pending": False,
                            "data": [{
                                "id": f"exp-{n}",
                                "label": f"Export Race #{n} <img src=x onerror=alert(1)>",
                                "format": "xlsx",
                                "file_name": f"race-{n}.xlsx",
                                "status": "completed",
                                "created_at": "2026-10-01T00:00:00Z",
                                "completed_at": "2026-10-01T00:01:00Z",
                                "expires_at": "2026-10-05T00:00:00Z",
                                "download_url": "javascript:alert(1)",
                            }],
                        }),
                    )
                    return
                route.continue_()

            page_p.route("**/exports*", intercept_exports)
            f_exp.evaluate(
                """() => new Promise((resolve) => {
                    window.AdasiExportCenter.refresh(true);
                    setTimeout(() => window.AdasiExportCenter.refresh(true), 40);
                    setTimeout(() => { window.AdasiExportCenter.refresh(true); resolve(); }, 80);
                })"""
            )
            f_exp.wait_for_timeout(900)
            exp_race = f_exp.evaluate(
                """() => {
                    const body = document.getElementById('exportJobsTableBody');
                    return {
                        text: body?.textContent || '',
                        imgTags: body?.querySelectorAll('img').length || 0,
                        jsLinks: body?.querySelectorAll('a[href^="javascript:"]').length || 0,
                        anyLinks: body?.querySelectorAll('a').length || 0,
                    };
                }"""
            )
            page_p.unroute("**/exports*", intercept_exports)

            # Test 401 session handoff
            page_p.route(
                "**/exports*",
                lambda route: route.fulfill(status=401, content_type="application/json", body='{"message":"Unauthenticated"}')
                if route.request.headers.get("accept", "").startswith("application/json")
                else route.continue_(),
            )
            handoff_called = f_exp.evaluate(
                """async () => {
                    let hit = 0;
                    const origObj = window.AdasiSessionSync;
                    window.AdasiSessionSync = { ...(origObj || {}), handleActionResponse: () => { hit++; } };
                    await window.AdasiExportCenter.refresh(true);
                    window.AdasiSessionSync = origObj;
                    return hit;
                }"""
            )
            results.append(GateResult(
                "Exports Hardening (DOM API, Safe URLs, 3x Race, 401 Handoff)",
                export_ui["rawH8"] == 0
                and export_ui["blocksJs"]
                and export_ui["blocksProtoRel"]
                and export_ui["allowsSameOrigin"]
                and "Export Race #3" in exp_race["text"]
                and exp_race["imgTags"] == 0
                and exp_race["jsLinks"] == 0
                and exp_race["anyLinks"] == 0
                and handoff_called == 1,
                json.dumps({"ui": export_ui, "race": exp_race, "handoff_401": handoff_called}),
            ))
            ctx_p.close()

            # --- 2. ADMIN ROLE GATE (Audit Logs InfiniteRowModel) ---
            ctx_a, page_a = login_role(browser, "admin@adasi.com", viewport=(1920, 1080))
            page_a.on("pageerror", lambda err: console_errors.append(f"admin pageerror: {err}"))
            f_a, _ = navigate_and_frame(page_a, f"{BASE_URL}/admin/auth-audit-logs")
            wait_grid_loaded(f_a)
            audit_geom = measure_ag_grid_geometry(f_a, "dense")
            f_a.evaluate(
                """() => {
                    const g = window.AdasiAgGrid.getAll()[0];
                    for (let i = 1; i <= 5; i++) g.setSearch(i === 5 ? '' : 'zzz_' + i, { reload: true });
                }"""
            )
            f_a.wait_for_timeout(900)
            audit_busy = f_a.evaluate("() => document.querySelector('[data-adasi-ag-grid]')?.getAttribute('aria-busy')")
            audit_rows = f_a.evaluate("() => document.querySelectorAll('[data-adasi-ag-grid] .ag-row').length")
            results.append(GateResult(
                "Audit Logs InfiniteRowModel Geometry & 5x Burst Zero Deadlock",
                audit_geom["stackedClips"] == 0 and audit_geom["deadGapPx"] <= 2.0 and audit_busy == "false" and audit_rows > 0,
                f"geom={json.dumps(audit_geom)}, aria-busy={audit_busy}, rows={audit_rows}",
            ))
            ctx_a.close()

            # --- 3. SUPPLIER ROLE GATE (Price History InfiniteRowModel + Supplier PO Queue) ---
            ctx_s, page_s = login_role(browser, "supplier1@test.com", viewport=(1920, 1080))
            page_s.on("pageerror", lambda err: console_errors.append(f"supplier pageerror: {err}"))
            f_s, _ = navigate_and_frame(page_s, f"{BASE_URL}/supplier/price-history")
            wait_grid_loaded(f_s)
            sup_geom = measure_ag_grid_geometry(f_s, "dense")
            sup_burst_reqs: list[str] = []
            page_s.on("request", lambda r: sup_burst_reqs.append(r.url) if "price-history/grid-data" in r.url else None)
            f_s.evaluate(
                """() => {
                    const g = window.AdasiAgGrid.getAll()[0];
                    for (let i = 1; i <= 5; i++) g.setSearch(i === 5 ? '' : 'zzz_' + i, { reload: true });
                }"""
            )
            wait_grid_loaded(f_s, timeout_ms=15000)
            sup_busy = f_s.evaluate("() => document.querySelector('[data-adasi-ag-grid]')?.getAttribute('aria-busy')")
            sup_rows = f_s.evaluate("() => document.querySelectorAll('[data-adasi-ag-grid] .ag-row').length")
            sup_block0_reqs = [u for u in sup_burst_reqs if "start_row=0" in u]
            results.append(GateResult(
                "Supplier Price History InfiniteRowModel Geometry & 5x Coalesced Burst",
                sup_geom["stackedClips"] == 0 and sup_geom["deadGapPx"] <= 2.0 and sup_busy == "false" and sup_rows > 0 and len(sup_block0_reqs) == 1,
                f"geom={json.dumps(sup_geom)}, aria-busy={sup_busy}, rows={sup_rows}, block0_http_reqs={len(sup_block0_reqs)}, total_http_reqs={len(sup_burst_reqs)}",
            ))

            f_spo, _ = navigate_and_frame(page_s, f"{BASE_URL}/supplier/purchase-orders")
            wait_grid_loaded(f_spo)
            spo_geom = measure_ag_grid_geometry(f_spo, "dense")
            results.append(GateResult(
                "Supplier Purchase Orders Dense Geometry (1920x1080)",
                spo_geom["stackedClips"] == 0 and spo_geom["actionClips"] == 0 and spo_geom["kebabClips"] == 0 and spo_geom["deadGapPx"] <= 2.0,
                json.dumps(spo_geom),
                spo_geom,
            ))
            ctx_s.close()

            # --- 4. FINANCE ROLE GATE (Vendor Master & Finance Invoices Geometry) ---
            ctx_f, page_f = login_role(browser, "finance@adasi.com", viewport=(1920, 1080))
            page_f.on("pageerror", lambda err: console_errors.append(f"finance pageerror: {err}"))
            for fin_label, fin_route in [
                ("Finance Vendor Master", "/finance/vendor-master"),
                ("Finance Invoices", "/finance/invoices"),
            ]:
                f_f, _ = navigate_and_frame(page_f, f"{BASE_URL}{fin_route}")
                wait_grid_loaded(f_f)
                fin_geom = measure_ag_grid_geometry(f_f, "dense")
                results.append(GateResult(
                    f"{fin_label} Dense Geometry (1920x1080)",
                    fin_geom["stackedClips"] == 0 and fin_geom["actionClips"] == 0 and fin_geom["kebabClips"] == 0 and fin_geom["deadGapPx"] <= 2.0,
                    json.dumps(fin_geom),
                    fin_geom,
                ))
            ctx_f.close()

        finally:
            browser.close()

    results.append(GateResult(
        "Zero Uncaught Browser Page Errors",
        len(console_errors) == 0,
        "none" if not console_errors else "; ".join(console_errors),
    ))

    passed = sum(1 for r in results if r.passed)
    failed = sum(1 for r in results if not r.passed)
    for r in results:
        mark = "PASS" if r.passed else "FAIL"
        print(f"[{mark}] {r.name} :: {r.detail}")
    print(f"\nSUMMARY: {passed}/{len(results)} gates passed, {failed} failed.")
    return 0 if failed == 0 else 1


if __name__ == "__main__":
    sys.exit(run_all())

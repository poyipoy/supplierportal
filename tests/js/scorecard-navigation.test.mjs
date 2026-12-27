import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window ??= {
    location: { origin: 'http://adasi_portal_supplier.test', href: 'http://adasi_portal_supplier.test' },
    document: { documentElement: { dataset: {} } },
    matchMedia: () => ({ matches: true }),
    getComputedStyle: () => ({ getPropertyValue: () => '' }),
    addEventListener: () => {},
};
globalThis.document ??= {
    documentElement: { dataset: {} },
    querySelector: () => null,
    addEventListener: () => {},
};
globalThis.MutationObserver ??= class {
    observe() {}
    disconnect() {}
};

const { register } = await import('../../resources/js/charts/renderers/scorecard.js');

const ORIGIN = 'http://adasi_portal_supplier.test';
const DETAIL_URL = `${ORIGIN}/v1/ADSI_DEV/purchasing/supplier-scorecards/abc123?period=12`;

function createMockElement() {
    return {
        dataset: {},
        style: {},
        options: [],
        value: 'all',
        hidden: false,
        textContent: '',
        closest: () => null,
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: () => {},
        replaceChildren: () => {},
        appendChild: () => {},
        setAttribute: () => {},
        dispatchEvent: () => {},
        contains: () => false,
    };
}

function installDomEnv({ embed = true, drillFn = null, navFn = null } = {}) {
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    const prevGetComputedStyle = globalThis.getComputedStyle;
    const prevMutationObserver = globalThis.MutationObserver;

    const assigned = [];
    const win = {
        location: {
            origin: ORIGIN,
            href: embed
                ? `${ORIGIN}/v1/ADSI_DEV/purchasing/supplier-scorecards?period=12&_embed=1`
                : `${ORIGIN}/v1/ADSI_DEV/purchasing/supplier-scorecards?period=12`,
            assign: (url) => assigned.push(url),
        },
        document: {
            documentElement: {
                dataset: embed ? { workspaceEmbed: 'true' } : {},
            },
        },
        matchMedia: () => ({ matches: true }),
        getComputedStyle: () => ({ getPropertyValue: () => '' }),
    };
    win.self = win;
    win.top = embed ? { location: { origin: ORIGIN } } : win;
    if (drillFn) win.AdasiDrillNavigate = drillFn;
    if (navFn) win.AdasiNavigateUrl = navFn;

    const doc = {
        documentElement: win.document.documentElement,
        querySelector: () => null,
        createElement: () => createMockElement(),
        createDocumentFragment: () => ({ appendChild: () => {} }),
    };

    globalThis.window = win;
    globalThis.document = doc;
    globalThis.getComputedStyle = win.getComputedStyle;

    return {
        assigned,
        win,
        restore() {
            globalThis.window = prevWindow;
            globalThis.document = prevDocument;
            globalThis.getComputedStyle = prevGetComputedStyle;
            globalThis.MutationObserver = prevMutationObserver;
        },
    };
}

function collectRenderers() {
    const map = new Map();
    register((kind, fn) => map.set(kind, fn));
    return map;
}

const mockKit = {
    plugins: {
        adasiDirectLabels: { id: 'adasiDirectLabels' },
        adasiParetoQuadrant: { id: 'adasiParetoQuadrant' },
        adasiTrajectoryArrows: { id: 'adasiTrajectoryArrows' },
        adasiCrosshairXY: { id: 'adasiCrosshairXY' },
    },
};

test('scorecard ranked bar click uses AdasiDrillNavigate inside embedded workspace', async () => {
    const drillCalls = [];
    const env = installDomEnv({
        embed: true,
        drillFn: (url, opts) => drillCalls.push({ url, opts }),
    });

    try {
        let capturedConfig = null;
        class MockChart {
            constructor(_canvas, config) {
                capturedConfig = config;
            }
        }

        const renderers = collectRenderers();
        await renderers.get('scorecard-ranked')({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload: {
                data: {
                    ranked_bars: [{
                        supplier_name: 'PT Steel Alpha',
                        grade: 'A',
                        total_score: 91.5,
                        po_count: 5,
                        is_low_sample: false,
                        is_normalized: false,
                        raw_kpis: {},
                        weighted_kpis: {},
                        detail_url: DETAIL_URL,
                    }],
                },
                meta: { scope: { visible_count: 1, total_suppliers: 1, rated_count: 1 } },
            },
            kit: mockKit,
        });

        assert.equal(typeof capturedConfig?.options?.onClick, 'function');
        capturedConfig.options.onClick({}, [{ index: 0 }]);

        assert.equal(env.assigned.length, 0, 'must not call raw window.location.assign without _embed=1');
        assert.deepEqual(drillCalls, [{
            url: DETAIL_URL,
            opts: { label: 'PT Steel Alpha', replaceAtChildDepth: true },
        }]);
    } finally {
        env.restore();
    }
});

test('scorecard pareto scatter click uses AdasiDrillNavigate inside embedded workspace', async () => {
    const drillCalls = [];
    const env = installDomEnv({
        embed: true,
        drillFn: (url, opts) => drillCalls.push({ url, opts }),
    });

    try {
        let capturedConfig = null;
        class MockChart {
            constructor(_canvas, config) {
                capturedConfig = config;
            }
        }

        const renderers = collectRenderers();
        await renderers.get('scorecard-pareto')({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload: {
                data: {
                    scatter: {
                        x_metric: 'price_score',
                        x_direction: 'higher_is_better',
                        pareto_enabled: false,
                        points: [{
                            supplier_hashid: 'abc123',
                            supplier_name: 'PT Steel Beta',
                            grade: 'A',
                            x: 88,
                            y: 90,
                            po_count: 4,
                            is_low_sample: false,
                            is_pareto: false,
                            is_context_only: false,
                            detail_url: DETAIL_URL,
                        }],
                    },
                },
                meta: { scope: { hs_family: 'all', hs_family_label: 'All' }, hs_families: [] },
            },
            kit: mockKit,
            reload: () => {},
        });

        assert.equal(typeof capturedConfig?.options?.onClick, 'function');
        capturedConfig.options.onClick({}, [{ datasetIndex: 0, index: 0 }]);

        assert.equal(env.assigned.length, 0, 'must not call raw window.location.assign without _embed=1');
        assert.deepEqual(drillCalls, [{
            url: DETAIL_URL,
            opts: { label: 'PT Steel Beta', replaceAtChildDepth: true },
        }]);
    } finally {
        env.restore();
    }
});

test('scorecard chart click falls back to AdasiNavigateUrl, then _embed=1 inside iframe, and rejects cross-origin URLs', async () => {
    const navCalls = [];
    const envNav = installDomEnv({
        embed: true,
        navFn: (url, opts) => navCalls.push({ url, opts }),
    });
    try {
        let cfg = null;
        class MockChart { constructor(_c, c) { cfg = c; } }
        const renderers = collectRenderers();
        await renderers.get('scorecard-ranked')({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload: {
                data: {
                    ranked_bars: [
                        { supplier_name: 'PT Valid', grade: 'A', total_score: 90, po_count: 3, detail_url: DETAIL_URL },
                        { supplier_name: 'Evil', grade: 'C', total_score: 10, po_count: 1, detail_url: 'https://evil.example/phish' },
                    ],
                },
                meta: { scope: {} },
            },
            kit: mockKit,
        });

        cfg.options.onClick({}, [{ index: 0 }]);
        cfg.options.onClick({}, [{ index: 1 }]);

        assert.equal(envNav.assigned.length, 0);
        assert.deepEqual(navCalls, [{ url: DETAIL_URL, opts: { label: 'PT Valid' } }]);
    } finally {
        envNav.restore();
    }

    const envEmbedFallback = installDomEnv({ embed: true });
    try {
        let cfg = null;
        class MockChart { constructor(_c, c) { cfg = c; } }
        const renderers = collectRenderers();
        await renderers.get('scorecard-ranked')({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload: {
                data: {
                    ranked_bars: [
                        { supplier_name: 'PT Fallback', grade: 'B', total_score: 75, po_count: 2, detail_url: DETAIL_URL },
                    ],
                },
                meta: { scope: {} },
            },
            kit: mockKit,
        });

        cfg.options.onClick({}, [{ index: 0 }]);
        assert.deepEqual(envEmbedFallback.assigned, [`${DETAIL_URL}&_embed=1`]);
    } finally {
        envEmbedFallback.restore();
    }

    const envTop = installDomEnv({ embed: false });
    try {
        let cfg = null;
        class MockChart { constructor(_c, c) { cfg = c; } }
        const renderers = collectRenderers();
        await renderers.get('scorecard-ranked')({
            frameEl: createMockElement(),
            canvas: createMockElement(),
            Chart: MockChart,
            payload: {
                data: {
                    ranked_bars: [
                        { supplier_name: 'PT Top', grade: 'B', total_score: 75, po_count: 2, detail_url: DETAIL_URL },
                    ],
                },
                meta: { scope: {} },
            },
            kit: mockKit,
        });

        cfg.options.onClick({}, [{ index: 0 }]);
        assert.deepEqual(envTop.assigned, [DETAIL_URL]);
    } finally {
        envTop.restore();
    }
});

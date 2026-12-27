import test from 'node:test';
import assert from 'node:assert/strict';
import * as toolbar from '../../resources/js/charts/toolbar.js';

const ORIGIN = 'http://adasi_portal_supplier.test';

test('resolveShareableViewUrl strips _embed while preserving filters and hash', () => {
    assert.equal(typeof toolbar.resolveShareableViewUrl, 'function');
    const url = toolbar.resolveShareableViewUrl({
        location: {
            origin: ORIGIN,
            href: `${ORIGIN}/v1/ADSI_DEV/purchasing/supplier-scorecards?period=6&grade=A&_embed=1#scorecardRankedChart`,
        },
    });
    assert.equal(
        url,
        `${ORIGIN}/v1/ADSI_DEV/purchasing/supplier-scorecards?period=6&grade=A#scorecardRankedChart`,
    );
});

test('copyTextToClipboard falls back to textarea execCommand copy on insecure HTTP origins', async () => {
    assert.equal(typeof toolbar.copyTextToClipboard, 'function');

    const appended = [];
    let removed = false;
    let execCalledWith = null;
    let restoredFocus = false;
    let selectedRange = null;

    const prevEl = {
        focus: (opts) => {
            restoredFocus = Boolean(opts?.preventScroll);
        },
    };
    const fakeTextarea = {
        value: '',
        style: {},
        setAttribute() {},
        focus() {},
        select() {},
        setSelectionRange(start, end) {
            selectedRange = [start, end];
        },
        remove() {
            removed = true;
        },
    };
    const fakeDoc = {
        activeElement: prevEl,
        body: {
            appendChild(el) {
                appended.push({ target: 'body', el });
            },
        },
        createElement(tag) {
            assert.equal(tag, 'textarea');
            return fakeTextarea;
        },
        execCommand(cmd) {
            execCalledWith = cmd;
            return true;
        },
    };

    const ok = await toolbar.copyTextToClipboard(`${ORIGIN}/test?period=12`, {
        environment: {
            isSecureContext: false,
            navigator: {}, // undefined clipboard on plain HTTP .test
            document: fakeDoc,
        },
    });

    assert.equal(ok, true);
    assert.equal(execCalledWith, 'copy');
    assert.equal(fakeTextarea.value, `${ORIGIN}/test?period=12`);
    assert.deepEqual(selectedRange, [0, `${ORIGIN}/test?period=12`.length]);
    assert.equal(removed, true);
    assert.equal(restoredFocus, true);
    assert.equal(appended.length, 1);
});

test('copyTextToClipboard mounts fallback textarea inside nearest open dialog focus trap', async () => {
    assert.equal(typeof toolbar.copyTextToClipboard, 'function');

    let mountTarget = null;
    const dialog = {
        appendChild() {
            mountTarget = 'dialog';
        },
    };
    const anchorEl = {
        closest: (selector) => (selector === 'dialog' ? dialog : null),
    };
    const fakeTextarea = {
        value: '',
        style: {},
        setAttribute() {},
        focus() {},
        select() {},
        remove() {},
    };
    const ok = await toolbar.copyTextToClipboard('https://example.test/view', {
        environment: {
            isSecureContext: true,
            navigator: {
                clipboard: {
                    writeText: async () => {
                        throw new Error('Permission denied');
                    },
                },
            },
            document: {
                activeElement: null,
                body: { appendChild: () => { mountTarget = 'body'; } },
                createElement: () => fakeTextarea,
                execCommand: () => true,
            },
        },
        anchorEl,
    });

    assert.equal(ok, true);
    assert.equal(mountTarget, 'dialog');
});

test('copyTextToClipboard uses navigator.clipboard.writeText in secure contexts', async () => {
    assert.equal(typeof toolbar.copyTextToClipboard, 'function');

    const written = [];
    const ok = await toolbar.copyTextToClipboard('https://adasi.example/scorecard?period=12', {
        environment: {
            isSecureContext: true,
            navigator: {
                clipboard: {
                    writeText: async (text) => {
                        written.push(text);
                    },
                },
            },
            document: {
                createElement: () => {
                    throw new Error('fallback should not run when Clipboard API succeeds');
                },
            },
        },
    });

    assert.equal(ok, true);
    assert.deepEqual(written, ['https://adasi.example/scorecard?period=12']);
});

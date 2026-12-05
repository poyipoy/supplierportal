import test from 'node:test';
import assert from 'node:assert/strict';
import {
    acquireOverlayModality,
    releaseOverlayModality,
    resetOverlayModality,
    syncMobileSidebarDrawerModality,
} from '../../resources/js/overlay-modality.js';

function createSidebarShellDom() {
    const classSet = new Set();
    const doc = {
        activeElement: null,
        body: {
            children: [],
            classList: {
                add: (name) => classSet.add(name),
                remove: (name) => classSet.delete(name),
                contains: (name) => classSet.has(name),
            },
        },
        defaultView: {
            dispatchEvent() {},
        },
    };

    const makeEl = (tagName, id = null, parent = null) => {
        const attrs = new Map();
        const el = {
            tagName,
            id,
            parentElement: parent,
            children: [],
            inert: false,
            isConnected: true,
            dataset: {},
            setAttribute(name, value) {
                attrs.set(name, String(value));
            },
            getAttribute(name) {
                return attrs.has(name) ? attrs.get(name) : null;
            },
            removeAttribute(name) {
                attrs.delete(name);
            },
            hasAttribute(name) {
                return attrs.has(name);
            },
            focus() {
                doc.activeElement = el;
            },
            contains(target) {
                let cursor = target;
                while (cursor) {
                    if (cursor === el) return true;
                    cursor = cursor.parentElement;
                }
                return false;
            },
        };
        if (parent) parent.children.push(el);
        return el;
    };

    const sidebarEl = makeEl('ASIDE', 'sidebar', doc.body);
    const sidebarOverlayEl = makeEl('DIV', 'sidebarOverlay', doc.body);
    const mainWrapperEl = makeEl('DIV', 'mainWrapper', doc.body);
    const toastRegionEl = makeEl('DIV', 'adasi-toast-region', doc.body);
    toastRegionEl.classList = { contains: (cls) => cls === 'adasi-toast-region' };
    const mobileToggleBtn = makeEl('BUTTON', null, mainWrapperEl);
    mobileToggleBtn.focus();

    return {
        doc,
        sidebarEl,
        sidebarOverlayEl,
        mainWrapperEl,
        toastRegionEl,
        mobileToggleBtn,
    };
}

test('mobile sidebar drawer applies dialog semantics, inerts #mainWrapper while keeping #sidebarOverlay interactive, and restores focus on close', () => {
    const {
        doc,
        sidebarEl,
        sidebarOverlayEl,
        mainWrapperEl,
        toastRegionEl,
        mobileToggleBtn,
    } = createSidebarShellDom();

    try {
        // Initial mobile closed baseline
        syncMobileSidebarDrawerModality({
            sidebarEl,
            isOpen: false,
            isDesktop: false,
            restoreFocus: false,
            doc,
        });
        assert.equal(sidebarEl.inert, true);
        assert.equal(sidebarEl.getAttribute('role'), null);
        assert.equal(sidebarEl.getAttribute('aria-modal'), null);
        assert.equal(mainWrapperEl.inert, false);

        // Open mobile drawer
        syncMobileSidebarDrawerModality({
            sidebarEl,
            isOpen: true,
            isDesktop: false,
            triggerEl: mobileToggleBtn,
            doc,
        });
        assert.equal(sidebarEl.inert, false);
        assert.equal(sidebarEl.getAttribute('role'), 'dialog');
        assert.equal(sidebarEl.getAttribute('aria-modal'), 'true');
        assert.equal(sidebarEl.getAttribute('aria-hidden'), 'false');
        assert.equal(mainWrapperEl.inert, true);
        assert.equal(sidebarOverlayEl.inert, false, 'backdrop scrim must remain clickable when mobile sidebar opens');
        assert.equal(toastRegionEl.inert, false);

        // Move focus into drawer, then close via Esc / backdrop -> releases background & restores toggle focus
        const navLink = { isConnected: true, focus() { doc.activeElement = this; } };
        navLink.focus();

        syncMobileSidebarDrawerModality({
            sidebarEl,
            isOpen: false,
            isDesktop: false,
            restoreFocus: true,
            doc,
        });
        assert.equal(mainWrapperEl.inert, false);
        assert.equal(sidebarEl.getAttribute('role'), null);
        assert.equal(sidebarEl.getAttribute('aria-modal'), null);
        assert.equal(sidebarEl.inert, true);
        assert.equal(doc.activeElement, mobileToggleBtn);
    } finally {
        resetOverlayModality(doc);
    }
});

test('resizing from open mobile drawer to desktop releases modality and keeps both sidebar and mainWrapper non-inert', () => {
    const { doc, sidebarEl, mainWrapperEl, mobileToggleBtn } = createSidebarShellDom();

    try {
        syncMobileSidebarDrawerModality({
            sidebarEl,
            isOpen: true,
            isDesktop: false,
            triggerEl: mobileToggleBtn,
            doc,
        });
        assert.equal(mainWrapperEl.inert, true);
        assert.equal(sidebarEl.getAttribute('role'), 'dialog');

        // Transition to desktop viewport
        syncMobileSidebarDrawerModality({
            sidebarEl,
            isOpen: false,
            isDesktop: true,
            restoreFocus: false,
            doc,
        });
        assert.equal(mainWrapperEl.inert, false);
        assert.equal(sidebarEl.inert, false);
        assert.equal(sidebarEl.getAttribute('role'), null);
        assert.equal(sidebarEl.getAttribute('aria-modal'), null);
        assert.equal(sidebarEl.getAttribute('aria-hidden'), 'false');
    } finally {
        resetOverlayModality(doc);
    }
});

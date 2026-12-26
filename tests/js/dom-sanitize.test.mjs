import test from 'node:test';
import assert from 'node:assert/strict';
import { sanitizeHtmlToFragment } from '../../resources/js/dom-sanitize.js';

function makeNode(tag, attrs = {}, { isConnected = true, children = [], content = null } = {}) {
    const map = new Map(Object.entries(attrs));
    const node = {
        tagName: tag.toUpperCase(),
        isConnected,
        namespaceURI: 'http://www.w3.org/1999/xhtml',
        parentNode: null,
        removed: false,
        attributes: Array.from(map.entries()).map(([name, value]) => ({ name, value })),
        getAttribute(name) {
            return map.get(name) ?? null;
        },
        removeAttribute(name) {
            map.delete(name);
            this.attributes = Array.from(map.entries()).map(([k, v]) => ({ name: k, value: v }));
        },
        remove() {
            this.removed = true;
            if (this.parentNode?.childNodes) {
                this.parentNode.childNodes = this.parentNode.childNodes.filter((child) => child !== this);
            }
            this.parentNode = null;
        },
        closest() {
            return null;
        },
        content,
        childNodes: children,
        contains(target) {
            if (target === this) return true;
            return this.childNodes.some((child) => child === target || child.contains?.(target));
        },
        querySelectorAll() {
            const list = [];
            for (const child of this.childNodes) {
                list.push(child);
                if (typeof child.querySelectorAll === 'function') {
                    list.push(...child.querySelectorAll('*'));
                }
            }
            return list;
        },
    };
    for (const child of children) {
        child.parentNode = node;
    }
    return node;
}

test('sanitizeHtmlToFragment sanitizes descendants inside <template>.content even when isConnected is false', () => {
    const innerImg = makeNode('img', { src: 'x', onerror: 'alert(1)' }, { isConnected: false });
    const innerScript = makeNode('script', {}, { isConnected: false });
    const innerLink = makeNode('a', { href: 'javascript:alert(1)' }, { isConnected: false });
    const tplContent = {
        childNodes: [innerImg, innerScript, innerLink],
        contains(target) {
            return this.childNodes.some((child) => child === target || child.contains?.(target));
        },
        querySelectorAll() {
            return [...this.childNodes];
        },
    };
    innerImg.parentNode = tplContent;
    innerScript.parentNode = tplContent;
    innerLink.parentNode = tplContent;

    const tpl = makeNode('template', {}, { isConnected: true, content: tplContent });
    const fakeBody = makeNode('body', {}, { isConnected: true, children: [tpl] });

    const originalParser = globalThis.DOMParser;
    globalThis.DOMParser = class {
        parseFromString() {
            return { body: fakeBody };
        }
    };
    try {
        const fakeDoc = {
            createDocumentFragment: () => ({ append() {} }),
            adoptNode: (n) => n,
        };
        sanitizeHtmlToFragment('<template><img src=x onerror=alert(1)><script>evil()</script><a href="javascript:alert(1)">x</a></template>', fakeDoc, {
            allowTemplate: true,
        });
    } finally {
        globalThis.DOMParser = originalParser;
    }

    assert.equal(innerImg.getAttribute('onerror'), null);
    assert.equal(innerScript.removed, true);
    assert.equal(innerLink.getAttribute('href'), null);
});

test('sanitizeHtmlToFragment skips already-removed descendants inside a container', () => {
    const child = makeNode('img', { src: 'x', onerror: 'alert(1)' }, { isConnected: true });
    const iframe = makeNode('iframe', { src: 'https://evil.example' }, { isConnected: true, children: [child] });
    const fakeBody = makeNode('body', {}, { isConnected: true, children: [iframe] });

    const originalParser = globalThis.DOMParser;
    globalThis.DOMParser = class {
        parseFromString() {
            return { body: fakeBody };
        }
    };
    try {
        const fakeDoc = {
            createDocumentFragment: () => ({ append() {} }),
            adoptNode: (n) => n,
        };
        sanitizeHtmlToFragment('<iframe src="https://evil.example"><img src=x onerror=alert(1)></iframe>', fakeDoc, {});
    } finally {
        globalThis.DOMParser = originalParser;
    }

    assert.equal(iframe.removed, true);
    // Descendant was skipped after parent iframe detachment; its own attribute was not mutated needlessly.
    assert.equal(child.getAttribute('onerror'), 'alert(1)');
});

import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { test } from 'node:test';

const views = [
    'resources/views/conversations/show.blade.php',
    'resources/views/partials/chat-drawer.blade.php',
];

for (const view of views) {
    const source = readFileSync(new URL(`../../${view}`, import.meta.url), 'utf8');

    test(`${view} checks the HTTP status before parsing send and quick-action responses`, () => {
        const parser = source.indexOf('async function readChatMutation(');
        assert.notEqual(parser, -1, 'Both mutations must use the guarded parser.');
        const statusCheck = source.indexOf('if (!response.ok)', parser);
        const jsonRead = source.indexOf('response.json()', parser);
        assert.ok(statusCheck > parser && statusCheck < jsonRead);
        assert.match(source.slice(statusCheck, jsonRead + 80), /response\.json\(\)\.catch\(/);
        assert.equal((source.match(/\.then\(\(response\) => readChatMutation\(response,/g) || []).length, 2);
        assert.doesNotMatch(source, /\.then\(\s*(?:res|response)\s*=>\s*(?:res|response)\.json\(/);
    });

    test(`${view} announces a failed send and exposes a retry control`, () => {
        assert.match(source, /role="status"[^>]*data-chat-send-status/);
        assert.match(source, /type="button"[^>]*data-chat-send-retry[^>]*hidden/);
        assert.match(source, /common\.chat\.not_sent/);
        assert.match(source, /common\.chat\.send_again/);
        assert.match(source, /isComposing\s*\|\|\s*\w+\.keyCode\s*===\s*229/);
    });
}

test('the drawer passes its element to the overlay modality API', () => {
    const drawer = readFileSync(new URL(`../../${views[1]}`, import.meta.url), 'utf8');
    assert.match(drawer, /AdasiOverlayModality\?\.acquire\?\.\(drawerEl,/);
    assert.match(drawer, /AdasiOverlayModality\?\.release\?\.\(drawerEl,/);
});

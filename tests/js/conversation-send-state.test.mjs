import { readdirSync, readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { test } from 'node:test';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const drawerModules = readdirSync(new URL('../../resources/js/chat-drawer/', import.meta.url))
    .map((file) => read(`resources/js/chat-drawer/${file}`)).join('\n');
const surfaces = [
    ['resources/views/conversations/show.blade.php', read('resources/views/conversations/show.blade.php')],
    ['the chat drawer', `${read('resources/views/partials/chat-drawer.blade.php')}\n${drawerModules}`],
];

for (const [surface, source] of surfaces) {
    test(`${surface} checks the HTTP status before parsing send and quick-action responses`, () => {
        const parser = source.indexOf('async function readChatMutation(');
        assert.notEqual(parser, -1, 'Both mutations must use the guarded parser.');
        const statusCheck = source.indexOf('if (!response.ok)', parser);
        const jsonRead = source.indexOf('response.json()', parser);
        assert.ok(statusCheck > parser && statusCheck < jsonRead);
        assert.match(source.slice(statusCheck, jsonRead + 80), /response\.json\(\)\.catch\(/);
        assert.equal((source.match(/\.then\(\(response\) => readChatMutation\(response,/g) || []).length, 2);
        assert.doesNotMatch(source, /\.then\(\s*(?:res|response)\s*=>\s*(?:res|response)\.json\(/);
    });

    test(`${surface} announces a failed send and exposes a retry control`, () => {
        assert.match(source, /role="status"[^>]*data-chat-send-status/);
        assert.match(source, /type="button"[^>]*data-chat-send-retry[^>]*hidden/);
        assert.match(source, /common\.chat\.not_sent/);
        assert.match(source, /common\.chat\.send_again/);
        assert.match(source, /isComposing\s*\|\|\s*\w+\.keyCode\s*===\s*229/);
    });
}

test('the drawer passes its element to the overlay modality API', () => {
    assert.match(drawerModules, /AdasiOverlayModality\?\.acquire\?\.\(drawerEl,/);
    assert.match(drawerModules, /AdasiOverlayModality\?\.release\?\.\(drawerEl,/);
});

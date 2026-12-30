import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

const read = (path) => readFileSync(path, 'utf8');

test('every ui-input-group class used in a view is styled in app.css', () => {
    const css = read('resources/css/app.css');
    const unknown = readdirSync('resources/views', { recursive: true })
        .filter((file) => file.endsWith('.blade.php'))
        .flatMap((file) => (read(join('resources/views', file)).match(/ui-input-group[\w-]*/g) ?? [])
            .filter((name) => !new RegExp(`\\.${name}(?![\\w-])`).test(css))
            .map((name) => `${file}: ${name}`));

    assert.deepEqual(unknown, []);
});

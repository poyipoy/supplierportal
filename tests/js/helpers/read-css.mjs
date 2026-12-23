import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Reads a CSS entry file and inlines `@import "./tokens.css";` so static tests
 * inspecting `:root` and `:root[data-theme="dark"]` see the shared token sheet
 * without pulling unrelated feature stylesheets (such as workspace-shell or flush).
 */
export function readCssWithImports(fileOrUrl) {
    const filePath = fileOrUrl instanceof URL ? fileURLToPath(fileOrUrl) : path.resolve(fileOrUrl);
    const source = readFileSync(filePath, 'utf8');
    const dir = path.dirname(filePath);
    return source.replace(/@import\s+["'](\.\/tokens\.css)["']\s*;/g, (_match, relPath) => {
        const target = path.resolve(dir, relPath);
        return readFileSync(target, 'utf8');
    });
}

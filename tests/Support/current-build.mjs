/**
 * Saved fixture pages keep the asset URLs of the build they were rendered with. Point the app stylesheet and the
 * app script at the current build, and drop the preload hints because they name files that may be gone.
 * Built files share one neutral name, so they are recognised by their tag and not by their file name.
 */
export function withCurrentBuild(html, manifest) {
    const css = `/build/${manifest['resources/css/app.css'].file}`;
    const js = `/build/${manifest['resources/js/app.js'].file}`;

    return html
        .replace(/<link rel="(?:module)?preload"[^>]*\/build\/assets\/[^>]*>/g, '')
        .replace(/(<link rel="stylesheet"[^>]*)\/build\/assets\/[\w.-]+\.css/g, `$1${css}`)
        .replace(/(<script type="module"[^>]*)\/build\/assets\/[\w.-]+\.js/, `$1${js}`);
}

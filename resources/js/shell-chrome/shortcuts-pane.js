/**
 * Quick Shortcuts slide-over pane (Favorites, Bookmarks, Recently Closed).
 * Reads live WorkspaceShell state when present, with safe localStorage + sidebar
 * fallback on authenticated non-shell pages (e.g. Profile / Security).
 */
import { isSameOriginHttpUrl } from '../origin-validator.js';

function normalizePath(rawUrl, origin) {
    try {
        const parsed = new URL(rawUrl, origin);
        return parsed.pathname.replace(/\/+$/, '') || '/';
    } catch {
        return '';
    }
}

function readLocalJson(storage, key, fallback = []) {
    try {
        const raw = storage?.getItem(key);
        if (!raw) return fallback;
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : fallback;
    } catch {
        return fallback;
    }
}

function buildSidebarCatalog(documentRef, origin) {
    const map = new Map();
    documentRef.querySelectorAll?.('#sidebar a.sidebar-link[href]').forEach((link) => {
        const rawHref = link.getAttribute('href') || '';
        if (!rawHref || !isSameOriginHttpUrl(rawHref, origin)) return;
        const absUrl = new URL(rawHref, origin).toString();
        const path = normalizePath(absUrl, origin);
        if (!path || map.has(path)) return;
        const label = (
            link.querySelector('.sidebar-link-label')?.textContent
            || link.dataset?.sidebarTooltip
            || link.getAttribute('aria-label')
            || link.textContent
            || ''
        ).trim();
        map.set(path, { label: label || path, category: '', href: absUrl, normalizedPath: path });
    });
    return map;
}

function readSnapshotFallback(config, windowRef, documentRef) {
    const origin = windowRef.location?.origin || 'http://localhost';
    const suffix = `${config?.accountId || 'guest'}:${config?.portalScope || 'import'}`;
    const storage = windowRef.localStorage;
    const sidebarMap = buildSidebarCatalog(documentRef, origin);

    const favKey = `adasi:workspace:favorites:${suffix}`;
    const bmKey = `adasi:workspace:bookmarks:${suffix}`;
    const recentKey = `adasi:workspace:recently-closed:${suffix}`;

    const favorites = readLocalJson(storage, favKey, [])
        .map((path) => sidebarMap.get(String(path || '').replace(/\/+$/, '') || '/'))
        .filter(Boolean);

    const bookmarks = readLocalJson(storage, bmKey, [])
        .filter((item) => item && typeof item.url === 'string' && isSameOriginHttpUrl(item.url, origin))
        .map((item) => ({
            label: String(item.label || item.url).trim(),
            category: '',
            href: new URL(item.url, origin).toString(),
            normalizedPath: normalizePath(item.url, origin),
            moduleKey: item.moduleKey || null,
        }));

    const recentlyClosed = readLocalJson(storage, recentKey, [])
        .filter((item) => item && typeof item.url === 'string' && isSameOriginHttpUrl(item.url, origin))
        .map((item) => ({
            label: String(item.label || item.url).trim(),
            url: new URL(item.url, origin).toString(),
            moduleKey: item.moduleKey || null,
        }));

    return {
        favorites,
        bookmarks,
        recentlyClosed,
        removeFavorite: (path) => {
            const next = readLocalJson(storage, favKey, []).filter((p) => p !== path);
            try { storage?.setItem(favKey, JSON.stringify(next)); } catch {}
        },
        removeBookmark: (url) => {
            const next = readLocalJson(storage, bmKey, []).filter((b) => b?.url !== url);
            try { storage?.setItem(bmKey, JSON.stringify(next)); } catch {}
        },
    };
}

export function renderShortcutsPane({
    drawer,
    config,
    copy,
    triggerEl = null,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    const scCopy = copy?.drawer?.shortcuts || {};
    const origin = windowRef.location?.origin || 'http://localhost';
    let query = '';
    let contentWrap = null;

    const getSource = () => {
        const shell = windowRef.AdasiWorkspaceShell;
        if (shell && typeof shell.getShortcutsSnapshot === 'function') {
            const snap = shell.getShortcutsSnapshot();
            return {
                favorites: Array.isArray(snap?.favorites) ? snap.favorites : [],
                bookmarks: Array.isArray(snap?.bookmarks) ? snap.bookmarks : [],
                recentlyClosed: Array.isArray(snap?.recentlyClosed) ? snap.recentlyClosed : [],
                removeFavorite: (path) => shell.removeFavoritePath?.(path),
                removeBookmark: (url) => shell.removeBookmarkUrl?.(url),
                reopenRecent: (url) => shell.reopenRecentlyClosed?.(url),
                hasWorkspaceShell: true,
            };
        }

        const fb = readSnapshotFallback(config, windowRef, documentRef);
        return {
            ...fb,
            reopenRecent: (url) => {
                if (isSameOriginHttpUrl(url, origin)) {
                    windowRef.location.assign(url);
                }
            },
            hasWorkspaceShell: false,
        };
    };

    const navigateTo = (url) => {
        if (!url || !isSameOriginHttpUrl(url, origin)) return;
        drawer.close({ restoreFocus: false });
        if (typeof windowRef.AdasiNavigateUrl === 'function') {
            windowRef.AdasiNavigateUrl(url);
        } else {
            windowRef.location.assign(url);
        }
    };

    const buildSection = (heading, items, emptyText, rowBuilder) => {
        const section = documentRef.createElement('section');
        section.className = 'shell-drawer-section';

        const h = documentRef.createElement('h3');
        h.className = 'shell-drawer-section__heading';
        h.textContent = `${heading} (${items.length})`;
        section.appendChild(h);

        if (items.length === 0) {
            const empty = documentRef.createElement('p');
            empty.className = 'tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:py-1';
            empty.textContent = emptyText;
            section.appendChild(empty);
            return section;
        }

        const ul = documentRef.createElement('ul');
        ul.className = 'shell-drawer-list';
        items.forEach((item) => ul.appendChild(rowBuilder(item)));
        section.appendChild(ul);
        return section;
    };

    const buildListContent = () => {
        if (!contentWrap) return;
        contentWrap.replaceChildren();

        const source = getSource();
        const needle = query.trim().toLowerCase();
        const matches = (label, meta = '') => !needle
            || String(label || '').toLowerCase().includes(needle)
            || String(meta || '').toLowerCase().includes(needle);

        const favorites = source.favorites.filter((item) => matches(item.label, item.category));
        const bookmarks = source.bookmarks.filter((item) => matches(item.label, item.category));
        const recent = source.recentlyClosed.filter((item) => matches(item.label, item.url));

        if (needle && favorites.length === 0 && bookmarks.length === 0 && recent.length === 0) {
            contentWrap.appendChild(drawer.buildEmpty({
                icon: 'search',
                title: scCopy.no_matches || 'No shortcuts match your filter.',
            }));
            return;
        }

        const makeRow = ({ label, meta, primaryAria, onOpen, actionIcon, actionAria, onAction }) => {
            const li = documentRef.createElement('li');
            li.className = 'shell-drawer-row';

            const mainBtn = documentRef.createElement('button');
            mainBtn.type = 'button';
            mainBtn.className = 'shell-drawer-row__main ui-focus-ring';
            mainBtn.setAttribute('aria-label', primaryAria);

            const titleSpan = documentRef.createElement('span');
            titleSpan.className = 'shell-drawer-row__title';
            titleSpan.textContent = label;
            mainBtn.appendChild(titleSpan);

            if (meta) {
                const metaSpan = documentRef.createElement('span');
                metaSpan.className = 'shell-drawer-row__meta';
                metaSpan.textContent = meta;
                mainBtn.appendChild(metaSpan);
            }

            mainBtn.addEventListener('click', onOpen);
            li.appendChild(mainBtn);

            if (onAction) {
                const actBtn = documentRef.createElement('button');
                actBtn.type = 'button';
                actBtn.className = 'shell-drawer-row__action ui-focus-ring';
                actBtn.setAttribute('aria-label', actionAria);
                const icon = drawer.cloneIcon(actionIcon);
                if (icon) actBtn.appendChild(icon);
                actBtn.addEventListener('click', (event) => {
                    event.stopPropagation();
                    onAction();
                });
                li.appendChild(actBtn);
            }

            return li;
        };

        contentWrap.appendChild(buildSection(
            scCopy.favorites || 'Favorites',
            favorites,
            scCopy.empty_favorites || 'No favorites yet.',
            (item) => makeRow({
                label: item.label,
                meta: item.category,
                primaryAria: (scCopy.open_item || 'Open :label').replace(':label', item.label),
                onOpen: () => navigateTo(item.href),
                actionIcon: 'x',
                actionAria: (scCopy.remove_item || 'Remove :label').replace(':label', item.label),
                onAction: () => {
                    source.removeFavorite(item.normalizedPath);
                    buildListContent();
                },
            }),
        ));

        contentWrap.appendChild(buildSection(
            scCopy.bookmarks || 'Bookmarks',
            bookmarks,
            scCopy.empty_bookmarks || 'No bookmarks yet.',
            (item) => makeRow({
                label: item.label,
                meta: item.category,
                primaryAria: (scCopy.open_item || 'Open :label').replace(':label', item.label),
                onOpen: () => navigateTo(item.href),
                actionIcon: 'x',
                actionAria: (scCopy.remove_item || 'Remove :label').replace(':label', item.label),
                onAction: () => {
                    source.removeBookmark(item.href);
                    buildListContent();
                },
            }),
        ));

        contentWrap.appendChild(buildSection(
            scCopy.recently_closed || 'Recently Closed',
            recent,
            scCopy.empty_recent || 'No recently closed sessions.',
            (item) => makeRow({
                label: item.label,
                meta: '',
                primaryAria: (scCopy.reopen_item || 'Reopen :label').replace(':label', item.label),
                onOpen: () => {
                    drawer.close({ restoreFocus: false });
                    source.reopenRecent(item.url);
                },
                actionIcon: 'rotate-ccw',
                actionAria: (scCopy.reopen_item || 'Reopen :label').replace(':label', item.label),
                onAction: () => {
                    drawer.close({ restoreFocus: false });
                    source.reopenRecent(item.url);
                },
            }),
        ));
    };

    const onShortcutsUpdated = () => {
        if (drawer.isOpen() && drawer.activeTool() === 'shortcuts') {
            buildListContent();
        }
    };

    drawer.open({
        tool: 'shortcuts',
        title: scCopy.title || 'Quick Shortcuts',
        subtitle: scCopy.subtitle || '',
        triggerEl,
        onClose: () => {
            windowRef.removeEventListener?.('adasi:shortcuts-updated', onShortcutsUpdated);
        },
    });

    // Search filter control
    const searchWrap = documentRef.createElement('div');
    searchWrap.className = 'shell-drawer-search';
    const searchIcon = documentRef.createElement('span');
    searchIcon.className = 'shell-drawer-search__icon';
    searchIcon.setAttribute('aria-hidden', 'true');
    const sIcon = drawer.cloneIcon('search');
    if (sIcon) searchIcon.appendChild(sIcon);

    const searchInput = documentRef.createElement('input');
    searchInput.type = 'search';
    searchInput.className = 'ui-input ui-focus-ring shell-drawer-search__input';
    searchInput.placeholder = scCopy.search_placeholder || 'Filter shortcuts...';
    searchInput.setAttribute('aria-label', scCopy.search_label || 'Filter shortcuts');
    searchInput.addEventListener('input', () => {
        query = searchInput.value;
        buildListContent();
    });
    searchWrap.append(searchIcon, searchInput);

    contentWrap = documentRef.createElement('div');
    contentWrap.className = 'tw:flex tw:flex-col tw:gap-4';

    drawer.setBody([searchWrap, contentWrap]);

    if (typeof windowRef.AdasiWorkspaceShell?.selectShortcuts === 'function') {
        const homeBtn = documentRef.createElement('button');
        homeBtn.type = 'button';
        homeBtn.className = 'shell-drawer-footer-link ui-focus-ring';
        const bmIcon = drawer.cloneIcon('bookmark');
        if (bmIcon) homeBtn.appendChild(bmIcon);
        const homeLabel = documentRef.createElement('span');
        homeLabel.textContent = scCopy.open_shortcuts_home || 'Open full Shortcuts board';
        homeBtn.appendChild(homeLabel);
        homeBtn.addEventListener('click', () => {
            drawer.close({ restoreFocus: false });
            windowRef.AdasiWorkspaceShell?.selectShortcuts?.();
        });
        drawer.setFooter(homeBtn);
    }

    windowRef.addEventListener?.('adasi:shortcuts-updated', onShortcutsUpdated);
    buildListContent();
}


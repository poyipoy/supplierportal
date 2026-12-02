export const SIDEBAR_TREE_STATE_VERSION = 1;
export const FLYOUT_VIEWPORT_PADDING = 8;

/**
 * Parse and sanitize persisted sidebar tree state against the currently rendered group IDs.
 */
export const parsePersistedState = (rawJson, validGroupIds) => {
    if (typeof rawJson !== 'string' || !rawJson.trim()) {
        return null;
    }

    let parsed;
    try {
        parsed = JSON.parse(rawJson);
    } catch {
        return null;
    }

    if (!parsed || typeof parsed !== 'object' || parsed.v !== SIDEBAR_TREE_STATE_VERSION) {
        return null;
    }

    if (!Array.isArray(parsed.expanded)) {
        return null;
    }

    const validSet = validGroupIds instanceof Set ? validGroupIds : new Set(validGroupIds || []);
    const expanded = [];
    const seen = new Set();

    for (const id of parsed.expanded) {
        if (typeof id !== 'string' || !validSet.has(id) || seen.has(id)) {
            continue;
        }
        seen.add(id);
        expanded.push(id);
    }

    return { v: SIDEBAR_TREE_STATE_VERSION, expanded };
};

/**
 * Create a pure state machine governing independent multi-expand groups (opening one group never
 * collapses another), active reveal, and search snapshots.
 */
export const createSidebarTreeState = ({
    groups = [],
    initialExpandedIds = [],
    persistedState = null,
} = {}) => {
    const groupMap = new Map();
    for (const group of groups) {
        if (!group || typeof group.id !== 'string') continue;
        groupMap.set(group.id, {
            id: group.id,
            level: Number(group.level) || 1,
            parentId: group.parentId || null,
        });
    }

    const expandedSet = new Set();
    const seedIds = Array.isArray(persistedState?.expanded)
        ? persistedState.expanded
        : initialExpandedIds;

    for (const id of seedIds) {
        if (groupMap.has(id)) {
            expandedSet.add(id);
        }
    }

    // Ensure initial active ancestors are always open even when persisted state exists.
    for (const id of initialExpandedIds) {
        if (groupMap.has(id)) {
            expandedSet.add(id);
        }
    }

    let searching = false;
    let searchQuery = '';
    let preSearchSnapshot = null;

    const setGroupExpanded = (groupId, nextExpanded) => {
        if (!groupMap.has(groupId)) return false;

        if (nextExpanded) {
            expandedSet.add(groupId);
        } else {
            expandedSet.delete(groupId);
        }

        return true;
    };

    const toggleGroup = (groupId) => {
        if (!groupMap.has(groupId)) return false;
        return setGroupExpanded(groupId, !expandedSet.has(groupId));
    };

    const revealGroupChain = (ancestorGroupIds = []) => {
        const validChain = ancestorGroupIds.filter((id) => groupMap.has(id));
        if (!validChain.length) return false;

        for (const id of validChain) {
            expandedSet.add(id);
            if (searching && preSearchSnapshot) {
                preSearchSnapshot.add(id);
            }
        }

        return true;
    };

    const beginSearch = (query, matchingGroupIds = []) => {
        const normalized = String(query || '').trim();
        if (!normalized) {
            return clearSearch();
        }

        if (!searching) {
            preSearchSnapshot = new Set(expandedSet);
            searching = true;
        }

        searchQuery = normalized;
        expandedSet.clear();
        for (const id of matchingGroupIds) {
            if (groupMap.has(id)) {
                expandedSet.add(id);
            }
        }

        return true;
    };

    const clearSearch = () => {
        if (!searching) {
            searchQuery = '';
            return false;
        }

        searching = false;
        searchQuery = '';
        expandedSet.clear();
        if (preSearchSnapshot) {
            for (const id of preSearchSnapshot) {
                if (groupMap.has(id)) {
                    expandedSet.add(id);
                }
            }
        }
        preSearchSnapshot = null;
        return true;
    };

    const isExpanded = (groupId) => expandedSet.has(groupId);
    const isSearching = () => searching;
    const getSearchQuery = () => searchQuery;
    const getExpandedIds = () => [...expandedSet];

    const serializeState = () => {
        const source = searching && preSearchSnapshot ? preSearchSnapshot : expandedSet;
        return JSON.stringify({
            v: SIDEBAR_TREE_STATE_VERSION,
            expanded: [...source].filter((id) => groupMap.has(id)),
        });
    };

    return {
        isExpanded,
        isSearching,
        getSearchQuery,
        getExpandedIds,
        setGroupExpanded,
        toggleGroup,
        revealGroupChain,
        beginSearch,
        clearSearch,
        serializeState,
    };
};

/**
 * Split label text into safe plain-text and matched-substring segments (case-insensitive, zero HTML parsing).
 */
export const splitHighlightSegments = (text, query) => {
    const source = String(text ?? '');
    const needle = String(query ?? '').trim();
    if (!source || !needle) {
        return [{ text: source, match: false }];
    }

    const lowerSource = source.toLowerCase();
    const lowerNeedle = needle.toLowerCase();
    const segments = [];
    let cursor = 0;

    while (cursor < source.length) {
        const foundAt = lowerSource.indexOf(lowerNeedle, cursor);
        if (foundAt === -1) {
            segments.push({ text: source.slice(cursor), match: false });
            break;
        }
        if (foundAt > cursor) {
            segments.push({ text: source.slice(cursor, foundAt), match: false });
        }
        segments.push({ text: source.slice(foundAt, foundAt + needle.length), match: true });
        cursor = foundAt + needle.length;
    }

    return segments.length ? segments : [{ text: source, match: false }];
};

const triangleSign = (p1, p2, p3) => (
    (p1.x - p3.x) * (p2.y - p3.y) - (p2.x - p3.x) * (p1.y - p3.y)
);

/**
 * Determine whether `point` lies inside the diagonal aim corridor from `origin` toward `childRect`,
 * so moving toward an open child panel across sibling rows does not switch or close it.
 */
export const isPointInAimTriangle = (point, origin, childRect, direction = 'right') => {
    if (!point || !origin || !childRect) {
        return false;
    }

    const isRight = direction !== 'left';
    if (isRight && point.x <= origin.x) {
        return false;
    }
    if (!isRight && point.x >= origin.x) {
        return false;
    }

    const edgeX = isRight ? childRect.left : childRect.right;
    const cornerTop = { x: edgeX, y: childRect.top - 12 };
    const cornerBottom = { x: edgeX, y: childRect.bottom + 12 };

    const d1 = triangleSign(point, origin, cornerTop);
    const d2 = triangleSign(point, cornerTop, cornerBottom);
    const d3 = triangleSign(point, cornerBottom, origin);

    const hasNeg = (d1 < 0) || (d2 < 0) || (d3 < 0);
    const hasPos = (d1 > 0) || (d2 > 0) || (d3 > 0);

    return !(hasNeg && hasPos);
};

/**
 * Compute edge-to-edge fixed viewport coordinates for a cascading flyout panel with vertical clamp and right-edge flip.
 */
export const computeFlyoutPanelPosition = ({
    anchorRect,
    panelWidth = 240,
    panelHeight = 200,
    viewportWidth = 1280,
    viewportHeight = 800,
    depth = 1,
    preferredDirection = 'right',
    padding = FLYOUT_VIEWPORT_PADDING,
} = {}) => {
    const safeVw = Math.max(320, Number(viewportWidth) || 1280);
    const safeVh = Math.max(240, Number(viewportHeight) || 800);
    const width = Math.min(Math.max(160, Number(panelWidth) || 240), safeVw - padding * 2);
    const maxHeight = Math.max(120, safeVh - padding * 2);
    const height = Math.min(Math.max(40, Number(panelHeight) || 200), maxHeight);
    const overlap = depth > 1 ? 1 : 0;

    let direction = preferredDirection === 'left' ? 'left' : 'right';
    let left;

    if (direction === 'right') {
        const candidateRight = Math.round((anchorRect?.right ?? 64) - overlap);
        if (candidateRight + width <= safeVw - padding) {
            left = candidateRight;
        } else {
            const candidateLeft = Math.round((anchorRect?.left ?? 64) - width + overlap);
            if (candidateLeft >= padding) {
                direction = 'left';
                left = candidateLeft;
            } else {
                left = Math.max(padding, safeVw - width - padding);
            }
        }
    } else {
        const candidateLeft = Math.round((anchorRect?.left ?? 64) - width + overlap);
        if (candidateLeft >= padding) {
            left = candidateLeft;
        } else {
            const candidateRight = Math.round((anchorRect?.right ?? 64) - overlap);
            if (candidateRight + width <= safeVw - padding) {
                direction = 'right';
                left = candidateRight;
            } else {
                left = padding;
            }
        }
    }

    const rawTop = Math.round(anchorRect?.top ?? padding);
    const maxTop = Math.max(padding, safeVh - height - padding);
    const top = Math.min(maxTop, Math.max(padding, rawTop));

    return {
        left,
        top,
        direction,
        maxHeight,
    };
};

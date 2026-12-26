/**
 * Infor LN-style Admin Menu Access Management Alpine component.
 *
 * Features:
 * - Split-pane master-detail (By Role / By Account) with keyboard-resizable splitter
 * - Server-driven hierarchical tree with true tri-state group checkboxes (.indeterminate)
 * - Role baseline toggle + Per-user 3-way override (Inherit / Allow / Deny)
 * - Real-time search with auto-expand, status filters, bulk actions, dual-scope suppliers
 * - Unsaved-changes guard (tab switch, target switch, beforeunload)
 * - AdasiAlert native <dialog> confirmation & toast feedback without full page reload
 * - Native <dialog> Audit History viewer
 */
export function adminMenuAccess() {
    const STORAGE_KEY_WIDTH = 'adasi.menuAccess.leftWidth';
    const DESKTOP_BREAKPOINT = 1024;
    const MIN_LEFT_WIDTH = 0;
    const DEFAULT_LEFT_WIDTH = 320;
    const SPLITTER_FALLBACK_WIDTH = 10;

    function readBootstrap() {
        const el = document.getElementById('menuAccessBootstrap');
        if (!el) {
            return {};
        }
        try {
            return JSON.parse(el.textContent || '{}');
        } catch {
            return {};
        }
    }

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function formatTemplate(template, replacements = {}) {
        let out = String(template ?? '');
        for (const [key, value] of Object.entries(replacements)) {
            out = out.replaceAll(`:${key}`, String(value ?? ''));
        }
        return out;
    }

    function pluralize(template, count) {
        const parts = String(template ?? '').split('|');
        const chosen = parts.length > 1 ? (Number(count) === 1 ? parts[0] : parts[1]) : parts[0];
        return formatTemplate(chosen, { count });
    }

    return {
        bootstrap: {},
        i18n: {},
        endpoints: {},
        icons: {},

        // Workspace mode & split width
        mode: 'role', // 'role' | 'user'
        leftWidth: DEFAULT_LEFT_WIDTH,
        isDraggingSplitter: false,
        viewportWidth: typeof window !== 'undefined' ? (window.innerWidth || 1280) : 1280,
        splitContainerWidth: 0,
        splitterTrackWidth: SPLITTER_FALLBACK_WIDTH,
        resizeObserver: null,
        windowResizeHandler: null,
        dragCleanup: null,

        // Left pane — Roles
        roles: [],
        roleSearch: '',
        selectedProfileKey: null,

        // Left pane — Users
        users: [],
        usersLoaded: false,
        usersLoading: false,
        usersError: null,
        userSearch: '',
        userRoleFilter: '',
        userOverridesOnly: false,
        userPagination: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        selectedUserId: null,
        userSearchTimer: null,

        // Right pane — Active Matrix & Draft State
        matrix: null,
        matrixLoading: false,
        matrixError: null,
        saving: false,
        treeSearch: '',
        statusFilter: 'all', // 'all' | 'allowed' | 'denied' | 'overridden'
        expandedGroups: {},

        // Saved snapshots vs live drafts keyed by numeric menu_id
        roleOriginal: {},
        roleDraft: {},
        userOriginal: {},
        userDraft: {},

        // Audit History <dialog> & Screen Reader Announcements
        auditOpen: false,
        auditScope: 'current', // 'current' | 'all'
        auditLoading: false,
        auditError: null,
        auditLogs: [],
        srAnnouncement: '',

        // Unsaved leave handler & in-flight request race guards
        beforeUnloadHandler: null,
        matrixAbortController: null,
        matrixRequestSeq: 0,
        usersAbortController: null,
        usersRequestSeq: 0,
        auditAbortController: null,
        auditRequestSeq: 0,

        init() {
            const data = readBootstrap();
            this.bootstrap = data;
            this.i18n = data.i18n || {};
            this.endpoints = data.endpoints || {};
            this.icons = data.icons || {};
            this.roles = Array.isArray(data.roles) ? data.roles : [];
            this.selectedProfileKey = data.initialProfileKey || (this.roles[0]?.profile_key ?? null);

            this.measureSplitBounds();
            this.restoreLeftWidth();

            if (typeof this.$nextTick === 'function') {
                this.$nextTick(() => {
                    this.measureSplitBounds();
                    if (this.leftWidth > this.maxLeftWidth) {
                        this.leftWidth = this.maxLeftWidth;
                    }
                    const splitEl = this.$refs?.splitContainer;
                    if (splitEl && typeof ResizeObserver === 'function') {
                        this.resizeObserver = new ResizeObserver(() => {
                            this.measureSplitBounds();
                            if (this.leftWidth > this.maxLeftWidth) {
                                this.leftWidth = this.maxLeftWidth;
                            }
                        });
                        this.resizeObserver.observe(splitEl);
                    }
                });
            }

            this.windowResizeHandler = () => {
                this.measureSplitBounds();
                if (this.leftWidth > this.maxLeftWidth) {
                    this.leftWidth = this.maxLeftWidth;
                }
            };
            window.addEventListener('resize', this.windowResizeHandler, { passive: true });

            if (data.initialMatrix) {
                this.applyMatrix(data.initialMatrix);
            } else if (this.selectedProfileKey) {
                this.loadRoleMatrix(this.selectedProfileKey);
            }

            this.beforeUnloadHandler = (event) => {
                if (this.dirtyCount > 0) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            window.addEventListener('beforeunload', this.beforeUnloadHandler);
        },

        destroy() {
            this.dragCleanup?.();
            this.resizeObserver?.disconnect();
            if (this.windowResizeHandler) {
                window.removeEventListener('resize', this.windowResizeHandler);
            }
            if (this.beforeUnloadHandler) {
                window.removeEventListener('beforeunload', this.beforeUnloadHandler);
            }
            if (this.userSearchTimer) {
                clearTimeout(this.userSearchTimer);
            }
            this.matrixAbortController?.abort();
            this.usersAbortController?.abort();
            this.auditAbortController?.abort();
        },

        // ─── Split Pane Resizing ───
        get isDesktopSplit() {
            return this.viewportWidth >= DESKTOP_BREAKPOINT;
        },

        get maxLeftWidth() {
            const containerWidth = this.splitContainerWidth > 0
                ? this.splitContainerWidth
                : Math.max(360, this.viewportWidth - 64);
            const splitterWidth = this.splitterTrackWidth > 0
                ? this.splitterTrackWidth
                : SPLITTER_FALLBACK_WIDTH;
            return Math.max(1, Math.floor(containerWidth - splitterWidth));
        },

        get isLeftCollapsed() {
            return this.isDesktopSplit && this.leftWidth <= MIN_LEFT_WIDTH;
        },

        get isRightCollapsed() {
            return this.isDesktopSplit && this.leftWidth >= this.maxLeftWidth;
        },

        get splitterEdge() {
            if (this.isLeftCollapsed) return 'start';
            if (this.isRightCollapsed) return 'end';
            return null;
        },

        get splitterValueText() {
            return `${Math.round(this.leftWidth)}px`;
        },

        measureSplitBounds() {
            if (typeof window !== 'undefined') {
                this.viewportWidth = window.innerWidth || 1280;
            }
            const splitEl = this.$refs?.splitContainer;
            if (!splitEl) {
                return;
            }
            const splitWidth = Math.round(splitEl.getBoundingClientRect?.().width || 0);
            if (splitWidth > 0) {
                this.splitContainerWidth = splitWidth;
            }
            const splitterEl = this.$refs?.splitterEl || splitEl.querySelector?.('.ui-menu-access-splitter');
            const splitterWidth = Math.round(splitterEl?.getBoundingClientRect?.().width || 0);
            if (splitterWidth > 0) {
                this.splitterTrackWidth = splitterWidth;
            }
        },

        clearStoredLeftWidth() {
            try {
                window.localStorage.removeItem(STORAGE_KEY_WIDTH);
            } catch {
                // Storage unavailable
            }
        },

        restoreLeftWidth() {
            this.measureSplitBounds();
            try {
                const raw = Number.parseInt(window.localStorage.getItem(STORAGE_KEY_WIDTH) || '', 10);
                const max = this.maxLeftWidth;
                if (Number.isFinite(raw) && raw > MIN_LEFT_WIDTH && raw < max) {
                    this.leftWidth = raw;
                }
            } catch {
                // Storage unavailable
            }
        },

        applyLeftWidth(width, { persist = true, clear = false } = {}) {
            this.measureSplitBounds();
            const max = this.maxLeftWidth;
            const hasValue = width !== null && width !== undefined && String(width).trim() !== '';
            const numeric = hasValue ? Number(width) : NaN;
            const target = Number.isFinite(numeric) ? Math.round(numeric) : DEFAULT_LEFT_WIDTH;
            const clamped = Math.max(MIN_LEFT_WIDTH, Math.min(max, target));
            this.leftWidth = clamped;

            if (clear || (persist && (clamped <= MIN_LEFT_WIDTH || clamped >= max))) {
                this.clearStoredLeftWidth();
            } else if (persist) {
                try {
                    window.localStorage.setItem(STORAGE_KEY_WIDTH, String(clamped));
                } catch {
                    // Ignore storage quota issues
                }
            }
            return clamped;
        },

        persistLeftWidth(width) {
            return this.applyLeftWidth(width, { persist: true });
        },

        resetSplitterWidth() {
            const applied = this.applyLeftWidth(DEFAULT_LEFT_WIDTH, { persist: false, clear: true });
            this.announce(`${applied}px`);
            return applied;
        },

        startSplitterDrag(event) {
            const splitEl = this.$refs?.splitContainer;
            if (!splitEl || !this.isDesktopSplit) {
                return;
            }
            if (event.button !== undefined && event.button !== 0) {
                return;
            }
            event.preventDefault();
            this.dragCleanup?.();
            this.measureSplitBounds();
            this.isDraggingSplitter = true;

            const splitterEl = this.$refs?.splitterEl || event.currentTarget;
            const pointerId = event.pointerId;
            const startX = event.touches ? event.touches[0].clientX : event.clientX;
            const startWidth = this.leftWidth;
            let latestWidth = startWidth;

            const onMove = (moveEvent) => {
                const clientX = moveEvent.touches ? moveEvent.touches[0].clientX : moveEvent.clientX;
                latestWidth = this.applyLeftWidth(startWidth + (clientX - startX), { persist: false });
            };
            const finish = () => {
                this.isDraggingSplitter = false;
                window.removeEventListener('pointermove', onMove);
                window.removeEventListener('pointerup', finish);
                window.removeEventListener('pointercancel', finish);
                window.removeEventListener('blur', finish);
                splitterEl?.removeEventListener?.('lostpointercapture', finish);
                this.dragCleanup = null;
                try {
                    if (pointerId !== undefined && pointerId !== null && splitterEl?.hasPointerCapture?.(pointerId)) {
                        splitterEl.releasePointerCapture(pointerId);
                    }
                } catch {
                    // Ignore pointer capture release failures
                }
                this.applyLeftWidth(latestWidth, { persist: true });
            };

            this.dragCleanup = finish;
            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', finish);
            window.addEventListener('pointercancel', finish);
            window.addEventListener('blur', finish);
            splitterEl?.addEventListener?.('lostpointercapture', finish, { once: true });
            try {
                if (pointerId !== undefined && pointerId !== null) {
                    splitterEl?.setPointerCapture?.(pointerId);
                }
            } catch {
                // Ignore pointer capture failures
            }
        },

        handleSplitterKeydown(event) {
            if (!this.isDesktopSplit) {
                return;
            }
            const step = event.shiftKey ? 40 : 16;
            let applied = null;
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                applied = this.applyLeftWidth(this.leftWidth - step, { persist: true });
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                applied = this.applyLeftWidth(this.leftWidth + step, { persist: true });
            } else if (event.key === 'Home') {
                event.preventDefault();
                applied = this.applyLeftWidth(MIN_LEFT_WIDTH, { persist: true });
            } else if (event.key === 'End') {
                event.preventDefault();
                applied = this.applyLeftWidth(this.maxLeftWidth, { persist: true });
            } else if (event.key === 'Enter') {
                event.preventDefault();
                this.resetSplitterWidth();
                return;
            }
            if (applied !== null) {
                this.announce(`${applied}px`);
            }
        },

        // ─── Text, Accessibility & Icon Helpers ───
        announce(message) {
            const text = String(message || '').trim();
            if (!text) {
                return;
            }
            this.srAnnouncement = '';
            window.requestAnimationFrame(() => {
                this.srAnnouncement = text;
            });
        },

        async handleTabKeydown(event) {
            const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];
            if (!keys.includes(event.key)) {
                return;
            }
            event.preventDefault();
            let nextMode = this.mode;
            if (event.key === 'Home') {
                nextMode = 'role';
            } else if (event.key === 'End') {
                nextMode = 'user';
            } else {
                nextMode = this.mode === 'role' ? 'user' : 'role';
            }
            await this.switchMode(nextMode);
            if (this.mode === nextMode) {
                const ref = nextMode === 'role' ? this.$refs.tabRole : this.$refs.tabUser;
                ref?.focus();
            }
        },

        handleRadioGroupKeydown(event, row) {
            if (row.isLocked) {
                return;
            }
            const order = ['inherit', 'allow', 'deny'];
            const currentIndex = Math.max(0, order.indexOf(row.overrideEffect || 'inherit'));
            let nextIndex = null;

            if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                nextIndex = (currentIndex + 1) % order.length;
            } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                nextIndex = (currentIndex - 1 + order.length) % order.length;
            } else if (event.key === 'Home') {
                nextIndex = 0;
            } else if (event.key === 'End') {
                nextIndex = order.length - 1;
            }

            if (nextIndex === null) {
                return;
            }
            event.preventDefault();
            const nextEffect = order[nextIndex];
            this.setUserLeafEffect(row, nextEffect);
            const group = event.currentTarget?.closest('[role="radiogroup"]');
            this.$nextTick(() => {
                group?.querySelector(`[data-radio-effect="${nextEffect}"]`)?.focus();
            });
        },

        t(path, replacements = {}) {
            const parts = path.split('.');
            let current = this.i18n;
            for (const part of parts) {
                if (current && typeof current === 'object' && part in current) {
                    current = current[part];
                } else {
                    return path;
                }
            }
            return formatTemplate(current, replacements);
        },

        tPlural(path, count) {
            const parts = path.split('.');
            let current = this.i18n;
            for (const part of parts) {
                if (current && typeof current === 'object' && part in current) {
                    current = current[part];
                } else {
                    return String(count);
                }
            }
            return pluralize(current, count);
        },

        iconHtml(name, fallback = 'file-text') {
            if (typeof name === 'string' && Object.hasOwn(this.icons, name)) {
                return this.icons[name];
            }
            return Object.hasOwn(this.icons, fallback) ? this.icons[fallback] : '';
        },

        // ─── Filtered Left Lists ───
        get filteredRoles() {
            const q = this.roleSearch.trim().toLowerCase();
            if (!q) {
                return this.roles;
            }
            return this.roles.filter((role) =>
                String(role.label || '').toLowerCase().includes(q)
                || String(role.description || '').toLowerCase().includes(q)
                || String(role.profile_key || '').toLowerCase().includes(q)
            );
        },

        get dirtyCount() {
            if (!this.matrix) {
                return 0;
            }
            if (this.matrix.mode === 'role') {
                let count = 0;
                for (const [id, orig] of Object.entries(this.roleOriginal)) {
                    if (Boolean(this.roleDraft[id]) !== Boolean(orig)) {
                        count++;
                    }
                }
                return count;
            }
            let count = 0;
            for (const [id, orig] of Object.entries(this.userOriginal)) {
                if (String(this.userDraft[id] || 'inherit') !== String(orig || 'inherit')) {
                    count++;
                }
            }
            return count;
        },

        get liveStats() {
            const stats = {
                total: 0,
                allowed: 0,
                denied: 0,
                inherited: 0,
                override_allow: 0,
                override_deny: 0,
                locked: 0,
            };
            if (!this.matrix || !Array.isArray(this.matrix.tree)) {
                return stats;
            }
            const walk = (nodes) => {
                for (const node of nodes) {
                    if (node.type === 'group') {
                        walk(node.children || []);
                        continue;
                    }
                    stats.total++;
                    if (node.is_locked) {
                        stats.locked++;
                    }
                    if (this.matrix.mode === 'role') {
                        const allowed = node.is_locked ? true : Boolean(this.roleDraft[node.id]);
                        if (allowed) {
                            stats.allowed++;
                        } else {
                            stats.denied++;
                        }
                    } else {
                        const effect = node.is_locked ? 'inherit' : (this.userDraft[node.id] || 'inherit');
                        const effective = this.resolveUserEffective(node, effect);
                        if (effective) {
                            stats.allowed++;
                        } else {
                            stats.denied++;
                        }
                        if (effect === 'allow') {
                            stats.override_allow++;
                        } else if (effect === 'deny') {
                            stats.override_deny++;
                        } else {
                            stats.inherited++;
                        }
                    }
                }
            };
            walk(this.matrix.tree);
            return stats;
        },

        // ─── Flattened Reactive Tree Rows (O(N), Instant Search & Auto-Expand) ───
        get visibleRows() {
            if (!this.matrix || !Array.isArray(this.matrix.tree)) {
                return [];
            }
            const q = this.treeSearch.trim().toLowerCase();
            const filter = this.statusFilter;
            const isRoleMode = this.matrix.mode === 'role';
            const rows = [];

            const leafMatches = (leaf) => {
                if (q) {
                    const haystack = `${leaf.label || ''} ${leaf.slug || ''} ${leaf.session_code || ''} ${leaf.route_name || ''}`.toLowerCase();
                    if (!haystack.includes(q)) {
                        return false;
                    }
                }
                if (filter === 'all') {
                    return true;
                }
                if (isRoleMode) {
                    const allowed = leaf.is_locked ? true : Boolean(this.roleDraft[leaf.id]);
                    return filter === 'allowed' ? allowed : !allowed;
                }
                const effect = leaf.is_locked ? 'inherit' : (this.userDraft[leaf.id] || 'inherit');
                const effective = this.resolveUserEffective(leaf, effect);
                if (filter === 'allowed') {
                    return effective;
                }
                if (filter === 'denied') {
                    return !effective;
                }
                if (filter === 'overridden') {
                    return effect !== 'inherit';
                }
                return true;
            };

            const collectLeaves = (node) => {
                if (node.type !== 'group') {
                    return [node];
                }
                const leaves = [];
                for (const child of node.children || []) {
                    leaves.push(...collectLeaves(child));
                }
                return leaves;
            };

            const visit = (nodes, depth) => {
                let anyMatched = false;
                for (const node of nodes) {
                    if (node.type === 'group') {
                        const groupMatchesText = q !== '' && `${node.label || ''} ${node.slug || ''}`.toLowerCase().includes(q);
                        const childRows = [];
                        const leaves = collectLeaves(node);
                        const matchingLeaves = groupMatchesText && filter === 'all'
                            ? leaves
                            : leaves.filter((leaf) => leafMatches(leaf));

                        if (matchingLeaves.length === 0) {
                            continue;
                        }

                        anyMatched = true;
                        const groupKey = String(node.slug || node.id);
                        const forceExpand = q !== '' || filter !== 'all';
                        const isExpanded = forceExpand ? true : Boolean(this.expandedGroups[groupKey]);
                        const triState = this.computeGroupState(leaves);

                        rows.push({
                            key: `g:${groupKey}`,
                            id: node.id,
                            slug: groupKey,
                            type: 'group',
                            isScopeRoot: Boolean(node.is_scope_root),
                            depth,
                            label: node.label,
                            icon: node.icon || (isExpanded ? 'folder-open' : 'folder'),
                            expanded: isExpanded,
                            triState: triState.state, // 'checked' | 'unchecked' | 'indeterminate'
                            allowedCount: triState.allowed,
                            totalCount: triState.total,
                            overrideCount: triState.overridden,
                            hasLocked: triState.hasLocked,
                            node,
                        });

                        if (isExpanded) {
                            // If group name itself matched search & filter is 'all', show all descendants under it
                            if (groupMatchesText && filter === 'all') {
                                const pushAll = (children, childDepth) => {
                                    for (const ch of children) {
                                        if (ch.type === 'group') {
                                            const chKey = String(ch.slug || ch.id);
                                            const chLeaves = collectLeaves(ch);
                                            const chTri = this.computeGroupState(chLeaves);
                                            rows.push({
                                                key: `g:${chKey}`,
                                                id: ch.id,
                                                slug: chKey,
                                                type: 'group',
                                                isScopeRoot: Boolean(ch.is_scope_root),
                                                depth: childDepth,
                                                label: ch.label,
                                                icon: ch.icon || 'folder-open',
                                                expanded: true,
                                                triState: chTri.state,
                                                allowedCount: chTri.allowed,
                                                totalCount: chTri.total,
                                                overrideCount: chTri.overridden,
                                                hasLocked: chTri.hasLocked,
                                                node: ch,
                                            });
                                            pushAll(ch.children || [], childDepth + 1);
                                        } else {
                                            rows.push(this.buildLeafRow(ch, childDepth));
                                        }
                                    }
                                };
                                pushAll(node.children || [], depth + 1);
                            } else {
                                visit(node.children || [], depth + 1);
                            }
                        }
                        void childRows;
                    } else if (leafMatches(node)) {
                        anyMatched = true;
                        rows.push(this.buildLeafRow(node, depth));
                    }
                }
                return anyMatched;
            };

            visit(this.matrix.tree, 0);
            return rows;
        },

        buildLeafRow(node, depth) {
            const isRoleMode = this.matrix.mode === 'role';
            if (isRoleMode) {
                const canAccess = node.is_locked ? true : Boolean(this.roleDraft[node.id]);
                const dirty = !node.is_locked && Boolean(this.roleDraft[node.id]) !== Boolean(this.roleOriginal[node.id]);
                return {
                    key: `i:${node.id}`,
                    id: node.id,
                    slug: node.slug,
                    type: 'item',
                    depth,
                    label: node.label,
                    icon: node.icon || 'file-text',
                    sessionCode: node.session_code,
                    routeName: node.route_name,
                    canAccess,
                    isLocked: Boolean(node.is_locked),
                    dynamicGate: node.dynamic_gate,
                    dirty,
                    node,
                };
            }

            const effect = node.is_locked ? 'inherit' : (this.userDraft[node.id] || 'inherit');
            const effectiveAllowed = this.resolveUserEffective(node, effect);
            const dirty = !node.is_locked && String(effect) !== String(this.userOriginal[node.id] || 'inherit');
            let source = 'role_deny';
            if (node.is_locked) {
                source = 'locked';
            } else if (effect === 'allow') {
                source = 'override_allow';
            } else if (effect === 'deny') {
                source = 'override_deny';
            } else {
                source = node.role_allowed ? 'role_allow' : 'role_deny';
            }

            return {
                key: `i:${node.id}`,
                id: node.id,
                slug: node.slug,
                type: 'item',
                depth,
                label: node.label,
                icon: node.icon || 'file-text',
                sessionCode: node.session_code,
                routeName: node.route_name,
                roleAllowed: Boolean(node.role_allowed),
                overrideEffect: effect,
                effectiveAllowed,
                source,
                isLocked: Boolean(node.is_locked),
                dynamicGate: node.dynamic_gate,
                dirty,
                node,
            };
        },

        resolveUserEffective(node, effect) {
            if (node.is_locked) {
                return true;
            }
            if (effect === 'allow') {
                return true;
            }
            if (effect === 'deny') {
                return false;
            }
            return Boolean(node.role_allowed);
        },

        computeGroupState(leaves) {
            let allowed = 0;
            let overridden = 0;
            let hasLocked = false;
            const total = leaves.length;

            for (const leaf of leaves) {
                if (leaf.is_locked) {
                    hasLocked = true;
                }
                if (this.matrix?.mode === 'role') {
                    if (leaf.is_locked || Boolean(this.roleDraft[leaf.id])) {
                        allowed++;
                    }
                } else {
                    const effect = leaf.is_locked ? 'inherit' : (this.userDraft[leaf.id] || 'inherit');
                    if (effect !== 'inherit') {
                        overridden++;
                    }
                    if (this.resolveUserEffective(leaf, effect)) {
                        allowed++;
                    }
                }
            }

            let state = 'unchecked';
            if (total > 0 && allowed === total) {
                state = 'checked';
            } else if (allowed > 0) {
                state = 'indeterminate';
            }

            return { state, allowed, total, overridden, hasLocked };
        },

        // ─── Navigation & Unsaved Guard ───
        async confirmDiscardIfDirty() {
            if (this.dirtyCount === 0) {
                return true;
            }
            if (window.AdasiAlert?.confirmDanger) {
                const res = await window.AdasiAlert.confirmDanger({
                    title: this.t('confirm.unsaved_title'),
                    text: this.t('confirm.unsaved_text', { count: this.dirtyCount }),
                    confirmText: this.t('confirm.unsaved_confirm'),
                    cancelText: this.t('confirm.unsaved_cancel'),
                });
                return Boolean(res?.isConfirmed);
            }
            return window.confirm(this.t('confirm.unsaved_text', { count: this.dirtyCount }));
        },

        async switchMode(nextMode) {
            if (this.mode === nextMode) {
                return;
            }
            if (!await this.confirmDiscardIfDirty()) {
                return;
            }

            this.mode = nextMode;
            this.treeSearch = '';
            this.statusFilter = 'all';

            if (nextMode === 'role') {
                const key = this.selectedProfileKey || this.roles[0]?.profile_key;
                if (key) {
                    await this.loadRoleMatrix(key);
                }
                return;
            }

            if (!this.usersLoaded) {
                await this.fetchUsers(1);
            }
            if (this.selectedUserId) {
                await this.loadUserMatrix(this.selectedUserId);
            } else if (this.users.length > 0) {
                await this.loadUserMatrix(this.users[0].id);
            } else {
                this.matrix = null;
            }
        },

        async selectRole(profileKey) {
            if (this.mode === 'role' && this.selectedProfileKey === profileKey && this.matrix?.mode === 'role') {
                return;
            }
            if (!await this.confirmDiscardIfDirty()) {
                return;
            }
            this.selectedProfileKey = profileKey;
            await this.loadRoleMatrix(profileKey);
        },

        async selectUser(userId) {
            if (this.mode === 'user' && this.selectedUserId === userId && this.matrix?.mode === 'user') {
                return;
            }
            if (!await this.confirmDiscardIfDirty()) {
                return;
            }
            this.selectedUserId = userId;
            await this.loadUserMatrix(userId);
        },

        // ─── Data Loading ───
        applyMatrix(matrix) {
            this.matrix = matrix;
            this.matrixError = null;
            this.roleOriginal = {};
            this.roleDraft = {};
            this.userOriginal = {};
            this.userDraft = {};
            this.expandedGroups = {};

            const walk = (nodes) => {
                for (const node of nodes || []) {
                    if (node.type === 'group') {
                        const key = String(node.slug || node.id);
                        this.expandedGroups[key] = true;
                        walk(node.children || []);
                    } else if (matrix.mode === 'role') {
                        const val = Boolean(node.can_access);
                        this.roleOriginal[node.id] = val;
                        this.roleDraft[node.id] = val;
                    } else {
                        const effect = String(node.override_effect || 'inherit');
                        this.userOriginal[node.id] = effect;
                        this.userDraft[node.id] = effect;
                    }
                }
            };
            walk(matrix.tree || []);
        },

        async loadRoleMatrix(profileKey) {
            this.matrixAbortController?.abort();
            const controller = new AbortController();
            this.matrixAbortController = controller;
            const seq = ++this.matrixRequestSeq;

            this.matrixLoading = true;
            this.matrixError = null;
            try {
                const url = this.endpoints.roleShowTemplate.replace('__PROFILE__', encodeURIComponent(profileKey));
                const response = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (seq !== this.matrixRequestSeq) {
                    return;
                }
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || this.t('feedback.load_error'));
                }
                this.selectedProfileKey = profileKey;
                this.applyMatrix(payload.matrix);
            } catch (error) {
                if (error?.name === 'AbortError' || seq !== this.matrixRequestSeq) {
                    return;
                }
                this.matrixError = error.message || this.t('feedback.load_error');
            } finally {
                if (seq === this.matrixRequestSeq) {
                    this.matrixLoading = false;
                }
            }
        },

        scheduleUsersFetch() {
            if (this.userSearchTimer) {
                clearTimeout(this.userSearchTimer);
            }
            this.userSearchTimer = setTimeout(() => {
                this.fetchUsers(1);
            }, 250);
        },

        async fetchUsers(page = 1) {
            this.usersAbortController?.abort();
            const controller = new AbortController();
            this.usersAbortController = controller;
            const seq = ++this.usersRequestSeq;

            this.usersLoading = true;
            this.usersError = null;
            try {
                const params = new URLSearchParams();
                params.set('page', String(page));
                if (this.userSearch.trim()) {
                    params.set('q', this.userSearch.trim());
                }
                if (this.userRoleFilter) {
                    params.set('role', this.userRoleFilter);
                }
                if (this.userOverridesOnly) {
                    params.set('overrides_only', '1');
                }
                const response = await fetch(`${this.endpoints.usersIndex}?${params.toString()}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (seq !== this.usersRequestSeq) {
                    return;
                }
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || this.t('feedback.load_error'));
                }
                this.users = payload.users || [];
                this.userPagination = payload.pagination || { current_page: 1, last_page: 1, per_page: 20, total: 0 };
                this.usersLoaded = true;
            } catch (error) {
                if (error?.name === 'AbortError' || seq !== this.usersRequestSeq) {
                    return;
                }
                this.usersError = error.message || this.t('feedback.load_error');
            } finally {
                if (seq === this.usersRequestSeq) {
                    this.usersLoading = false;
                }
            }
        },

        async loadUserMatrix(userId) {
            this.matrixAbortController?.abort();
            const controller = new AbortController();
            this.matrixAbortController = controller;
            const seq = ++this.matrixRequestSeq;

            this.matrixLoading = true;
            this.matrixError = null;
            try {
                const url = this.endpoints.userShowTemplate.replace('__USER__', encodeURIComponent(userId));
                const response = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (seq !== this.matrixRequestSeq) {
                    return;
                }
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || this.t('feedback.load_error'));
                }
                this.selectedUserId = userId;
                this.applyMatrix(payload.matrix);
            } catch (error) {
                if (error?.name === 'AbortError' || seq !== this.matrixRequestSeq) {
                    return;
                }
                this.matrixError = error.message || this.t('feedback.load_error');
            } finally {
                if (seq === this.matrixRequestSeq) {
                    this.matrixLoading = false;
                }
            }
        },

        retryLoadMatrix() {
            if (this.mode === 'role' && this.selectedProfileKey) {
                this.loadRoleMatrix(this.selectedProfileKey);
            } else if (this.mode === 'user' && this.selectedUserId) {
                this.loadUserMatrix(this.selectedUserId);
            }
        },

        // ─── Tree Mutations & Bulk Actions ───
        toggleGroupExpanded(groupSlug) {
            this.expandedGroups[groupSlug] = !this.expandedGroups[groupSlug];
        },

        expandAll() {
            for (const key of Object.keys(this.expandedGroups)) {
                this.expandedGroups[key] = true;
            }
            this.announce(this.t('aria.announced_expanded_all'));
        },

        collapseAll() {
            for (const key of Object.keys(this.expandedGroups)) {
                this.expandedGroups[key] = false;
            }
            this.announce(this.t('aria.announced_collapsed_all'));
        },

        toggleRoleLeaf(row) {
            if (row.isLocked) {
                return;
            }
            this.roleDraft[row.id] = !Boolean(this.roleDraft[row.id]);
        },

        toggleRoleGroup(row) {
            const targetState = row.triState !== 'checked';
            const cascade = (node) => {
                if (node.type === 'group') {
                    for (const child of node.children || []) {
                        cascade(child);
                    }
                    return;
                }
                if (!node.is_locked) {
                    this.roleDraft[node.id] = targetState;
                }
            };
            cascade(row.node);
        },

        setUserLeafEffect(row, effect) {
            if (row.isLocked) {
                return;
            }
            this.userDraft[row.id] = effect;
        },

        applyUserGroupEffect(row, effect) {
            const cascade = (node) => {
                if (node.type === 'group') {
                    for (const child of node.children || []) {
                        cascade(child);
                    }
                    return;
                }
                if (!node.is_locked) {
                    this.userDraft[node.id] = effect;
                }
            };
            cascade(row.node);
        },

        toggleUserGroupCheckbox(row) {
            const nextEffect = row.triState === 'checked' ? 'deny' : 'allow';
            this.applyUserGroupEffect(row, nextEffect);
        },

        selectAllRole() {
            if (!this.matrix || this.matrix.mode !== 'role') {
                return;
            }
            const walk = (nodes) => {
                for (const node of nodes || []) {
                    if (node.type === 'group') {
                        walk(node.children || []);
                    } else if (!node.is_locked) {
                        this.roleDraft[node.id] = true;
                    }
                }
            };
            walk(this.matrix.tree);
            this.announce(this.t('aria.announced_allowed_all'));
        },

        clearAllRole() {
            if (!this.matrix || this.matrix.mode !== 'role') {
                return;
            }
            const walk = (nodes) => {
                for (const node of nodes || []) {
                    if (node.type === 'group') {
                        walk(node.children || []);
                    } else if (!node.is_locked) {
                        this.roleDraft[node.id] = false;
                    }
                }
            };
            walk(this.matrix.tree);
            this.announce(this.t('aria.announced_denied_all'));
        },

        discardChanges() {
            if (!this.matrix) {
                return;
            }
            if (this.matrix.mode === 'role') {
                this.roleDraft = { ...this.roleOriginal };
            } else {
                this.userDraft = { ...this.userOriginal };
            }
            this.announce(this.t('aria.announced_discarded'));
        },

        // ─── Save & Reset Actions ───
        async saveChanges() {
            if (this.saving || !this.matrix || this.dirtyCount === 0) {
                return;
            }

            const targetName = this.matrix.mode === 'role'
                ? this.matrix.label
                : `${this.matrix.user?.name || ''}`;
            const confirmText = this.matrix.mode === 'role'
                ? this.t('confirm.save_role_text', { count: this.dirtyCount, target: targetName })
                : this.t('confirm.save_user_text', { count: this.dirtyCount, target: targetName });

            if (window.AdasiAlert?.confirm) {
                const res = await window.AdasiAlert.confirm({
                    title: this.t('confirm.save_title'),
                    text: confirmText,
                    confirmText: this.t('confirm.save_confirm'),
                    cancelText: this.t('confirm.cancel'),
                    confirmTone: 'primary',
                });
                if (!res?.isConfirmed) {
                    return;
                }
            }

            this.saving = true;
            try {
                if (this.matrix.mode === 'role') {
                    await this.submitRoleSave();
                } else {
                    await this.submitUserSave();
                }
            } catch (error) {
                this.notify('error', error?.message || this.t('feedback.save_error'));
            } finally {
                this.saving = false;
            }
        },

        async submitRoleSave() {
            const profileKey = this.matrix.profile_key;
            const permissions = Object.entries(this.roleDraft).map(([menuId, canAccess]) => ({
                menu_id: Number(menuId),
                can_access: Boolean(canAccess),
            }));

            const url = this.endpoints.roleUpdateTemplate.replace('__PROFILE__', encodeURIComponent(profileKey));
            const response = await fetch(url, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    expected_version: this.matrix.version,
                    permissions,
                }),
            });

            const payload = await response.json().catch(() => ({}));

            if (response.status === 409 && payload.matrix) {
                this.applyMatrix(payload.matrix);
                if (Array.isArray(payload.roles)) {
                    this.roles = payload.roles;
                }
                this.notify('warning', payload.message || this.t('errors.version_conflict'));
                return;
            }

            if (!response.ok || !payload.success) {
                const errorMessage = this.extractErrorMessage(payload);
                this.notify('error', errorMessage);
                return;
            }

            if (Array.isArray(payload.roles)) {
                this.roles = payload.roles;
            }
            if (payload.matrix) {
                this.applyMatrix(payload.matrix);
            }
            this.notify('success', payload.message || this.t('feedback.role_saved', { count: payload.changed_count || 0 }));
        },

        async submitUserSave() {
            const userId = this.matrix.user?.id;
            if (!userId) {
                return;
            }
            const overrides = Object.entries(this.userDraft).map(([menuId, effect]) => ({
                menu_id: Number(menuId),
                effect: String(effect || 'inherit'),
            }));

            const url = this.endpoints.userUpdateTemplate.replace('__USER__', encodeURIComponent(userId));
            const response = await fetch(url, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    expected_version: this.matrix.version,
                    overrides,
                }),
            });

            const payload = await response.json().catch(() => ({}));

            if (response.status === 409 && payload.matrix) {
                this.applyMatrix(payload.matrix);
                this.notify('warning', payload.message || this.t('errors.version_conflict'));
                return;
            }

            if (!response.ok || !payload.success) {
                const errorMessage = this.extractErrorMessage(payload);
                this.notify('error', errorMessage);
                return;
            }

            if (payload.matrix) {
                this.applyMatrix(payload.matrix);
                this.syncUserListEntry(payload.matrix);
            }
            this.notify('success', payload.message || this.t('feedback.user_saved', { count: payload.changed_count || 0 }));
        },

        async resetUserToRoleDefault() {
            if (this.saving || !this.matrix || this.matrix.mode !== 'user' || !this.matrix.user?.id) {
                return;
            }

            const name = this.matrix.user.name || '';
            if (window.AdasiAlert?.confirmDanger) {
                const res = await window.AdasiAlert.confirmDanger({
                    title: this.t('confirm.reset_title'),
                    text: this.t('confirm.reset_text', { name }),
                    confirmText: this.t('confirm.reset_confirm'),
                    cancelText: this.t('confirm.cancel'),
                });
                if (!res?.isConfirmed) {
                    return;
                }
            }

            this.saving = true;
            try {
                const url = this.endpoints.userResetTemplate.replace('__USER__', encodeURIComponent(this.matrix.user.id));
                const response = await fetch(url, {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        expected_version: this.matrix.version,
                    }),
                });
                const payload = await response.json().catch(() => ({}));
                if (response.status === 409 && payload.matrix) {
                    this.applyMatrix(payload.matrix);
                    this.syncUserListEntry(payload.matrix);
                    this.notify('warning', payload.message || this.t('errors.version_conflict'));
                    return;
                }
                if (!response.ok || !payload.success) {
                    this.notify('error', this.extractErrorMessage(payload));
                    return;
                }
                if (payload.matrix) {
                    this.applyMatrix(payload.matrix);
                    this.syncUserListEntry(payload.matrix);
                }
                this.notify('success', payload.message || this.t('feedback.user_reset', { count: payload.changed_count || 0 }));
            } catch (error) {
                this.notify('error', error?.message || this.t('feedback.save_error'));
            } finally {
                this.saving = false;
            }
        },

        syncUserListEntry(matrix) {
            const userId = matrix.user?.id;
            if (!userId) {
                return;
            }
            const entry = this.users.find((u) => u.id === userId);
            if (entry && matrix.stats) {
                entry.allowed_count = matrix.stats.allowed;
                entry.total_count = matrix.stats.total;
                entry.override_allow_count = matrix.stats.override_allow;
                entry.override_deny_count = matrix.stats.override_deny;
            }
        },

        extractErrorMessage(payload) {
            if (payload?.errors && typeof payload.errors === 'object') {
                const firstKey = Object.keys(payload.errors)[0];
                const firstVal = payload.errors[firstKey];
                if (Array.isArray(firstVal) && firstVal[0]) {
                    return String(firstVal[0]);
                }
            }
            return String(payload?.message || this.t('feedback.save_error'));
        },

        notify(type, message) {
            if (window.AdasiToast && typeof window.AdasiToast[type] === 'function') {
                window.AdasiToast[type](message);
                return;
            }
            if (window.AdasiAlert?.toast) {
                window.AdasiAlert.toast({
                    type,
                    text: message,
                    duration: 3500,
                });
            }
        },

        // ─── Audit History <dialog> ───
        async openAuditDialog(scope = 'current') {
            this.auditScope = scope;
            this.auditOpen = true;
            const dialog = this.$refs.auditDialog;
            if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }
            await this.loadAuditLogs();
        },

        closeAuditDialog() {
            this.auditOpen = false;
            const dialog = this.$refs.auditDialog;
            if (dialog && dialog.open) {
                dialog.close();
            }
            this.$nextTick(() => {
                this.$refs.historyTrigger?.focus();
            });
        },

        async switchAuditScope(scope) {
            this.auditScope = scope;
            await this.loadAuditLogs();
        },

        async loadAuditLogs() {
            this.auditAbortController?.abort();
            const controller = new AbortController();
            this.auditAbortController = controller;
            const seq = ++this.auditRequestSeq;

            this.auditLoading = true;
            this.auditError = null;
            try {
                const params = new URLSearchParams();
                if (this.auditScope === 'current' && this.matrix) {
                    if (this.matrix.mode === 'role') {
                        params.set('target_type', 'role');
                        params.set('profile_key', this.matrix.profile_key);
                    } else if (this.matrix.user?.id) {
                        params.set('target_type', 'user');
                        params.set('user_id', this.matrix.user.id);
                    }
                }
                const response = await fetch(`${this.endpoints.auditLogs}?${params.toString()}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (seq !== this.auditRequestSeq) {
                    return;
                }
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || this.t('feedback.load_error'));
                }
                this.auditLogs = payload.logs || [];
            } catch (error) {
                if (error?.name === 'AbortError' || seq !== this.auditRequestSeq) {
                    return;
                }
                this.auditError = error.message || this.t('feedback.load_error');
            } finally {
                if (seq === this.auditRequestSeq) {
                    this.auditLoading = false;
                }
            }
        },

        get auditSubtitle() {
            if (this.auditScope === 'all' || !this.matrix) {
                return this.t('audit.subtitle_all');
            }
            if (this.matrix.mode === 'role') {
                return this.t('audit.subtitle_role', { target: this.matrix.label });
            }
            return this.t('audit.subtitle_user', { target: this.matrix.user?.name || '' });
        },

        get statusBarText() {
            if (this.saving) {
                return this.t('status_bar.saving');
            }
            if (this.matrixLoading) {
                return this.t('status_bar.loading');
            }
            if (this.dirtyCount > 0) {
                return this.t('status_bar.modified', { count: this.dirtyCount });
            }
            return this.t('status_bar.ready');
        },

        // ─── CSP-safe getters & helpers ───
        get rootStyle() { return { '--menu-access-left-width': `${this.leftWidth}px` }; },
        get hasDirtyChanges() { return this.dirtyCount > 0; },
        get dirtyBadgeText() { return this.tPlural('badges.unsaved_count', this.dirtyCount); },
        get saveDisabled() { return this.saving || this.dirtyCount === 0 || !this.matrix; },
        get discardDisabled() { return this.saving || this.dirtyCount === 0; },
        get saveButtonLabel() { return this.saving ? this.t('actions.saving') : this.t('actions.save'); },
        get splitClass() { return { 'tw:select-none': this.isDraggingSplitter }; },
        get resizingAttr() { return this.isDraggingSplitter ? 'true' : null; },
        get splitterClass() { return { 'is-dragging': this.isDraggingSplitter }; },
        get activeRatioText() {
            return this.t('badges.active_ratio', { allowed: this.liveStats.allowed, total: this.liveStats.total });
        },
        get showLastSaved() { return Boolean(this.matrix && this.matrix.last_updated_by); },
        get showNeverSaved() { return Boolean(this.matrix && !this.matrix.last_updated_by); },
        get lastSavedText() {
            return this.t('status_bar.last_saved', {
                time: this.matrix?.last_updated_at || '',
                actor: this.matrix?.last_updated_by || '',
            });
        },
        openCurrentAuditDialog() { this.openAuditDialog('current'); },

        // Audit dialog helpers
        get isAuditScopeCurrent() { return this.auditScope === 'current'; },
        get isAuditScopeAll() { return this.auditScope === 'all'; },
        get auditScopeCurrentClass() { return { 'is-active': this.auditScope === 'current' }; },
        get auditScopeAllClass() { return { 'is-active': this.auditScope === 'all' }; },
        get auditScopeCurrentPressed() { return (this.auditScope === 'current').toString(); },
        get auditScopeAllPressed() { return (this.auditScope === 'all').toString(); },
        get showAuditCount() { return !this.auditLoading && !this.auditError && this.auditLogs.length > 0; },
        get auditEntriesCountText() { return this.tPlural('audit.entries_count', this.auditLogs.length); },
        get auditSpinnerClass() { return { 'tw:animate-spin': this.auditLoading }; },
        get showAuditError() { return !this.auditLoading && Boolean(this.auditError); },
        get showAuditEmpty() { return !this.auditLoading && !this.auditError && this.auditLogs.length === 0; },
        get showAuditList() { return !this.auditLoading && !this.auditError && this.auditLogs.length > 0; },
        get auditSkeletonRows() { return [1, 2, 3]; },
        get userSkeletonRows() { return [1, 2, 3, 4, 5]; },
        get matrixSkeletonRows() { return [1, 2, 3, 4, 5, 6, 7, 8]; },
        switchAuditCurrent() { this.switchAuditScope('current'); },
        switchAuditAll() { this.switchAuditScope('all'); },
        handleAuditBackdropClick(event) {
            if (event?.target === this.$refs?.auditDialog) {
                this.closeAuditDialog();
            }
        },
        auditChangesOf(log) { return log?.changes || []; },
        auditChangeAfterClass(ch) {
            return {
                'tw:text-success': ch?.after === 'allow',
                'tw:text-error': ch?.after === 'deny',
                'tw:text-on-surface': ch?.after !== 'allow' && ch?.after !== 'deny',
            };
        },

        // Left pane helpers
        get isRoleMode() { return this.mode === 'role'; },
        get isUserMode() { return this.mode === 'user'; },
        get roleTabClass() { return { 'is-active': this.mode === 'role' }; },
        get userTabClass() { return { 'is-active': this.mode === 'user' }; },
        get roleAriaSelected() { return (this.mode === 'role').toString(); },
        get userAriaSelected() { return (this.mode === 'user').toString(); },
        get roleTabIndex() { return this.mode === 'role' ? 0 : -1; },
        get userTabIndex() { return this.mode === 'user' ? 0 : -1; },
        get leftCollapsedAttr() { return this.isLeftCollapsed ? 'true' : null; },
        get rightCollapsedAttr() { return this.isRightCollapsed ? 'true' : null; },
        get hasRoleSearch() { return this.roleSearch.length > 0; },
        get hasNoFilteredRoles() { return this.filteredRoles.length === 0; },
        get hasUserSearch() { return this.userSearch.length > 0; },
        get roleFilterOptionsList() { return this.bootstrap.roleFilterOptions || []; },
        get showUsersError() { return !this.usersLoading && Boolean(this.usersError); },
        get showUsersReady() { return !this.usersLoading && !this.usersError; },
        get hasNoUsers() { return this.users.length === 0; },
        get hasMultipleUserPages() { return this.userPagination.last_page > 1; },
        get prevUserDisabled() { return this.userPagination.current_page <= 1 || this.usersLoading; },
        get nextUserDisabled() { return this.userPagination.current_page >= this.userPagination.last_page || this.usersLoading; },
        get userPageText() { return `${this.userPagination.current_page} / ${this.userPagination.last_page}`; },
        switchToRoleMode() { this.switchMode('role'); },
        switchToUserMode() { this.switchMode('user'); },
        clearRoleSearch() { this.roleSearch = ''; },
        clearUserSearch() { this.userSearch = ''; this.fetchUsers(1); },
        fetchUsersFirstPage() { this.fetchUsers(1); },
        fetchUsersCurrentPage() { this.fetchUsers(this.userPagination.current_page); },
        fetchUsersPrevPage() { this.fetchUsers(this.userPagination.current_page - 1); },
        fetchUsersNextPage() { this.fetchUsers(this.userPagination.current_page + 1); },
        roleOptionClass(role) { return { 'is-selected': this.selectedProfileKey === role?.profile_key }; },
        roleOptionCurrent(role) { return this.selectedProfileKey === role?.profile_key ? 'true' : null; },
        roleIconMarkup(role) { return this.iconHtml(role?.icon, 'shield-check'); },
        roleUsersCountText(role) { return this.tPlural('badges.users_count', role?.user_count); },
        roleAllowedRatioText(role) {
            return this.t('badges.active_ratio', { allowed: role?.allowed_count, total: role?.total_count });
        },
        selectRoleItem(role) { this.selectRole(role?.profile_key); },
        userOptionClass(u) { return { 'is-selected': this.selectedUserId === u?.id }; },
        userOptionCurrent(u) { return this.selectedUserId === u?.id ? 'true' : null; },
        isUserInactive(u) { return !u?.is_active; },
        userScopesOf(u) { return u?.scopes || []; },
        userAllowedRatioText(u) {
            return this.t('badges.active_ratio', { allowed: u?.allowed_count, total: u?.total_count });
        },
        hasOverrideAllow(u) { return Number(u?.override_allow_count) > 0; },
        hasOverrideDeny(u) { return Number(u?.override_deny_count) > 0; },
        overrideAllowBadge(u) { return `+${u?.override_allow_count ?? 0}`; },
        overrideDenyBadge(u) { return `-${u?.override_deny_count ?? 0}`; },
        selectUserItem(u) { this.selectUser(u?.id); },

        // Tree pane helpers
        get showMatrixError() { return !this.matrixLoading && Boolean(this.matrixError); },
        get showMatrixEmpty() { return !this.matrixLoading && !this.matrixError && !this.matrix; },
        get showMatrixContent() { return !this.matrixLoading && !this.matrixError && Boolean(this.matrix); },
        get isMatrixRole() { return Boolean(this.matrix && this.matrix.mode === 'role'); },
        get isMatrixUser() { return Boolean(this.matrix && this.matrix.mode === 'user'); },
        get matrixRoleIconMarkup() { return this.iconHtml(this.matrix?.icon, 'shield-check'); },
        get matrixUserScopes() { return this.matrix?.user?.scopes || []; },
        get matrixUserName() { return this.matrix?.user?.name || ''; },
        get matrixUserRoleLabel() { return this.matrix?.user?.role_label || ''; },
        get matrixUserEmail() { return this.matrix?.user?.email || ''; },
        get matrixUserIsLegacyAccounting() { return Boolean(this.matrix?.user?.is_legacy_accounting); },
        get hasOverrideAllowStat() { return this.liveStats.override_allow > 0; },
        get hasOverrideDenyStat() { return this.liveStats.override_deny > 0; },
        get hasTreeSearch() { return this.treeSearch.length > 0; },
        clearTreeSearch() { this.treeSearch = ''; },
        get statusAllClass() { return { 'is-active': this.statusFilter === 'all' }; },
        get statusAllowedClass() { return { 'is-active': this.statusFilter === 'allowed' }; },
        get statusDeniedClass() { return { 'is-active': this.statusFilter === 'denied' }; },
        get statusOverriddenClass() { return { 'is-active': this.statusFilter === 'overridden' }; },
        get statusAllPressed() { return (this.statusFilter === 'all').toString(); },
        get statusAllowedPressed() { return (this.statusFilter === 'allowed').toString(); },
        get statusDeniedPressed() { return (this.statusFilter === 'denied').toString(); },
        get statusOverriddenPressed() { return (this.statusFilter === 'overridden').toString(); },
        setStatusAll() { this.statusFilter = 'all'; },
        setStatusAllowed() { this.statusFilter = 'allowed'; },
        setStatusDenied() { this.statusFilter = 'denied'; },
        setStatusOverridden() { this.statusFilter = 'overridden'; },
        get resetUserDisabled() {
            return this.saving || (this.liveStats.override_allow === 0 && this.liveStats.override_deny === 0 && this.dirtyCount === 0);
        },
        get hasNoUserScopes() { return Boolean(this.matrix && this.matrix.mode === 'user' && (this.matrix.tree || []).length === 0); },
        get hasNoVisibleRows() { return Boolean(this.matrix && (this.matrix.tree || []).length > 0 && this.visibleRows.length === 0); },
        rowDepthAttr(row) { return (row?.depth ?? 0) + 1; },
        rowClass(row) {
            return {
                'ui-menu-tree__row--group': row?.type === 'group',
                'ui-menu-tree__row--scope': Boolean(row?.isScopeRoot),
                'ui-menu-tree__row--dirty': row?.type === 'item' && Boolean(row?.dirty),
            };
        },
        rowStyle(row) { return { paddingInlineStart: `${0.75 + (row?.depth ?? 0) * 1.375}rem` }; },
        isRowGroup(row) { return row?.type === 'group'; },
        isRowItem(row) { return row?.type === 'item'; },
        isRowItemRole(row) { return row?.type === 'item' && this.matrix?.mode === 'role'; },
        isRowItemUser(row) { return row?.type === 'item' && this.matrix?.mode === 'user'; },
        isRowGroupUser(row) { return row?.type === 'group' && this.matrix?.mode === 'user'; },
        rowExpandedAttr(row) { return String(Boolean(row?.expanded)); },
        isRowCollapsed(row) { return !row?.expanded; },
        rowToggleAriaLabel(row) { return this.t('aria.toggle_branch', { label: row?.label }); },
        toggleRowGroupExpanded(row) { this.toggleGroupExpanded(row?.slug); },
        isRowTriChecked(row) { return row?.triState === 'checked'; },
        syncGroupCheckbox(el, row) {
            if (el) el.indeterminate = row?.triState === 'indeterminate';
        },
        rowGroupCheckboxAriaLabel(row) { return this.t('aria.group_checkbox', { label: row?.label }); },
        handleGroupCheckboxChange(row) {
            if (this.matrix?.mode === 'role') {
                this.toggleRoleGroup(row);
            } else {
                this.toggleUserGroupCheckbox(row);
            }
        },
        rowRoleCheckboxAriaLabel(row) { return this.t('aria.role_checkbox', { label: row?.label }); },
        rowIconMarkup(row) { return this.iconHtml(row?.icon, row?.type === 'group' ? 'folder' : 'file-text'); },
        rowLabelClass(row) { return row?.type === 'group' ? 'tw:font-bold tw:text-on-surface' : 'tw:font-medium tw:text-on-surface'; },
        rowCountText(row) { return `(${row?.allowedCount ?? 0}/${row?.totalCount ?? 0})`; },
        rowHasDynamicGate(row) { return row?.type === 'item' && Boolean(row?.dynamicGate); },
        rowDynamicGateTitle(row) {
            return row?.dynamicGate === 'ga_approvals'
                ? this.t('badges.dynamic_gate_ga_approvals')
                : this.t('badges.dynamic_gate_dept_head');
        },
        rowHasOverrides(row) { return Number(row?.overrideCount) > 0; },
        rowOverrideCountText(row) { return `${row?.overrideCount ?? 0} ${this.t('filters.status_overridden')}`; },
        rowInheritAriaLabel(row) { return `${this.t('actions.group_inherit')}: ${row?.label || ''}`; },
        rowAllowAriaLabel(row) { return `${this.t('actions.group_allow')}: ${row?.label || ''}`; },
        rowDenyAriaLabel(row) { return `${this.t('actions.group_deny')}: ${row?.label || ''}`; },
        applyRowGroupInherit(row) { this.applyUserGroupEffect(row, 'inherit'); },
        applyRowGroupAllow(row) { this.applyUserGroupEffect(row, 'allow'); },
        applyRowGroupDeny(row) { this.applyUserGroupEffect(row, 'deny'); },
        rowIsRoleAllowedChip(row) { return !row?.isLocked && Boolean(row?.canAccess); },
        rowIsRoleDeniedChip(row) { return !row?.isLocked && !row?.canAccess; },
        rowSourceIsLocked(row) { return row?.source === 'locked'; },
        rowSourceIsOverrideAllow(row) { return row?.source === 'override_allow'; },
        rowSourceIsOverrideDeny(row) { return row?.source === 'override_deny'; },
        rowSourceIsRoleAllow(row) { return row?.source === 'role_allow'; },
        rowSourceIsRoleDeny(row) { return row?.source === 'role_deny'; },
        rowEffectGroupAriaLabel(row) { return this.t('aria.user_effect_group', { label: row?.label }); },
        rowInheritClass(row) { return { 'is-inherit': row?.overrideEffect === 'inherit' }; },
        rowAllowClass(row) { return { 'is-allow': row?.overrideEffect === 'allow' }; },
        rowDenyClass(row) { return { 'is-deny': row?.overrideEffect === 'deny' }; },
        rowInheritChecked(row) { return (row?.overrideEffect === 'inherit').toString(); },
        rowAllowChecked(row) { return (row?.overrideEffect === 'allow').toString(); },
        rowDenyChecked(row) { return (row?.overrideEffect === 'deny').toString(); },
        rowInheritTabIndex(row) { return row?.isLocked ? -1 : (row?.overrideEffect === 'inherit' ? 0 : -1); },
        rowAllowTabIndex(row) { return row?.isLocked ? -1 : (row?.overrideEffect === 'allow' ? 0 : -1); },
        rowDenyTabIndex(row) { return row?.isLocked ? -1 : (row?.overrideEffect === 'deny' ? 0 : -1); },
        setRowInherit(row) { this.setUserLeafEffect(row, 'inherit'); },
        setRowAllow(row) { this.setUserLeafEffect(row, 'allow'); },
        setRowDeny(row) { this.setUserLeafEffect(row, 'deny'); },
    };
}

import { createLucideIcon, el, extractErrorMessage, notifySessionExpired, readCsrfToken } from './format.js';

const DEFAULT_PARTICIPANT_LABELS = Object.freeze({
    title: 'Participants',
    empty: 'No active participants loaded.',
    join: 'Join conversation',
    addHeading: 'Add Purchasing participant',
    selectUser: 'Select Purchasing user',
    roleLabel: 'Role',
    canDecide: 'Allow commercial decisions',
    addButton: 'Add participant',
    remove: 'Remove',
    confirmRemoveTitle: 'Remove participant?',
    confirmRemoveBody: 'This user will lose access to this negotiation immediately.',
    joinedAt: 'Joined',
    decisionBadge: 'Can decide',
    ownerProtected: 'Owner',
    countSummary: ':count active',
    colName: 'Participant',
    colSide: 'Party',
    colRole: 'Role',
    colAccess: 'Decision access',
    colJoined: 'Joined',
    colActions: 'Actions',
    sideLabels: {
        BUYER: 'Purchasing',
        SUPPLIER: 'Supplier',
    },
    roleLabels: {
        OWNER: 'Owner',
        COLLABORATOR: 'Collaborator',
        AUDITOR: 'Auditor',
    },
    accessDecide: 'Can decide',
    accessComment: 'Comment only',
    accessReadonly: 'Read-only',
});

function participantsSignature(items) {
    return items.map((m) => [
        m?.id ?? '',
        m?.name ?? '',
        m?.side ?? '',
        m?.role ?? '',
        m?.can_decide ? 1 : 0,
        m?.joined_at ?? '',
        m?.joined_at_display ?? '',
    ].join('\u0001')).join('\u0002');
}

/**
 * Buyer-only participant management panel (NEG-25).
 * Supplier role is strictly refused from rendering or calling participant endpoints.
 */
export function mountNegotiationParticipants(mountEl, {
    role = 'supplier',
    participantsUrl = null,
    participantDestroyUrlTemplate = null,
    canManageParticipants = false,
    canJoin = false,
    participants = [],
    eligibleBuyerUsers = [],
    labels = {},
    onChanged = null,
    onParticipantsUpdated = null,
    confirmRemove = null,
    fetchImpl = (...args) => globalThis.fetch(...args),
    windowObj = typeof window !== 'undefined' ? window : null,
    documentObj = typeof document !== 'undefined' ? document : null,
} = {}) {
    if (!mountEl || !documentObj || role !== 'purchasing') return null;

    const doc = documentObj;
    const l = {
        ...DEFAULT_PARTICIPANT_LABELS,
        ...(labels || {}),
        sideLabels: {
            ...DEFAULT_PARTICIPANT_LABELS.sideLabels,
            ...(labels?.sideLabels || {}),
        },
        roleLabels: {
            ...DEFAULT_PARTICIPANT_LABELS.roleLabels,
            ...(labels?.roleLabels || {}),
        },
    };
    let list = Array.isArray(participants) ? [...participants] : [];
    let lastSignature = participantsSignature(list);
    let allowJoin = Boolean(canJoin);
    let busy = false;
    let destroyed = false;
    let formRefs = null;

    const header = el(doc, 'div', 'neg-pane-header');
    const titleGroup = el(doc, 'div', 'tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:gap-y-1');
    titleGroup.append(el(doc, 'h2', 'neg-pane-header__title', l.title));
    const countMeta = el(doc, 'span', 'neg-pane-header__meta ui-tabular-nums');
    titleGroup.append(countMeta);
    const headerActions = el(doc, 'div', 'neg-participants__header-actions');
    header.append(titleGroup, headerActions);

    const status = el(doc, 'p', 'neg-participants__status');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.hidden = true;

    const listHost = el(doc, 'div', 'neg-participants__list-host');
    const actionsHost = el(doc, 'div', 'neg-participants__actions');

    const setStatus = (msg = '') => {
        status.replaceChildren();
        const text = String(msg ?? '').trim();
        if (!text) {
            status.hidden = true;
            return;
        }
        const icon = createLucideIcon(doc, 'alert-triangle', 14);
        if (icon) status.append(icon);
        status.append(el(doc, 'span', '', text));
        status.hidden = false;
    };

    const setBusy = (nextBusy) => {
        busy = Boolean(nextBusy);
        if (formRefs?.addBtn) formRefs.addBtn.disabled = busy;
        headerActions.querySelectorAll?.('[data-participant-join]')?.forEach((btn) => {
            btn.disabled = busy;
        });
        listHost.querySelectorAll?.('[data-participant-remove]')?.forEach((btn) => {
            btn.disabled = busy;
        });
    };

    const resetAddForm = () => {
        if (!formRefs) return;
        formRefs.userSelect.value = '';
        formRefs.roleSelect.value = 'COLLABORATOR';
        formRefs.decideCheck.checked = false;
        formRefs.decideCheck.disabled = false;
    };

    const applyParticipants = (next, { notify = true } = {}) => {
        if (!Array.isArray(next)) return;
        const nextSignature = participantsSignature(next);
        if (nextSignature === lastSignature) return;
        list = [...next];
        lastSignature = nextSignature;
        renderList();
        if (notify) onParticipantsUpdated?.([...list]);
    };

    const resolveDestroyUrl = (participantId) => {
        if (participantDestroyUrlTemplate) {
            return participantDestroyUrlTemplate.replace('__PARTICIPANT__', encodeURIComponent(participantId));
        }
        return participantsUrl ? `${participantsUrl.replace(/\/$/, '')}/${encodeURIComponent(participantId)}` : null;
    };

    const removeParticipant = async (participant) => {
        if (busy || destroyed || participant.role === 'OWNER' || participant.side !== 'BUYER') return;
        const url = resolveDestroyUrl(participant.id);
        if (!url) return;

        let confirmed = true;
        if (typeof confirmRemove === 'function') {
            confirmed = await confirmRemove(participant);
        } else if (typeof windowObj?.AdasiAlert?.confirmDanger === 'function') {
            const res = await windowObj.AdasiAlert.confirmDanger({
                title: l.confirmRemoveTitle,
                text: l.confirmRemoveBody,
                confirmText: l.remove,
            });
            confirmed = Boolean(res?.isConfirmed);
        }
        if (!confirmed) return;

        setBusy(true);
        setStatus('');
        try {
            const csrf = readCsrfToken(doc);
            const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
            if (csrf) headers['X-CSRF-TOKEN'] = csrf;

            const response = await fetchImpl(url, { method: 'DELETE', headers });
            if (response.status === 401 || response.status === 419) {
                notifySessionExpired(response, windowObj);
                return;
            }
            const payload = await response.json().catch(() => null);
            if (!response.ok) {
                setStatus(extractErrorMessage(payload, 'Unable to remove participant.'));
                return;
            }
            if (Array.isArray(payload?.participants)) {
                applyParticipants(payload.participants);
            } else {
                applyParticipants(list.filter((p) => p.id !== participant.id));
            }
            await onChanged?.();
        } finally {
            setBusy(false);
        }
    };

    const addOrJoin = async (bodyObj, { fromForm = false } = {}) => {
        if (busy || destroyed || !participantsUrl) return;
        setBusy(true);
        setStatus('');
        try {
            const csrf = readCsrfToken(doc);
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            if (csrf) headers['X-CSRF-TOKEN'] = csrf;

            const response = await fetchImpl(participantsUrl, {
                method: 'POST',
                headers,
                body: JSON.stringify(bodyObj),
            });
            if (response.status === 401 || response.status === 419) {
                notifySessionExpired(response, windowObj);
                return;
            }
            const payload = await response.json().catch(() => null);
            if (!response.ok) {
                setStatus(extractErrorMessage(payload, 'Unable to update participants.'));
                return;
            }
            const isSelfJoin = bodyObj?.user_id === undefined || bodyObj?.user_id === null;
            if (isSelfJoin) {
                allowJoin = false;
            }
            if (Array.isArray(payload?.participants)) {
                applyParticipants(payload.participants);
            }
            if (isSelfJoin) {
                renderList();
            }
            if (fromForm) {
                resetAddForm();
            }
            await onChanged?.();
        } finally {
            setBusy(false);
        }
    };

    const renderList = () => {
        listHost.replaceChildren();
        headerActions.replaceChildren();
        countMeta.textContent = String(l.countSummary).replace(':count', String(list.length));

        if (list.length === 0) {
            const empty = el(doc, 'div', 'neg-pane-empty');
            const icon = createLucideIcon(doc, 'users', 24);
            if (icon) {
                icon.setAttribute('class', 'neg-pane-empty__icon');
                empty.append(icon);
            }
            empty.append(
                el(doc, 'p', 'neg-pane-empty__title', l.title),
                el(doc, 'p', 'neg-pane-empty__desc', l.empty),
            );
            listHost.append(empty);
        } else {
            const scroll = el(doc, 'div', 'neg-table-scroll neg-table-scroll--flush');
            scroll.setAttribute('role', 'region');
            scroll.setAttribute('tabindex', '0');
            scroll.setAttribute('aria-label', l.title);

            const table = el(doc, 'table', 'ui-table neg-participants-table');
            const thead = el(doc, 'thead');
            const htr = el(doc, 'tr');
            for (const [text, cls] of [
                [l.colName, ''],
                [l.colSide, ''],
                [l.colRole, ''],
                [l.colAccess, ''],
                [l.colJoined, 'tw:text-right'],
            ]) {
                const th = el(doc, 'th', cls, text);
                th.setAttribute('scope', 'col');
                htr.append(th);
            }
            if (canManageParticipants) {
                const actTh = el(doc, 'th', 'tw:text-right neg-participants__actions-col', l.colActions);
                actTh.setAttribute('scope', 'col');
                htr.append(actTh);
            }
            thead.append(htr);

            const tbody = el(doc, 'tbody');
            for (const member of list) {
                const tr = el(doc, 'tr');
                tr.setAttribute('data-participant-row', String(member.id));

                const sideLabel = l.sideLabels[member.side] || member.side || '-';
                const roleLabel = l.roleLabels[member.role] || member.role || '-';
                const accessLabel = member.can_decide
                    ? l.accessDecide
                    : (member.role === 'AUDITOR' ? l.accessReadonly : l.accessComment);

                const accessTd = el(doc, 'td');
                accessTd.append(el(
                    doc,
                    'span',
                    `neg-participants__access${member.can_decide ? ' neg-participants__access--decide' : ''}`,
                    accessLabel,
                ));

                tr.append(
                    el(doc, 'td', 'ui-col-data-name tw:font-semibold', member.name || '-'),
                    el(doc, 'td', '', sideLabel),
                    el(doc, 'td', '', roleLabel),
                    accessTd,
                    el(doc, 'td', 'tw:text-right ui-tabular-nums', member.joined_at_display || member.joined_at || '-'),
                );

                if (canManageParticipants) {
                    const actTd = el(doc, 'td', 'neg-participants__actions-cell tw:text-right');
                    // Never render Remove on OWNER or SUPPLIER rows (protects last owner invariant).
                    if (member.side === 'BUYER' && member.role !== 'OWNER') {
                        const actGroup = el(doc, 'div', 'neg-participants__row-actions');
                        const rmBtn = el(doc, 'button', 'ui-data-action ui-data-action--danger ui-motion ui-focus-ring');
                        rmBtn.setAttribute('type', 'button');
                        rmBtn.setAttribute('data-participant-remove', String(member.id));
                        if (member.name) rmBtn.setAttribute('aria-label', `${l.remove}: ${member.name}`);
                        const trashIcon = createLucideIcon(doc, 'trash-2', 14);
                        if (trashIcon) rmBtn.append(trashIcon);
                        rmBtn.append(el(doc, 'span', '', l.remove));
                        rmBtn.disabled = busy;
                        rmBtn.addEventListener('click', () => void removeParticipant(member));
                        actGroup.append(rmBtn);
                        actTd.append(actGroup);
                    }
                    tr.append(actTd);
                }

                tbody.append(tr);
            }
            table.append(thead, tbody);
            scroll.append(table);
            listHost.append(scroll);
        }

        if (allowJoin && participantsUrl) {
            const joinBtn = el(doc, 'button', 'ui-button ui-button--outline-primary ui-button--sm ui-focus-ring', l.join);
            joinBtn.setAttribute('type', 'button');
            joinBtn.setAttribute('data-participant-join', '');
            joinBtn.disabled = busy;
            joinBtn.addEventListener('click', () => void addOrJoin({}));
            headerActions.append(joinBtn);
        }
    };

    const renderAddForm = () => {
        actionsHost.replaceChildren();
        formRefs = null;
        if (!(canManageParticipants && participantsUrl && Array.isArray(eligibleBuyerUsers) && eligibleBuyerUsers.length > 0)) {
            return;
        }
        const addSection = el(doc, 'div', 'neg-participants__add-section');
        addSection.append(el(doc, 'h3', 'neg-participants__add-title', l.addHeading));

        const addForm = el(doc, 'form', 'neg-participants__add-form');
        addForm.setAttribute('data-track-unsaved', 'false');

        const userField = el(doc, 'label', 'neg-participants__field');
        userField.append(el(doc, 'span', 'neg-participants__field-label', l.selectUser));
        const userSelect = el(doc, 'select', 'ui-select ui-select--sm');
        userSelect.setAttribute('name', 'user_id');
        userSelect.setAttribute('aria-label', l.selectUser);
        const placeholderOpt = el(doc, 'option', '', l.selectUser);
        placeholderOpt.value = '';
        userSelect.append(placeholderOpt);
        for (const u of eligibleBuyerUsers) {
            const opt = el(doc, 'option', '', u.name);
            opt.value = String(u.id);
            opt.setAttribute('value', String(u.id));
            userSelect.append(opt);
        }
        userField.append(userSelect);

        const roleField = el(doc, 'label', 'neg-participants__field');
        roleField.append(el(doc, 'span', 'neg-participants__field-label', l.roleLabel));
        const roleSelect = el(doc, 'select', 'ui-select ui-select--sm');
        roleSelect.setAttribute('name', 'role');
        roleSelect.setAttribute('aria-label', l.roleLabel);
        for (const r of ['COLLABORATOR', 'AUDITOR']) {
            const opt = el(doc, 'option', '', l.roleLabels[r] || r);
            opt.value = r;
            opt.setAttribute('value', r);
            roleSelect.append(opt);
        }
        roleField.append(roleSelect);

        const decideLabel = el(doc, 'label', 'neg-compare__toggle');
        const decideCheck = el(doc, 'input', 'ui-check');
        decideCheck.setAttribute('type', 'checkbox');
        decideCheck.setAttribute('name', 'can_decide');
        decideLabel.append(decideCheck, el(doc, 'span', 'tw:text-ui-xs', l.canDecide));

        roleSelect.addEventListener('change', () => {
            const isAuditor = roleSelect.value === 'AUDITOR';
            decideCheck.disabled = isAuditor;
            if (isAuditor) decideCheck.checked = false;
        });

        const addBtn = el(doc, 'button', 'ui-button ui-button--outline-primary ui-button--sm ui-focus-ring', l.addButton);
        addBtn.setAttribute('type', 'submit');
        addBtn.disabled = busy;

        addForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const uid = Number(userSelect.value);
            if (!uid) return;
            void addOrJoin({
                user_id: uid,
                role: roleSelect.value || 'COLLABORATOR',
                can_decide: roleSelect.value !== 'AUDITOR' && Boolean(decideCheck.checked),
            }, { fromForm: true });
        });

        addForm.append(userField, roleField, decideLabel, addBtn);
        addSection.append(addForm);
        actionsHost.append(addSection);
        formRefs = { userSelect, roleSelect, decideCheck, addBtn };
    };

    mountEl.replaceChildren();
    mountEl.append(header, status, listHost, actionsHost);
    renderList();
    renderAddForm();

    return Object.freeze({
        setParticipants(next) {
            applyParticipants(next, { notify: false });
        },
        destroy() {
            destroyed = true;
        },
    });
}


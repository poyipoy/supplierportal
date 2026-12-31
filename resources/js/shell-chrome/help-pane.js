/**
 * Session Help & Keyboard Shortcuts slide-over pane.
 * Displays active session identity (Session Code with copy action, Screen, Context),
 * module-specific operational guidance, global navigation shortcuts, and Infor LN
 * AG Grid shortcuts.
 */

function buildShortcutList(documentRef, items) {
    const ul = documentRef.createElement('ul');
    ul.className = 'shell-kbd-list';

    items.forEach(({ label, keys }) => {
        const li = documentRef.createElement('li');
        li.className = 'shell-kbd-list__item';

        const desc = documentRef.createElement('span');
        desc.className = 'tw:text-on-surface';
        desc.textContent = label;

        const keyGroup = documentRef.createElement('span');
        keyGroup.className = 'shell-kbd-group';
        keys.forEach((keyLabel) => {
            const kbd = documentRef.createElement('kbd');
            kbd.className = 'shell-kbd';
            kbd.textContent = keyLabel;
            keyGroup.appendChild(kbd);
        });

        li.append(desc, keyGroup);
        ul.appendChild(li);
    });

    return ul;
}

export function renderHelpPane({
    drawer,
    config,
    copy,
    context,
    onCopySessionCode = null,
    triggerEl = null,
    documentRef = globalThis.document,
} = {}) {
    const helpCopy = copy?.help || {};
    const keysCopy = helpCopy.keys || {};
    const modulesCopy = helpCopy.modules || {};

    const sessionCode = context?.sessionCode || config?.session?.code || 'adasi000m000';
    const sessionLabel = context?.sessionLabel || config?.session?.label || '-';
    const moduleKey = context?.moduleKey || config?.session?.moduleKey || '_default';
    const contextText = [config?.companyCoreLabel, config?.roleLabel].filter(Boolean).join(' · ');
    const moduleDesc = modulesCopy[moduleKey] || modulesCopy._default || '';

    drawer.open({
        tool: 'help',
        title: helpCopy.title || 'Session Help & Shortcuts',
        subtitle: helpCopy.subtitle || '',
        triggerEl,
    });

    // 1. Active Session Identity Well
    const sessionSection = documentRef.createElement('section');
    sessionSection.className = 'shell-drawer-section';

    const sessionHeading = documentRef.createElement('h3');
    sessionHeading.className = 'shell-drawer-section__heading';
    sessionHeading.textContent = helpCopy.session_heading || 'Active Session';
    sessionSection.appendChild(sessionHeading);

    const well = documentRef.createElement('div');
    well.className = 'shell-help-well';

    const dl = documentRef.createElement('dl');
    dl.className = 'shell-help-well__grid';

    const addRow = (term, valueNode) => {
        const row = documentRef.createElement('div');
        row.className = 'shell-help-well__row';
        const dt = documentRef.createElement('dt');
        dt.textContent = term;
        const dd = documentRef.createElement('dd');
        if (typeof valueNode === 'string') {
            dd.textContent = valueNode;
        } else {
            dd.appendChild(valueNode);
        }
        row.append(dt, dd);
        dl.appendChild(row);
    };

    const codeWrap = documentRef.createElement('span');
    codeWrap.className = 'tw:inline-flex tw:items-center tw:gap-1.5 ui-tabular-nums';
    const codeText = documentRef.createElement('span');
    codeText.textContent = sessionCode;
    codeWrap.appendChild(codeText);

    if (typeof onCopySessionCode === 'function') {
        const copyBtn = documentRef.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'shell-drawer-row__action ui-focus-ring';
        copyBtn.setAttribute('aria-label', `${helpCopy.copy_code || 'Copy code'}: ${sessionCode}`);
        const copyIcon = drawer.cloneIcon('copy');
        if (copyIcon) copyBtn.appendChild(copyIcon);
        copyBtn.addEventListener('click', () => {
            void onCopySessionCode(sessionCode);
        });
        codeWrap.appendChild(copyBtn);
    }

    addRow(helpCopy.session_code_label || 'Session Code', codeWrap);
    addRow(helpCopy.session_screen_label || 'Screen', sessionLabel);
    if (contextText) {
        addRow(helpCopy.session_context_label || 'Context', contextText);
    }
    well.appendChild(dl);

    if (moduleDesc) {
        const descP = documentRef.createElement('p');
        descP.className = 'shell-help-desc';
        descP.textContent = moduleDesc;
        well.appendChild(descP);
    }
    sessionSection.appendChild(well);

    // 2. Global Navigation Shortcuts
    const globalSection = documentRef.createElement('section');
    globalSection.className = 'shell-drawer-section';
    const globalHeading = documentRef.createElement('h3');
    globalHeading.className = 'shell-drawer-section__heading';
    globalHeading.textContent = helpCopy.global_keys_heading || 'Global Navigation';
    globalSection.appendChild(globalHeading);
    globalSection.appendChild(buildShortcutList(documentRef, [
        { label: keysCopy.global_search || 'Open global document search', keys: ['Ctrl', 'K'] },
        { label: keysCopy.close_overlay || 'Close open dialog, menu, or right panel', keys: ['Esc'] },
        { label: keysCopy.rail_arrows || 'Move between buttons on the right toolbar', keys: ['↑', '↓'] },
    ]));

    // 3. Infor LN Grid Shortcuts
    const gridSection = documentRef.createElement('section');
    gridSection.className = 'shell-drawer-section';
    const gridHeading = documentRef.createElement('h3');
    gridHeading.className = 'shell-drawer-section__heading';
    gridHeading.textContent = helpCopy.grid_keys_heading || 'Grid Shortcuts (Infor LN)';
    gridSection.appendChild(gridHeading);
    gridSection.appendChild(buildShortcutList(documentRef, [
        { label: keysCopy.grid_find || 'Focus inline grid Find bar', keys: ['f'] },
        { label: keysCopy.grid_filter || 'Toggle grid QBE filter row', keys: ['-'] },
        { label: keysCopy.grid_rows || 'Move to next / previous grid record', keys: ['j', 'k'] },
        { label: keysCopy.grid_open || 'Open focused record detail', keys: ['Enter'] },
        { label: keysCopy.grid_copy_cell || 'Copy focused cell text', keys: ['Ctrl', 'C'] },
        { label: keysCopy.grid_copy_rows || 'Copy checked rows as TSV', keys: ['Ctrl', 'Shift', 'C'] },
        { label: keysCopy.grid_print || 'Open Print dialog for checked rows', keys: ['p'] },
    ]));

    if (helpCopy.grid_keys_note) {
        const note = documentRef.createElement('p');
        note.className = 'tw:m-0 tw:text-ui-xs tw:text-on-surface-variant';
        note.textContent = helpCopy.grid_keys_note;
        gridSection.appendChild(note);
    }

    drawer.setBody([sessionSection, globalSection, gridSection]);
}


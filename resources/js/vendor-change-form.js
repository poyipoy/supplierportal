/**
 * Supplier Profile > Request changes (Flush surface): the profile change form.
 *
 * Every tracked field carries the active master value in data-change-original. A field whose value
 * differs from it is "changed": the row shows a text marker, the status line counts the changes,
 * and Submit stays disabled until at least one field differs, so a request never repeats the
 * master as it is. Revert puts every field back to the master value. The server is unchanged.
 *
 * The profile and bank forms post separately and a successful post reloads the page, which drops
 * whatever is still typed in the other form. Before either form submits, it checks its peer
 * (data-peer-form) and, when the peer holds unsent input, asks first; Cancel has the focus.
 * Validation failures do not reload (data-async-submit), so they never lose the peer's input.
 */

const BANK_DOCUMENT_TYPE = 'SURAT_PERNYATAAN_REKENING';

const normalize = (value) => String(value ?? '').replace(/\r\n?/g, '\n').trim();

/** Names of the fields in a form whose value differs from data-change-original. */
export function unsavedFieldNames(form) {
    if (!form?.querySelectorAll) {
        return [];
    }

    return [...form.querySelectorAll('[data-change-original]')]
        .filter((field) => normalize(field.value) !== normalize(field.dataset.changeOriginal))
        .map((field) => field.name);
}

/**
 * Submit guard shared by both forms. Returns true when the submit may go ahead now; otherwise it
 * cancels the event, asks, and resubmits with the same submitter once the user confirms.
 */
export function guardPeerBeforeSubmit(event, form, state, { doc = globalThis.document, alert = globalThis.window?.AdasiAlert } = {}) {
    if (state.peerConfirmed) {
        return true;
    }
    const peer = form?.dataset?.peerForm ? doc?.getElementById?.(form.dataset.peerForm) : null;
    if (!peer || unsavedFieldNames(peer).length === 0) {
        return true;
    }
    const data = form.dataset;
    const ask = alert?.confirmDanger
        ? alert.confirmDanger({ title: data.peerTitle, text: data.peerText, confirmText: data.peerContinue, cancelText: data.peerBack })
        : Promise.resolve({ isConfirmed: globalThis.window?.confirm?.(`${data.peerTitle}\n\n${data.peerText}`) === true });

    event.preventDefault();
    const submitter = event.submitter ?? null;
    return Promise.resolve(ask).then((result) => {
        if (!result?.isConfirmed) {
            return false;
        }
        state.peerConfirmed = true;
        try {
            form.requestSubmit(submitter);
        } finally {
            state.peerConfirmed = false;
        }

        return false;
    });
}

export function vendorChangeForm() {
    // Captured in init(): Alpine magics read from a removed or nested scope resolve to the wrong
    // element, so methods use this closure instead of this.$el.
    let rootElement = null;

    const trackedFields = () => (rootElement
        ? [...rootElement.querySelectorAll('[data-change-original]')]
        : []);

    return {
        changed: {},
        changedCount: 0,

        init() {
            rootElement = this.$el;
            this.track();
        },

        track() {
            const names = unsavedFieldNames(rootElement);
            this.changed = Object.fromEntries(names.map((name) => [name, true]));
            this.changedCount = names.length;
        },

        isChanged(name) {
            return this.changed[name] === true;
        },

        get hasChanges() {
            return this.changedCount > 0;
        },

        get isClean() {
            return this.changedCount === 0;
        },

        get statusText() {
            const data = rootElement?.dataset ?? {};
            if (this.changedCount === 0) {
                return data.statusNone ?? '';
            }
            const template = this.changedCount === 1 ? data.statusOne : data.statusMany;

            return String(template ?? '').replace(':count', String(this.changedCount));
        },

        peerConfirmed: false,

        confirmSubmit(event) {
            guardPeerBeforeSubmit(event, rootElement, this);
        },

        revert() {
            trackedFields().forEach((field) => {
                if (normalize(field.value) === normalize(field.dataset.changeOriginal)) {
                    return;
                }
                field.value = field.dataset.changeOriginal ?? '';
                // Custom selects and the unsaved-changes guard listen for these.
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            });
            this.track();
            trackedFields()[0]?.focus?.();
        },
    };
}

/**
 * Opens the "Legal documents" satellite tab, preselects the bank declaration type and moves focus
 * to it, so a supplier without that document can upload one without hunting for the tab.
 */
export function openVendorDocumentsTab(doc = globalThis.document) {
    const tab = doc?.getElementById?.('vendor-documents-tab');
    if (!tab) {
        return false;
    }
    tab.click();
    const typeSelect = doc.getElementById('document_type');
    if (typeSelect && [...(typeSelect.options ?? [])].some((option) => option.value === BANK_DOCUMENT_TYPE)) {
        typeSelect.value = BANK_DOCUMENT_TYPE;
        typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
    }
    const target = typeSelect ?? doc.getElementById('vendor-documents');
    target?.scrollIntoView?.({ block: 'center' });
    target?.focus?.();

    return true;
}

export function vendorBankChangeForm() {
    let rootElement = null;

    return {
        peerConfirmed: false,

        init() {
            rootElement = this.$el;
        },

        confirmSubmit(event) {
            guardPeerBeforeSubmit(event, rootElement, this);
        },

        openDocuments() {
            openVendorDocumentsTab();
        },
    };
}

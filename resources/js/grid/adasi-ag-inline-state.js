/**
 * Immutable-snapshot dirty buffer & error state store for ADASI AG Grid quick inline editing.
 *
 * Leaf/pure module with zero DOM dependencies so it can be unit-tested in Node cleanly.
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

export function normalizeInlineValue(value, inlineCol = null) {
    const nullable = Boolean(inlineCol?.nullable);
    if (value === null || value === undefined) {
        return nullable ? null : '';
    }

    const editor = String(inlineCol?.editor || 'text').toLowerCase();
    const rawStr = typeof value === 'string' ? value : String(value);

    if (editor === 'text') {
        const trimmed = rawStr.trim();
        return nullable && trimmed === '' ? null : trimmed;
    }

    if (editor === 'number' || editor === 'decimal') {
        const trimmed = rawStr.trim();
        return nullable && trimmed === '' ? null : trimmed;
    }

    if (editor === 'date') {
        const trimmed = rawStr.trim();
        return nullable && trimmed === '' ? null : trimmed;
    }

    if (editor === 'select') {
        const trimmed = rawStr.trim();
        return nullable && trimmed === '' ? null : trimmed;
    }

    return nullable && rawStr.trim() === '' ? null : rawStr;
}

export function valuesEqual(a, b, inlineCol = null) {
    const normA = normalizeInlineValue(a, inlineCol);
    const normB = normalizeInlineValue(b, inlineCol);
    if (normA === null && normB === null) return true;
    if (normA === null || normB === null) return false;
    return String(normA) === String(normB);
}

/**
 * Resolve option list for `(rowId, colKey)`, merging column-static options
 * with row-specific `extra_options` (e.g. a legacy invalid department head).
 */
export function resolveInlineOptions(colMeta, baselineMeta = null) {
    const baseOptions = Array.isArray(colMeta?.inline?.options) ? colMeta.inline.options : [];
    const extra = Array.isArray(baselineMeta?.extraOptions?.[colMeta?.colId || colMeta?.field])
        ? baselineMeta.extraOptions[colMeta.colId || colMeta.field]
        : [];
    if (extra.length === 0) return baseOptions;

    const seen = new Set(baseOptions.map((o) => String(o?.value ?? '')));
    const merged = [...baseOptions];
    for (const item of extra) {
        if (!item || typeof item !== 'object') continue;
        const valKey = String(item.value ?? '');
        if (seen.has(valKey)) continue;
        seen.add(valKey);
        merged.push(item);
    }
    return merged;
}

export function createInlineStateStore({ columns = [] } = {}) {
    const colInlineMap = new Map();
    for (const col of Array.isArray(columns) ? columns : []) {
        const key = String(col?.colId || col?.field || '');
        if (!key || !col?.inline || col.inline.editable !== true) continue;
        colInlineMap.set(key, col);
    }

    // rowId -> { version, editable, disabledFields: Set<string>, values: Map<string, any>, extraOptions, readOnlyReason, rawRow }
    const baselines = new Map();
    // rowId -> Map<colKey, normalizedValue>
    const drafts = new Map();
    // rowId -> { type: 'validation'|'conflict'|'forbidden'|'not_found', message: string, currentRow: object|null, fields: Map<string, string[]> }
    const errors = new Map();

    const extractRowId = (row) => (row && (row.id !== undefined && row.id !== null) ? String(row.id) : '');

    const hydrateOneRow = (row) => {
        const rowId = extractRowId(row);
        if (!rowId) return null;
        const metaInline = row?.meta?.inline;
        if (!metaInline || typeof metaInline !== 'object') {
            baselines.set(rowId, {
                version: '',
                editable: false,
                disabledFields: new Set(),
                values: new Map(),
                extraOptions: {},
                readOnlyReason: null,
                rawRow: row,
            });
            return rowId;
        }

        const values = new Map();
        const rawValues = metaInline.values && typeof metaInline.values === 'object' ? metaInline.values : {};
        for (const [colKey, colMeta] of colInlineMap.entries()) {
            const hasExplicit = Object.prototype.hasOwnProperty.call(rawValues, colKey);
            const fallbackCell = row?.cells?.[colKey];
            const rawVal = hasExplicit ? rawValues[colKey] : (fallbackCell?.raw ?? null);
            values.set(colKey, normalizeInlineValue(rawVal, colMeta.inline));
        }

        baselines.set(rowId, {
            version: typeof metaInline.version === 'string' ? metaInline.version : '',
            editable: Boolean(metaInline.editable),
            disabledFields: new Set(Array.isArray(metaInline.disabled_fields) ? metaInline.disabled_fields.map(String) : []),
            values,
            extraOptions: metaInline.extra_options && typeof metaInline.extra_options === 'object' ? metaInline.extra_options : {},
            readOnlyReason: typeof metaInline.read_only_reason === 'string' ? metaInline.read_only_reason : null,
            rawRow: row,
        });
        return rowId;
    };

    const hydrateRows = (rows = [], { preserveDrafts = false } = {}) => {
        if (!preserveDrafts) {
            drafts.clear();
            errors.clear();
        }
        baselines.clear();
        for (const row of Array.isArray(rows) ? rows : []) {
            hydrateOneRow(row);
        }
    };

    const isColumnConfiguredEditable = (colKey) => colInlineMap.has(String(colKey || ''));

    const isRowEditable = (rowId) => Boolean(baselines.get(String(rowId || ''))?.editable);

    const isCellEditable = (rowId, colKey) => {
        const key = String(colKey || '');
        if (!colInlineMap.has(key)) return false;
        const base = baselines.get(String(rowId || ''));
        if (!base || !base.editable) return false;
        return !base.disabledFields.has(key);
    };

    const getBaseline = (rowId) => baselines.get(String(rowId || '')) || null;

    const getOriginalValue = (rowId, colKey) => {
        const base = baselines.get(String(rowId || ''));
        return base ? (base.values.get(String(colKey)) ?? null) : null;
    };

    const getValue = (rowId, colKey) => {
        const id = String(rowId || '');
        const key = String(colKey || '');
        const rowDraft = drafts.get(id);
        if (rowDraft && rowDraft.has(key)) {
            return rowDraft.get(key);
        }
        return getOriginalValue(id, key);
    };

    const isCellDirty = (rowId, colKey) => {
        const rowDraft = drafts.get(String(rowId || ''));
        return Boolean(rowDraft && rowDraft.has(String(colKey)));
    };

    const isRowDirty = (rowId) => {
        const rowDraft = drafts.get(String(rowId || ''));
        return Boolean(rowDraft && rowDraft.size > 0);
    };

    const isDirty = () => drafts.size > 0;

    const stageCell = (rowId, colKey, nextValue) => {
        const id = String(rowId || '');
        const key = String(colKey || '');
        const colMeta = colInlineMap.get(key);
        if (!colMeta || !isCellEditable(id, key)) {
            return { changed: false, isDirty: isDirty() };
        }

        const normalized = normalizeInlineValue(nextValue, colMeta.inline);
        const original = getOriginalValue(id, key);
        const matchesBaseline = valuesEqual(normalized, original, colMeta.inline);

        let rowDraft = drafts.get(id);
        if (matchesBaseline) {
            if (rowDraft && rowDraft.has(key)) {
                rowDraft.delete(key);
                if (rowDraft.size === 0) drafts.delete(id);
            }
        } else {
            if (!rowDraft) {
                rowDraft = new Map();
                drafts.set(id, rowDraft);
            }
            rowDraft.set(key, normalized);
        }

        const rowErr = errors.get(id);
        if (rowErr) {
            rowErr.fields.delete(key);
            rowErr.fields.delete('_row');
            if (rowErr.type !== 'conflict' && rowErr.fields.size === 0) {
                errors.delete(id);
            }
        }

        return { changed: !matchesBaseline || isCellDirty(id, key), isDirty: isDirty() };
    };

    const revertCell = (rowId, colKey) => {
        const id = String(rowId || '');
        const key = String(colKey || '');
        const rowDraft = drafts.get(id);
        if (rowDraft) {
            rowDraft.delete(key);
            if (rowDraft.size === 0) drafts.delete(id);
        }
        const rowErr = errors.get(id);
        if (rowErr) {
            rowErr.fields.delete(key);
            if (rowErr.type !== 'conflict' && rowErr.fields.size === 0) errors.delete(id);
        }
    };

    const revertRow = (rowId) => {
        const id = String(rowId || '');
        drafts.delete(id);
        errors.delete(id);
    };

    const revertAll = () => {
        drafts.clear();
        errors.clear();
    };

    const buildBatchPayload = () => {
        const rows = [];
        for (const [rowId, rowDraft] of drafts.entries()) {
            if (rowDraft.size === 0) continue;
            const base = baselines.get(rowId);
            if (!base || !base.editable) continue;
            const changes = {};
            for (const [colKey, value] of rowDraft.entries()) {
                changes[colKey] = value;
            }
            rows.push({
                id: rowId,
                version: base.version,
                changes,
            });
        }
        return { rows };
    };

    const applyBatchResponse = (payload = {}) => {
        const results = Array.isArray(payload?.results) ? payload.results : [];
        const savedIds = [];
        const errorIds = [];
        const savedRows = new Map();
        let conflicts = 0;
        let firstErrorTarget = null;

        for (const item of results) {
            if (!item || typeof item !== 'object') continue;
            const id = String(item.id ?? '');
            if (!id) continue;

            if (item.status === 'saved' && item.row) {
                hydrateOneRow(item.row);
                drafts.delete(id);
                errors.delete(id);
                savedIds.push(id);
                savedRows.set(id, item.row);
                continue;
            }

            errorIds.push(id);
            const fieldMap = new Map();
            if (item.errors && typeof item.errors === 'object' && !Array.isArray(item.errors)) {
                for (const [colKey, msgs] of Object.entries(item.errors)) {
                    const list = Array.isArray(msgs) ? msgs.map(String).filter(Boolean) : [String(msgs)];
                    if (list.length > 0) {
                        fieldMap.set(colKey, list);
                        if (!firstErrorTarget && colKey !== '_row' && colInlineMap.has(colKey)) {
                            firstErrorTarget = { rowId: id, colKey };
                        }
                    }
                }
            }
            if (!firstErrorTarget) {
                const rowDraft = drafts.get(id);
                const firstCol = rowDraft ? rowDraft.keys().next().value : null;
                firstErrorTarget = { rowId: id, colKey: firstCol || null };
            }

            const errType = item.status === 'conflict' ? 'conflict'
                : (item.status === 'forbidden' ? 'forbidden'
                    : (item.status === 'not_found' ? 'not_found' : 'validation'));

            if (errType === 'conflict') conflicts += 1;

            errors.set(id, {
                type: errType,
                message: typeof item.message === 'string' ? item.message : '',
                currentRow: item.current_row && typeof item.current_row === 'object' ? item.current_row : null,
                fields: fieldMap,
            });
        }

        return {
            total: results.length,
            saved: savedIds.length,
            failed: errorIds.length,
            conflicts,
            savedIds,
            savedRows,
            errorIds,
            firstErrorTarget,
        };
    };

    const acceptServerRow = (rowId) => {
        const id = String(rowId || '');
        const err = errors.get(id);
        const currentRow = err?.currentRow || null;
        if (!currentRow) return null;
        hydrateOneRow(currentRow);
        drafts.delete(id);
        errors.delete(id);
        return currentRow;
    };

    const getRowErrors = (rowId) => errors.get(String(rowId || '')) || null;

    const getCellError = (rowId, colKey) => {
        const rowErr = errors.get(String(rowId || ''));
        if (!rowErr) return null;
        const fieldMsgs = rowErr.fields.get(String(colKey));
        if (Array.isArray(fieldMsgs) && fieldMsgs.length > 0) return fieldMsgs[0];
        if (rowErr.type === 'conflict' || rowErr.type === 'forbidden' || rowErr.type === 'not_found') {
            return null;
        }
        return null;
    };

    const getSummary = () => {
        let dirtyCellCount = 0;
        for (const rowDraft of drafts.values()) {
            dirtyCellCount += rowDraft.size;
        }
        let conflictRowCount = 0;
        for (const rowErr of errors.values()) {
            if (rowErr.type === 'conflict') conflictRowCount += 1;
        }
        return {
            isDirty: drafts.size > 0,
            dirtyRowCount: drafts.size,
            dirtyCellCount,
            errorRowCount: errors.size,
            conflictRowCount,
            errorEntries: [...errors.entries()].map(([id, err]) => ({ id, ...err })),
        };
    };

    return {
        isColumnConfiguredEditable,
        getColumnInlineConfig: (colKey) => colInlineMap.get(String(colKey || ''))?.inline || null,
        getBaseline,
        hydrateRows,
        hydrateOneRow,
        isRowEditable,
        isCellEditable,
        getOriginalValue,
        getValue,
        isCellDirty,
        isRowDirty,
        isDirty,
        stageCell,
        revertCell,
        revertRow,
        revertAll,
        buildBatchPayload,
        applyBatchResponse,
        acceptServerRow,
        getRowErrors,
        getCellError,
        getSummary,
    };
}


import test from 'node:test';
import assert from 'node:assert/strict';
import { adasiFileUploadComponent, installDocumentDropGuard } from '../../resources/js/file-upload.js';

const messages = {
    statusEmpty: 'None yet',
    statusCount: ':count file',
    statusCountOf: ':count of :max files',
    singleOnly: 'This document accepts 1 file, but :count files were dropped.',
    chooseText: 'Choose PDF',
    addText: 'Add PDF',
    replaceText: 'Replace PDF',
};

function withDataTransfer(run) {
    const previous = globalThis.DataTransfer;
    globalThis.DataTransfer = class {
        files = [];
        items = { add: file => this.files.push(file) };
    };
    try {
        return run();
    } finally {
        globalThis.DataTransfer = previous;
    }
}

function rowUploader(options = {}) {
    const counts = [];
    const uploader = adasiFileUploadComponent({ allowedExtensions: ['pdf'], messages, undoableRemoval: true, ...options });
    uploader.$refs = { fileInput: { id: 'file_row', files: [] } };
    uploader.$dispatch = (_, detail) => counts.push(detail.count);
    return { uploader, counts };
}

function fakeDocument() {
    const listeners = {};
    const toasts = [];
    return {
        listeners,
        toasts,
        addEventListener: (name, listener) => { (listeners[name] ||= []).push(listener); },
        defaultView: { AdasiToast: { warning: message => toasts.push(message) } },
    };
}

function dragEvent(types, extra = {}) {
    const event = { dataTransfer: { types, files: [] }, defaultPrevented: false, target: { matches: () => false }, ...extra };
    event.preventDefault = () => { event.defaultPrevented = true; };
    return event;
}

test('a file dropped outside every upload control is blocked and explained, other drags are untouched', () => {
    const doc = fakeDocument();
    installDocumentDropGuard('Drop it on a document row.', doc);
    const [onDragOver] = doc.listeners.dragover;
    const [onDrop] = doc.listeners.drop;

    const over = dragEvent(['Files']);
    onDragOver(over);
    assert.equal(over.defaultPrevented, true);

    const drop = dragEvent(['Files']);
    onDrop(drop);
    assert.equal(drop.defaultPrevented, true);
    assert.deepEqual(doc.toasts, ['Drop it on a document row.']);

    const elementDrag = dragEvent(['text/plain']);
    onDrop(elementDrag);
    assert.equal(elementDrag.defaultPrevented, false);

    const nativeInput = dragEvent(['Files'], { target: { matches: selector => selector === 'input[type="file"]' } });
    onDrop(nativeInput);
    assert.equal(nativeInput.defaultPrevented, false);
    assert.equal(doc.toasts.length, 1);
});

test('the drop guard installs once per document and keeps the latest message', () => {
    const doc = fakeDocument();
    installDocumentDropGuard('', doc);
    installDocumentDropGuard('Second message', doc);
    assert.equal(doc.listeners.drop.length, 1);
    doc.listeners.drop[0](dragEvent(['Files']));
    assert.deepEqual(doc.toasts, ['Second message']);
});

test('removing a stored file can be undone in place, and only included files count', () => withDataTransfer(() => {
    const { uploader, counts } = rowUploader({ existingFiles: [{ id: 7, name: 'po.pdf' }] });
    assert.equal(uploader.rowStatus, '1 file');
    uploader.removeExistingFile(0);
    assert.equal(uploader.existingFiles.length, 1);
    assert.equal(uploader.existingFiles[0].excluded, true);
    assert.equal(uploader.totalFilesCount, 0);
    assert.equal(uploader.hasListedFiles, true);
    assert.equal(uploader.rowStatus, 'None yet');
    assert.equal(counts.at(-1), 0);
    uploader.restoreExistingFile(0);
    assert.equal(uploader.existingFiles[0].excluded, false);
    assert.equal(counts.at(-1), 1);
}));

test('choosing a new file for a single slot excludes the stored one, and restoring it drops the new file', () => withDataTransfer(() => {
    const { uploader } = rowUploader({ existingFiles: [{ id: 7, name: 'po.pdf' }] });
    const replacement = { name: 'po-rev.pdf', size: 2048 };
    uploader.handleFiles([replacement]);
    assert.equal(uploader.existingFiles[0].excluded, true);
    assert.deepEqual(uploader.stagedFiles, [replacement]);
    assert.equal(uploader.triggerText, 'Replace PDF');
    uploader.restoreExistingFile(0);
    assert.deepEqual(uploader.stagedFiles, []);
    assert.equal(uploader.existingFiles[0].excluded, false);
    assert.deepEqual(uploader.$refs.fileInput.files, []);
}));

test('restoring a stored file never pushes a multi-file slot past its limit', () => withDataTransfer(() => {
    const { uploader } = rowUploader({ multiple: true, maxFiles: 2, existingFiles: [{ id: 1, name: 'gr-1.pdf' }, { id: 2, name: 'gr-2.pdf' }] });
    uploader.removeExistingFile(1);
    uploader.handleFiles([{ name: 'gr-3.pdf', size: 10 }]);
    assert.equal(uploader.totalFilesCount, 2);
    assert.equal(uploader.rowStatus, '2 of 2 files');
    uploader.restoreExistingFile(1);
    assert.equal(uploader.existingFiles[1].excluded, true);
    assert.ok(uploader.clientError);
}));

test('dropping several files on a single-file row keeps none of them and says why', () => withDataTransfer(() => {
    const { uploader } = rowUploader();
    uploader.handleDrop({ dataTransfer: { files: [{ name: 'a.pdf', size: 1 }, { name: 'b.pdf', size: 1 }] } });
    assert.deepEqual(uploader.stagedFiles, []);
    assert.equal(uploader.clientError, 'This document accepts 1 file, but 2 files were dropped.');
    assert.equal(uploader.triggerText, 'Choose PDF');
}));

test('a new file opens in the in-app blob preview and its object URL is released on removal', async () => withDataTransfer(async () => {
    const previousWindow = globalThis.window;
    const created = [];
    const revoked = [];
    const previewCalls = [];
    const opened = [];
    const createObjectURL = URL.createObjectURL;
    const revokeObjectURL = URL.revokeObjectURL;
    URL.createObjectURL = file => { created.push(file); return `blob:preview-${created.length}`; };
    URL.revokeObjectURL = url => revoked.push(url);
    globalThis.window = {
        open: (...args) => opened.push(args),
        AdasiPdfViewer: {
            openBlobPreview: async (payload) => { previewCalls.push(payload); return true; },
        },
    };
    try {
        const { uploader } = rowUploader({ multiple: true, maxFiles: 5 });
        uploader.handleFiles([{ name: 'gr.pdf', size: 10 }]);
        assert.equal(uploader.previewStaged(0), 'blob:preview-1');
        assert.equal(opened.length, 0, 'previewStaged must never call window.open');
        assert.equal(previewCalls.length, 1);
        assert.equal(previewCalls[0].title, 'gr.pdf');
        uploader.removeStagedFile(0);
        assert.deepEqual(revoked, ['blob:preview-1']);
    } finally {
        URL.createObjectURL = createObjectURL;
        URL.revokeObjectURL = revokeObjectURL;
        globalThis.window = previousWindow;
    }
}));

test('the row highlight survives entering child elements and ignores non-file drags', () => {
    const { uploader } = rowUploader();
    const files = { dataTransfer: { types: ['Files'] } };
    uploader.dragEnter(files);
    uploader.dragEnter(files);
    uploader.dragLeave(files);
    assert.equal(uploader.isDragging, true);
    uploader.dragLeave(files);
    assert.equal(uploader.isDragging, false);
    uploader.dragEnter({ dataTransfer: { types: ['text/plain'] } });
    assert.equal(uploader.isDragging, false);
});

test('after a listed file is removed, focus returns to the row trigger through the component root', () => {
    const focused = [];
    const { uploader } = rowUploader();
    uploader.$el = { querySelector: selector => (selector === '[data-file-upload-trigger]' ? { focus: () => focused.push('trigger') } : null) };
    uploader.$refs.fileInput.addEventListener = () => {};
    uploader.init();
    // A removed <li> has no component root of its own; the method must not depend on it.
    uploader.focusTrigger();
    assert.deepEqual(focused, ['trigger']);
});

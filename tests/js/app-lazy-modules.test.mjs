import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const app = read('resources/js/app.js');

test('page-specific modules are not part of the entry bundle', () => {
    for (const module of ['calendar', 'arrival-calendar', 'filter-bar', 'advanced-export', 'dashboard-editor', 'customization-form', 'notification-preferences', 'security-password-form', 'supplier-audit-form', 'psi-form', 'ga-claim-form', 'pages/admin-menu-access', 'regional-sample', 'exchange-rates', 'time-picker', 'quotation-availability-guard', 'grid/adasi-ag-grid', 'grid/adasi-matrix-grid', 'grid/adasi-pr-items-preview', 'quotation-entry-form', 'inter-supplier-comparison', 'table-group-toggles', 'checkbox-range-select', 'workbench-360', 'pr-infor-form', 'record-workspace', 'negotiation/workspace', 'lookup-modal', 'chart-dialog', 'comparison-flush', 'inter-supplier-offer-grid', 'qc-inspection-form', 'finance-invoice-verification', 'profile-avatar-cropper', 'invoice-pdf-suggestions', 'po-detail', 'chat-drawer', 'shell-chrome/index']) {
        assert.doesNotMatch(app, new RegExp(`^import[^\\n]*'\\./${module}(\\.js)?'`, 'm'), `${module} must stay a dynamic import`);
        assert.match(app, new RegExp(`import\\('\\./${module}'\\)`), `${module} must still be loaded where its markup is present`);
    }
    assert.doesNotMatch(app, /^import[^\n]*'ag-grid-community'/m, 'ag-grid-community must never be statically imported in app.js');
    assert.doesNotMatch(app, /^import[^\n]*'chart\.js'/m, 'chart.js must never be statically imported in app.js');
    assert.doesNotMatch(app, /^import[^\n]*'\.\/charts\/(chartjs-runtime|index)/m, 'chart analytics runtime must stay dynamically imported');
    assert.doesNotMatch(app, /pdfjs-dist|invoice-pdf-(reader|parse)/, 'pdf.js and the invoice reader load only through invoice-pdf-suggestions');
    assert.doesNotMatch(
        read('resources/js/invoice-pdf-reader.js'),
        /^\s*(?:import|export)\b[^;(]*['"]pdfjs-dist/m,
        'pdf.js is loaded on the first read, never by a static import',
    );
});

test('gated Alpine components are registered before Alpine starts', () => {
    const awaited = app.indexOf('await Promise.allSettled(pageComponents)');
    const start = app.indexOf('Alpine.start();');
    assert.ok(awaited > 0 && start > awaited, 'the gated imports must be awaited before Alpine.start()');
    for (const name of ['customizationForm', 'notificationPreferencesForm', 'supplierAuditForm', 'psiForm', 'gaClaimForm', 'gaSettlementForm', 'adminMenuAccess', 'profileAvatarForm']) {
        assert.match(app, new RegExp(`Alpine\\.data\\('${name}', module\\.${name}\\)`));
    }
});

test('each marker selector matches the markup that needs the module', () => {
    const markers = [
        ['[x-data^="customizationForm"]', 'resources/views/profile/customization.blade.php', 'x-data="customizationForm"'],
        ['[x-data^="notificationPreferencesForm"]', 'resources/views/profile/notifications.blade.php', 'x-data="notificationPreferencesForm"'],
        ['[x-data^="supplierAuditForm"]', 'resources/views/local-supplier/supplier-audits/edit.blade.php', 'x-data="supplierAuditForm"'],
        ['[x-data^="psiForm"]', 'resources/views/supplier/shipments/_preshipment_form.blade.php', 'x-data="psiForm"'],
        ['[x-data^="gaClaimForm"]', 'resources/views/employee/claims/create.blade.php', 'x-data="gaClaimForm"'],
        ['[x-data^="gaSettlementForm"]', 'resources/views/ga/settlements/form.blade.php', 'x-data="gaSettlementForm"'],
        ['[x-data^="adminMenuAccess"]', 'resources/views/admin/menu-access/index.blade.php', 'x-data="adminMenuAccess()"'],
        ['[data-advanced-export], [data-format-export-form]', 'resources/views/components/export/advanced-modal.blade.php', 'data-advanced-export'],
        ['[data-dashboard-audience] [data-editor-config]', 'resources/views/components/ui/dashboard-layout.blade.php', 'data-editor-config'],
        ['[data-exchange-rates-workspace]', 'resources/views/admin/exchange-rates/index.blade.php', 'data-exchange-rates-workspace'],
        ["'[data-adasi-date-picker], [data-adasi-date-range]'", 'resources/views/components/ui/date-picker.blade.php', 'data-adasi-date-picker'],
        ["'[data-adasi-filter-bar]'", 'resources/views/components/ui/filter-bar.blade.php', 'data-adasi-filter-bar'],
        ["'[data-adasi-ag-grid]'", 'resources/views/components/ui/ag-grid.blade.php', 'data-adasi-ag-grid'],
        ['[data-adasi-matrix]', 'resources/views/purchasing/pr/create.blade.php', 'data-adasi-matrix'],
        ['[data-adasi-matrix]', 'resources/views/purchasing/pr/edit.blade.php', 'data-adasi-matrix'],
        ['[data-adasi-matrix]', 'resources/views/admin/exchange-rates/_annual_matrix.blade.php', 'data-adasi-matrix'],
        ['[data-pr-items-preview-drawer]', 'resources/views/purchasing/pr/index.blade.php', 'data-pr-items-preview-drawer'],
        ['[data-quotation-entry-config]', 'resources/views/supplier/quotations/create.blade.php', 'data-quotation-entry-config'],
        ['#interSupplierConfig', 'resources/views/purchasing/comparison/_inter_supplier_content.blade.php', 'id="interSupplierConfig"'],
        ['[data-adasi-matrix]', 'resources/views/purchasing/comparison/_inter_supplier_content.blade.php', 'data-adasi-matrix'],
        ['[data-comparison-toolbar]', 'resources/views/components/purchasing/comparison-toolbar.blade.php', 'data-comparison-toolbar'],
        ['[data-inter-comparison-matrix], [data-inter-award-form]', 'resources/views/purchasing/comparison/_inter_supplier_content.blade.php', 'data-inter-award-form'],
        ['[data-adasi-matrix]', 'resources/views/supplier/shipments/create.blade.php', 'data-adasi-matrix'],
        ['[data-group-toggle]', 'resources/views/supplier/shipments/create.blade.php', 'data-group-toggle'],
        ['[data-group-toggle]', 'resources/views/procurement/_po_group_banner_row.blade.php', 'data-group-toggle'],
        ['[data-range-select]', 'resources/views/supplier/po/show.blade.php', 'data-range-select'],
        ['[data-workbench-360]', 'resources/views/components/ui/workbench-360.blade.php', 'data-workbench-360'],
        ['[data-adasi-chart-dialog]', 'resources/views/components/ui/chart-dialog.blade.php', 'data-adasi-chart-dialog'],
        ['[data-pr-infor-form]', 'resources/views/purchasing/pr/create.blade.php', 'data-pr-infor-form'],
        ['[data-pr-infor-form]', 'resources/views/purchasing/pr/edit.blade.php', 'data-pr-infor-form'],
        ['[data-ui-browse-field], [data-ui-lookup-modal]', 'resources/views/components/ui/browse-field.blade.php', 'data-ui-browse-field'],
        ['[data-record-workspace]', 'resources/views/components/ui/record-workspace.blade.php', 'data-record-workspace'],
        ['[data-negotiation-workspace]', 'resources/views/conversations/workspace.blade.php', 'data-negotiation-workspace'],
        ['[data-qc-inspection-form]', 'resources/views/qc/inspections/create.blade.php', 'data-qc-inspection-form'],
        ['[data-finance-invoice-verification]', 'resources/views/finance/invoices/partials/_verification_workspace.blade.php', 'data-finance-invoice-verification'],
        ['[data-security-password-form]', 'resources/views/profile/partials/update-password-form.blade.php', 'data-security-password-form'],
        ['[x-data^="profileAvatarForm"]', 'resources/views/profile/partials/update-profile-avatar-form.blade.php', 'x-data="profileAvatarForm"'],
        ['[data-invoice-pdf-reading]', 'resources/views/local-invoices/partials/pdf-reading.blade.php', 'data-invoice-pdf-reading'],
        ['[data-po-detail-config]', 'resources/views/purchasing/po/show.blade.php', 'data-po-detail-config'],
        ['[data-arrival-calendar-workspace]', 'resources/views/arrival-schedule/_calendar.blade.php', 'data-arrival-calendar-workspace'],
        ['[data-shell-right-rail], [data-shell-statusbar]', 'resources/views/partials/shell-right-rail.blade.php', 'data-shell-right-rail'],
        ['[data-shell-right-rail], [data-shell-statusbar]', 'resources/views/partials/shell-status-bar.blade.php', 'data-shell-statusbar'],
    ];
    for (const [selector, view, markup] of markers) {
        assert.ok(app.includes(selector), `app.js gates on ${selector}`);
        assert.ok(read(view).includes(markup), `${view} still renders ${markup}`);
    }
    assert.ok(read('resources/views/components/ui/date-range-picker.blade.php').includes('data-adasi-date-range'));
    assert.ok(!app.includes('data-wasm-pdf-compress'), 'app.js must not reference removed data-wasm-pdf-compress');
    assert.ok(!app.includes('pdf-wasm-compress'), 'app.js must not import removed pdf-wasm-compress');
    assert.ok(!app.includes('erp-wasm-bridge'), 'app.js must not reference removed erp-wasm-bridge');
    assert.ok(!app.includes('data-erp-delta-sync'), 'app.js must not reference removed data-erp-delta-sync');
    for (const view of [
        'resources/views/finance/local-procurement/_upload_po_modal.blade.php',
        'resources/views/finance/local-procurement/_upload_gr_modal.blade.php',
        'resources/views/local-invoices/form.blade.php',
    ]) {
        assert.ok(!read(view).includes('data-wasm-pdf-compress'), `${view} must not retain data-wasm-pdf-compress`);
    }
});

test('the calendar stand-in keeps the AdasiCalendar contract until calendar.js replaces it', () => {
    assert.match(app, /window\.AdasiCalendar = Object\.freeze\(\{[\s\S]*initialize:[\s\S]*reset:[\s\S]*closeActive:/);
    assert.match(read('resources/js/calendar.js'), /window\.AdasiCalendar = Object\.freeze\(\{\s*initialize: initializeAdasiCalendars,\s*reset: resetAdasiCalendar,\s*closeActive: closeActiveCalendar,/);
    assert.ok(app.indexOf('window.AdasiCalendar.initialize(document)') > app.indexOf('Alpine.start();'), 'calendars boot after Alpine renders');
});

test('the filter-bar stand-in keeps the AdasiFilterBar contract until filter-bar.js replaces it', () => {
    assert.match(app, /window\.AdasiFilterBar = Object\.freeze\(\{[\s\S]*bindLive:[\s\S]*sync:[\s\S]*reset:/);
    assert.match(read('resources/js/filter-bar.js'), /window\.AdasiFilterBar = Object\.freeze\(\{\s*bindLive,\s*sync,\s*reset,\s*\}\);/);
});

test('the AG Grid stand-in keeps the AdasiAgGrid contract until grid/adasi-ag-grid.js replaces it', () => {
    assert.match(app, /window\.AdasiAgGrid = Object\.freeze\(\{[\s\S]*create:[\s\S]*boot:[\s\S]*initialize:[\s\S]*get:[\s\S]*destroy:[\s\S]*getAll:/);
    assert.match(read('resources/js/grid/adasi-ag-grid.js'), /window\.AdasiAgGrid = AdasiAgGrid;/);
});

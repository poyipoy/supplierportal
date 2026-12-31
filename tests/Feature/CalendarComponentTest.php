<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class CalendarComponentTest extends TestCase
{
    public function test_date_picker_preserves_a_native_date_input_until_progressive_enhancement_runs(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.date-picker name="deadline" id="claimDeadline" label="Response Deadline" value="2026-08-27" min="2026-08-28" required helper="Choose a business deadline." />
BLADE);

        $this->assertStringContainsString('data-adasi-date-picker', $html);
        $this->assertStringContainsString('id="claimDeadline"', $html);
        $this->assertStringContainsString('name="deadline"', $html);
        $this->assertStringContainsString('type="date"', $html);
        $this->assertStringContainsString('value="2026-08-27"', $html);
        $this->assertStringContainsString('min="2026-08-28"', $html);
        $this->assertStringContainsString('data-calendar-native-input', $html);
        $this->assertStringContainsString('data-calendar-trigger', $html);
        $this->assertStringContainsString('data-calendar-label="Response Deadline"', $html);
        $this->assertStringContainsString('aria-haspopup="dialog"', $html);
        $this->assertStringContainsString('Choose a business deadline.', $html);
        $this->assertStringContainsString('data-calendar-prev', $html);
        $this->assertStringContainsString('data-calendar-next', $html);
        $this->assertStringContainsString('data-calendar-year-toggle', $html);
        $this->assertStringContainsString('data-calendar-year-panel', $html);
        $this->assertStringContainsString('data-calendar-days-grid', $html);
        $this->assertStringContainsString('data-calendar-today', $html);
        $this->assertStringNotContainsString('#', $html, 'Date picker must not introduce raw colour literals.');
    }

    public function test_date_picker_without_closed_dates_renders_the_same_markup_as_before(): void
    {
        $plain = Blade::render('<x-ui.date-picker name="d" id="d1" :allowed-days-of-week="[3]" />');
        $nulled = Blade::render('<x-ui.date-picker name="d" id="d1" :allowed-days-of-week="[3]" :disabled-dates="null" />');

        $this->assertSame($plain, $nulled);
        $this->assertStringNotContainsString('data-calendar-closed', $plain);
    }

    public function test_date_picker_passes_closed_dates_as_escaped_data(): void
    {
        $html = Blade::render(
            '<x-ui.date-picker name="d" id="d1" :disabled-dates="$closed" />',
            ['closed' => ['2027-03-10' => '"><script>x</script>']],
        );

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertSame(1, preg_match('/data-calendar-closed-dates="([^"]*)"/', $html, $matches));
        $this->assertSame(['2027-03-10' => '"><script>x</script>'], json_decode(html_entity_decode($matches[1], ENT_QUOTES), true));
        foreach (['data-calendar-closed-message', 'data-calendar-closed-day-label', 'data-calendar-closed-list-label'] as $attribute) {
            $this->assertStringContainsString($attribute.'="', $html);
        }
    }

    public function test_date_picker_supports_compact_size(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.date-picker name="po_date" id="local_po_date" size="sm" value="2026-11-06" />
BLADE);

        $this->assertStringContainsString('ui-calendar--sm', $html);
        $this->assertStringContainsString('ui-calendar-trigger--sm', $html);
        $this->assertStringContainsString('tw:min-h-[var(--ui-control-height-sm)]', $html);
        $this->assertStringNotContainsString('tw:min-h-[var(--ui-control-height-md)]', $html);
    }

    public function test_local_procurement_form_uses_compact_date_picker_and_aligned_labels(): void
    {
        $content = file_get_contents(resource_path('views/finance/local-procurement/form.blade.php'));

        $this->assertStringContainsString('<label for="supplier_id" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">', $content);
        $this->assertStringContainsString('<label for="local_po_date" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-0">', $content);
        $this->assertStringContainsString('id="local_po_date"', $content);
        $this->assertStringContainsString('size="sm"', $content);
    }

    public function test_date_picker_enhanced_container_keeps_grid_gap_for_label_alignment(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.date-picker name="gr_date" id="add_new_gr_date" label="Tanggal GR" size="sm" :required="true" />
BLADE);

        $this->assertStringContainsString('<div data-calendar-native class="tw:grid tw:gap-1.5">', $html);
        $this->assertStringContainsString('<div data-calendar-enhanced hidden class="tw:grid tw:gap-1.5">', $html);
        $this->assertMatchesRegularExpression('/id="[^"]+-enhanced"[^>]*class="tw:block tw:text-ui-sm tw:font-semibold tw:text-on-surface"/', $html);

        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertMatchesRegularExpression('/html\.js\s+\.ui-calendar\s+\[data-calendar-enhanced\]\[hidden\]\s*\{[^}]*display:\s*grid\s*!important;/', $css);
    }

    public function test_date_range_picker_keeps_names_ids_and_range_commit_contract(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.date-range-picker id="quotationDateRangeControl" granularity="month" start-name="date_from" start-id="quotationDateFrom" start-label="From" start-value="2026-05" end-name="date_to" end-id="quotationDateTo" end-label="To" end-value="2026-08" error-id="quotationDateError" compact />
BLADE);

        $this->assertStringContainsString('id="quotationDateRangeControl"', $html);
        $this->assertStringContainsString('data-adasi-date-range', $html);
        $this->assertStringContainsString('id="quotationDateFrom"', $html);
        $this->assertStringContainsString('id="quotationDateTo"', $html);
        $this->assertStringContainsString('name="date_from"', $html);
        $this->assertStringContainsString('name="date_to"', $html);
        $this->assertStringContainsString('type="month"', $html);
        $this->assertStringContainsString('id="quotationDateError"', $html);
        $this->assertStringContainsString('data-calendar-apply', $html);
        $this->assertStringContainsString('data-calendar-month-grid', $html);
        $this->assertStringNotContainsString('#', $html, 'Calendar components must not introduce raw colour literals.');
    }

    public function test_day_range_uses_cally_grid_with_monday_first_and_explicit_actions(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.date-range-picker start-name="audit_date_from" start-id="auditDateFrom" end-name="audit_date_to" end-id="auditDateTo" />
BLADE);
        $styles = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('calendar-range data-calendar-day-grid months="2" first-day-of-week="1"', $html);
        $this->assertStringContainsString('data-calendar-year-toggle', $html);
        $this->assertStringContainsString('data-calendar-year-view', $html);
        $this->assertStringContainsString('data-calendar-year-panel', $html);
        $this->assertStringContainsString('data-calendar-cancel', $html);
        $this->assertStringContainsString('data-calendar-clear', $html);
        $this->assertStringContainsString('--ui-calendar-cell-size: 2rem;', $styles);
        $this->assertStringContainsString('--ui-calendar-anchor-gap: var(--ui-space-1);', $styles);
        $this->assertStringContainsString('.ui-calendar-mobile-scrim', $styles);
        $this->assertStringContainsString('calendar-month::part(range-inner)', $styles);
        $this->assertStringContainsString('calendar-month::part(button):hover:not(:disabled)', $styles);
        $this->assertStringContainsString('calendar-month::part(today)', $styles);
        $this->assertStringNotContainsString('calendar-month::part(button):hover:not([disabled])', $styles);
        $this->assertStringNotContainsString('calendar-month::part(today):not([aria-pressed="true"])', $styles);
        $this->assertStringNotContainsString('linear-gradient', implode('', [
            file_get_contents(resource_path('views/components/ui/date-picker.blade.php')),
            file_get_contents(resource_path('views/components/ui/date-range-picker.blade.php')),
        ]));
    }

    public function test_calendar_runtime_uses_dynamic_engine_loading_and_a_single_range_commit_event(): void
    {
        $runtime = file_get_contents(resource_path('js/calendar.js'));

        $this->assertStringContainsString("await import('cally')", $runtime);
        $this->assertStringContainsString("'adasi:date-range-commit'", $runtime);
        $this->assertStringContainsString("'adasi:calendar-reset'", $runtime);
        $this->assertStringContainsString('data-calendar-native-input', $runtime);
        $this->assertStringContainsString('MOBILE_BREAKPOINT', $runtime);
        $this->assertStringContainsString("getComputedStyle(this.panel).getPropertyValue('--ui-calendar-anchor-gap')", $runtime);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', file_get_contents(resource_path('css/app.css')));
    }

    public function test_active_date_controls_use_the_shared_calendar_components_and_keep_sensitive_identifiers(): void
    {
        $audit = file_get_contents(resource_path('views/admin/auth-audit-logs/index.blade.php'));
        $quotations = file_get_contents(resource_path('views/purchasing/quotations/index.blade.php'));
        $report = file_get_contents(resource_path('views/purchasing/reports/index.blade.php'));
        $supplierQuotation = file_get_contents(resource_path('views/supplier/quotations/create.blade.php'));

        $filterBarRuntime = file_get_contents(resource_path('js/filter-bar.js'));

        $this->assertStringContainsString('x-ui.date-range-picker', $audit);
        $this->assertStringContainsString("picker: '#auditDateRange'", $audit);
        $this->assertStringContainsString("'adasi:date-range-commit'", $filterBarRuntime);
        // Grid-first: quotation dates are filtered in the grid's date filter cells; no native date input.
        $this->assertStringNotContainsString('type="date"', $quotations);
        $this->assertStringContainsString('x-ui.date-range-picker', $report);
        $this->assertStringContainsString('id="validityPeriod"', $supplierQuotation);
    }

    public function test_calendar_and_table_layout_contracts_keep_controls_compact_and_aligned(): void
    {
        $styles = file_get_contents(resource_path('css/app.css'));
        $supplierQuotation = file_get_contents(resource_path('views/supplier/quotations/create.blade.php'));

        $this->assertStringContainsString('.ui-date-range-picker__native-compact', $styles);
        $this->assertStringContainsString('.quotation-material-section > .ui-form-section__header', $styles);
        $this->assertStringContainsString('top: var(--topbar-height);', $styles);
        $this->assertStringContainsString('grid-template-columns: repeat(2, minmax(0, 1fr));', $styles);
        $this->assertStringContainsString('--ui-calendar-panel-padding: var(--ui-space-1);', $styles);
        $this->assertStringContainsString('--ui-calendar-grid-gap: var(--ui-space-1);', $styles);
        $this->assertStringContainsString('column-gap: var(--ui-space-2);', $styles);
        $this->assertStringContainsString('margin-inline-end: var(--ui-space-2);', $styles);
        $this->assertStringContainsString('min-width: max-content;', $styles);
        $this->assertStringContainsString('padding-inline-end: 1.75rem;', $styles);
        $this->assertStringContainsString('padding-inline-start: 1.75rem;', $styles);
        $this->assertStringNotContainsString('.dt-orderable-none', $styles);
        $this->assertStringContainsString('.ui-ag-grid', $styles);
        // Quotation paired-row table styles live in app.css (no inline <style> in the view).
        $this->assertStringContainsString('--q-col-weight: 145px;', $styles);
        $this->assertStringContainsString('--q-col-total-weight: 130px;', $styles);
        $this->assertStringContainsString('.quotation-col-weight { width: var(--q-col-weight); }', $styles);
        $this->assertStringContainsString('.quotation-col-total-weight { width: var(--q-col-total-weight); }', $styles);
        $this->assertStringContainsString('<th scope="col">{{ __(\'supplier.copy.kg_per_unit\') }}</th>', $supplierQuotation);
        $this->assertStringContainsString('<th scope="col">{{ __(\'supplier.copy.total_kg\') }}</th>', $supplierQuotation);
        $this->assertSame('KG / Unit', __('supplier.copy.kg_per_unit', [], 'en'));
        $this->assertSame('Total KG', __('supplier.copy.total_kg', [], 'en'));
        $this->assertStringContainsString('.quotation-sticky-row-type', $styles);
        $this->assertStringContainsString('quotation-sticky-row-type', $supplierQuotation);
        // The table is exactly the column sum. Sticky offsets are measured by AdasiMatrixGrid
        // (--ui-sticky-col-left) and fall back to the same column widths, so they cannot overlap.
        $this->assertStringContainsString('width: var(--q-table-width) !important;', $styles);
        $this->assertStringContainsString('left: var(--ui-sticky-col-left, var(--q-col-number));', $styles);
        $this->assertStringContainsString('left: var(--ui-sticky-col-left, calc(var(--q-col-number) + var(--q-col-material)));', $styles);
        $this->assertStringContainsString('data-matrix-sticky="start" data-matrix-col="material"', $supplierQuotation);
        $this->assertStringNotContainsString('2180px', $supplierQuotation);
        $this->assertStringNotContainsString('2180px', $styles);
        $this->assertStringNotContainsString('<style', $supplierQuotation);
        $this->assertStringContainsString('.availability-toggle', $styles);
        $this->assertStringContainsString('availability-toggle', $supplierQuotation);
        $this->assertStringContainsString('quotation-material-section', $supplierQuotation);
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\PrintDefaultsRequest;
use App\Http\Requests\PrintListReportRequest;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\PrintDefaults;
use App\Support\Pdf\FormDocument;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Grid print dialog (Infor LN "Print ..." session): the workspace preview tab, the list report PDF,
 * and the per-grid print defaults. Official document PDFs keep their own routes and policies; the
 * browser fetches them directly, so nothing here re-implements their authorization.
 */
class PrintPreviewController extends Controller
{
    public function show(Request $request, string $printJob): View
    {
        $title = Str::limit(trim(strip_tags((string) $request->query('title', ''))), 150, '');

        return view('print.preview', [
            'printJob' => $printJob,
            'printTitle' => $title !== '' ? $title : __('table.print_dialog.title_generic'),
        ]);
    }

    public function listReport(PrintListReportRequest $request): Response
    {
        $validated = $request->validated();
        $columns = array_values(array_map(static fn (array $column): array => [
            'label' => (string) $column['label'],
            'align' => (string) $column['align'],
        ], $validated['columns']));
        $columnCount = count($columns);
        $rows = array_map(
            static fn (array $cells): array => array_map(
                static fn (int $index): string => (string) ($cells[$index] ?? ''),
                range(0, $columnCount - 1),
            ),
            array_values(array_map('array_values', $validated['rows'])),
        );
        $user = $request->user();

        $pdf = Pdf::loadView('pdf.list-report', [
            'title' => (string) $validated['title'],
            'headerText' => trim((string) ($validated['header_text'] ?? '')),
            'showLines' => (bool) $validated['lines'],
            'columns' => $columns,
            'rows' => $rows,
            'orientation' => $validated['orientation'],
            'paper' => $validated['paper'],
            'letterhead' => FormDocument::letterhead(),
            'fonts' => FormDocument::fonts(),
            'printedBy' => __('table.print_dialog.report_printed_by', [
                'name' => (string) $user->name,
                'time' => BusinessTime::format(BusinessTime::now()),
            ]),
            'recordCount' => trans_choice('table.print_dialog.report_records', count($rows), ['count' => count($rows)]),
        ])->setPaper($validated['paper'], $validated['orientation']);

        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $fontMetrics = $dompdf->getFontMetrics();
        $font = $fontMetrics->getFont('helvetica');
        $pageLabel = __('table.print_dialog.report_page');
        $canvas->page_text(
            $canvas->get_width() - 28.35 - $fontMetrics->getTextWidth($pageLabel, $font, 7),
            $canvas->get_height() - 22,
            $pageLabel,
            $font,
            7,
            [0, 0, 0],
        );

        $filename = Str::slug((string) $validated['title']) ?: 'list-report';

        return InlinePreviewResponse::applySameOriginFramingHeaders(response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    public function showDefaults(Request $request, UserPreferenceService $preferences, string $printKey): JsonResponse
    {
        return response()->json(['defaults' => $preferences->printDefaults($request->user(), $printKey)]);
    }

    public function updateDefaults(PrintDefaultsRequest $request, UserPreferenceService $preferences, string $printKey): JsonResponse
    {
        return response()->json([
            'defaults' => $preferences->savePrintDefaults($request->user(), $printKey, PrintDefaults::sanitize($request->validated())),
        ]);
    }

    public function destroyDefaults(Request $request, UserPreferenceService $preferences, string $printKey): JsonResponse
    {
        $preferences->savePrintDefaults($request->user(), $printKey, null);

        return response()->json(['defaults' => null]);
    }
}

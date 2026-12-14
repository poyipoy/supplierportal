<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Universal Infor LN record line detail view for grids without a dedicated server detail route.
 * Renders the empty shell populated safely client-side from the top-window record-detail store.
 */
class GridRecordDetailController extends Controller
{
    public function show(Request $request, string $recordJob): View
    {
        $title = Str::limit(trim(strip_tags((string) $request->query('title', ''))), 150, '');

        return view('grid.record-detail', [
            'recordJob' => $recordJob,
            'recordTitle' => $title !== '' ? $title : __('table.record_detail.title'),
        ]);
    }
}

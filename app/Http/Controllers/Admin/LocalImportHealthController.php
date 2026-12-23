<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\LocalInvoice\LocalProcurementImportHealth;
use Illuminate\View\View;

/** Admin view of the PO/GR imports queue and what recent imports cost the worker. */
class LocalImportHealthController extends Controller
{
    public function index(LocalProcurementImportHealth $health): View
    {
        return view('admin.import-health.index', ['health' => $health->snapshot()]);
    }
}

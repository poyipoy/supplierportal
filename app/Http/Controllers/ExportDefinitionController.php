<?php

namespace App\Http\Controllers;

use App\Services\Export\ExportPresetService;
use App\Support\Export\ExportDefinitions;
use Illuminate\Http\Request;

class ExportDefinitionController extends Controller
{
    public function show(Request $request, string $exportKey, ExportPresetService $service)
    {
        $definition = $service->definition($exportKey, $request->user());

        return response()->json(ExportDefinitions::toClientCatalog($definition));
    }
}

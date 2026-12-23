<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Ui\LookupController;
use App\Support\Export\ExportDefinitions;
use App\Support\Export\ExportDocumentLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ExportDocumentLookupController extends Controller
{
    public function index(Request $request, ExportDocumentLookup $lookup): JsonResponse
    {
        $params = $request->validate([
            'export_key' => ['required', 'string', 'max:64'],
            ...LookupController::queryRules(),
        ]);

        try {
            $definition = ExportDefinitions::get($params['export_key']);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        abort_unless(ExportDefinitions::authorizeForUser($definition, $request->user()), 403);
        abort_unless(ExportDocumentLookup::supports($definition), 404);

        return response()->json($lookup->query($definition, $request->user(), $params, $request->query()));
    }
}

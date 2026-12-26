<?php

namespace App\Http\Controllers;

use App\Services\GlobalSearch\GlobalSearchService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class GlobalSearchController extends Controller
{
    public function index(Request $request, GlobalSearchService $search): JsonResponse
    {
        // Answer in JSON even when the URL is opened directly: there is no page to redirect back to.
        $validator = Validator::make($request->query(), [
            'q' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! mb_check_encoding($value, 'UTF-8')) {
                    $fail(__('validation.string', ['attribute' => $attribute]));
                }
            }, 'min:2', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        return response()->json($search->search($request->user(), $validator->validated()['q']));
    }
}

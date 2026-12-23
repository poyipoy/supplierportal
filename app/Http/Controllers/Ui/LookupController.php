<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use App\Models\PrItem;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Ui\LookupRegistry;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LookupController extends Controller
{
    public function index(Request $request, string $entity, LookupRegistry $registry): JsonResponse
    {
        $cleanEntity = strtolower(trim($entity));
        if (! $registry->exists($cleanEntity)) {
            abort(404);
        }

        $user = $request->user();
        if ($user === null || ! $registry->allows($user, $cleanEntity)) {
            abort(403);
        }

        $validated = $request->validate([
            ...self::queryRules(),
            // Supplier (User hash or ext_<20hex> benchmark token) that narrows the historical_materials zoom; ignored by other entities.
            'supplier' => ['nullable', 'string', 'max:64', 'regex:/^(?:[A-Za-z0-9]+|ext_[a-f0-9]{20})$/'],
            // Exact shape that narrows the historical_materials zoom to the page's Shape filter.
            'shape' => ['nullable', 'string', Rule::in(PrItem::SHAPES)],
            // PR hash whose items the comparison_pr_materials zoom lists; ignored by other entities.
            'pr' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+$/'],
        ]);

        return response()->json($registry->query($user, $cleanEntity, $validated));
    }

    /**
     * Search, column filter, sort and paging parameters every zoom endpoint accepts.
     *
     * @return array<string, mixed>
     */
    public static function queryRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'filters' => ['nullable', 'array', 'max:12'],
            'filters.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) || is_numeric($value)) {
                    if (mb_strlen((string) $value) > 120) {
                        $fail(__('validation.max.string', ['attribute' => $attribute, 'max' => 120]));
                    }

                    return;
                }
                if (! is_array($value)) {
                    $fail(__('validation.string', ['attribute' => $attribute]));

                    return;
                }
                $op = strtolower(trim((string) ($value['op'] ?? '')));
                if ($op === '' || ! in_array($op, GridFilterCriterion::OPERATORS, true)) {
                    $fail(__('validation.in', ['attribute' => $attribute.'.op']));

                    return;
                }
                foreach (['val', 'val_to'] as $boundKey) {
                    if (isset($value[$boundKey]) && (! is_scalar($value[$boundKey]) || mb_strlen((string) $value[$boundKey]) > 120)) {
                        $fail(__('validation.max.string', ['attribute' => $attribute.'.'.$boundKey, 'max' => 120]));

                        return;
                    }
                }
                if (isset($value['values'])) {
                    if (! is_array($value['values']) || count($value['values']) > GridFilterCriterion::MAX_IN_VALUES) {
                        $fail(__('validation.array', ['attribute' => $attribute.'.values']));

                        return;
                    }
                    foreach ($value['values'] as $entry) {
                        if (! is_scalar($entry) || mb_strlen((string) $entry) > 120) {
                            $fail(__('validation.max.string', ['attribute' => $attribute.'.values', 'max' => 120]));

                            return;
                        }
                    }
                }
            }],
            'exact' => ['nullable', 'boolean'],
            'exact_cols' => ['nullable', 'array', 'max:12'],
            'exact_cols.*' => ['nullable', 'string', 'max:48', 'regex:/^[a-z][a-z0-9_]*$/'],
            'sort_col' => ['nullable', 'string', 'max:48', 'regex:/^[a-z][a-z0-9_]*$/'],
            'sort_dir' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:50'],
            'context' => ['nullable', 'in:all,local,import,unlinked'],
            'value_key' => ['nullable', 'in:hash,id,code'],
            'exclude' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+$/'],
        ];
    }
}

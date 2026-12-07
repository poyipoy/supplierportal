<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Services\PurchaseOrderGenerationService;
use App\Support\Grid\AwardConsolidationGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\HashidCodec;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\OrderSelectionInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AwardConsolidationController extends Controller
{
    public function create(Request $request, AwardConsolidationGridBuilder $gridBuilder)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'supplier_id' => 'nullable|string',
            'currency' => ['nullable', Rule::in(ExchangeRate::CURRENCIES)],
        ]);
        $supplier = $gridBuilder->resolveSupplierFilter($filters['supplier_id'] ?? null);

        $gridData = $gridBuilder->ssrData($request, [
            'supplier' => $supplier,
            'currency' => $filters['currency'] ?? null,
            'search' => trim((string) ($filters['search'] ?? '')),
        ]);

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('pr_item_awards')->distinct()->pluck('supplier_id'))
            ->orderBy('name')->get(['id', 'name']);

        return view('purchasing.po.consolidate-awards', array_merge($gridData, compact('suppliers')));
    }

    public function gridData(Request $request, AwardConsolidationGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request);
    }

    public function store(Request $request, PurchaseOrderGenerationService $generator)
    {
        $rawAwardIds = $request->input('award_ids');
        if (is_array($rawAwardIds)) {
            $request->merge([
                'award_ids' => array_map(static function (mixed $value): mixed {
                    if (is_string($value) && $value !== '' && ! ctype_digit($value)) {
                        return HashidCodec::decode($value) ?? $value;
                    }

                    return $value;
                }, $rawAwardIds),
            ]);
        }
        $validated = $request->validate([
            'award_ids' => 'required|array|min:1|max:1000',
            'award_ids.*' => 'required|integer|distinct|exists:pr_item_awards,id',
            'estimated_arrival' => 'required|date',
            'notes' => 'nullable|string|max:5000',
            'port_of_discharge' => ['required', Rule::in(LogisticsTerms::ports())],
            'confirm_port_of_discharge' => 'accepted',
            // M04-W: values are validated per line by the generation service.
            'order_qty' => 'nullable|array',
            'accept_spec' => 'nullable|array',
        ]);

        try {
            // The service reloads awards and quotation eligibility under the
            // shared PR -> PR item -> quotation -> item -> award lock order.
            $pos = $generator->generateFromAwards($validated['award_ids'], $request->user(), [
                'require_single_supplier' => true,
                'estimated_arrival' => $validated['estimated_arrival'],
                'notes' => $validated['notes'] ?? null,
                'port_of_discharge' => $validated['port_of_discharge'] ?? null,
                'selections' => OrderSelectionInput::fromRequest($request),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['award_ids' => $exception->getMessage()]);
        }

        return redirect()->route('purchasing.purchase-orders.show', $pos->first())
            ->with('success', __('purchasing.copy.selected_item_awards_consolidated_into_one_purchase_order'));
    }
}

<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Period;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class PeriodController extends Controller
{
    /**
     * Display a listing of the periods.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $query = Period::with('creator:id,name');

            return DataTables::eloquent($query)
                ->defaultOrder(fn ($query) => $query
                    ->orderByDesc('year')
                    ->orderByRaw('month IS NULL DESC')
                    ->orderByDesc('month'))
                ->addColumn('name_display', fn ($p) => $p->name)
                ->addColumn('month_display', fn ($p) => $p->is_annual ? __('purchasing.copy.annual') : date('F', mktime(0, 0, 0, $p->month, 1)).' ('.$p->month.')')
                ->addColumn('year_display', fn ($p) => $p->year)
                ->addColumn('status_badge', fn ($p) => $p->status === 'open'
                    ? '<span class="ui-status-chip ui-status-chip--success">'.e(__('purchasing.copy.open')).'</span>'
                    : '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('purchasing.copy.closed')).'</span>')
                ->addColumn('creator_name', fn ($p) => $p->creator->name ?? '-')
                ->addColumn('action', function ($p) {
                    return '<button type="button" class="ui-data-action ui-data-action--primary ui-focus-ring btn-edit"
                        data-id="'.$p->id.'"
                        data-name="'.e($p->name).'"
                        data-month="'.($p->month ?? '').'"
                        data-year="'.$p->year.'"
                        data-status="'.$p->status.'" aria-label="'.e(__('purchasing.action_names.edit_period', ['name' => $p->name])).'">'.e(__('purchasing.copy.edit')).'</button>';
                })
                ->rawColumns(['status_badge', 'action'])
                ->only(['name_display', 'month_display', 'year_display', 'status_badge', 'creator_name', 'action'])
                ->make(true);
        }

        return view('purchasing.periods.index');
    }

    /**
     * Store a newly created period in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'nullable|string|max:255',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'required|integer|min:2000',
            'status' => 'required|in:open,closed',
        ]);

        $exists = Period::where('year', $request->year)
            ->when($request->filled('month'), fn ($query) => $query->where('month', $request->month), fn ($query) => $query->whereNull('month'))
            ->exists();

        if ($exists) {
            return back()->with('error', $request->filled('month')
                ? __('purchasing.copy.a_period_for_the_selected_month_and_year_already_exists')
                : __('purchasing.copy.an_annual_period_for_the_selected_year_already_exists'));
        }

        Period::create([
            'name' => $request->filled('name') ? trim($request->name) : 'Period '.$request->year,
            'month' => $request->filled('month') ? (int) $request->month : null,
            'year' => $request->year,
            'status' => $request->status,
            'created_by' => auth()->id(),
        ]);

        return back()->with('success', __('purchasing.copy.period_successfully_added'));
    }

    /**
     * Update the specified period in storage.
     */
    public function update(Request $request, string $id)
    {
        $period = Period::findOrFail($id);

        $request->validate([
            'name' => 'nullable|string|max:255',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'required|integer|min:2000',
            'status' => 'required|in:open,closed',
        ]);

        // Check uniqueness if changed
        if ($request->month != $period->month || $request->year != $period->year) {
            $exists = Period::where('year', $request->year)
                ->when($request->filled('month'), fn ($query) => $query->where('month', $request->month), fn ($query) => $query->whereNull('month'))
                ->where('id', '!=', $period->id)
                ->exists();

            if ($exists) {
                return back()->with('error', $request->filled('month')
                    ? __('purchasing.copy.a_period_for_the_selected_month_and_year_already_exists')
                    : __('purchasing.copy.an_annual_period_for_the_selected_year_already_exists'));
            }
        }

        $period->update([
            'name' => $request->filled('name') ? trim($request->name) : ($period->name ?: 'Period '.$request->year),
            'month' => $request->filled('month') ? (int) $request->month : null,
            'year' => $request->year,
            'status' => $request->status,
        ]);

        return back()->with('success', __('purchasing.copy.period_successfully_updated'));
    }
}

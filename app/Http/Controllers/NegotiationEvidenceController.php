<?php

namespace App\Http\Controllers;

use App\Exports\NegotiationEvidenceExport;
use App\Models\NegotiationThread;
use App\Support\BusinessTime;
use App\Support\ExportDispatcher;
use Illuminate\Http\Request;

class NegotiationEvidenceController extends Controller
{
    public function store(Request $request, NegotiationThread $negotiation)
    {
        $actor = $request->user();
        $this->authorize('evidence', $negotiation);
        $request->validate(['include_internal' => 'sometimes|boolean']);
        $internal = $request->boolean('include_internal', $actor->isAdmin());
        abort_if($actor->isSupplier() && $internal, 403);

        $job = ExportDispatcher::dispatch(
            __('negotiation.evidence'),
            NegotiationEvidenceExport::class,
            [$negotiation->id, $actor->id, $actor->role, $internal],
            'negotiation-'.$negotiation->getRouteKey().'-'.BusinessTime::today()->toDateString().'.xlsx',
        );

        return $request->expectsJson()
            ? response()->json(['success' => true, 'job_id' => $job->getRouteKey(), 'status_url' => route('exports.status', $job, absolute: false)])
            : redirect()->route('exports.index');
    }
}

<?php

namespace App\Http\Controllers;

use App\Exports\NegotiationEvidenceExport;
use App\Models\NegotiationThread;
use App\Support\BusinessTime;
use App\Support\ExportDispatcher;
use App\Support\PortalPath;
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

        $message = __('purchasing.copy.the_export_request_was_accepted_the_file_will_download_automatically_when_ready');

        return $request->expectsJson()
            ? response()->json([
                'success' => true,
                'job_id' => $job->getRouteKey(),
                'export_job_id' => $job->getRouteKey(),
                'message' => $message,
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $job, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $job, $request),
            ])
            : redirect()->route('exports.index')->with('info', $message);
    }
}

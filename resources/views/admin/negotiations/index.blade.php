@extends('layouts.app')
@section('title', __('negotiation.evidence'))
@section('page-title', __('negotiation.evidence'))
@section('content')
    <x-ui.ag-grid id="adminNegotiationEvidenceGrid" table-key="admin.negotiations" variant="index"
        :title="__('negotiation.evidence')" :data-url="route('admin.negotiations.grid-data')"
        :columns="$columns" :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']" :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false" command-bar searchable />
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const grid = document.getElementById('adminNegotiationEvidenceGrid');
    if (!grid) return;

    grid.addEventListener('adasi:ag-grid:action', (event) => {
        const action = event?.detail?.action;
        if (action?.key !== 'evidence' || !action?.url) return;
        if (typeof window.AdasiAsyncExport?.startExport !== 'function') return;

        event.preventDefault();
        void window.AdasiAsyncExport.startExport(null, { url: action.url });
    });
});
</script>
@endpush

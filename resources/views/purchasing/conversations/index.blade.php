@extends('layouts.app')

@section('title', __('purchasing.copy.negotiation_chat_adasi_portal'))
@section('page-title', __('purchasing.copy.negotiations_with_suppliers'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('purchasing.copy.negotiations_with_suppliers')" />

    <x-ui.ag-grid
        id="purchasingConversationsGrid"
        variant="index"
        table-key="purchasing.conversations"
        drill-action="detail"
        :title="__('purchasing.copy.supplier_conversations')"
        :data-url="route('purchasing.conversations.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('purchasing.copy.no_conversations_yet')"
        :empty-description="__('purchasing.copy.negotiation_threads_will_appear_after_a_supplier_conversation_is_started')"
        command-bar
        searchable
        :search-placeholder="__('table.search.conversations_purchasing_placeholder')"
        :search-label="__('table.search.conversations_label')"
    >
        <x-slot:help>{{ __('purchasing.copy.follow_supplier_conversations_in_their_pr_or_po_context_and_prioritize_threads_that_need_a_response') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

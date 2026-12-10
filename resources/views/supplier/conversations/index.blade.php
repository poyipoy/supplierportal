@extends('layouts.app')

@section('title', __('supplier.copy.negotiations_chat_adasi_portal'))
@section('page-title', __('supplier.copy.negotiations_with_purchasing'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('supplier.copy.negotiations_with_purchasing')" />

    <x-ui.ag-grid
        id="supplierConversationsGrid"
        variant="index"
        table-key="supplier.conversations"
        drill-action="detail"
        :title="__('supplier.copy.active_negotiation_channels')"
        :data-url="route('supplier.conversations.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :empty-title="__('supplier.copy.no_negotiations_yet')"
        :empty-description="__('supplier.copy.negotiation_channels_will_appear_when_a_purchasing_conversation_is_opened')"
        command-bar
        searchable
        :search-placeholder="__('table.search.conversations_supplier_placeholder')"
        :search-label="__('table.search.conversations_label')"
    >
        <x-slot:help>{{ __('supplier.copy.direct_messaging_channels_linked_to_your_supplier_purchase_requisitions_and_purchase_orders') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection

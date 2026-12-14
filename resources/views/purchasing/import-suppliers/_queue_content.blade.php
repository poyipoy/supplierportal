{{-- Swapped by server tabs: Tier 1 AG Grid for one import-supplier review queue. --}}
@php
    $emptyTitle = match (true) {
        $search !== '' => __('supplier_contact.directory.empty_filtered'),
        $queue === 'pending' => __('supplier_contact.directory.empty_pending'),
        $queue === 'missing' => __('supplier_contact.directory.empty_missing'),
        default => __('supplier_contact.directory.empty'),
    };
    $emptyDescription = $queue === 'pending' && $search === ''
        ? __('supplier_contact.directory.empty_pending_hint')
        : null;
@endphp

<x-ui.ag-grid
    id="importSuppliersGrid-{{ $queue }}"
    variant="index"
    table-key="purchasing.import_suppliers"
    drill-action="detail"
    :title="__('supplier_contact.directory.title')"
    :data-url="route('purchasing.import-suppliers.grid-data')"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :columns="$gridColumns"
    :page-size="$pageSize"
    :initial-search="$search"
    :empty-title="$emptyTitle"
    :empty-description="$emptyDescription"
    command-bar
    searchable
    :search-placeholder="__('table.search.import_suppliers_placeholder')"
    :search-label="__('table.search.import_suppliers_label')"
>
    <x-slot:create>
        <x-ui.grid-command
            create
            :href="route('purchasing.import-suppliers.create')"
            :aria-label="__('table.toolbar.new').': '.__('supplier_contact.register.cta')"
            :data-ui-tooltip="__('supplier_contact.register.cta').' (c)'"
        />
    </x-slot:create>
    <x-slot:scope>
        <input type="hidden" name="contact" value="{{ $queue }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    @if($queue === 'pending')
        <x-slot:references>
            <x-ui.grid-command-item icon="arrow-right" :href="route('purchasing.import-suppliers.index', ['contact' => 'missing'])">
                {{ __('supplier_contact.directory.view_missing') }}
            </x-ui.grid-command-item>
        </x-slot:references>
    @endif
    <x-slot:help>{{ __('supplier_contact.directory.description') }}</x-slot:help>
</x-ui.ag-grid>

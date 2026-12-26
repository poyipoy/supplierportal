<x-ui.empty-state
    icon="lock"
    :title="$pr->pr_number"
    :description="\App\Support\Procurement\SealedOffers::statusText($pr)"
    :action-url="route('purchasing.requisitions.show', $pr)"
    :action-text="__('purchasing.sealed.go_to_requisition')"
    action-icon="arrow-right"
/>

<div class="ui-arrival__content" data-arrival-content>
    @if($tab === 'calendar')
        @include('arrival-schedule._calendar')
    @elseif($tab === 'shipment')
        @include('arrival-schedule._shipment-board')
    @else
        @include('arrival-schedule._po-board')
    @endif
</div>

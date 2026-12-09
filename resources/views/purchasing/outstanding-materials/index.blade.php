@extends('layouts.app')

@section('title', __('purchasing.outstanding_materials.title').' - ADASI Portal')
@section('page-title', __('purchasing.outstanding_materials.title'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:min-w-0 tw:gap-4">
    <x-ui.grid-page-title :title="__('purchasing.outstanding_materials.title')" />

    @include('shared.outstanding-materials._table', [
        'poShowRouteName' => 'purchasing.purchase-orders.show',
    ])
</div>
@endsection

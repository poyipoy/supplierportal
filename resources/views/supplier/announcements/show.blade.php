@extends('layouts.app')

@section('title', $announcement->title . ' - ADASI Portal')
@section('page-title', __('supplier.copy.announcement_details'))

@section('content')
@php
    $publishedAt = $regionalFormatter->timestamp($announcement->published_at, 'datetime_comma');
@endphp

{{-- One-pane record: an announcement has no satellite collection of its own. --}}
<x-ui.record-workspace id="supplier-announcement-ws" storage-key="supplier.announcement" variant="single">
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="supplier-announcement-menu"
            :title="$announcement->title"
            :eyebrow="__('supplier.copy.adasi_announcement')"
            :description="__('supplier.page.published', ['date' => $publishedAt])"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('purchasing.breadcrumbs.announcements') => route('supplier.announcements.index'),
                $announcement->title => null,
            ]"
        >
            <x-slot:actions>
                <x-ui.button :href="route('supplier.announcements.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier.copy.back_to_announcements') }}</span>
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('supplier.record.title')" :value="$announcement->title" :wide="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('supplier.record.status')">
                <x-ui.status-chip tone="success">{{ __('supplier.record.status_published') }}</x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field :label="__('supplier.record.published_at')" :value="$publishedAt" :numeric="true" />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-ui.record-columns :count="1">
        <x-ui.record-fields :title="__('common.record_workspace.group_text')">
            <x-ui.record-field :label="__('supplier.record.content')" :wide="true">
                <article class="tw:text-on-surface tw:text-ui-sm tw:leading-relaxed tw:whitespace-pre-line">{{ $announcement->content }}</article>
                <p class="tw:m-0 tw:mt-3 tw:text-on-surface-variant tw:text-ui-xs">
                    {{ __('supplier.copy.official_announcement_distributed_to_authorized_suppliers_by_pt_astra_daido_steel_indonesia') }}
                </p>
            </x-ui.record-field>
        </x-ui.record-fields>
    </x-ui.record-columns>
</x-ui.record-workspace>
@endsection

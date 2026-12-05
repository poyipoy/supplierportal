@extends('layouts.app')

@section('title', filled($initialTitle ?? null) && ! preg_match('/^ADASI(?:\s+Supplier)?\s+Portal$/i', trim((string) $initialTitle)) ? trim((string) $initialTitle).' – ADASI Supplier Portal' : 'ADASI Supplier Portal')
@section('page-title', $initialTitle ?? 'Dashboard')

@php
    $isWorkspaceShell = true;
    $isShortcutsInitial = ($initialMode ?? 'frame') === 'shortcuts' || empty($initialEmbedUrl);
@endphp

@section('content')
    @include('partials.workspace-shortcuts-panel', [
        'isShortcutsInitial' => $isShortcutsInitial,
        'initialEmbedUrl' => $initialEmbedUrl ?? null,
        'initialTitle' => $initialTitle ?? 'ADASI Portal',
    ])
@endsection

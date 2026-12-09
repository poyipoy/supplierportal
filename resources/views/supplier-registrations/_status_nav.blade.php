{{-- Isi nav status; dirender server untuk halaman penuh dan fragmen server tabs agar href (search terbawa) dan hitungan selalu segar. --}}
@php
    $tabs = [
        'ALL' => ['label' => __('local_procurement.registration.all'), 'icon' => 'layers'],
        'PENDING' => ['label' => __('local_procurement.registration.pending_review'), 'icon' => 'clock'],
        'REVISION' => ['label' => __('local_procurement.registration.revision_required'), 'icon' => 'alert-circle'],
        'APPROVED' => ['label' => __('local_procurement.registration.approved'), 'icon' => 'check-circle'],
        'REJECTED' => ['label' => __('local_procurement.registration.rejected'), 'icon' => 'x-circle'],
    ];
@endphp
@php
    $navSearch = isset($initialSearch) && is_string($initialSearch) && $initialSearch !== ''
        ? $initialSearch
        : (is_string(request('search')) && request('search') !== '' ? request('search') : null);
@endphp
@foreach ($tabs as $key => $tab)
    <a
        href="{{ route('supplier-registrations.index', array_filter(['status' => $key, 'search' => $navSearch], static fn ($v) => $v !== null && $v !== '')) }}"
        class="ui-focus-ring ui-motion tw:group tw:inline-flex tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3.5 tw:py-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant tw:no-underline tw:hover:bg-surface-container tw:aria-[current=page]:border-primary tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground"
        data-server-tab data-tab-name="{{ $key }}"
        @if ($statusFilter === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$tab['icon']" size="xs" />
        <span>{{ $tab['label'] }}</span>
        <span class="tw:inline-flex tw:items-center tw:justify-center tw:rounded-full tw:bg-surface-high tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:text-on-surface tw:group-aria-[current=page]:bg-primary tw:group-aria-[current=page]:text-primary-foreground" data-tab-count="{{ $key }}">
            {{ $counts[$key] ?? 0 }}
        </span>
    </a>
@endforeach

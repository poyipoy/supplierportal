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
    $cardLinkClass = 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border tw:border-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground';
@endphp
@foreach ($tabs as $key => $tab)
    @php
        $count = (int) ($counts[$key] ?? 0);
        $countText = isset($regionalFormatter)
            ? $regionalFormatter->money((string) $count, 0)
            : number_format($count);
        $countTone = $key === 'PENDING' && $count > 0
            ? 'tw:bg-warning-container tw:text-warning-container-foreground'
            : 'tw:bg-surface tw:text-on-surface-variant';
    @endphp
    <a
        href="{{ route('supplier-registrations.index', array_filter(['status' => $key, 'search' => $navSearch], static fn ($v) => $v !== null && $v !== '')) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass($cardLinkClass) }}"
        data-server-tab data-tab-name="{{ $key }}"
        @if ($statusFilter === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$tab['icon']" size="sm" class="tw:shrink-0" />
        <span>{{ $tab['label'] }}</span>
        <span class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none '.$countTone.' tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}" data-tab-count="{{ $key }}">
            {{ $countText }}
        </span>
    </a>
@endforeach

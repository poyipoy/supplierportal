@props([
    'mode' => 'form',
    'name' => 'company_branch',
    'selected' => null,
    'idPrefix' => 'company-branch',
    'legend' => null,
    'helper' => null,
    'printUrl' => null,
    'downloadUrl' => null,
    'printLabel' => null,
    'downloadLabel' => null,
    'format' => null,
    'printVariant' => 'primary',
])

@php
    use App\Support\Pdf\FormDocument;

    $branches = FormDocument::branches();
    $current = FormDocument::normalizeBranch(
        $mode === 'form'
            ? (string) old($name, (string) ($selected ?? ''))
            : (string) ($selected ?? '')
    );

    $appendQuery = static function (?string $baseUrl, array $params): ?string {
        if ($baseUrl === null || $baseUrl === '') {
            return null;
        }
        $filtered = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        if ($filtered === []) {
            return $baseUrl;
        }
        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl.$separator.http_build_query($filtered);
    };
@endphp

@if($mode === 'print-toolbar')
    @php
        $initialPrintHref = $appendQuery($printUrl, ['branch' => $current, 'format' => $format]);
        $initialDownloadHref = $appendQuery($downloadUrl, ['branch' => $current, 'format' => $format, 'download' => '1']);
    @endphp
    <div
        {{ $attributes->class(['tw:inline-flex tw:flex-wrap tw:items-center tw:gap-2']) }}
        x-data="{
            branch: @js($current),
            printBase: @js($printUrl),
            downloadBase: @js($downloadUrl),
            format: @js($format),
            buildUrl(base, extra = {}) {
                if (!base) return '#';
                const url = new URL(base, window.location.origin);
                if (this.branch) url.searchParams.set('branch', this.branch);
                if (this.format) url.searchParams.set('format', this.format);
                Object.entries(extra).forEach(([k, v]) => url.searchParams.set(k, v));
                return url.pathname + url.search;
            }
        }"
    >
        <label for="{{ $idPrefix }}-select" class="tw:sr-only">{{ __('payment_voucher.fields.company_branch_print') }}</label>
        <select
            id="{{ $idPrefix }}-select"
            x-model="branch"
            class="ui-select ui-select--sm tw:w-auto tw:min-w-44"
        >
            @foreach($branches as $slug => $meta)
                <option value="{{ $slug }}" @selected($current === $slug)>{{ $meta['label'] }}</option>
            @endforeach
        </select>

        @if($initialDownloadHref)
            <x-ui.button
                :href="$initialDownloadHref"
                x-bind:href="buildUrl(downloadBase, { download: '1' })"
                variant="outline"
                size="sm"
                data-download-pdf
                data-no-loader
            >
                <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                {{ $downloadLabel ?: __('payment_voucher.actions.download_pdf') }}
            </x-ui.button>
        @endif

        @if($initialPrintHref)
            <x-ui.button
                :href="$initialPrintHref"
                x-bind:href="buildUrl(printBase)"
                target="_blank"
                rel="noopener"
                :variant="$printVariant"
                size="sm"
            >
                <x-slot:leading><x-ui.icon name="printer" size="sm" /></x-slot:leading>
                {{ $printLabel ?: __('payment_voucher.actions.print_pdf') }}
            </x-ui.button>
        @endif
    </div>
@else
    @php
        $helpId = $helper !== false ? $idPrefix.'-help' : null;
        $hasBranchError = isset($errors) && $errors->has($name);
        $errorId = $hasBranchError ? $idPrefix.'-error' : null;
        $fieldsetDescribedBy = implode(' ', array_filter([$helpId, $errorId]));
    @endphp
    <fieldset
        {{ $attributes->class(['tw:m-0 tw:border-0 tw:p-0 tw:min-w-0 tw:grid tw:gap-2']) }}
        @if($fieldsetDescribedBy !== '') aria-describedby="{{ $fieldsetDescribedBy }}" @endif
    >
        <legend class="tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
            {{ $legend ?: __('payment_voucher.fields.company_branch') }}
            <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
        </legend>
        @if($helper !== false)
            <p id="{{ $helpId }}" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                {{ $helper ?: __('payment_voucher.fields.company_branch_help') }}
            </p>
        @endif
        <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-3 tw:gap-2.5">
            @foreach($branches as $slug => $meta)
                <label
                    for="{{ $idPrefix }}-{{ $slug }}"
                    class="ui-motion tw:flex tw:min-h-11 tw:cursor-pointer tw:items-start tw:gap-2.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:p-3 tw:text-on-surface tw:hover:bg-surface-low tw:has-[:checked]:border-primary tw:has-[:checked]:bg-primary-container tw:has-[:checked]:text-primary-container-foreground"
                >
                    <input
                        id="{{ $idPrefix }}-{{ $slug }}"
                        type="radio"
                        name="{{ $name }}"
                        value="{{ $slug }}"
                        class="ui-focus-ring tw:mt-0.5 tw:h-4 tw:w-4 tw:shrink-0"
                        required
                        @if($hasBranchError) aria-invalid="true" @endif
                        @checked($current === $slug)
                    >
                    <span class="tw:min-w-0 tw:flex-1">
                        <span class="tw:block tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $meta['label'] }}</span>
                        <span class="tw:block tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ $meta['address'] }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        @error($name)
            <p id="{{ $errorId }}" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
        @enderror
    </fieldset>
@endif

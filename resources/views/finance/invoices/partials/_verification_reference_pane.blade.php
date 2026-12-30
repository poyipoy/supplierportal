@php
    $supplierProfile = $invoice->supplier?->supplier;
    $isPkp = (bool) ($supplierProfile?->is_pkp ?? false);
    $vendorCategory = $supplierProfile?->vendor_category;
    $categoryDisplay = match ($vendorCategory) {
        'Barang' => __('finance.verify_ui.vendor_goods'),
        'Jasa' => __('finance.verify_ui.vendor_services'),
        default => __('finance.verify_ui.vendor_other'),
    };

    $matchStatus = (string) ($invoice->three_way_match_status ?? \App\Models\LocalInvoice::MATCH_PO_CEILING_ONLY);
    $matchTone = match ($matchStatus) {
        \App\Models\LocalInvoice::MATCH_EXACT => 'success',
        \App\Models\LocalInvoice::MATCH_WITHIN_TOLERANCE => 'info',
        \App\Models\LocalInvoice::MATCH_VARIANCE_DETECTED => 'warning',
        default => 'neutral',
    };
    $matchLabelKey = 'finance.three_way_match.status.'.strtolower($matchStatus);

    $docsCollection = ($latestRev && $latestRev->documents->isNotEmpty())
        ? $latestRev->documents
        : $invoice->documents;

    $categorySpecs = [
        ['key' => 'invoice', 'label' => __('local_invoice.documents.types.invoice'), 'types' => ['invoice']],
        ['key' => 'tax_invoice', 'label' => __('local_invoice.documents.types.tax_invoice'), 'types' => ['tax_invoice']],
        ['key' => 'purchase_order', 'label' => __('local_invoice.documents.types.purchase_order'), 'types' => ['purchase_order']],
        ['key' => 'delivery_note', 'label' => __('local_invoice.documents.types.delivery_note'), 'types' => ['delivery_note', 'surat_jalan']],
        ['key' => 'goods_receipt', 'label' => __('local_invoice.documents.types.goods_receipt'), 'types' => ['goods_receipt']],
        ['key' => 'supporting', 'label' => __('local_invoice.documents.types.supporting'), 'types' => ['supporting']],
    ];

    $manifestCategories = [];
    $firstNonEmptyKey = null;
    foreach ($categorySpecs as $spec) {
        $catDocs = $docsCollection ? $docsCollection->whereIn('document_type', $spec['types'])->values() : collect();
        $mappedFiles = $catDocs->map(fn ($doc) => [
            'id' => $doc->hashid ?? (string) $doc->id,
            'name' => $doc->original_filename ?: $spec['label'],
            'url' => route('local-invoice-documents.show', $doc),
            'downloadUrl' => route('local-invoice-documents.show', [$doc, 'download' => 1]),
            'mime' => $doc->mime_type ?? 'application/pdf',
            'size' => $doc->formatted_file_size ?? '',
        ])->all();

        if ($firstNonEmptyKey === null && count($mappedFiles) > 0) {
            $firstNonEmptyKey = $spec['key'];
        }

        $manifestCategories[] = [
            'key' => $spec['key'],
            'label' => $spec['label'],
            'files' => $mappedFiles,
        ];
    }

    $manifestPayload = [
        'activeCategory' => $firstNonEmptyKey ?? 'invoice',
        'categories' => $manifestCategories,
    ];
@endphp

<div class="ui-invoice-verify__panel">
    <div class="ui-invoice-verify__section-head">
        <div class="ui-invoice-verify__section-title-group">
            <h2 class="ui-invoice-verify__section-title">{{ __('finance.verify_ui.context_title') }}</h2>
        </div>
        <x-ui.status-chip :tone="$matchTone" size="sm">
            {{ __($matchLabelKey) }}
        </x-ui.status-chip>
    </div>

    <div class="ui-invoice-verify__context-grid">
        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">{{ __('local_invoice.detail.dpp') }}</span>
            <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $rupiah($invoice->invoice_amount) }}</span>
        </div>
        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">PPN ({{ $invoice->ppn_scheme ?? '11%' }})</span>
            <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $rupiah($invoice->tax_amount) }}</span>
        </div>
        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">{{ rtrim((string) __('local_invoice.form.total_summary'), ': ') }}</span>
            <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $rupiah($invoice->invoice_amount + $invoice->tax_amount) }}</span>
        </div>
        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">{{ __('local_invoice.labels.due_date') }}</span>
            <span class="ui-invoice-verify__kv-value ui-tabular-nums">
                {{ $invoice->due_date ? $regionalFormatter->date($invoice->due_date, 'human') : __('finance.waiting_cashier') }}
            </span>
        </div>

        @if($invoice->expected_gr_dpp_amount !== null)
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.three_way_expected_gr') }}</span>
                <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $rupiah($invoice->expected_gr_dpp_amount) }}</span>
            </div>
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.three_way_variance') }}</span>
                <span @class(['ui-invoice-verify__kv-value ui-tabular-nums', 'tw:text-error' => $invoice->hasThreeWayVariance()])>
                    {{ $rupiah($invoice->gr_dpp_variance_amount ?? 0) }}
                </span>
            </div>
        @endif

        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.vendor_tax_profile') }}</span>
            <span class="ui-invoice-verify__kv-value">
                {{ $isPkp ? __('finance.verify_ui.pkp_label') : __('finance.verify_ui.non_pkp_label') }} · {{ $categoryDisplay }}
            </span>
        </div>
        <div class="ui-invoice-verify__kv">
            <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.bank_account_status') }}</span>
            <span class="ui-invoice-verify__kv-value ui-tabular-nums">
                {{ $bank ? $bank->bank_name.' · '.$bank->account_number : __('finance.verify_ui.bank_missing') }}
            </span>
        </div>
    </div>
</div>

<div class="ui-invoice-verify__panel">
    <div class="ui-invoice-verify__section-head">
        <div class="ui-invoice-verify__section-title-group">
            <h2 class="ui-invoice-verify__section-title">{{ __('finance.verify_ui.doc_inspector_title') }}</h2>
        </div>
        <x-ui.button type="button" variant="outline" size="sm" data-fv-doc-open-full hidden>
            <x-ui.icon name="maximize-2" size="sm" />
            <span>{{ __('finance.verify_ui.doc_open_frame') }}</span>
        </x-ui.button>
    </div>

    <script type="application/json" data-fv-docs-manifest>@json($manifestPayload)</script>

    <div class="ui-invoice-verify__doc-tabs" role="group" aria-label="{{ __('finance.verify_ui.doc_switcher_aria') }}">
        @foreach($manifestCategories as $cat)
            <button
                type="button"
                class="ui-invoice-verify__doc-tab ui-focus-ring"
                data-fv-doc-tab="{{ $cat['key'] }}"
                data-has-files="{{ count($cat['files']) > 0 ? 'true' : 'false' }}"
                aria-pressed="{{ ($manifestPayload['activeCategory'] === $cat['key']) ? 'true' : 'false' }}"
            >
                <span>{{ $cat['label'] }}</span>
                <span class="ui-tabular-nums">({{ count($cat['files']) }})</span>
            </button>
        @endforeach
    </div>

    <div class="ui-invoice-verify__doc-subfiles" role="group" aria-label="{{ __('finance.verify_ui.doc_subfiles_aria') }}" data-fv-doc-subfiles hidden></div>

    <div class="ui-invoice-verify__doc-meta-bar">
        <span class="tw:font-semibold tw:text-on-surface tw:truncate" data-fv-doc-name>-</span>
        <span class="tw:text-on-surface-variant ui-tabular-nums" data-fv-doc-count>0</span>
    </div>

    <div class="ui-invoice-verify__doc-stage" data-fv-doc-stage data-viewer-state="loading">
        <div class="ui-invoice-verify__doc-state" data-fv-viewer-panel="loading">
            <x-ui.icon name="loader-2" size="md" class="tw:animate-spin tw:text-primary" aria-hidden="true" />
            <span>{{ __('finance.verify_ui.doc_loading') }}</span>
        </div>

        <div class="ui-invoice-verify__doc-state" data-fv-viewer-panel="empty" hidden>
            <x-ui.icon name="file-x" size="md" class="tw:text-on-surface-variant" aria-hidden="true" />
            <span data-fv-doc-empty-text></span>
        </div>

        <div class="ui-invoice-verify__doc-state" data-fv-viewer-panel="error" hidden>
            <x-ui.icon name="triangle-alert" size="md" class="tw:text-error" aria-hidden="true" />
            <span>{{ __('finance.verify_ui.doc_load_error') }}</span>
            <x-ui.button type="button" variant="outline" size="sm" data-fv-doc-retry>
                <x-ui.icon name="rotate-cw" size="sm" />
                <span>{{ __('finance.verify_ui.doc_retry') }}</span>
            </x-ui.button>
        </div>

        <div class="ui-invoice-verify__doc-state" data-fv-viewer-panel="unsupported" hidden>
            <x-ui.icon name="file-down" size="md" class="tw:text-on-surface-variant" aria-hidden="true" />
            <span>{{ __('finance.verify_ui.doc_unsupported_inline') }}</span>
            <x-ui.button href="#" variant="outline" size="sm" data-fv-doc-download download>
                <x-ui.icon name="download" size="sm" />
                <span>{{ __('finance.verify_ui.doc_download_same_tab') }}</span>
            </x-ui.button>
        </div>

        <iframe class="ui-invoice-verify__doc-frame" data-fv-doc-frame title="{{ __('finance.verify_ui.doc_inspector_title') }}" hidden></iframe>
        <img class="ui-invoice-verify__doc-img" data-fv-doc-img alt="{{ __('finance.verify_ui.doc_inspector_title') }}" hidden>
    </div>
</div>

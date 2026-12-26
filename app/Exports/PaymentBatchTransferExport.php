<?php

namespace App\Exports;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\User;
use App\Services\Payment\PaymentTransferGuard;
use App\Support\BankTransferMapping;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Bulk Transfer Export for DRP Supplier and DRP Claim batches.
 *
 * Generates one TARIKAN TRANSFER workbook with selected PaymentBatch rows in
 * Data (columns A:U as Text), retaining Legend, bank code and Swift Code.
 *
 * Constructor contract: (int $actorId, list<int> $batchIds)
 *   - Identical scalar signature as PaymentBatchDrpExport for ExportDispatcher compatibility.
 *
 * @see PaymentBatchTransferSheetRenderer
 */
class PaymentBatchTransferExport implements GeneratesWorkbook, HasLocalePreference, TracksExportProgress
{
    use InteractsWithExportProgress;

    /** @var Collection<int, PaymentBatch>|null */
    private ?Collection $cachedBatches = null;

    /**
     * @param  int  $actorId  User ID initiating the export
     * @param  list<int>  $batchIds  PaymentBatch IDs to export
     */
    public function __construct(
        public readonly int $actorId,
        public readonly array $batchIds,
    ) {}

    /**
     * Generate the transfer spreadsheet and save to storage.
     */
    public function generateWorkbook(string $path, string $disk): void
    {
        $this->authorizeActor();

        $batches = DB::transaction(fn () => app(PaymentTransferGuard::class)->lockedBatches($this->batchIds));

        if ($batches->isEmpty()) {
            throw new RuntimeException('No eligible payment batches found for transfer export.');
        }

        // Validate every requested batch has active payable items
        foreach ($batches as $batch) {
            $expectedType = $batch->batch_type === PaymentBatch::TYPE_SUPPLIER
                ? LocalInvoice::class
                : GaClaim::class;

            $hasActiveItems = $batch->groups->contains(function (PaymentGroup $group) use ($expectedType) {
                return $group->status !== PaymentGroup::STATUS_CANCELLED
                    && $group->items->contains(
                        fn (PaymentItem $item) => $item->status === PaymentItem::STATUS_ACTIVE
                            && $item->payable_type === $expectedType
                    );
            });

            if (! $hasActiveItems) {
                throw new RuntimeException(
                    "Batch [{$batch->batch_number}] contains no active payment items for transfer export."
                );
            }
        }

        // Validate bank mappings for all groups before generating
        $bankFailures = BankTransferMapping::validateBatches($batches);
        if (! empty($bankFailures)) {
            $details = collect($bankFailures)
                ->map(fn ($f) => "[{$f['batch_number']}] bank: {$f['bank_name']}")
                ->join(', ');

            throw new RuntimeException(
                "Bank mapping validation failed for transfer export. Unresolvable banks: {$details}"
            );
        }

        $renderer = app(PaymentBatchTransferSheetRenderer::class);
        $spreadsheet = DB::transaction(function () use ($renderer) {
            $guard = app(PaymentTransferGuard::class);
            $fresh = $guard->lockedBatches($this->batchIds);
            $spreadsheet = $renderer->render($fresh);
            $guard->markExported($fresh, User::findOrFail($this->actorId));

            return $spreadsheet;
        }, 3);

        $tempPath = tempnam(sys_get_temp_dir(), 'drp_transfer_');
        if ($tempPath === false) {
            throw new RuntimeException('Failed to create temporary file for transfer export.');
        }

        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tempPath);

            $stream = fopen($tempPath, 'r');
            try {
                Storage::disk($disk)->put($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Estimated total rows for progress tracking.
     */
    public function progressTotalRows(): int
    {
        $batches = $this->getBatches();
        $total = 0;

        foreach ($batches as $batch) {
            $expectedType = $batch->batch_type === PaymentBatch::TYPE_SUPPLIER
                ? LocalInvoice::class
                : GaClaim::class;

            foreach ($batch->groups as $group) {
                if ($group->status !== PaymentGroup::STATUS_CANCELLED) {
                    $activeItemsCount = $group->items
                        ->where('status', PaymentItem::STATUS_ACTIVE)
                        ->where('payable_type', $expectedType)
                        ->count();

                    if ($activeItemsCount > 0) {
                        $total++;
                    }
                }
            }
        }

        return max(1, $total);
    }

    /**
     * Eager-load eligible DRP Supplier and DRP Claim payment batches.
     *
     * @return Collection<int, PaymentBatch>
     */
    public function getBatches(): Collection
    {
        if ($this->cachedBatches !== null) {
            return $this->cachedBatches;
        }

        $cleanBatchIds = array_values(array_filter(array_map('intval', $this->batchIds)));

        if (empty($cleanBatchIds)) {
            return $this->cachedBatches = collect();
        }

        return $this->cachedBatches = PaymentBatch::query()
            ->whereIn('batch_type', PaymentTransferGuard::ELIGIBLE_BATCH_TYPES)
            ->whereIn('id', $cleanBatchIds)
            ->whereIn('status', PaymentTransferGuard::ELIGIBLE_STATUSES)
            ->with([
                'groups' => fn ($q) => $q
                    ->where('status', '!=', PaymentGroup::STATUS_CANCELLED)
                    ->orderBy('id')
                    ->with([
                        'items' => fn ($q) => $q
                            ->where('status', PaymentItem::STATUS_ACTIVE)
                            ->whereIn('payable_type', [LocalInvoice::class, GaClaim::class])
                            ->orderBy('id')
                            ->with([
                                'payable' => static function (MorphTo $morphTo): void {
                                    $morphTo->morphWith([
                                        GaClaim::class => ['paymentVoucher', 'employee.user', 'bankAccount'],
                                    ]);
                                },
                            ]),
                    ]),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    private function authorizeActor(): void
    {
        $actor = User::find($this->actorId);

        if ($actor === null || ! $actor->isAuthenticationEligible() || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new RuntimeException('Unauthorized actor for DRP transfer export.');
        }
    }
}

<?php

namespace App\Exports;

use App\Contracts\AcceptsExportOptions;
use App\Contracts\TracksExportProgress;
use App\Exports\Advanced\Concerns\UsesColumnCatalog;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Exports\Concerns\StylesOperationalWorkbook;
use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Models\GaClaim;
use App\Models\User;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithCustomQuerySize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;

/**
 * Advance Payment monitoring export, one row per advance request, with the page's queue and filters
 * (AdvanceMonitoringFilters). Constructor arguments are JSON-serializable (actor id + validated
 * filters); columns and format arrive through applyOptions().
 */
class AdvanceMonitoringExport implements AcceptsExportOptions, FromQuery, HasLocalePreference, TracksExportProgress, WithColumnWidths, WithCustomChunkSize, WithCustomCsvSettings, WithCustomQuerySize, WithHeadings, WithMapping, WithStyles
{
    use InteractsWithExportProgress;
    use StylesOperationalWorkbook;
    use UsesColumnCatalog;

    public function __construct(private int $actorId, private array $filters = []) {}

    public function query()
    {
        $authUser = Auth::user();
        $actor = ($authUser instanceof User && (int) $authUser->getKey() === $this->actorId)
            ? $authUser
            : User::findOrFail($this->actorId);
        abort_unless(Gate::forUser($actor)->allows('monitorAdvances', GaClaim::class), 403);

        $query = GaClaim::query()->setEagerLoads([])->withDisbursedOn()->with($this->catalogEagerLoads());
        AdvanceMonitoringFilters::apply($query, $this->filters);

        return $query->orderBy('ga_claims.id');
    }

    public function headings(): array
    {
        return $this->catalogHeadings();
    }

    public function map($advance): array
    {
        return $this->catalogMap($advance);
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function progressTotalRows(): int
    {
        return $this->querySize();
    }

    public function columnWidths(): array
    {
        return $this->catalogWidths();
    }

    protected function workbookPresentationEnabled(): bool
    {
        return $this->catalogStylesEnabled();
    }

    protected function workbookWrappedColumns(): array
    {
        return $this->catalogWrappedColumns();
    }

    protected function workbookNumberFormats(): array
    {
        return $this->catalogNumberFormats();
    }
}

<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InformationController extends Controller
{
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return view('local-supplier.information', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'local_supplier.information', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => trim((string) $request->query('search', '')),
            'initialFilters' => [],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Local Supplier published announcements.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = Announcement::query()->whereNotNull('announcements.published_at');

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('announcements.published_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('announcements.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: static function (Announcement $ann) use ($request, $regionalFormatter): array {
                $showUrl = PortalPath::routePath('local-supplier.information.show', $ann->id, $request);
                $excerpt = Str::limit(trim(strip_tags((string) $ann->content)), 140);

                return GridResponse::row(
                    id: (string) $ann->id,
                    cells: [
                        'title' => GridCells::link(
                            raw: $ann->title,
                            href: $showUrl,
                            formatted: $ann->title,
                            subtitle: $excerpt !== '' ? $excerpt : null,
                        ),
                        'published_at' => GridCells::datetime(
                            raw: $ann->published_at,
                            formatted: $ann->published_at
                                ? $regionalFormatter->timestamp($ann->published_at, 'datetime_comma')
                                : '—',
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: __('supplier.copy.read_full_announcement'),
                            url: $showUrl,
                            primary: true,
                            icon: 'arrow-right',
                        ),
                    ],
                    mmtRef: $ann->title,
                );
            },
        );
    }

    public function show(Announcement $announcement)
    {
        if (! $announcement->published_at) {
            abort(404);
        }

        return view('local-supplier.information-show', compact('announcement'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'title',
                'headerName' => __('admin.copy.announcement'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'flex' => 2.2,
                'minWidth' => 260,
            ],
            [
                'field' => 'published_at',
                'headerName' => __('admin.copy.publication_date'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 195,
                'minWidth' => 160,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 150,
                'minWidth' => 124,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'title',
                dbColumn: 'announcements.title',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->where(static function (Builder $group) use ($term): void {
                        GridQueryApplier::applyLike($group, 'announcements.title', $term, GridFilterCriterion::OP_CONTAINS, false, 'and');
                        GridQueryApplier::applyLike($group, 'announcements.content', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    });
                },
            ),
            GridColumn::datetime('published_at', 'announcements.published_at', filterable: true, sortable: true),
        ]);
    }
}

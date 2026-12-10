<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AnnouncementController extends Controller
{
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $initialSearch = trim((string) $request->query('search', ''));
        $initialFilters = [];
        $status = $request->query('status');
        if (is_string($status) && in_array($status, ['published', 'draft'], true)) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $status,
            ];
        }

        return view('admin.announcements.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.announcements', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Admin Announcements.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = Announcement::query()->with('creator:id,name');

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('announcements.created_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('announcements.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: static function (Announcement $ann) use ($request, $regionalFormatter): array {
                $isPublished = $ann->published_at !== null;
                $editUrl = PortalPath::routePath('admin.announcements.edit', $ann->id, $request);
                $toggleUrl = PortalPath::routePath('admin.announcements.toggle-publish', $ann->id, $request);
                $destroyUrl = PortalPath::routePath('admin.announcements.destroy', $ann->id, $request);
                $excerpt = Str::limit(trim(strip_tags((string) $ann->content)), 110);

                return GridResponse::row(
                    id: (string) $ann->id,
                    cells: [
                        'title' => GridCells::link(
                            raw: $ann->title,
                            href: $editUrl,
                            formatted: $ann->title,
                            subtitle: $excerpt !== '' ? $excerpt : null,
                        ),
                        'creator_name' => GridCells::text($ann->creator?->name, $ann->creator?->name ?? '—'),
                        'status' => GridCells::status(
                            raw: $isPublished ? 'published' : 'draft',
                            label: $isPublished ? __('admin.copy.published') : __('admin.copy.draft'),
                            tone: $isPublished ? 'success' : 'neutral',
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
                            key: 'edit',
                            label: __('admin.copy.edit'),
                            url: $editUrl,
                            primary: true,
                            icon: 'pencil',
                        ),
                        GridAction::make(
                            key: 'toggle_publish',
                            label: $isPublished ? __('admin.copy.move_to_draft') : __('admin.copy.publish_announcement'),
                            url: $toggleUrl,
                            method: 'POST',
                            tone: $isPublished ? 'warning' : 'success',
                            icon: $isPublished ? 'eye-off' : 'megaphone',
                        ),
                        GridAction::make(
                            key: 'delete',
                            label: __('admin.copy.delete_announcement'),
                            url: $destroyUrl,
                            method: 'DELETE',
                            tone: 'danger',
                            confirm: true,
                            confirmTitle: __('admin.copy.delete_this_announcement'),
                            confirmMessage: __('admin.copy.the_announcement_will_be_permanently_removed_from_the_portal'),
                            icon: 'trash-2',
                        ),
                    ],
                    mmtRef: $ann->title,
                );
            },
        );
    }

    public function create()
    {
        return view('admin.announcements.create');
    }

    public function store(Request $request)
    {
        $request->validate(['title' => 'required|string|max:255', 'content' => 'required|string']);
        Announcement::create([
            'title' => $request->input('title'), 'content' => $request->input('content'),
            'created_by' => auth()->id(),
            'published_at' => $request->has('is_published') ? now() : null,
        ]);

        return redirect()->route('admin.announcements.index')->with('success', __('admin.copy.announcement_successfully_created'));
    }

    public function edit(Announcement $announcement)
    {
        return view('admin.announcements.edit', compact('announcement'));
    }

    public function update(Request $request, Announcement $announcement)
    {
        $request->validate(['title' => 'required|string|max:255', 'content' => 'required|string']);
        $announcement->update([
            'title' => $request->input('title'), 'content' => $request->input('content'),
            'published_at' => $request->has('is_published') ? ($announcement->published_at ?? now()) : null,
        ]);

        return redirect()->route('admin.announcements.index')->with('success', __('admin.copy.announcement_successfully_updated'));
    }

    public function destroy(Request $request, Announcement $announcement)
    {
        $announcement->delete();
        $message = __('admin.copy.announcement_successfully_deleted');

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->route('admin.announcements.index')->with('success', $message);
    }

    public function togglePublish(Request $request, Announcement $announcement)
    {
        $announcement->update(['published_at' => $announcement->published_at ? null : now()]);
        $message = $announcement->published_at ? __('admin.copy.announcement_published') : __('admin.copy.announcement_withdrawn');

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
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
                'flex' => 1.8,
                'minWidth' => 240,
            ],
            [
                'field' => 'creator_name',
                'headerName' => __('admin.copy.owner'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 180,
                'minWidth' => 140,
            ],
            [
                'field' => 'status',
                'headerName' => __('admin.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'published', 'label' => __('admin.copy.published')],
                    ['value' => 'draft', 'label' => __('admin.copy.draft')],
                ],
                'width' => 145,
                'minWidth' => 120,
            ],
            [
                'field' => 'published_at',
                'headerName' => __('admin.copy.publication_date'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 190,
                'minWidth' => 156,
            ],
            [
                'field' => 'actions',
                'headerName' => __('admin.copy.actions'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 160,
                'minWidth' => 136,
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
            GridColumn::text(
                key: 'creator_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('creator', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'creator', 'users.name', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(SELECT COALESCE(u.name, '') FROM users AS u WHERE u.id = announcements.created_by LIMIT 1) {$direction}");
                },
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: ['published', 'draft'],
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $statusSql = "CASE WHEN announcements.published_at IS NOT NULL THEN 'published' ELSE 'draft' END";
                    GridEloquentFilters::applySubqueryEnum($q, $statusSql, $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(CASE WHEN announcements.published_at IS NOT NULL THEN 'published' ELSE 'draft' END) {$direction}");
                },
            ),
            GridColumn::datetime('published_at', 'announcements.published_at', filterable: true, sortable: true),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\TableView\StoreTableViewRequest;
use App\Http\Requests\TableView\UpdateTableViewRequest;
use App\Models\User;
use App\Models\UserTableView;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UserTableViewController extends Controller
{
    public function index(Request $request, string $tableKey): JsonResponse
    {
        abort_unless(TableViewRegistry::exists($tableKey), 404);
        Gate::authorize('viewAny', [UserTableView::class, $tableKey]);

        /** @var User $user */
        $user = $request->user();
        $audience = TableViewRegistry::audienceFor($user, $tableKey);

        $rows = UserTableView::query()
            ->visibleTo($user, $tableKey, $audience)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $personal = $rows
            ->filter(static fn (UserTableView $view): bool => $view->scope === UserTableView::SCOPE_PERSONAL)
            ->map(static fn (UserTableView $view): array => TableViewRegistry::present($view, $user, $request))
            ->values();

        $team = $rows
            ->filter(static fn (UserTableView $view): bool => $view->scope === UserTableView::SCOPE_TEAM)
            ->map(static fn (UserTableView $view): array => TableViewRegistry::present($view, $user, $request))
            ->values();

        $defaultView = $rows->first(
            static fn (UserTableView $view): bool => $view->isOwnedBy($user) && (bool) $view->is_default
        );

        return response()->json([
            'data' => $personal->concat($team)->values(),
            'personal' => $personal,
            'team' => $team,
            'default_view_id' => $defaultView?->getRouteKey(),
            'can_share_team_views' => TableViewRegistry::canShareTeam($user, $tableKey),
        ]);
    }

    public function store(StoreTableViewRequest $request, string $tableKey): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $payload = $request->validatedPayload();

        try {
            $view = DB::transaction(function () use ($actor, $tableKey, $payload): UserTableView {
                $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();

                $existingCount = UserTableView::query()
                    ->where('user_id', $lockedActor->id)
                    ->where('table_key', $tableKey)
                    ->count();

                if ($existingCount >= UserTableView::MAX_VIEWS_PER_TABLE) {
                    throw ValidationException::withMessages([
                        'name' => __('table.views.limit_reached', ['limit' => UserTableView::MAX_VIEWS_PER_TABLE]),
                    ]);
                }

                $duplicateExists = UserTableView::query()
                    ->where('user_id', $lockedActor->id)
                    ->where('table_key', $tableKey)
                    ->where('name', $payload['name'])
                    ->exists();

                if ($duplicateExists) {
                    throw ValidationException::withMessages([
                        'name' => __('table.views.duplicate_name'),
                    ]);
                }

                $audience = $payload['scope'] === UserTableView::SCOPE_TEAM
                    ? TableViewRegistry::audienceFor($lockedActor, $tableKey)
                    : null;

                if ($payload['scope'] === UserTableView::SCOPE_TEAM && $audience === null) {
                    abort(403);
                }

                if ($payload['is_default']) {
                    UserTableView::query()
                        ->where('user_id', $lockedActor->id)
                        ->where('table_key', $tableKey)
                        ->where('is_default', true)
                        ->update(['is_default' => false]);
                }

                $model = new UserTableView;
                $model->user_id = $lockedActor->id;
                $model->fill([
                    'table_key' => $tableKey,
                    'scope' => $payload['scope'],
                    'audience' => $audience,
                    'name' => $payload['name'],
                    'is_default' => $payload['is_default'],
                    'state' => $payload['state'],
                ]);
                $model->save();

                return $model;
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw ValidationException::withMessages([
                    'name' => __('table.views.duplicate_name'),
                ]);
            }

            throw $exception;
        }

        return response()->json([
            'data' => TableViewRegistry::present($view, $actor, $request),
        ], 201);
    }

    public function update(UpdateTableViewRequest $request, UserTableView $tableView): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $payload = $request->validatedPayload();

        try {
            $updated = DB::transaction(function () use ($actor, $tableView, $payload): UserTableView {
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $lockedView = UserTableView::query()->lockForUpdate()->findOrFail($tableView->id);
                Gate::forUser($actor)->authorize('update', $lockedView);

                if (isset($payload['name']) && $payload['name'] !== $lockedView->name) {
                    $duplicateExists = UserTableView::query()
                        ->where('user_id', $lockedView->user_id)
                        ->where('table_key', $lockedView->table_key)
                        ->where('name', $payload['name'])
                        ->whereKeyNot($lockedView->id)
                        ->exists();

                    if ($duplicateExists) {
                        throw ValidationException::withMessages([
                            'name' => __('table.views.duplicate_name'),
                        ]);
                    }
                }

                if (($payload['is_default'] ?? false) === true) {
                    UserTableView::query()
                        ->where('user_id', $lockedView->user_id)
                        ->where('table_key', $lockedView->table_key)
                        ->where('is_default', true)
                        ->whereKeyNot($lockedView->id)
                        ->update(['is_default' => false]);
                }

                $lockedView->fill($payload);
                $lockedView->save();

                return $lockedView;
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw ValidationException::withMessages([
                    'name' => __('table.views.duplicate_name'),
                ]);
            }

            throw $exception;
        }

        return response()->json([
            'data' => TableViewRegistry::present($updated, $actor, $request),
        ]);
    }

    public function destroy(Request $request, UserTableView $tableView): Response
    {
        Gate::authorize('delete', $tableView);

        $tableView->delete();

        return response()->noContent();
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' && in_array($driverCode, [1062, 19], true);
    }
}

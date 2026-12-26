<?php

namespace App\Services\GlobalSearch;

use App\Models\Supplier;
use App\Models\User;
use App\Services\Maintenance\MaintenanceResolver;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

/**
 * One searchable document type. A provider never widens access: pages() names the pages the role
 * already has, and query() applies the row rule of that role's list or detail page.
 */
abstract class SearchProvider
{
    public const LIMIT = 5;

    public function __construct(private readonly MenuAccessService $menus) {}

    abstract public function type(): string;

    /**
     * Route names this user's results depend on. 'show' is the page a result opens; every named
     * route must be open to the user. Null means the role has no such page, and no query runs.
     *
     * @return array<string, string>|null
     */
    abstract protected function pages(User $user): ?array;

    /** Documents this user may read, before the search term. */
    abstract protected function query(User $user): Builder;

    /** Restricts to the term and ranks the matches. */
    abstract protected function matching(Builder $query, User $user, string $term): void;

    /**
     * @param  array<string, string>  $pages
     * @return array{number: string, name: ?string, status: ?array{label: string, tone: string}, url: string}
     */
    abstract protected function item(Model $document, User $user, array $pages): array;

    /** Fixed extra loading for the rows that will be shown. */
    protected function prepare(Collection $documents, User $user): void {}

    /** @return array<string, string>|null */
    final public function openPages(User $user): ?array
    {
        $pages = $this->pages($user);
        if ($pages === null) {
            return null;
        }

        foreach ($pages as $route) {
            if (! $this->menus->canAccessRoute($user, $route) || $this->underMaintenance($user, $route)) {
                return null;
            }
        }

        return $pages;
    }

    /**
     * @param  array<string, string>  $pages
     * @return array{has_more: bool, items: list<array<string, mixed>>}
     */
    final public function search(User $user, string $term, array $pages): array
    {
        $query = $this->query($user);
        $this->matching($query, $user, $term);

        $found = $query->limit(self::LIMIT + 1)->get();
        $shown = $found->take(self::LIMIT);
        if ($shown->isNotEmpty()) {
            $this->prepare($shown, $user);
        }

        return [
            'has_more' => $found->count() > self::LIMIT,
            'items' => $shown->map(fn (Model $document): array => $this->item($document, $user, $pages))->values()->all(),
        ];
    }

    /**
     * Contains-match on the number columns (and optionally a name), ranked: the exact number,
     * then numbers starting with the term, then the rest, newest first.
     *
     * @param  list<string>  $numbers  qualified column names written in code, never taken from the request
     */
    protected function matchNumber(Builder $query, string $term, array $numbers, ?Closure $alsoMatch = null): void
    {
        $query->where(function (Builder $match) use ($term, $numbers, $alsoMatch): void {
            foreach ($numbers as $column) {
                $this->orContains($match, $column, $term);
            }
            if ($alsoMatch !== null) {
                $alsoMatch($match);
            }
        });

        $model = $query->getModel();
        $exact = implode(' or ', array_map(fn (string $column): string => "{$column} = ?", $numbers));
        $starts = implode(' or ', array_map(fn (string $column): string => "{$column} like ? escape '!'", $numbers));

        $query->orderByRaw("case when {$exact} then 0 when {$starts} then 1 else 2 end", [
            ...array_fill(0, count($numbers), $term),
            ...array_fill(0, count($numbers), GridQueryApplier::escapeLike($term, '!').'%'),
        ])
            ->orderByDesc($model->qualifyColumn('created_at'))
            ->orderByDesc($model->getQualifiedKeyName());
    }

    /** For a relation subquery: ORed there, the term would cancel the relation's own condition. */
    protected function contains(Builder $query, string $column, string $term): void
    {
        GridQueryApplier::applyLike($query, $column, $term);
    }

    /** For a group of alternatives. */
    protected function orContains(Builder $query, string $column, string $term): void
    {
        GridQueryApplier::applyLike($query, $column, $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
    }

    /** OR: the document's supplier account or company name contains the term. */
    protected function orSupplierName(Builder $query, string $term): void
    {
        $query->orWhereHas('supplier', fn (Builder $account) => $account->where(function (Builder $name) use ($term): void {
            $this->orContains($name, 'users.name', $term);
            $name->orWhereHas('supplier', fn (Builder $profile) => $this->contains($profile, (new Supplier)->getTable().'.company_name', $term));
        }));
    }

    protected function supplierName(?User $account): ?string
    {
        return $account === null ? null : ($account->supplier?->company_name ?: $account->name);
    }

    /** @return array{label: string, tone: string} */
    protected function status(string $label, string $tone): array
    {
        return ['label' => $label, 'tone' => $tone];
    }

    /** @return array{label: string, tone: string} */
    protected function financeStatus(object|string $status): array
    {
        return $this->status(StatusHelper::localFinanceLabel($status), StatusHelper::localFinanceTone($status));
    }

    protected function url(string $route, mixed $parameters): string
    {
        return PortalPath::routePath($route, $parameters);
    }

    private function underMaintenance(User $user, string $routeName): bool
    {
        if ($user->isAdmin()) {
            return false;
        }

        $maintenance = app(MaintenanceResolver::class);
        if ($maintenance->effectiveRecords()->isEmpty()) {
            return false;
        }

        $registry = app(MaintenanceModuleRegistry::class);
        $route = Route::getRoutes()->getByName($routeName);
        $modules = $route === null ? [] : $registry->applicableModules($registry->classifyRoute($route), $user);

        return $maintenance->globalRecords()->isNotEmpty() || $maintenance->moduleRecordsFor($modules)->isNotEmpty();
    }
}

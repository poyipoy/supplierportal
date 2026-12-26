<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaApprovalService;
use App\Services\GlobalSearch\SearchProvider;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * GA claims. Finance, Purchasing and GA see every claim as their claim lists do, an employee only
 * their own, and Admin only the claims of the GA approval queue.
 */
final class GaClaimProvider extends SearchProvider
{
    public function type(): string
    {
        return 'ga_claim';
    }

    protected function pages(User $user): ?array
    {
        return match ($user->role) {
            'finance' => ['list' => 'finance.ga-claims.index', 'show' => 'finance.ga-claims.show'],
            'purchasing', 'ga' => [
                'list' => $user->role.'.payment-vouchers.index',
                'show' => $user->role.'.payment-vouchers.claims.show',
            ],
            'employee' => ['list' => 'employee.claims.index', 'show' => 'employee.claims.show'],
            'admin' => app(GaApprovalService::class)->isGaApprover($user)
                ? ['list' => 'ga.approvals.index', 'show' => 'ga.approvals.show']
                : null,
            default => null,
        };
    }

    protected function query(User $user): Builder
    {
        $query = GaClaim::query()->with('employee:id,name');

        if ($user->role === 'employee') {
            $employee = $user->employee;

            $query->where(function (Builder $own) use ($user, $employee): void {
                $own->where('ga_claims.submitted_by', $user->id);
                if ($employee !== null) {
                    $own->orWhere('ga_claims.employee_id', $employee->id);
                }
            });
        }

        if ($user->role === 'admin') {
            $approvals = app(GaApprovalService::class);

            $query->where(fn (Builder $queued) => $queued
                ->whereIn('ga_claims.id', $approvals->scopedQueueQuery($user, 'pending')->select('ga_claims.id'))
                ->orWhereIn('ga_claims.id', $approvals->scopedQueueQuery($user, 'history')->select('ga_claims.id')));
        }

        return $query;
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber(
            $query,
            $term,
            ['ga_claims.claim_number'],
            $user->role === 'employee' ? null : fn (Builder $match) => $match->orWhereHas(
                'employee',
                fn (Builder $employee) => $this->contains($employee, 'employees.name', $term),
            ),
        );
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var GaClaim $document */
        return [
            'number' => (string) $document->claim_number,
            'name' => $user->role === 'employee' ? null : $document->employee?->name,
            'status' => $this->status(
                StatusHelper::gaClaimLabel((string) $document->status),
                StatusHelper::gaClaimTone((string) $document->status),
            ),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

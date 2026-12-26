<?php

namespace App\Services\GlobalSearch\Providers;

use App\Models\PaymentBatch;
use App\Models\User;
use App\Services\GlobalSearch\SearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** DRP batches, limited to the batch types and statuses the user's DRP menus open. */
final class PaymentBatchProvider extends SearchProvider
{
    use AllowedPaymentBatches;

    public function type(): string
    {
        return 'drp_batch';
    }

    protected function pages(User $user): ?array
    {
        if (! in_array($user->role, ['finance', 'purchasing'], true) || $this->allowedBatches($user) === []) {
            return null;
        }

        return ['show' => $user->role.'.drp.show'];
    }

    protected function query(User $user): Builder
    {
        $query = PaymentBatch::query();
        $this->onlyAllowedBatches($query, $this->allowedBatches($user));

        return $query;
    }

    protected function matching(Builder $query, User $user, string $term): void
    {
        $this->matchNumber($query, $term, ['payment_batches.batch_number']);
    }

    protected function item(Model $document, User $user, array $pages): array
    {
        /** @var PaymentBatch $document */
        return [
            'number' => (string) $document->batch_number,
            'name' => null,
            'status' => $this->financeStatus($document->status),
            'url' => $this->url($pages['show'], $document),
        ];
    }
}

<?php

namespace App\Services\GlobalSearch;

use App\Models\User;
use App\Services\GlobalSearch\Providers\GaClaimProvider;
use App\Services\GlobalSearch\Providers\ImportPurchaseOrderProvider;
use App\Services\GlobalSearch\Providers\ImportRequisitionProvider;
use App\Services\GlobalSearch\Providers\ImportSupplierProvider;
use App\Services\GlobalSearch\Providers\InvoiceVoucherProvider;
use App\Services\GlobalSearch\Providers\LocalInvoiceProvider;
use App\Services\GlobalSearch\Providers\LocalPurchaseOrderProvider;
use App\Services\GlobalSearch\Providers\LocalVendorProvider;
use App\Services\GlobalSearch\Providers\MaterialClaimProvider;
use App\Services\GlobalSearch\Providers\PaymentBatchProvider;
use App\Services\GlobalSearch\Providers\PaymentVoucherProvider;
use App\Services\GlobalSearch\Providers\ShipmentProvider;

/** Document search across both cores, limited to what the user can already open. */
final class GlobalSearchService
{
    /** Display order of the result groups. */
    private const PROVIDERS = [
        ImportRequisitionProvider::class,
        ImportPurchaseOrderProvider::class,
        ShipmentProvider::class,
        MaterialClaimProvider::class,
        LocalPurchaseOrderProvider::class,
        LocalInvoiceProvider::class,
        PaymentVoucherProvider::class,
        InvoiceVoucherProvider::class,
        PaymentBatchProvider::class,
        GaClaimProvider::class,
        ImportSupplierProvider::class,
        LocalVendorProvider::class,
    ];

    /**
     * @return array{
     *     groups: list<array{type: string, label: string, has_more: bool, items: list<array<string, mixed>>}>,
     *     searched: list<string>
     * }
     */
    public function search(User $user, string $term): array
    {
        $groups = [];
        $searched = [];

        if (! $user->isAuthenticationEligible()) {
            return ['groups' => $groups, 'searched' => $searched];
        }

        foreach (self::PROVIDERS as $class) {
            /** @var SearchProvider $provider */
            $provider = app($class);
            $pages = $provider->openPages($user);
            if ($pages === null) {
                continue;
            }

            $label = __('global_search.types.'.$provider->type());
            $searched[] = $label;
            $found = $provider->search($user, $term, $pages);
            if ($found['items'] !== []) {
                $groups[] = ['type' => $provider->type(), 'label' => $label, ...$found];
            }
        }

        return ['groups' => $groups, 'searched' => $searched];
    }
}

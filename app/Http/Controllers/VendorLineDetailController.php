<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SupplierBankAccount;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class VendorLineDetailController extends Controller
{
    public function showVendorBankAccount(
        Request $request,
        User $vendor,
        SupplierBankAccount $vendorBankAccount,
    ): View {
        return $this->renderBankAccount($request, $vendor, $vendorBankAccount, ownProfile: false);
    }

    public function showOwnBankAccount(
        Request $request,
        SupplierBankAccount $vendorBankAccount,
    ): View {
        /** @var User $vendor */
        $vendor = $request->user();

        return $this->renderBankAccount($request, $vendor, $vendorBankAccount, ownProfile: true);
    }

    public function showContactHistory(
        Request $request,
        User $vendor,
        SupplierChangeRequest $changeRequest,
    ): View {
        abort_unless($vendor->isImportEligible() || $vendor->supplier !== null, 404);
        abort_unless((int) $changeRequest->supplier_id === (int) $vendor->id, 404);
        abort_unless($changeRequest->change_type === SupplierChangeRequest::TYPE_CONTACT, 404);

        $vendor->loadMissing('supplier');
        $changeRequest->load(['requester', 'reviewer']);

        $orderedIds = SupplierChangeRequest::query()
            ->where('supplier_id', $vendor->id)
            ->where('change_type', SupplierChangeRequest::TYPE_CONTACT)
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $changeRequest->id,
            static fn (string|int $id): string => PortalPath::routePath(
                'purchasing.import-suppliers.history.show',
                ['vendor' => $vendor, 'changeRequest' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('purchasing.import-suppliers.history-show', [
            'vendor' => $vendor,
            'changeRequest' => $changeRequest,
            'vendorUrl' => PortalPath::routePath('purchasing.import-suppliers.show', $vendor, $request),
            'recordNav' => $recordNav,
        ]);
    }

    private function renderBankAccount(
        Request $request,
        User $vendor,
        SupplierBankAccount $vendorBankAccount,
        bool $ownProfile,
    ): View {
        abort_unless((int) $vendorBankAccount->supplier_id === (int) $vendor->id, 404);

        $vendor->loadMissing('supplier');
        $vendorBankAccount->load('verifier');

        $routeName = (string) $request->route()?->getName();
        $prefix = match (true) {
            $ownProfile => 'local-supplier.vendor-profile',
            str_starts_with($routeName, 'purchasing.local-vendors.') => 'purchasing.local-vendors',
            default => 'finance.vendor-master',
        };

        $orderedIds = SupplierBankAccount::query()
            ->where('supplier_id', $vendor->id)
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $vendorBankAccount->id,
            static fn (string|int $id): string => PortalPath::routePath(
                $prefix.'.bank-accounts.show',
                $ownProfile
                    ? ['vendorBankAccount' => HashidCodec::encode((int) $id)]
                    : ['vendor' => $vendor, 'vendorBankAccount' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('vendors.bank-account-show', [
            'vendor' => $vendor,
            'account' => $vendorBankAccount,
            'ownProfile' => $ownProfile,
            'includeVerifiedAt' => $prefix === 'finance.vendor-master',
            'vendorUrl' => PortalPath::routePath($prefix.'.show', $ownProfile ? [] : $vendor, $request),
            'recordNav' => $recordNav,
        ]);
    }
}

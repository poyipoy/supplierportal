<?php

namespace App\Http\Middleware;

use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Traits\HasHashids;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class DecodeHashids
{
    /**
     * Route parameter keys for models that use HasHashids.
     * Only these keys will be decoded from hash to integer.
     *
     * TWO naming conventions exist in this project:
     *  1. Manual routes with explicit {id}: `/purchase-orders/{id}`, `/inspections/{id}`, etc.
     *  2. Route::resource() which auto-names the parameter as the SINGULAR of the resource:
     *       Route::resource('requisitions')  → {requisition}
     *       Route::resource('quotations')    → {quotation}
     *       Route::resource('claims')        → {claim}
     *       Route::resource('users')         → {user}
     *
     * Models WITHOUT HasHashids (Period, Notification, Announcement, ExchangeRate)
     * are intentionally excluded — their URLs stay as plain integers.
     * Attachment used to be in this list too, but now uses HasHashids with
     * native implicit route-model binding (see routes/web.php + AttachmentController),
     * so it's decoded directly by Laravel and no longer needs this middleware.
     */
    protected const HASHED_PARAM_KEYS = [
        'negotiation',
        'participant',
        'procurementImport',
        'poDocumentBatch',
        'benchmarkLine',
        'invoice',
        'preset',
        'document',
        // Local Supplier settlement/master routes use implicit model binding
        // with hashed route keys. Keep these names in the decode allow-list so
        // a raw integer can never reach the controller through a crafted URL.
        'purchaseOrder',
        'purchase_order',
        'goodsReceipt',
        'voucher',
        'paymentVoucher',
        'payment',
        'refund',
        'batch',
        'businessHoliday',
        // ── Manual {id} routes ─────────────────────────────────────────────────
        'id',            // PurchaseOrder, Claim (supplier), QcInspection, Conversation show routes
        'pr_id',         // Supplier: quotations/create, quotations/store
        'po_id',         // QC: inspections/create, inspections/store; Purchasing: conversations/start-po
        'quotation_id',  // Purchasing: purchase-orders/create
        'inspection_id', // Purchasing: claims/create
        'supplier_id',   // Purchasing: conversations/start-pr
        'shipment_id',   // Shipments
        'award_id',      // PO item awards (material progress)

        // ── Route::resource() auto-named singular parameters ───────────────────
        'requisition',   // Route::resource('requisitions') → PurchaseRequisition
        'quotation',     // Route::resource('quotations')   → Quotation (purchasing + supplier)
        'claim',         // Route::resource('claims')       → MaterialClaim (purchasing resource)
        'user',          // Route::resource('users')        → User (admin)
        'shipment',      // Route::resource('shipments')    → Shipment
        'goodsLocation', // Supplier goods locations (implicit binding)
        'department',    // Department master routes (implicit binding)
        'employee',      // Employee master & bank account routes (implicit binding)
        'bankAccount',   // EmployeeBankAccount nested routes (implicit binding)
        'draft',         // FormDraft (claim, settlement and voucher drafts; implicit binding)
        'draftDocument', // FormDraftDocument nested under a draft (implicit binding)
        'attempt',       // Supplier registration attempt
        'hash',          // Context Smart Panel entity hashid (/context-panel/{entityType}/{hash})
        'tableView',     // UserTableView saved grid views (/table-views/{tableView})

        // ── Line / record detail pages (implicit binding, HasHashids models) ───
        'prItem',            // PR line detail
        'pr_item',           // PR item resource endpoints (implicit binding)
        'shipmentItem',      // Shipment line detail
        'paymentItem',       // DRP payment line detail
        'grHistory',         // Invoice GR history line detail
        'transfer',          // Invoice payment transfer detail
        'vendorBankAccount', // Vendor bank account detail
        'changeRequest',     // Import supplier contact history detail
        'vendor',            // Import/Local supplier detail & scorecard routes
        'legalDocument',     // Import supplier legal document review route
    ];

    /**
     * Route names whose {id} parameter should NOT be decoded (plain-integer models).
     * These use Attachment, Period, Notification, or Announcement — no HasHashids.
     */
    protected const PLAIN_ROUTE_PREFIXES = [
        'notifications.',
        'admin.announcements.',
        'supplier.announcements.',
        'local-supplier.information.',
        'admin.exchange-rates.',
        'purchasing.periods.',
        'purchasing.po-documents.',
    ];

    /** Routes with an intentional raw integer parameter. */
    protected const PLAIN_ROUTE_NAMES = [
    ];

    public function handle(Request $request, Closure $next)
    {
        if ($route = $request->route()) {
            $routeName = $route->getName() ?? '';

            if (in_array($routeName, self::PLAIN_ROUTE_NAMES, true)) {
                return $next($request);
            }

            // Skip decoding entirely for routes that use plain-integer models
            foreach (self::PLAIN_ROUTE_PREFIXES as $prefix) {
                if (str_starts_with($routeName, $prefix)) {
                    return $next($request);
                }
            }

            $parameters = $route->parameters();
            $canonical = $route->originalParameters();
            $needsRedirect = false;

            foreach ($parameters as $key => $value) {
                // Implicit models can have keys outside the scalar allow-list (e.g. attachment).
                if ($value instanceof Model && in_array(HasHashids::class, class_uses_recursive($value), true)) {
                    $canonical[$key] = $value->getRouteKey();
                    $needsRedirect = $needsRedirect || $canonical[$key] !== $route->originalParameter($key);

                    continue;
                }

                // Only decode parameters for known hashed models
                if (! in_array($key, self::HASHED_PARAM_KEYS, true)) {
                    continue;
                }

                // Implicit bindings are already model objects when this middleware runs.
                if (! is_string($value)) {
                    continue;
                }

                $id = HashidCodec::decode($value);
                abort_if($id === null, 404);

                $canonical[$key] = HashidCodec::encode($id);
                $needsRedirect = $needsRedirect || $canonical[$key] !== $value;
                $route->setParameter($key, $id);
            }

            if ($needsRedirect && in_array($request->method(), ['GET', 'HEAD'], true)) {
                $path = PortalPath::httpPath(URL::toRoute($route, $canonical, false), $request);
                $query = $request->server->get('QUERY_STRING', '');

                return new RedirectResponse($path.($query !== '' ? '?'.$query : ''), 301);
            }
        }

        return $next($request);
    }
}

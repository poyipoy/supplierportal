<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalInvoice;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\BusinessCalendar;
use App\Support\NotificationCategory;
use App\Support\NotificationDomain;

/** Tells suppliers that the office is closed on a day they scheduled a document delivery. */
class DeliveryClosureNotifier
{
    public function __construct(
        private readonly BusinessCalendar $calendar,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * One notice per supplier and date: the event key repeats, so a second call sends nothing.
     * The returned counts cover every invoice scheduled on the date, notified before or not.
     *
     * @param  string  $date  Y-m-d
     * @return array{invoices: int, suppliers: int}
     */
    public function notify(string $date, ?int $supplierId = null): array
    {
        $holiday = $this->calendar->closureName($date);
        if ($holiday === null) {
            return ['invoices' => 0, 'suppliers' => 0];
        }

        $counts = LocalInvoice::query()
            ->where('status', LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT)
            ->where('scheduled_physical_delivery_date', $date)
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) AS invoices')
            ->pluck('invoices', 'supplier_id');

        if ($counts->isNotEmpty()) {
            $next = $this->calendar->nextDeliveryDate($date);

            foreach (User::query()->whereKey($counts->keys())->get() as $supplier) {
                $this->notifications->send(
                    $supplier,
                    'local_invoice.delivery_date_closed',
                    "local_invoice.delivery_date_closed:{$supplier->id}:{$date}",
                    'notifications.invoice.events.delivery_date_closed.title',
                    'notifications.invoice.events.delivery_date_closed.'.($next ? 'message' : 'message_no_next'),
                    route('local-supplier.invoices.index', absolute: false),
                    'receipt',
                    ['category' => NotificationCategory::INVOICE, 'domain' => NotificationDomain::LOCAL],
                    ['holiday' => $holiday, 'count' => (int) $counts[$supplier->id]],
                    array_filter([
                        'closed_date' => '@date:'.$date,
                        'next_date' => $next ? '@date:'.$next->toDateString() : null,
                    ]),
                );
            }
        }

        return ['invoices' => (int) $counts->sum(), 'suppliers' => $counts->count()];
    }
}

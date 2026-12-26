<?php

namespace App\Console\Commands;

use App\Models\LocalInvoice;
use App\Services\LocalInvoice\DeliveryClosureNotifier;
use App\Services\LocalInvoice\InvoiceNotificationService;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use Illuminate\Console\Command;

class SendLocalInvoiceDeliveryReminders extends Command
{
    protected $signature = 'local-invoices:send-delivery-reminders';

    protected $description = 'Send physical document delivery reminders to suppliers for upcoming Wednesday schedules';

    public function handle(
        InvoiceNotificationService $notificationService,
        DeliveryClosureNotifier $closureNotifier,
        BusinessCalendar $calendar,
    ): int {
        // Find invoices waiting for physical documents with delivery date scheduled within next 3 days
        $targetDateStart = BusinessTime::today();
        $targetDateEnd = $targetDateStart->addDays(3);

        $invoices = LocalInvoice::where('status', LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT)
            ->whereNotNull('scheduled_physical_delivery_date')
            ->whereBetween('scheduled_physical_delivery_date', [$targetDateStart->toDateString(), $targetDateEnd->toDateString()])
            ->where(function ($query) {
                $query->whereNull('delivery_reminder_sent_at')
                    ->orWhereColumn('delivery_reminder_sent_at', '<', 'rescheduled_at');
            })
            ->get();

        $this->info("Found {$invoices->count()} invoices with upcoming physical delivery schedules.");

        foreach ($invoices as $invoice) {
            // Never remind a supplier to deliver on a day the office is closed.
            $closed = config('business_calendar.delivery_enabled')
                && $calendar->closureName($invoice->scheduled_physical_delivery_date) !== null;

            if ($closed) {
                $closureNotifier->notify($invoice->scheduled_physical_delivery_date->toDateString(), $invoice->supplier_id);
            } else {
                $notificationService->sendPhysicalDeliveryReminder($invoice);
            }
            $invoice->update(['delivery_reminder_sent_at' => now()]);
            $this->line('Sent '.($closed ? 'closed date notice' : 'delivery reminder')." for invoice [{$invoice->invoice_number}] to [{$invoice->supplier?->email}].");
        }

        return self::SUCCESS;
    }
}

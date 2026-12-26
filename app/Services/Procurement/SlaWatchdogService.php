<?php

namespace App\Services\Procurement;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Enums\PoAcknowledgementStatus;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\NegotiationThread;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\SlaEscalationLog;
use App\Models\User;
use App\Services\Ga\GaClaimService;
use App\Services\NotificationService;
use App\Support\BusinessCalendar;
use App\Support\BusinessTime;
use App\Support\NotificationCategory;
use App\Support\Procurement\SealedOffers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

class SlaWatchdogService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly BusinessCalendar $calendar,
        private readonly QuotationDeadlineService $deadlines,
    ) {}

    /**
     * Evaluate all enabled SLA monitor rules and dispatch idempotent reminders/escalations.
     *
     * @return array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}
     */
    public function evaluateAll(): array
    {
        if (! (bool) config('sla_monitors.enabled', true)) {
            return [
                'dispatched' => 0,
                'by_rule' => [],
            ];
        }

        $summary = [
            'dispatched' => 0,
            'by_rule' => [
                'import_po_unacknowledged' => ['reminder' => 0, 'escalation' => 0],
                'pr_bidding_stale' => ['reminder' => 0, 'escalation' => 0],
                'pr_quotation_deadline' => ['reminder' => 0, 'escalation' => 0],
                'qc_waiting_inspection' => ['reminder' => 0, 'escalation' => 0],
                'local_invoice_verification_pending' => ['reminder' => 0, 'escalation' => 0],
                'ga_advance_settlement_overdue' => ['reminder' => 0, 'escalation' => 0],
                'negotiation_turn_overdue' => ['reminder' => 0, 'escalation' => 0],
            ],
        ];

        // Nothing is claimed either, so a stage falling due now goes out at the next run in office hours.
        if (config('business_calendar.sla_enabled') && ! $this->calendar->isWithinOfficeHours()) {
            return $summary;
        }

        $this->evaluateImportPoUnacknowledged($summary);
        $this->evaluatePrBiddingStale($summary);
        $this->evaluatePrQuotationDeadline($summary);
        $this->evaluateQcWaitingInspection($summary);
        $this->evaluateLocalInvoiceVerificationPending($summary);
        $this->evaluateGaAdvanceSettlementOverdue($summary);
        $this->evaluateNegotiationTurnOverdue($summary);

        return $summary;
    }

    /**
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluateImportPoUnacknowledged(array &$summary): void
    {
        $ruleKey = 'import_po_unacknowledged';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $reminderCutoff = BusinessTime::toStorage($this->calendar->slaCutoff($now, max(1, (int) ($config['reminder_hours'] ?? 48))));
        $escalationCutoff = $this->calendar->slaCutoff($now, max(1, (int) ($config['escalation_hours'] ?? 96)));

        $pos = PurchaseOrder::query()
            ->with(['supplier', 'creator'])
            ->where('status', 'active')
            ->where('acknowledgement_status', PoAcknowledgementStatus::PENDING->value)
            ->where('created_at', '<=', $reminderCutoff)
            ->get();

        $purchasingRecipients = User::query()
            ->where('role', 'purchasing')
            ->where('is_active', true)
            ->get();

        foreach ($pos as $po) {
            if ($po->supplier && $this->claimEscalationStage($ruleKey, PurchaseOrder::class, (int) $po->id, SlaEscalationLog::STAGE_REMINDER, $po->supplier->id, 'supplier', ['po_number' => $po->po_number])) {
                $this->notifications->send(
                    $po->supplier,
                    'sla.import_po_unacknowledged.reminder',
                    "sla.{$ruleKey}.reminder.{$po->id}",
                    'sla.notifications.import_po_reminder_title',
                    'sla.notifications.import_po_reminder_body',
                    route('supplier.purchase-orders.show', $po, false),
                    'clock',
                    [
                        'po_id' => $po->id,
                        'category' => NotificationCategory::DOCUMENT,
                        'domain' => 'import',
                    ],
                    ['number' => $po->po_number],
                );
                $summary['dispatched']++;
                $summary['by_rule'][$ruleKey]['reminder']++;
            }

            if ($po->created_at !== null && $po->created_at->lte($escalationCutoff)) {
                $recipients = $purchasingRecipients
                    ->when($po->creator instanceof User, fn (Collection $c) => $c->push($po->creator))
                    ->unique('id')
                    ->values();

                if ($recipients->isNotEmpty() && $this->claimEscalationStage($ruleKey, PurchaseOrder::class, (int) $po->id, SlaEscalationLog::STAGE_ESCALATION, $po->created_by, 'purchasing', ['po_number' => $po->po_number])) {
                    $this->notifications->send(
                        $recipients,
                        'sla.import_po_unacknowledged.escalation',
                        "sla.{$ruleKey}.escalation.{$po->id}",
                        'sla.notifications.import_po_escalation_title',
                        'sla.notifications.import_po_escalation_body',
                        route('purchasing.purchase-orders.show', $po, false),
                        'alert-triangle',
                        [
                            'po_id' => $po->id,
                            'category' => NotificationCategory::DOCUMENT,
                            'domain' => 'import',
                        ],
                        [
                            'number' => $po->po_number,
                            'supplier' => $po->supplier?->name ?? '—',
                        ],
                    );
                    $summary['dispatched']++;
                    $summary['by_rule'][$ruleKey]['escalation']++;
                }
            }
        }
    }

    /**
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluatePrBiddingStale(array &$summary): void
    {
        $ruleKey = 'pr_bidding_stale';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $reminderCutoff = BusinessTime::toStorage($this->calendar->slaCutoff($now, max(1, (int) ($config['reminder_hours'] ?? 72))));
        $escalationCutoff = $this->calendar->slaCutoff($now, max(1, (int) ($config['escalation_hours'] ?? 120)));

        $prs = PurchaseRequisition::query()
            ->with(['invitedSuppliers', 'quotations', 'creator'])
            ->where('status', 'bidding')
            // A requisition with a deadline is covered by pr_quotation_deadline.
            ->whereNull('quotation_deadline_at')
            ->where('created_at', '<=', $reminderCutoff)
            ->get();

        $purchasingRecipients = User::query()
            ->where('role', 'purchasing')
            ->where('is_active', true)
            ->get();

        foreach ($prs as $pr) {
            $respondedSupplierIds = $pr->quotations
                ->whereIn('status', ['submitted', 'accepted', 'rejected', 'all_unavailable'])
                ->pluck('supplier_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $pendingSuppliers = $pr->invitedSuppliers
                ->filter(fn (User $s) => ! in_array((int) $s->id, $respondedSupplierIds, true));

            if ($pendingSuppliers->isNotEmpty() && $this->claimEscalationStage($ruleKey, PurchaseRequisition::class, (int) $pr->id, SlaEscalationLog::STAGE_REMINDER, null, 'supplier', ['pr_number' => $pr->pr_number])) {
                $this->notifications->send(
                    $pendingSuppliers,
                    'sla.pr_bidding_stale.reminder',
                    "sla.{$ruleKey}.reminder.{$pr->id}",
                    'sla.notifications.pr_bidding_reminder_title',
                    'sla.notifications.pr_bidding_reminder_body',
                    route('supplier.quotations.create', ['pr_id' => $pr->hashid], false),
                    'clock',
                    [
                        'pr_id' => $pr->id,
                        'category' => NotificationCategory::QUOTATION,
                        'domain' => 'import',
                    ],
                    ['number' => $pr->pr_number],
                );
                $summary['dispatched']++;
                $summary['by_rule'][$ruleKey]['reminder']++;
            }

            if ($pr->created_at !== null && $pr->created_at->lte($escalationCutoff)) {
                $recipients = $purchasingRecipients
                    ->when($pr->creator instanceof User, fn (Collection $c) => $c->push($pr->creator))
                    ->unique('id')
                    ->values();

                if ($recipients->isNotEmpty() && $this->claimEscalationStage($ruleKey, PurchaseRequisition::class, (int) $pr->id, SlaEscalationLog::STAGE_ESCALATION, $pr->created_by, 'purchasing', ['pr_number' => $pr->pr_number])) {
                    $this->notifications->send(
                        $recipients,
                        'sla.pr_bidding_stale.escalation',
                        "sla.{$ruleKey}.escalation.{$pr->id}",
                        'sla.notifications.pr_bidding_escalation_title',
                        'sla.notifications.pr_bidding_escalation_body',
                        route('purchasing.requisitions.show', $pr, false),
                        'alert-triangle',
                        [
                            'pr_id' => $pr->id,
                            'category' => NotificationCategory::QUOTATION,
                            'domain' => 'import',
                        ],
                        ['number' => $pr->pr_number],
                    );
                    $summary['dispatched']++;
                    $summary['by_rule'][$ruleKey]['escalation']++;
                }
            }
        }
    }

    /**
     * Before the deadline: a reminder to the suppliers who may quote and have not answered, once per
     * stage (the last one only, when both are already due). After it: one notice to the creator,
     * reported as the escalation. The stage carries the deadline, so a new one starts over.
     *
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluatePrQuotationDeadline(array &$summary): void
    {
        $ruleKey = 'pr_quotation_deadline';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $firstHours = max(1, (int) ($config['reminder_hours'] ?? 48));
        $finalHours = min($firstHours, max(1, (int) ($config['final_reminder_hours'] ?? 24)));

        PurchaseRequisition::query()
            ->with(['quotations', 'creator'])
            ->whereIn('status', QuotationDeadlineService::EXTENDABLE_STATUSES)
            // Leaves room for a stopped scheduler without rereading every old requisition each hour.
            ->where('quotation_deadline_at', '>=', now()->subDays(30))
            ->chunkById(200, function (Collection $prs) use ($ruleKey, $now, $firstHours, $finalHours, &$summary): void {
                foreach ($prs as $pr) {
                    $deadline = $pr->quotation_deadline_at;
                    $suffix = '@'.$deadline->getTimestamp();

                    if ($pr->isQuotationClosed($now)) {
                        $this->notifyDeadlinePassed($ruleKey, $pr, $suffix, $summary);

                        continue;
                    }

                    $hours = match (true) {
                        $this->calendar->slaCutoff($deadline, $finalHours)->lte($now) => $finalHours,
                        $this->calendar->slaCutoff($deadline, $firstHours)->lte($now) => $firstHours,
                        default => null,
                    };
                    if ($hours === null) {
                        continue;
                    }

                    $answered = $pr->quotations->where('status', '!=', Quotation::STATUS_DRAFT)->pluck('supplier_id')->map(fn ($id) => (int) $id)->all();
                    $pending = $this->deadlines->suppliersWhoMayQuote($pr)
                        ->reject(fn (User $supplier) => in_array((int) $supplier->id, $answered, true))
                        ->values();

                    if ($pending->isEmpty() || ! $this->claimEscalationStage($ruleKey, PurchaseRequisition::class, (int) $pr->id, SlaEscalationLog::STAGE_REMINDER.'_'.$hours.$suffix, null, 'supplier', ['pr_number' => $pr->pr_number])) {
                        continue;
                    }

                    $this->notifications->send(
                        $pending,
                        "sla.{$ruleKey}.reminder",
                        "sla.{$ruleKey}.reminder.{$pr->id}.{$hours}{$suffix}",
                        'sla.notifications.pr_deadline_reminder_title',
                        'sla.notifications.pr_deadline_reminder_body',
                        route('supplier.quotations.create', ['pr_id' => $pr->hashid], false),
                        'clock',
                        [
                            'pr_id' => $pr->id,
                            'category' => NotificationCategory::QUOTATION,
                            'domain' => 'import',
                        ],
                        ['number' => $pr->pr_number, 'deadline' => BusinessTime::format($deadline, 'd/m/Y H:i')],
                    );
                    $summary['dispatched']++;
                    $summary['by_rule'][$ruleKey]['reminder']++;
                }
            });
    }

    /**
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function notifyDeadlinePassed(string $ruleKey, PurchaseRequisition $pr, string $suffix, array &$summary): void
    {
        $creator = $pr->creator;
        if (! $creator instanceof User || ! $creator->isAuthenticationEligible()
            || ! $this->claimEscalationStage($ruleKey, PurchaseRequisition::class, (int) $pr->id, SlaEscalationLog::STAGE_ESCALATION.$suffix, (int) $creator->id, $creator->role, ['pr_number' => $pr->pr_number])) {
            return;
        }

        // A count only: offer values stay where they are reviewed. While sealed, "all
        // unavailable" counts too, or the number would tell that a supplier offers nothing.
        $isSealed = $pr->hasSealedOffers();
        $offers = $pr->quotations->whereNotIn('status', $isSealed
            ? [Quotation::STATUS_DRAFT]
            : [Quotation::STATUS_DRAFT, Quotation::STATUS_ALL_UNAVAILABLE])->count();

        $this->notifications->send(
            $creator,
            "sla.{$ruleKey}.closed",
            "sla.{$ruleKey}.closed.{$pr->id}{$suffix}",
            'sla.notifications.pr_deadline_closed_title',
            $isSealed ? 'sla.notifications.pr_deadline_closed_sealed_body' : 'sla.notifications.pr_deadline_closed_body',
            route($creator->role === 'admin' ? 'admin.requisitions.show' : 'purchasing.requisitions.show', $pr, false),
            'clock',
            [
                'pr_id' => $pr->id,
                'category' => NotificationCategory::QUOTATION,
                'domain' => 'import',
            ],
            ['number' => $pr->pr_number, 'count' => $offers],
        );
        $summary['dispatched']++;
        $summary['by_rule'][$ruleKey]['escalation']++;
    }

    /**
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluateQcWaitingInspection(array &$summary): void
    {
        $ruleKey = 'qc_waiting_inspection';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $reminderCutoff = BusinessTime::toStorage($this->calendar->slaCutoff($now, max(1, (int) ($config['reminder_hours'] ?? 48))));
        $escalationCutoff = $this->calendar->slaCutoff($now, max(1, (int) ($config['escalation_hours'] ?? 96)));

        $pos = PurchaseOrder::query()
            ->where('status', 'waiting_qc')
            ->where('updated_at', '<=', $reminderCutoff)
            ->get();

        $qcUsers = User::query()
            ->where('role', 'qc')
            ->where('is_active', true)
            ->get();

        $escalationUsers = User::query()
            ->whereIn('role', ['qc', 'purchasing'])
            ->where('is_active', true)
            ->get();

        foreach ($pos as $po) {
            if ($qcUsers->isNotEmpty() && $this->claimEscalationStage($ruleKey, PurchaseOrder::class, (int) $po->id, SlaEscalationLog::STAGE_REMINDER, null, 'qc', ['po_number' => $po->po_number])) {
                $this->notifications->send(
                    $qcUsers,
                    'sla.qc_waiting_inspection.reminder',
                    "sla.{$ruleKey}.reminder.{$po->id}",
                    'sla.notifications.qc_waiting_reminder_title',
                    'sla.notifications.qc_waiting_reminder_body',
                    route('qc.inspections.create', $po, false),
                    'clock',
                    [
                        'po_id' => $po->id,
                        'category' => NotificationCategory::DOCUMENT,
                        'domain' => 'import',
                    ],
                    ['number' => $po->po_number],
                );
                $summary['dispatched']++;
                $summary['by_rule'][$ruleKey]['reminder']++;
            }

            if ($po->updated_at !== null && $po->updated_at->lte($escalationCutoff)) {
                if ($escalationUsers->isNotEmpty() && $this->claimEscalationStage($ruleKey, PurchaseOrder::class, (int) $po->id, SlaEscalationLog::STAGE_ESCALATION, null, 'purchasing', ['po_number' => $po->po_number])) {
                    $this->notifications->send(
                        $escalationUsers,
                        'sla.qc_waiting_inspection.escalation',
                        "sla.{$ruleKey}.escalation.{$po->id}",
                        'sla.notifications.qc_waiting_escalation_title',
                        'sla.notifications.qc_waiting_escalation_body',
                        route('purchasing.purchase-orders.show', $po, false),
                        'alert-triangle',
                        [
                            'po_id' => $po->id,
                            'category' => NotificationCategory::DOCUMENT,
                            'domain' => 'import',
                        ],
                        ['number' => $po->po_number],
                    );
                    $summary['dispatched']++;
                    $summary['by_rule'][$ruleKey]['escalation']++;
                }
            }
        }
    }

    /**
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluateLocalInvoiceVerificationPending(array &$summary): void
    {
        $ruleKey = 'local_invoice_verification_pending';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $reminderCutoff = BusinessTime::toStorage($this->calendar->slaCutoff($now, max(1, (int) ($config['reminder_hours'] ?? 72))));
        $escalationCutoff = $this->calendar->slaCutoff($now, max(1, (int) ($config['escalation_hours'] ?? 120)));

        $invoices = LocalInvoice::query()
            ->where('status', LocalInvoice::STATUS_UNDER_VERIFICATION)
            ->where(function ($query) use ($reminderCutoff): void {
                $query->where('cashier_received_at', '<=', $reminderCutoff)
                    ->orWhere(function ($q) use ($reminderCutoff): void {
                        $q->whereNull('cashier_received_at')
                            ->where('updated_at', '<=', $reminderCutoff);
                    });
            })
            ->get();

        $financeUsers = User::query()
            ->where('role', 'finance')
            ->where('is_active', true)
            ->get();

        $escalationUsers = User::query()
            ->whereIn('role', ['finance', 'admin'])
            ->where('is_active', true)
            ->get();

        foreach ($invoices as $invoice) {
            if ($financeUsers->isNotEmpty() && $this->claimEscalationStage($ruleKey, LocalInvoice::class, (int) $invoice->id, SlaEscalationLog::STAGE_REMINDER, null, 'finance', ['invoice_number' => $invoice->invoice_number])) {
                $this->notifications->send(
                    $financeUsers,
                    'sla.local_invoice_verification_pending.reminder',
                    "sla.{$ruleKey}.reminder.{$invoice->id}",
                    'sla.notifications.local_invoice_reminder_title',
                    'sla.notifications.local_invoice_reminder_body',
                    route('finance.invoices.show', $invoice, false),
                    'clock',
                    [
                        'local_invoice_id' => $invoice->id,
                        'category' => NotificationCategory::INVOICE,
                        'domain' => 'local',
                    ],
                    ['number' => $invoice->invoice_number],
                );
                $summary['dispatched']++;
                $summary['by_rule'][$ruleKey]['reminder']++;
            }

            $referenceTime = $invoice->cashier_received_at ?? $invoice->updated_at;
            if ($referenceTime !== null && $referenceTime->lte($escalationCutoff)) {
                if ($escalationUsers->isNotEmpty() && $this->claimEscalationStage($ruleKey, LocalInvoice::class, (int) $invoice->id, SlaEscalationLog::STAGE_ESCALATION, null, 'finance', ['invoice_number' => $invoice->invoice_number])) {
                    $this->notifications->send(
                        $escalationUsers,
                        'sla.local_invoice_verification_pending.escalation',
                        "sla.{$ruleKey}.escalation.{$invoice->id}",
                        'sla.notifications.local_invoice_escalation_title',
                        'sla.notifications.local_invoice_escalation_body',
                        route('finance.invoices.show', $invoice, false),
                        'alert-triangle',
                        [
                            'local_invoice_id' => $invoice->id,
                            'category' => NotificationCategory::INVOICE,
                            'domain' => 'local',
                        ],
                        ['number' => $invoice->invoice_number],
                    );
                    $summary['dispatched']++;
                    $summary['by_rule'][$ruleKey]['escalation']++;
                }
            }
        }
    }

    /**
     * One reminder per open Advance Payment past ga_claims.advance_settlement_alert_days, sent to the
     * employee account and the claimant; no escalation (advance monitoring decision M5).
     *
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluateGaAdvanceSettlementOverdue(array &$summary): void
    {
        $ruleKey = 'ga_advance_settlement_overdue';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $advances = GaClaim::query()
            ->whereAdvanceSettlementOverdue()
            ->withDisbursedOn()
            ->with(['employee.user', 'submitter', 'advanceSettlement'])
            ->orderBy('ga_claims.id')
            ->get();

        foreach ($advances as $advance) {
            if (! $this->claimEscalationStage($ruleKey, GaClaim::class, (int) $advance->id, SlaEscalationLog::STAGE_REMINDER, $advance->employee?->user_id, 'employee', ['claim_number' => $advance->claim_number])) {
                continue;
            }
            app(GaClaimService::class)->notifyAdvanceSettlementReminder($advance);
            $summary['dispatched']++;
            $summary['by_rule'][$ruleKey]['reminder']++;
        }
    }

    /**
     * Atomically record an escalation stage in `sla_escalation_logs`.
     * Returns true only when this call newly created the record (idempotent across runs).
     *
     * @param  array<string, mixed>  $metadata
     */
    /**
     * NEG-14: one reminder to the turn holder and one escalation to the buyer
     * owner per turn. The stage carries the turn start, so a new turn starts a
     * new pair, and a rerun of the same turn finds the claimed stage. Finished,
     * expired and locked (PR cancelled, awarded, PO issued) threads are skipped.
     *
     * @param  array{dispatched: int, by_rule: array<string, array{reminder: int, escalation: int}>}  $summary
     */
    private function evaluateNegotiationTurnOverdue(array &$summary): void
    {
        $ruleKey = 'negotiation_turn_overdue';
        $config = config("sla_monitors.rules.{$ruleKey}", []);
        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $now = BusinessTime::now();
        $reminderHours = max(1, (int) ($config['reminder_hours'] ?? 24));
        $escalationHours = max($reminderHours, (int) ($config['escalation_hours'] ?? 48));
        $escalationCutoff = $this->calendar->slaCutoff($now, $escalationHours);

        NegotiationThread::query()
            ->with(['purchaseRequisition', 'quotation', 'supplier', 'conversation.purchasingUser', 'conversation.participants.user'])
            ->whereIn('status', [NegotiationStatus::SUBMITTED->value, NegotiationStatus::COUNTERED->value, NegotiationStatus::PENDING_APPROVAL->value])
            ->where('turn_started_at', '<=', BusinessTime::toStorage($this->calendar->slaCutoff($now, $reminderHours)))
            // Nobody can act on a sealed offer, so no turn is overdue yet.
            ->tap(fn ($query) => SealedOffers::whereUnsealed($query, 'negotiation_threads.pr_id'))
            ->chunkById(200, function (Collection $threads) use ($ruleKey, $now, $escalationCutoff, &$summary): void {
                foreach ($threads as $thread) {
                    if ($thread->effectiveStatus() !== $thread->status || $thread->lockReason() !== null) {
                        continue;
                    }

                    $startedAt = $thread->turn_started_at;
                    $suffix = '@'.$startedAt->getTimestamp();
                    $hours = (int) floor($startedAt->diffInHours($now, true));
                    $owner = $thread->conversation?->purchasingUser;
                    $holders = match ($thread->turn) {
                        NegotiationTurn::SUPPLIER => collect([$thread->supplier]),
                        NegotiationTurn::APPROVER => $thread->conversation?->participants
                            ->filter(fn ($participant) => $participant->user && $participant->user->can('approve', $thread))
                            ->map(fn ($participant) => $participant->user) ?? collect(),
                        default => collect([$owner]),
                    };
                    $holders = $holders->filter(fn ($user) => $user instanceof User && $user->isAuthenticationEligible()
                        && ($user->isPurchasing() || $user->isImportEligible())
                        && ($thread->conversation === null || $thread->conversation->activeParticipant($user) !== null))->unique('id')->values();
                    $pr = $thread->purchaseRequisition;
                    $params = ['pr_number' => $pr?->pr_number ?? '-', 'hours' => $hours];
                    $meta = ['negotiation_thread_id' => $thread->id, 'turn' => $thread->turn->value, 'turn_started_at' => $startedAt->toIso8601String()];
                    $data = ['quotation_id' => $thread->quotation_id, 'pr_id' => $thread->pr_id, 'category' => NotificationCategory::QUOTATION, 'domain' => 'import'];

                    if ($holders->isNotEmpty() && $this->claimEscalationStage($ruleKey, NegotiationThread::class, (int) $thread->id, SlaEscalationLog::STAGE_REMINDER.$suffix, $holders->first()->id, strtolower($thread->turn->value), $meta)) {
                        $this->notifications->send(
                            $holders,
                            'sla.negotiation_turn_overdue.reminder',
                            "sla.{$ruleKey}.reminder.{$thread->id}{$suffix}",
                            'negotiation_flow.sla.reminder_title',
                            'negotiation_flow.sla.reminder_body',
                            $thread->turn === NegotiationTurn::SUPPLIER
                                ? route('supplier.quotations.show', $thread->quotation, false)
                                : route('purchasing.quotations.show', $thread->quotation, false),
                            'clock',
                            $data,
                            $params,
                        );
                        $summary['dispatched']++;
                        $summary['by_rule'][$ruleKey]['reminder']++;
                    }

                    if ($owner instanceof User && $owner->isPurchasing() && $owner->isAuthenticationEligible()
                        && $thread->conversation?->activeParticipant($owner) !== null && $startedAt->lte($escalationCutoff)
                        && $this->claimEscalationStage($ruleKey, NegotiationThread::class, (int) $thread->id, SlaEscalationLog::STAGE_ESCALATION.$suffix, $owner->id, 'purchasing', $meta)) {
                        $this->notifications->send(
                            $owner,
                            'sla.negotiation_turn_overdue.escalation',
                            "sla.{$ruleKey}.escalation.{$thread->id}{$suffix}",
                            'negotiation_flow.sla.escalation_title',
                            'negotiation_flow.sla.escalation_body',
                            route('purchasing.quotations.show', $thread->quotation, false),
                            'alert-triangle',
                            $data,
                            $params,
                            ['turn' => 'negotiation_flow.sla.turn_'.strtolower($thread->turn->value)],
                        );
                        $summary['dispatched']++;
                        $summary['by_rule'][$ruleKey]['escalation']++;
                    }
                }
            });
    }

    private function claimEscalationStage(
        string $ruleKey,
        string $subjectType,
        int $subjectId,
        string $stage,
        ?int $recipientUserId = null,
        ?string $recipientRole = null,
        array $metadata = [],
    ): bool {
        try {
            $log = SlaEscalationLog::query()->firstOrCreate(
                [
                    'rule_key' => $ruleKey,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'stage' => $stage,
                ],
                [
                    'recipient_user_id' => $recipientUserId,
                    'recipient_role' => $recipientRole,
                    'dispatched_at' => BusinessTime::now(),
                    'metadata' => $metadata,
                ],
            );

            return $log->wasRecentlyCreated;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}

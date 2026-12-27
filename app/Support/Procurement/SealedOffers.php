<?php

namespace App\Support\Procurement;

use App\Exceptions\BusinessRuleException;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Procurement\QuotationDeadlineService;
use App\Services\RegionalDisplayFormatter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one SQL reading of "these offers are sealed" (the PHP twin is
 * PurchaseRequisition::hasSealedOffers()). A requisition is sealed from the
 * moment it is chosen until one Purchasing user opens the offers; a passed
 * deadline alone opens nothing. Do not rebuild this condition elsewhere.
 *
 * $prIdColumn is a column name the caller owns, never user input.
 */
final class SealedOffers
{
    /** Keep only rows whose requisition is not sealed. */
    public static function whereUnsealed(Builder|QueryBuilder $query, string $prIdColumn = 'quotations.pr_id'): void
    {
        $query->whereRaw('NOT '.self::sealedSql($prIdColumn));
    }

    /**
     * Keep only rows whose already-joined requisition alias is not sealed.
     * Callers must join `$prAlias` on the quotation's `pr_id` so the predicate
     * evaluates against the exact same requisition row as `whereUnsealed()`.
     */
    public static function whereUnsealedOnJoinedRequisition(
        Builder|QueryBuilder $query,
        string $prAlias = 'purchase_requisitions',
    ): void {
        $query->whereRaw("NOT ({$prAlias}.is_sealed = 1 AND {$prAlias}.offers_opened_at IS NULL)");
    }

    /** SQL that is true when the requisition behind $prIdColumn is sealed. */
    public static function sealedSql(string $prIdColumn = 'quotations.pr_id'): string
    {
        return "EXISTS (SELECT 1 FROM purchase_requisitions AS sealed_pr WHERE sealed_pr.id = {$prIdColumn}"
            .' AND sealed_pr.is_sealed = 1 AND sealed_pr.offers_opened_at IS NULL)';
    }

    /** $expression, or NULL for a sealed row, so sorting and filtering cannot probe a value. */
    public static function maskSql(string $expression, string $prIdColumn = 'quotations.pr_id'): string
    {
        return 'CASE WHEN '.self::sealedSql($prIdColumn)." THEN NULL ELSE {$expression} END";
    }

    /** One sentence for a screen that cannot show the offers yet: why, and what happens next. */
    public static function statusText(PurchaseRequisition $pr): string
    {
        if ($pr->offers_opened_at !== null) {
            return __('purchasing.sealed.opened_by', [
                'name' => User::query()->whereKey($pr->offers_opened_by)->value('name') ?? '-',
                'at' => app(RegionalDisplayFormatter::class)->zonedTimestamp($pr->offers_opened_at),
            ]);
        }
        if (in_array($pr->status, ['draft', 'rejected'], true)) {
            return __('purchasing.sealed.draft_status');
        }
        if (! in_array($pr->status, QuotationDeadlineService::EXTENDABLE_STATUSES, true)) {
            return __('purchasing.sealed.stopped');
        }

        return $pr->isQuotationClosed()
            ? __('purchasing.sealed.ready')
            : __('purchasing.sealed.waiting', ['deadline' => app(RegionalDisplayFormatter::class)->zonedTimestamp($pr->quotation_deadline_at)]);
    }

    /**
     * Guard of every decision on an offer. Call it with the requisition row
     * already locked, so an opening cannot slip between check and write.
     *
     * @throws BusinessRuleException
     */
    public static function assertOpened(PurchaseRequisition $lockedRequisition): void
    {
        if ($lockedRequisition->hasSealedOffers()) {
            throw new BusinessRuleException(__('purchasing.sealed.decision_blocked'));
        }
    }
}

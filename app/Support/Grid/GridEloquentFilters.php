<?php

namespace App\Support\Grid;

use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Support\HashidCodec;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Shared Eloquent filter, sort, and typed-cell helpers for server-side ADASI AG Grid endpoints.
 *
 * All raw SQL expressions use parameterized bindings, explicit ESCAPE '!', and strict
 * MySQL 8.0 / MariaDB 11.4 compatibility.
 */
final class GridEloquentFilters
{
    public static function applyRelatedText(
        Builder $query,
        string $relation,
        string $column,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column): void {
                $rel->whereNotNull($column)->where($column, '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereHas($relation, static function (Builder $rel) use ($column): void {
                $rel->whereNotNull($column)->where($column, '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $query->whereHas($relation, static function (Builder $rel) use ($column, $criterion): void {
                $rel->whereIn($column, $criterion->values);
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }

        if ($op === GridFilterCriterion::OP_NOT_CONTAINS) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column, $val): void {
                GridQueryApplier::applyLike($rel, $column, $val, GridFilterCriterion::OP_CONTAINS);
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($column, $val): void {
                $rel->where($column, '=', $val);
            });

            return;
        }

        $query->whereHas($relation, static function (Builder $rel) use ($column, $op, $val): void {
            if ($op === GridFilterCriterion::OP_EQ) {
                $rel->where($column, '=', $val);

                return;
            }
            if (in_array($op, [GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_STARTS, GridFilterCriterion::OP_ENDS], true)) {
                GridQueryApplier::applyLike($rel, $column, $val, $op);
            }
        });
    }

    /**
     * Match Period QBE filters against both `periods.name` and the displayed `Period::display_label`
     * (annual `YYYY` or monthly `Name (MM/YYYY)`), compatible with MySQL 8.0 and MariaDB 11.4.
     */
    public static function applyPeriodDisplay(
        Builder $query,
        string $relation,
        GridFilterCriterion $criterion,
    ): void {
        $displayExpr = "CASE WHEN periods.month IS NULL THEN CAST(periods.year AS CHAR) ELSE CONCAT(COALESCE(periods.name, ''), ' (', LPAD(periods.month, 2, '0'), '/', periods.year, ')') END";
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereDoesntHave($relation);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereHas($relation);

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($criterion->values), '?'));
            $query->whereHas($relation, static function (Builder $rel) use ($displayExpr, $placeholders, $criterion): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $placeholders, $criterion): void {
                    $sub->whereIn('periods.name', $criterion->values)
                        ->orWhereRaw("({$displayExpr}) IN ({$placeholders})", $criterion->values);
                });
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereHas($relation, static function (Builder $rel) use ($displayExpr, $val): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $val): void {
                    $sub->where('periods.name', '=', $val)
                        ->orWhereRaw("({$displayExpr}) = ?", [$val]);
                });
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereDoesntHave($relation, static function (Builder $rel) use ($displayExpr, $val): void {
                $rel->where(static function (Builder $sub) use ($displayExpr, $val): void {
                    $sub->where('periods.name', '=', $val)
                        ->orWhereRaw("({$displayExpr}) = ?", [$val]);
                });
            });

            return;
        }

        $escaped = GridQueryApplier::escapeLike($val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_NOT_CONTAINS => '%'.$escaped.'%',
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => null,
        };
        if ($pattern === null) {
            return;
        }

        $matcher = static function (Builder $rel) use ($displayExpr, $pattern): void {
            $rel->where(static function (Builder $sub) use ($displayExpr, $pattern): void {
                $sub->whereRaw("periods.name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("({$displayExpr}) LIKE ? ESCAPE '!'", [$pattern]);
            });
        };

        if ($op === GridFilterCriterion::OP_NOT_CONTAINS) {
            $query->whereDoesntHave($relation, $matcher);

            return;
        }

        $query->whereHas($relation, $matcher);
    }

    /**
     * @param  list<mixed>  $bindings
     */
    public static function applySubqueryNumeric(
        Builder $query,
        string $subSql,
        array $bindings,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) IS NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) IS NOT NULL", $bindings);

            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = [];
            foreach ($criterion->values as $raw) {
                $parsed = GridCriterionNormalizer::parseStrictDecimal($raw);
                if ($parsed !== null) {
                    $valid[] = $parsed;
                }
            }
            $valid = array_values(array_unique($valid));
            if ($valid === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($valid), '?'));
            $query->whereRaw("({$subSql}) IN ({$placeholders})", array_merge($bindings, $valid));

            return;
        }

        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
            $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->valTo) : null;
            if ($from === null && $to === null) {
                return;
            }
            $query->where(static function (Builder $sub) use ($subSql, $bindings, $from, $to): void {
                if ($from !== null) {
                    $sub->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$from]));
                }
                if ($to !== null) {
                    $sub->whereRaw("({$subSql}) <= ?", array_merge($bindings, [$to]));
                }
            });

            return;
        }

        $parsed = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDecimal($criterion->val) : null;
        if ($parsed === null) {
            return;
        }

        $sqlOp = match ($op) {
            GridFilterCriterion::OP_EQ => '=',
            GridFilterCriterion::OP_NEQ => '!=',
            GridFilterCriterion::OP_GT => '>',
            GridFilterCriterion::OP_GTE => '>=',
            GridFilterCriterion::OP_LT => '<',
            GridFilterCriterion::OP_LTE => '<=',
            default => null,
        };

        if ($sqlOp !== null) {
            $query->whereRaw("({$subSql}) {$sqlOp} ?", array_merge($bindings, [$parsed]));
        }
    }

    public static function applyPurchaseOrderStatus(Builder $query, GridFilterCriterion $criterion): void
    {
        $allowed = ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'];
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereNull('purchase_orders.status');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereNotNull('purchase_orders.status');

            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, $allowed));
            if ($valid === []) {
                return;
            }
            $includeOverdue = in_array('overdue', $valid, true);
            $plainStatuses = array_values(array_diff($valid, ['overdue']));

            $query->where(static function (Builder $sub) use ($includeOverdue, $plainStatuses): void {
                if ($plainStatuses !== []) {
                    $sub->whereIn('purchase_orders.status', $plainStatuses);
                }
                if ($includeOverdue) {
                    $sub->orWhere(static fn (Builder $ov) => PurchaseOrder::whereOverdue($ov));
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, $allowed, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            if ($val === 'overdue') {
                PurchaseOrder::whereOverdue($query);
            } else {
                $query->where('purchase_orders.status', '=', $val);
            }

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            if ($val === 'overdue') {
                $query->whereNot(static fn (Builder $ov) => PurchaseOrder::whereOverdue($ov));
            } else {
                $query->where('purchase_orders.status', '!=', $val);
            }
        }
    }

    /**
     * Chronological period sort (year, month with annual first in ASC, name) via correlated subqueries.
     */
    public static function applyPeriodOrder(
        Builder $query,
        string $dir,
        string $periodIdColumn = 'purchase_requisitions.period_id',
    ): void {
        if (preg_match('/\A[A-Za-z0-9_]{1,64}\.[A-Za-z0-9_]{1,64}\z/', $periodIdColumn) !== 1) {
            throw new InvalidArgumentException("Invalid period foreign key column [{$periodIdColumn}].");
        }

        $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $query->orderByRaw(
            "(SELECT p.year FROM periods AS p WHERE p.id = {$periodIdColumn} LIMIT 1) {$direction}, "
            ."(SELECT COALESCE(p.month, 0) FROM periods AS p WHERE p.id = {$periodIdColumn} LIMIT 1) {$direction}, "
            ."(SELECT COALESCE(p.name, '') FROM periods AS p WHERE p.id = {$periodIdColumn} LIMIT 1) {$direction}"
        );
    }

    /**
     * Deterministic sort for PO `period_name` across linked quotations -> purchase_requisitions -> periods.
     */
    public static function applyPoPeriodOrder(Builder $query, string $dir): void
    {
        $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $agg = $direction === 'ASC' ? 'MIN' : 'MAX';
        $sub = "SELECT {$agg}(p.year * 100 + COALESCE(p.month, 0)) "
            .'FROM po_quotations AS poq '
            .'INNER JOIN quotations AS q ON q.id = poq.quotation_id AND q.deleted_at IS NULL '
            .'INNER JOIN purchase_requisitions AS pr ON pr.id = q.pr_id AND pr.deleted_at IS NULL '
            .'INNER JOIN periods AS p ON p.id = pr.period_id '
            .'WHERE poq.po_id = purchase_orders.id';

        $query->orderByRaw("(({$sub}) IS NULL) ASC, ({$sub}) {$direction}");
    }

    /**
     * Deterministic sort for PO `pr_reference` across linked quotations -> purchase_requisitions.
     */
    public static function applyPoPrReferenceOrder(Builder $query, string $dir): void
    {
        $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $agg = $direction === 'ASC' ? 'MIN' : 'MAX';
        $sub = "SELECT {$agg}(pr.pr_number) "
            .'FROM po_quotations AS poq '
            .'INNER JOIN quotations AS q ON q.id = poq.quotation_id AND q.deleted_at IS NULL '
            .'INNER JOIN purchase_requisitions AS pr ON pr.id = q.pr_id AND pr.deleted_at IS NULL '
            .'WHERE poq.po_id = purchase_orders.id';

        $query->orderByRaw("(({$sub}) IS NULL) ASC, ({$sub}) {$direction}");
    }

    /**
     * Typed zero-raw-HTML twin of StatusHelper::shipmentMissingDocumentsHtml().
     *
     * @return array<string, mixed>
     */
    public static function shipmentMissingDocumentsCell(Shipment $shipment): array
    {
        $summary = $shipment->missingDocumentsSummary();
        $badges = [];

        if ($summary['is_complete']) {
            $badges[] = [
                'label' => __('shipments.copy.all_documents_complete'),
                'tone' => 'success',
                'icon' => 'circle-check',
            ];
        } else {
            $progressText = __('shipments.copy.documents_progress', [
                'uploaded' => $summary['uploaded_count'],
                'total' => $summary['total_count'],
            ]);
            $missingText = implode(', ', $summary['missing_labels']);
            $badges[] = [
                'label' => $progressText,
                'tone' => 'warning',
                'icon' => 'triangle-alert',
                'tooltip' => $missingText !== '' ? $missingText : null,
            ];
            if ($missingText !== '') {
                $badges[] = [
                    'label' => $missingText,
                    'tone' => 'neutral',
                    'tooltip' => $missingText,
                ];
            }
        }

        if (($summary['revised_count'] ?? 0) > 0) {
            $badges[] = [
                'label' => __('shipments.copy.revised_badge', ['count' => $summary['revised_count']]),
                'tone' => 'info',
                'icon' => 'info',
            ];
        }

        return GridCells::badgeList($badges);
    }

    /**
     * Filter shipments by document completeness (`complete` = all 4 required doc types uploaded/done,
     * `missing` = fewer than 4), matching Shipment::missingDocumentsSummary().
     */
    public static function applyShipmentMissingDocuments(Builder $query, GridFilterCriterion $criterion): void
    {
        $requiredTypes = [
            ShipmentDocument::DOC_TYPE_INVOICE,
            ShipmentDocument::DOC_TYPE_PACKING_LIST,
            ShipmentDocument::DOC_TYPE_BL,
            ShipmentDocument::DOC_TYPE_FORM_E,
        ];
        $doneStatuses = ['received', 'verified', 'issued', 'processing', 'done'];
        $typePlaceholders = implode(', ', array_fill(0, count($requiredTypes), '?'));
        $statusPlaceholders = implode(', ', array_fill(0, count($doneStatuses), '?'));

        $caseSql = 'CASE WHEN (SELECT COUNT(DISTINCT sd.doc_type) FROM shipment_documents AS sd '
            ."WHERE sd.shipment_id = shipments.id AND sd.doc_type IN ({$typePlaceholders}) "
            ."AND (sd.status IN ({$statusPlaceholders}) OR EXISTS ("
            .'SELECT 1 FROM attachments AS att WHERE att.attachable_type = ? AND att.attachable_id = sd.id'
            ."))) >= 4 THEN 'complete' ELSE 'missing' END";

        $bindings = array_merge($requiredTypes, $doneStatuses, [ShipmentDocument::class]);

        self::applySubqueryEnum($query, $caseSql, $criterion, $bindings);
    }

    /**
     * Safely decode a business claim identifier (`CLM-<HASH>` or `<hash>`) into a numeric PK
     * without ever querying a non-existent `claim_number` column or accepting raw integer IDs.
     */
    /**
     * Match virtual `claim_number` (`CLM-<UPPER_HASH>`) values against `material_claims.id`
     * without ever matching raw integer database IDs.
     *
     * Because `MaterialClaim::claim_number` uppercases the case-sensitive Hashid, exact case-sensitive
     * decoding is tried first and then a scoped ID scan checks `'CLM-' . strtoupper(HashidCodec::encode($id))`.
     *
     * @return list<int>
     */
    public static function matchClaimNumberIds(string $input, string $op = GridFilterCriterion::OP_CONTAINS, ?int $supplierId = null): array
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return [];
        }

        $candidate = preg_replace('/^CLM-/i', '', $trimmed) ?? $trimmed;
        if ($candidate === '' || ctype_digit($trimmed) || ctype_digit($candidate)) {
            return [];
        }

        $needle = strtoupper($trimmed);

        // Fast O(1) path for exact canonical Hashid input on `eq`.
        if ($op === GridFilterCriterion::OP_EQ) {
            $decoded = HashidCodec::decode($candidate);
            if ($decoded !== null) {
                $exists = MaterialClaim::query()
                    ->when($supplierId !== null, static fn (Builder $q) => $q->where('supplier_id', $supplierId))
                    ->whereKey($decoded)
                    ->exists();

                return $exists ? [$decoded] : [];
            }
        }

        $matched = [];
        MaterialClaim::query()
            ->when($supplierId !== null, static fn (Builder $q) => $q->where('supplier_id', $supplierId))
            ->select('id')
            ->orderBy('id')
            ->chunkById(1000, static function ($rows) use (&$matched, $needle, $op): void {
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $claimNumber = 'CLM-'.strtoupper(HashidCodec::encode($id));
                    $isMatch = match ($op) {
                        GridFilterCriterion::OP_EQ, GridFilterCriterion::OP_NEQ => $claimNumber === $needle || substr($claimNumber, 4) === $needle,
                        GridFilterCriterion::OP_STARTS => str_starts_with($claimNumber, $needle) || str_starts_with(substr($claimNumber, 4), $needle),
                        GridFilterCriterion::OP_ENDS => str_ends_with($claimNumber, $needle),
                        default => str_contains($claimNumber, $needle),
                    };
                    if ($isMatch) {
                        $matched[] = $id;
                    }
                }
            });

        return $matched;
    }

    /**
     * Apply a safe global-search clause against virtual `claim_number` (`material_claims.id`).
     */
    public static function applyClaimNumberSearch(Builder $query, string $term, ?int $supplierId = null): void
    {
        $ids = self::matchClaimNumberIds($term, GridFilterCriterion::OP_CONTAINS, $supplierId);
        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('material_claims.id', $ids);
    }

    /**
     * Apply a safe QBE criterion against the virtual `claim_number` column (`material_claims.id`).
     */
    public static function applyClaimNumberFilter(Builder $query, GridFilterCriterion $criterion, ?int $supplierId = null): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $ids = [];
            foreach ($criterion->values as $val) {
                foreach (self::matchClaimNumberIds($val, GridFilterCriterion::OP_EQ, $supplierId) as $id) {
                    $ids[$id] = $id;
                }
            }
            if ($ids === []) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->whereIn('material_claims.id', array_values($ids));

            return;
        }

        $val = $criterion->val;
        if ($val === null || trim($val) === '') {
            return;
        }

        $matchOp = $op === GridFilterCriterion::OP_NOT_CONTAINS ? GridFilterCriterion::OP_CONTAINS : $op;
        $ids = self::matchClaimNumberIds($val, $matchOp, $supplierId);

        if ($op === GridFilterCriterion::OP_NEQ || $op === GridFilterCriterion::OP_NOT_CONTAINS) {
            if ($ids !== []) {
                $query->whereNotIn('material_claims.id', $ids);
            }

            return;
        }

        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('material_claims.id', $ids);
    }

    /**
     * Apply a parameterized QBE text filter against a safe SQL expression or correlated subquery.
     * Always uses explicit ESCAPE '!' for MySQL 8.0 / MariaDB 11.4 compatibility.
     *
     * @param  list<mixed>  $bindings
     */
    public static function applySubqueryText(
        Builder $query,
        string $subSql,
        GridFilterCriterion $criterion,
        array $bindings = [],
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("COALESCE(({$subSql}), '') = ''", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("COALESCE(({$subSql}), '') != ''", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($criterion->values), '?'));
            $query->whereRaw("({$subSql}) IN ({$placeholders})", array_merge($bindings, $criterion->values));

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }
        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereRaw("({$subSql}) = ?", array_merge($bindings, [$val]));

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereRaw("({$subSql}) != ?", array_merge($bindings, [$val]));

            return;
        }

        $escaped = GridQueryApplier::escapeLike((string) $val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => '%'.$escaped.'%',
        };
        $operator = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$subSql}) {$operator} ? ESCAPE '!'", array_merge($bindings, [$pattern]));
    }

    /**
     * Apply a parameterized QBE enum filter against a safe SQL expression or correlated subquery.
     *
     * @param  list<mixed>  $bindings
     */
    public static function applySubqueryEnum(
        Builder $query,
        string $subSql,
        GridFilterCriterion $criterion,
        array $bindings = [],
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) IS NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) IS NOT NULL", $bindings);

            return;
        }

        $values = $op === GridFilterCriterion::OP_IN
            ? $criterion->values
            : ($criterion->val !== null ? [$criterion->val] : []);
        if ($values === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $sqlOp = $op === GridFilterCriterion::OP_NEQ ? 'NOT IN' : 'IN';
        $query->whereRaw("({$subSql}) {$sqlOp} ({$placeholders})", array_merge($bindings, $values));
    }

    /**
     * Apply a parameterized calendar-date QBE filter against a derived Y-m-d SQL expression.
     *
     * @param  list<mixed>  $bindings
     */
    public static function applySubqueryDate(
        Builder $query,
        string $subSql,
        array $bindings,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) IS NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) IS NOT NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDate($criterion->val) : null;
            $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseStrictDate($criterion->valTo) : null;
            if ($from === null && $to === null) {
                return;
            }
            $query->where(static function (Builder $sub) use ($subSql, $bindings, $from, $to): void {
                if ($from !== null) {
                    $sub->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$from]));
                }
                if ($to !== null) {
                    $sub->whereRaw("({$subSql}) <= ?", array_merge($bindings, [$to]));
                }
            });

            return;
        }

        $date = $criterion->val !== null ? GridCriterionNormalizer::parseStrictDate($criterion->val) : null;
        if ($date === null) {
            return;
        }

        $sqlOp = match ($op) {
            GridFilterCriterion::OP_EQ => '=',
            GridFilterCriterion::OP_NEQ => '!=',
            GridFilterCriterion::OP_GT => '>',
            GridFilterCriterion::OP_GTE => '>=',
            GridFilterCriterion::OP_LT => '<',
            GridFilterCriterion::OP_LTE => '<=',
            default => null,
        };
        if ($sqlOp !== null) {
            $query->whereRaw("({$subSql}) {$sqlOp} ?", array_merge($bindings, [$date]));
        }
    }

    /**
     * Apply a BusinessTime-aligned UTC timestamp QBE filter against a derived SQL datetime expression.
     *
     * @param  list<mixed>  $bindings
     */
    public static function applySubqueryDateTime(
        Builder $query,
        string $subSql,
        array $bindings,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) IS NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) IS NOT NULL", $bindings);

            return;
        }
        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $from = $criterion->val !== null ? GridCriterionNormalizer::parseDateTimeInput($criterion->val) : null;
            $to = $criterion->valTo !== null ? GridCriterionNormalizer::parseDateTimeInput($criterion->valTo) : null;
            if ($from === null && $to === null) {
                return;
            }
            $query->where(static function (Builder $sub) use ($subSql, $bindings, $from, $to): void {
                if ($from !== null) {
                    $sub->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$from['start_utc']]));
                }
                if ($to !== null) {
                    if ($to['is_day']) {
                        $sub->whereRaw("({$subSql}) < ?", array_merge($bindings, [$to['next_start_utc']]));
                    } else {
                        $sub->whereRaw("({$subSql}) <= ?", array_merge($bindings, [$to['start_utc']]));
                    }
                }
            });

            return;
        }

        if ($criterion->val === null) {
            return;
        }
        $parsed = GridCriterionNormalizer::parseDateTimeInput($criterion->val);
        if ($parsed === null) {
            return;
        }

        if ($parsed['is_day']) {
            $startUtc = $parsed['start_utc'];
            $nextStartUtc = $parsed['next_start_utc'];

            match ($op) {
                GridFilterCriterion::OP_EQ => $query->where(static function (Builder $group) use ($subSql, $bindings, $startUtc, $nextStartUtc): void {
                    $group->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$startUtc]))
                        ->whereRaw("({$subSql}) < ?", array_merge($bindings, [$nextStartUtc]));
                }),
                GridFilterCriterion::OP_NEQ => $query->where(static function (Builder $group) use ($subSql, $bindings, $startUtc, $nextStartUtc): void {
                    $group->whereRaw("({$subSql}) < ?", array_merge($bindings, [$startUtc]))
                        ->orWhereRaw("({$subSql}) >= ?", array_merge($bindings, [$nextStartUtc]));
                }),
                GridFilterCriterion::OP_GT => $query->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$nextStartUtc])),
                GridFilterCriterion::OP_GTE => $query->whereRaw("({$subSql}) >= ?", array_merge($bindings, [$startUtc])),
                GridFilterCriterion::OP_LT => $query->whereRaw("({$subSql}) < ?", array_merge($bindings, [$startUtc])),
                GridFilterCriterion::OP_LTE => $query->whereRaw("({$subSql}) < ?", array_merge($bindings, [$nextStartUtc])),
                default => null,
            };

            return;
        }

        $instantUtc = $parsed['start_utc'];
        $sqlOp = match ($op) {
            GridFilterCriterion::OP_EQ => '=',
            GridFilterCriterion::OP_NEQ => '!=',
            GridFilterCriterion::OP_GT => '>',
            GridFilterCriterion::OP_GTE => '>=',
            GridFilterCriterion::OP_LT => '<',
            GridFilterCriterion::OP_LTE => '<=',
            default => null,
        };
        if ($sqlOp !== null) {
            $query->whereRaw("({$subSql}) {$sqlOp} ?", array_merge($bindings, [$instantUtc]));
        }
    }
}

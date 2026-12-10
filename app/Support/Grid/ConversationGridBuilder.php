<?php

namespace App\Support\Grid;

use App\Models\Conversation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\ConversationPresenter;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Shared Tier 1 AG Grid query, column definition, and row-mapping builder for
 * Purchasing and Supplier negotiation conversation inboxes.
 */
final class ConversationGridBuilder
{
    public const ALLOWED_STATUSES = [
        Conversation::STATUS_OPEN,
        Conversation::STATUS_WAITING_SUPPLIER,
        Conversation::STATUS_WAITING_PURCHASING,
        Conversation::STATUS_RESOLVED,
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function columns(bool $isSupplier): array
    {
        $partnerField = $isSupplier ? 'purchasing_officer' : 'supplier_name';
        $partnerHeader = $isSupplier
            ? __('supplier.copy.purchasing_officer')
            : __('purchasing.copy.supplier');

        $statusOptions = $isSupplier
            ? [
                ['value' => Conversation::STATUS_OPEN, 'label' => __('purchasing.copy.active')],
                ['value' => Conversation::STATUS_WAITING_SUPPLIER, 'label' => __('purchasing.copy.needs_reply')],
                ['value' => Conversation::STATUS_WAITING_PURCHASING, 'label' => __('purchasing.copy.waiting_for_purchasing')],
                ['value' => Conversation::STATUS_RESOLVED, 'label' => __('purchasing.copy.completed')],
            ]
            : [
                ['value' => Conversation::STATUS_OPEN, 'label' => __('purchasing.copy.active')],
                ['value' => Conversation::STATUS_WAITING_PURCHASING, 'label' => __('purchasing.copy.needs_reply')],
                ['value' => Conversation::STATUS_WAITING_SUPPLIER, 'label' => __('purchasing.copy.waiting_for_supplier')],
                ['value' => Conversation::STATUS_RESOLVED, 'label' => __('purchasing.copy.completed')],
            ];

        return [
            [
                'field' => 'document_context',
                'headerName' => $isSupplier ? __('supplier.copy.document_reference') : __('purchasing.copy.document_context'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 220,
                'minWidth' => 170,
            ],
            [
                'field' => $partnerField,
                'headerName' => $partnerHeader,
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 200,
                'minWidth' => 150,
            ],
            [
                'field' => 'latest_message',
                'headerName' => $isSupplier ? __('supplier.copy.latest_message') : __('purchasing.copy.latest_message'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1.5,
                'minWidth' => 210,
            ],
            [
                'field' => 'unread_count',
                'headerName' => __('table.conversations.unread'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 130,
                'minWidth' => 104,
            ],
            [
                'field' => 'last_activity',
                'headerName' => $isSupplier ? __('supplier.copy.last_active') : __('purchasing.copy.last_activity'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 150,
            ],
            [
                'field' => 'status',
                'headerName' => $isSupplier ? __('supplier.copy.status_sla') : __('purchasing.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'width' => 210,
                'minWidth' => 165,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 140,
                'minWidth' => 116,
            ],
        ];
    }

    public static function response(
        Request $request,
        User $actor,
        bool $isSupplier,
        RegionalDisplayFormatter $regionalFormatter,
    ): GridResponse {
        $userId = (int) $actor->getKey();
        $ownerColumn = $isSupplier ? 'conversations.supplier_user_id' : 'conversations.purchasing_user_id';
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = Conversation::query()
            ->where($ownerColumn, $userId)
            ->with($isSupplier
                ? ['conversable', 'purchasingUser:id,name', 'latestMessage.sender:id,name']
                : ['conversable', 'supplierUser.supplier:id,user_id,company_name', 'latestMessage.sender:id,name']
            )
            ->withMax('messages', 'created_at')
            ->withCount([
                'messages as unread_messages_count' => static function (Builder $q) use ($userId): void {
                    $q->where('sender_id', '!=', $userId)->whereNull('read_at');
                },
            ]);

        $lastActivitySql = self::lastActivitySql();

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: self::columnMap($userId, $isSupplier),
            defaultOrder: static function (Builder $q) use ($lastActivitySql): void {
                $q->orderByRaw("({$lastActivitySql}) DESC");
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('conversations.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: static function (Conversation $conv) use ($request, $actor, $userId, $isSupplier, $regionalFormatter): array {
                $sla = ConversationPresenter::slaMeta($conv, $actor);
                $statusTone = self::toneFromLegacyBadge($conv->statusBadgeClassFor($actor));
                $slaTone = self::toneFromLegacyBadge((string) ($sla['class'] ?? ''));

                $isPr = $conv->conversable_type === PurchaseRequisition::class;
                $chatUrl = $isSupplier
                    ? PortalPath::routePath('supplier.conversations.show', $conv, $request)
                    : PortalPath::routePath('purchasing.conversations.show', $conv, $request);

                $unreadCount = (int) ($conv->unread_messages_count ?? 0);
                $latest = $conv->latestMessage;
                $lastActivityAt = $latest?->created_at
                    ?? ($conv->messages_max_created_at ? Carbon::parse((string) $conv->messages_max_created_at) : null)
                    ?? $conv->updated_at
                    ?? $conv->created_at;

                $statusLabel = $conv->statusLabelFor($actor);
                $slaBadges = [];
                if (isset($sla['label']) && (string) $sla['label'] !== '' && (string) $sla['label'] !== $statusLabel) {
                    $slaBadges[] = ['label' => (string) $sla['label'], 'tone' => $slaTone];
                }

                $partnerKey = $isSupplier ? 'purchasing_officer' : 'supplier_name';
                $partnerValue = $isSupplier
                    ? ($conv->purchasingUser?->name ?? '—')
                    : ($conv->supplierUser?->supplier?->company_name ?? $conv->supplierUser?->name ?? '—');

                $emptyMessageCopy = $isSupplier
                    ? __('supplier.copy.no_messages_sent_yet')
                    : __('purchasing.copy.no_messages_yet');

                $openLabel = $isSupplier
                    ? __('supplier.audit_ui.open_chat')
                    : __('purchasing.audit_ui.open_chat');

                return GridResponse::row(
                    id: $conv->getRouteKey(),
                    cells: [
                        'document_context' => GridCells::link(
                            raw: $conv->context_label,
                            href: $chatUrl,
                            formatted: $conv->context_label,
                            badges: [['label' => $isPr ? 'PR' : 'PO', 'tone' => $isPr ? 'info' : 'success']],
                        ),
                        $partnerKey => GridCells::text($partnerValue, $partnerValue),
                        'latest_message' => GridCells::text(
                            raw: $latest?->body,
                            formatted: $latest ? Str::limit((string) $latest->body, 70) : $emptyMessageCopy,
                            tooltip: $latest?->body,
                            subtitle: $latest && (int) $latest->sender_id === $userId ? __('purchasing.copy.your_reply') : null,
                        ),
                        'unread_count' => GridCells::number(
                            raw: $unreadCount,
                            formatted: $unreadCount > 0
                                ? __('table.conversations.unread_count', ['count' => $unreadCount])
                                : __('table.conversations.all_read'),
                            maxDecimals: 0,
                        ),
                        'last_activity' => GridCells::datetime(
                            raw: $lastActivityAt,
                            formatted: $lastActivityAt ? $regionalFormatter->timestamp($lastActivityAt, 'datetime') : '—',
                            subtitle: $lastActivityAt ? $lastActivityAt->copy()->locale(app()->getLocale())->diffForHumans() : null,
                        ),
                        'status' => GridCells::status(
                            raw: (string) ($conv->status ?? Conversation::STATUS_OPEN),
                            label: $statusLabel,
                            tone: $statusTone,
                            tooltip: isset($sla['description']) ? (string) $sla['description'] : null,
                            badges: $slaBadges,
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: $openLabel,
                            url: $chatUrl,
                            primary: true,
                            tone: $unreadCount > 0 ? 'primary' : 'default',
                            icon: $isSupplier ? 'message-square' : 'message-square-text',
                        ),
                    ],
                    mmtRef: $conv->context_label,
                );
            },
        );
    }

    private static function columnMap(int $userId, bool $isSupplier): GridColumnMap
    {
        $docSql = self::documentContextSql();
        $docBindings = [PurchaseRequisition::class, PurchaseOrder::class];
        $unreadSql = self::unreadCountSql();
        $lastActivitySql = self::lastActivitySql();
        $latestMessageSql = self::latestMessageSql();

        $partnerColumn = $isSupplier
            ? GridColumn::text(
                key: 'purchasing_officer',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchasingUser', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'purchasingUser', 'users.name', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(SELECT COALESCE(u.name, '') FROM users AS u WHERE u.id = conversations.purchasing_user_id LIMIT 1) {$direction}");
                },
            )
            : GridColumn::text(
                key: 'supplier_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $subSql = self::supplierNameSql();
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        $subSql,
                        new GridFilterCriterion('supplier_name', GridFilterCriterion::OP_CONTAINS, $term),
                    );
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText($q, self::supplierNameSql(), $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $subSql = self::supplierNameSql();
                    $q->orderByRaw("({$subSql}) {$direction}");
                },
            );

        return GridColumnMap::make([
            GridColumn::text(
                key: 'document_context',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term) use ($docSql, $docBindings): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        $docSql,
                        new GridFilterCriterion('document_context', GridFilterCriterion::OP_CONTAINS, $term),
                        $docBindings,
                    );
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($docSql, $docBindings): void {
                    GridEloquentFilters::applySubqueryText($q, $docSql, $criterion, $docBindings);
                },
                sortUsing: static function (Builder $q, string $dir) use ($docSql, $docBindings): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$docSql}) {$direction}", $docBindings);
                },
            ),
            $partnerColumn,
            GridColumn::text(
                key: 'latest_message',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term) use ($latestMessageSql): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        $latestMessageSql,
                        new GridFilterCriterion('latest_message', GridFilterCriterion::OP_CONTAINS, $term),
                    );
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($latestMessageSql): void {
                    GridEloquentFilters::applySubqueryText($q, $latestMessageSql, $criterion);
                },
            ),
            GridColumn::number(
                key: 'unread_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($unreadSql, $userId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$unreadSql}) {$direction}", [$userId]);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($unreadSql, $userId): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $unreadSql, [$userId], $criterion);
                },
            ),
            GridColumn::datetime(
                key: 'last_activity',
                dbColumn: null,
                filterable: true,
                sortable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($lastActivitySql): void {
                    GridEloquentFilters::applySubqueryDateTime($q, $lastActivitySql, [], $criterion);
                },
                sortUsing: static function (Builder $q, string $dir) use ($lastActivitySql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$lastActivitySql}) {$direction}");
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'conversations.status',
                allowedValues: self::ALLOWED_STATUSES,
                searchable: false,
                filterable: true,
                sortable: true,
            ),
        ]);
    }

    private static function documentContextSql(): string
    {
        return "CASE WHEN conversations.conversable_type = ? THEN CONCAT('PR: ', COALESCE((SELECT pr.pr_number FROM purchase_requisitions AS pr WHERE pr.id = conversations.conversable_id LIMIT 1), '')) WHEN conversations.conversable_type = ? THEN CONCAT('PO: ', COALESCE((SELECT po.po_number FROM purchase_orders AS po WHERE po.id = conversations.conversable_id LIMIT 1), '')) ELSE '' END";
    }

    private static function supplierNameSql(): string
    {
        return "COALESCE((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = conversations.supplier_user_id LIMIT 1), (SELECT u.name FROM users AS u WHERE u.id = conversations.supplier_user_id LIMIT 1), '')";
    }

    private static function latestMessageSql(): string
    {
        return 'SELECT m.body FROM messages AS m WHERE m.conversation_id = conversations.id ORDER BY m.id DESC LIMIT 1';
    }

    private static function unreadCountSql(): string
    {
        return 'SELECT COUNT(*) FROM messages AS m_unread WHERE m_unread.conversation_id = conversations.id AND m_unread.sender_id != ? AND m_unread.read_at IS NULL';
    }

    private static function lastActivitySql(): string
    {
        return 'COALESCE((SELECT MAX(m_last.created_at) FROM messages AS m_last WHERE m_last.conversation_id = conversations.id), conversations.updated_at, conversations.created_at)';
    }

    private static function toneFromLegacyBadge(string $badgeClass): string
    {
        if (str_contains($badgeClass, 'success')) {
            return 'success';
        }
        if (str_contains($badgeClass, 'warning')) {
            return 'warning';
        }
        if (str_contains($badgeClass, 'danger')) {
            return 'error';
        }
        if (str_contains($badgeClass, 'primary')) {
            return 'info';
        }

        return 'neutral';
    }
}

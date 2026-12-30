@extends('layouts.app')

@php
    use App\Enums\NegotiationStatus;
    use App\Models\User;
    use App\Support\BusinessTime;
    use App\Support\Negotiation\NegotiationFeatures;
    use App\Support\StatusHelper;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Route;

    $viewer = $viewer ?? auth()->user();
    $regionalFormatter ??= app(\App\Services\RegionalDisplayFormatter::class);
    $isSupplierSide = $viewer?->isSupplier() ?? false;
    $isBuyerSide = ! $isSupplierSide;

    $thread = $negotiationThread ?? null;
    $state = $negotiationState ?? null;
    $hasNegotiationThread = $thread !== null || is_array($state);
    $isPurchaseOrder = ($conversation->conversable_type ?? null) === \App\Models\PurchaseOrder::class
        || (($chatContext['type'] ?? null) === 'PO');
    $showComparison = $hasNegotiationThread && ! $isPurchaseOrder;

    $statusRaw = is_array($state) ? ($state['status'] ?? null) : ($thread?->effectiveStatus()->value ?? null);
    $statusEnum = is_string($statusRaw) ? NegotiationStatus::tryFrom($statusRaw) : null;
    $statusLabel = $statusRaw !== null
        ? ($isSupplierSide && $statusEnum === NegotiationStatus::PENDING_APPROVAL
            ? __('negotiation.buyer_reviewing')
            : StatusHelper::negotiationLabel($statusRaw))
        : $conversation->statusLabelFor($viewer);
    $statusTone = $statusEnum !== null ? StatusHelper::negotiationTone($statusEnum) : 'info';

    $turnRaw = is_array($state) ? ($state['turn'] ?? null) : ($statusEnum?->turn($thread?->turn)->value ?? null);
    $turnLabel = match (true) {
        $isSupplierSide && $turnRaw === 'APPROVER' => __('negotiation_workspace.turns.buyer_reviewing'),
        is_string($turnRaw) => __('negotiation_workspace.turns.'.$turnRaw),
        default => $conversation->statusLabelFor($viewer),
    };

    $offerVersion = is_array($state) ? ($state['offer_version'] ?? null) : ($thread?->current_offer_version ?? null);
    $agreedOfferVersion = is_array($state) ? ($state['agreed_offer_version'] ?? null) : ($thread?->agreed_offer_version ?? null);
    $lockReason = is_array($state) ? ($state['lock_reason'] ?? null) : ($thread?->lockReason() ?? null);
    $isConversationLocked = method_exists($conversation, 'isResolved')
        ? $conversation->isResolved()
        : ($conversation->status === \App\Models\Conversation::STATUS_RESOLVED);
    $isExpired = $statusEnum === NegotiationStatus::EXPIRED;
    $isAgreed = $statusEnum === NegotiationStatus::AGREED;
    $isRejected = $statusEnum === NegotiationStatus::REJECTED;

    $canMessage = $viewer !== null && Gate::forUser($viewer)->allows('message', $conversation);
    $canNoteInternal = false;
    $canManageParticipants = false;
    $canJoin = false;
    if ($isBuyerSide && $viewer !== null) {
        $stateCanNote = is_array($state) ? ($state['permissions']['note_internal'] ?? null) : null;
        $canNoteInternal = is_bool($stateCanNote)
            ? $stateCanNote
            : Gate::forUser($viewer)->allows('noteInternal', $conversation);
        $canManageParticipants = Gate::forUser($viewer)->allows('manageParticipants', $conversation);
        $canJoin = $conversation->activeParticipant($viewer) === null
            && Gate::forUser($viewer)->allows('join', $conversation);
    }

    $partnerUser = $isSupplierSide ? $conversation->purchasingUser : $conversation->supplierUser;
    $partnerName = $isSupplierSide
        ? ($conversation->purchasingUser?->name ?? __('negotiation_workspace.summary.counterparty'))
        : ($conversation->supplierUser?->supplier?->company_name ?? $conversation->supplierUser?->name ?? __('negotiation_workspace.summary.counterparty'));
    $partnerAvatarUrl = $partnerUser?->avatarUrlForPeer($viewer);

    $deadlineRaw = is_array($state)
        ? ($state['response_due_date'] ?? $state['validity_until'] ?? null)
        : ($thread?->response_due_date?->toDateString() ?? $thread?->validity_until?->toDateString());
    $deadlineDisplay = $deadlineRaw ? $regionalFormatter->date($deadlineRaw, 'human') : null;

    $backUrl = $isBuyerSide
        ? (class_exists(\App\Support\PurchasingNavigation::class) ? \App\Support\PurchasingNavigation::backUrl('purchasing.conversations.index') : route('purchasing.conversations.index'))
        : route('supplier.conversations.index');

    $versionsCollection = $showComparison && $thread !== null && ! $thread->quotation?->isSealedFor($viewer)
        ? collect($offerVersions ?? $thread->versions()->with('lines')->orderBy('offer_version')->get())
        : collect();
    $versionsById = $versionsCollection->keyBy('id');
    $versionsByNumber = $versionsCollection->keyBy('offer_version');

    $versionsPayload = $versionsCollection->map(fn ($ver): array => [
        'id' => $ver->id,
        'offer_version' => (int) $ver->offer_version,
        'party' => $ver->party,
        'kind' => $ver->kind,
        'basis_offer_version' => $ver->basis_offer_version !== null ? (int) $ver->basis_offer_version : null,
        'currency' => $ver->currency,
        'payment_terms' => $ver->payment_terms,
        'note' => $ver->note,
        'estimated_delivery' => $ver->estimated_delivery?->toDateString(),
        'validity_period' => $ver->validity_period?->toDateString(),
        'response_due_date' => $ver->response_due_date?->toDateString(),
        'total_amount' => $ver->total_amount !== null ? (string) $ver->total_amount : null,
        'total_amount_idr' => $ver->total_amount_idr !== null ? (string) $ver->total_amount_idr : null,
        'created_at' => $ver->created_at?->toIso8601String(),
        'created_by_name' => $ver->created_by_name,
        'lines' => $ver->relationLoaded('lines')
            ? $ver->lines->map(fn ($line): array => $line->only([
                'pr_item_id', 'material_name', 'shape', 'requested_qty', 'is_available',
                'qty', 'price_per_kg', 'weight_per_unit', 'total_weight_kg', 'amount', 'dimensions', 'notes',
            ]))->values()->all()
            : [],
    ])->values()->all();

    $rawMessages = collect($messages ?? $conversation->messages ?? []);
    $visibleMessages = $rawMessages
        ->filter(function ($msg) use ($isSupplierSide): bool {
            $visibility = is_array($msg) ? ($msg['visibility'] ?? 'external') : ($msg->visibility ?? 'external');

            return ! ($isSupplierSide && $visibility === 'internal');
        })
        ->sortBy(function ($msg): array {
            $createdAt = is_array($msg) ? ($msg['created_at'] ?? null) : ($msg->created_at ?? null);
            $ts = $createdAt ? BusinessTime::toBusiness($createdAt)->getTimestamp() : 0;
            $id = (int) (is_array($msg) ? ($msg['id'] ?? 0) : ($msg->id ?? 0));

            return [$ts, $id];
        })
        ->values();

    $groupedTimeline = $visibleMessages
        ->groupBy(function ($msg) use ($regionalFormatter): string {
            $createdAt = is_array($msg) ? ($msg['created_at'] ?? null) : ($msg->created_at ?? null);

            return $createdAt
                ? ($regionalFormatter->chatDateKey($createdAt) ?? $regionalFormatter->chatDateKey(BusinessTime::now()))
                : $regionalFormatter->chatDateKey(BusinessTime::now());
        })
        ->map(function ($items, string $dateKey) use ($viewer, $regionalFormatter): array {
            $first = $items->first();
            $firstCreatedAt = is_array($first) ? ($first['created_at'] ?? null) : ($first?->created_at ?? null);
            $label = $firstCreatedAt
                ? $regionalFormatter->chatDateLabel($firstCreatedAt)
                : $regionalFormatter->chatDateLabel(BusinessTime::now());

            return [
                'date_key' => $dateKey,
                'date_label' => $label,
                'messages' => $items->map(function ($msg) use ($viewer, $regionalFormatter): array {
                    if (is_array($msg)) {
                        $msgType = $msg['type'] ?? 'text';
                        $msgSenderId = $msg['sender_id'] ?? null;
                        if (empty($msg['time']) && ! empty($msg['created_at'])) {
                            $msg['time'] = $regionalFormatter->chatTimestamp($msg['created_at']);
                        }
                        if (empty($msg['time_short']) && ! empty($msg['created_at'])) {
                            $msg['time_short'] = $regionalFormatter->chatTimeShort($msg['created_at']);
                        }
                        if (empty($msg['sender_key'])) {
                            $msg['sender_key'] = $msgType === 'system'
                                ? 'system'
                                : ($msgSenderId ? substr(hash('sha256', 'msg-sender:'.$msgSenderId), 0, 12) : 'unknown');
                        }
                        if (! array_key_exists('is_read', $msg)) {
                            $msg['is_read'] = $msgType !== 'system'
                                && (int) ($msgSenderId ?? 0) === (int) ($viewer?->id ?? -1)
                                && ! empty($msg['read_at']);
                        }
                        if (empty($msg['read_at_display']) && ! empty($msg['read_at'])) {
                            $msg['read_at_display'] = $regionalFormatter->chatTimestamp($msg['read_at']);
                        }

                        return $msg;
                    }

                    $senderKey = $msg->type === 'system'
                        ? 'system'
                        : ($msg->sender_id ? substr(hash('sha256', 'msg-sender:'.$msg->sender_id), 0, 12) : 'unknown');

                    return [
                        'id' => $msg->id,
                        'sender_id' => $msg->sender_id,
                        'sender_key' => $senderKey,
                        'sender_name' => $msg->type === 'system' ? __('negotiation_workspace.timeline.system_sender') : ($msg->sender?->name ?? __('negotiation_workspace.timeline.system_sender')),
                        'sender_avatar_url' => ($msg->type === 'system' || ! $msg->sender) ? null : $msg->sender->avatarUrlForPeer($viewer),
                        'body' => $msg->body,
                        'type' => $msg->type ?? 'text',
                        'visibility' => $msg->visibility ?? 'external',
                        'client_message_id' => $msg->client_message_id,
                        'negotiation_offer_version_id' => $msg->negotiation_offer_version_id,
                        'created_at' => $msg->created_at?->toIso8601String(),
                        'time' => $msg->created_at ? $regionalFormatter->chatTimestamp($msg->created_at) : '',
                        'time_short' => $msg->created_at ? $regionalFormatter->chatTimeShort($msg->created_at) : '',
                        'is_read' => $msg->type !== 'system' && (int) ($msg->sender_id ?? 0) === (int) ($viewer?->id ?? -1) && $msg->read_at !== null,
                        'read_at' => $msg->read_at?->toIso8601String(),
                        'read_at_display' => $msg->read_at ? $regionalFormatter->chatTimestamp($msg->read_at) : null,
                        'attachments' => $msg->attachments->map(fn ($attachment) => [
                            'name' => $attachment->file_name,
                            'url' => route('attachments.show', $attachment, absolute: false),
                        ])->values()->all(),
                    ];
                })->values()->all(),
            ];
        })
        ->values();

    $participantsCollection = $isBuyerSide
        ? collect($participants ?? $conversation->participants()->whereNull('removed_at')->with('user')->orderBy('joined_at')->orderBy('id')->get())
        : collect();

    $participantsPayload = $isBuyerSide
        ? $participantsCollection->map(fn ($member): array => \App\Support\Negotiation\NegotiationPresenter::formatParticipant($member))->values()->all()
        : null;

    $eligibleBuyerUsers = ($isBuyerSide && $canManageParticipants)
        ? User::query()
            ->where('role', 'purchasing')
            ->where('is_active', true)
            ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])
            ->values()
            ->all()
        : null;

    // Attachment sender filter options: strictly derived from visible senders only.
    $attachmentSenders = collect([
        $conversation->purchasingUser,
        $conversation->supplierUser,
    ])->filter()->unique('id')->map(fn (User $u): array => [
        'id' => $u->getRouteKey(),
        'name' => $u->isSupplier() ? ($u->supplier?->company_name ?? $u->name) : $u->name,
    ])->values()->all();

    $bottomTabs = [
        [
            'id' => 'neg-conversation',
            'label' => __('negotiation_workspace.tabs.conversation'),
            'icon' => 'message-circle-more',
            'count' => $visibleMessages->count(),
        ],
    ];
    if ($showComparison) {
        $bottomTabs[] = [
            'id' => 'neg-comparison',
            'label' => __('negotiation_workspace.tabs.comparison'),
            'icon' => 'git-compare-arrows',
            'count' => $versionsCollection->count(),
        ];
    }
    $bottomTabs[] = [
        'id' => 'neg-attachments',
        'label' => __('negotiation_workspace.tabs.attachments'),
        'icon' => 'paperclip',
    ];
    if ($isBuyerSide) {
        $bottomTabs[] = [
            'id' => 'neg-participants',
            'label' => __('negotiation_workspace.tabs.participants'),
            'icon' => 'users',
            'count' => $participantsCollection->count(),
        ];
    }
    $bottomActive = $activeTab ?? 'neg-conversation';

    $convKey = $conversation->getRouteKey();
    $threadKey = $thread?->getRouteKey();
    $safeStateForClient = is_array($state) ? $state : [];
    if ($isSupplierSide) {
        unset($safeStateForClient['permissions']['note_internal'], $safeStateForClient['permissions']['approve']);
    }

    $lastVisibleMessage = $visibleMessages->last();
    $latestVisibleMessageId = (int) (is_array($lastVisibleMessage) ? ($lastVisibleMessage['id'] ?? 0) : ($lastVisibleMessage?->id ?? 0));

    $workspaceConfig = array_filter([
        'role' => $isSupplierSide ? 'supplier' : 'purchasing',
        'userId' => $viewer?->id,
        'conversationId' => $convKey,
        'negotiationId' => $threadKey,
        'partnerName' => $partnerName,
        'offerVersion' => $offerVersion,
        'status' => $statusRaw,
        'statusLabel' => $statusLabel,
        'current' => $state['current'] ?? [],
        'turn' => $turnRaw,
        'lockReason' => $lockReason,
        'permissions' => $safeStateForClient['permissions'] ?? [],
        'canMessage' => $canMessage,
        'canNoteInternal' => $isBuyerSide ? $canNoteInternal : null,
        'canManageParticipants' => $isBuyerSide ? $canManageParticipants : null,
        'canJoin' => $isBuyerSide ? $canJoin : null,
        'participants' => $participantsPayload,
        'eligibleBuyerUsers' => $eligibleBuyerUsers,
        'versions' => $showComparison ? $versionsPayload : null,
        'attachmentSenders' => $attachmentSenders,
        'defaultResponseDays' => NegotiationFeatures::defaultResponseDays(),
        'latestMessageId' => $latestVisibleMessageId,
        'realtimeSignalEnabled' => NegotiationFeatures::realtimeSignalEnabled(),
        'realtimeClientReady' => NegotiationFeatures::realtimeClientReady(),
        'latestUrl' => Route::has('conversations.messages.latest') ? route('conversations.messages.latest', $conversation, absolute: false) : null,
        'readUrl' => Route::has('conversations.read') ? route('conversations.read', $conversation, absolute: false) : null,
        'olderUrl' => Route::has('conversations.messages.older') ? route('conversations.messages.older', $conversation, absolute: false) : null,
        'sendUrl' => $canMessage && Route::has('conversations.messages.store') ? route('conversations.messages.store', $conversation, absolute: false) : null,
        'searchUrl' => Route::has('conversations.messages.search') ? route('conversations.messages.search', $conversation, absolute: false) : null,
        'attachmentsUrl' => Route::has('conversations.attachments.index') ? route('conversations.attachments.index', $conversation, absolute: false) : null,
        'stateUrl' => ($threadKey !== null && Route::has('negotiations.state')) ? route('negotiations.state', $thread, absolute: false) : null,
        'versionsUrl' => ($showComparison && $threadKey !== null && Route::has('negotiations.versions.index')) ? route('negotiations.versions.index', $thread, absolute: false) : null,
        'compareUrl' => ($showComparison && $threadKey !== null && Route::has('negotiations.versions.compare')) ? route('negotiations.versions.compare', $thread, absolute: false) : null,
        'decisionsUrl' => ($isBuyerSide && $threadKey !== null && Route::has('negotiations.decisions.store')) ? route('negotiations.decisions.store', $thread, absolute: false) : null,
        'revisionRequestsUrl' => ($isBuyerSide && $threadKey !== null && Route::has('negotiations.revision-requests.store')) ? route('negotiations.revision-requests.store', $thread, absolute: false) : null,
        'counterOffersUrl' => ($isBuyerSide && $threadKey !== null && Route::has('negotiations.counter-offers.store')) ? route('negotiations.counter-offers.store', $thread, absolute: false) : null,
        'approvalsUrl' => ($isBuyerSide && $threadKey !== null && Route::has('negotiations.approvals.store')) ? route('negotiations.approvals.store', $thread, absolute: false) : null,
        'counterResponsesUrl' => ($isSupplierSide && $threadKey !== null && Route::has('negotiations.counter-responses.store')) ? route('negotiations.counter-responses.store', $thread, absolute: false) : null,
        'supplierQuotationUrl' => ($isSupplierSide && $thread?->pr_id && Route::has('supplier.quotations.create')) ? route('supplier.quotations.create', ['pr_id' => $thread->pr_id], absolute: false) : null,
        'participantsUrl' => ($isBuyerSide && Route::has('conversations.participants.store')) ? route('conversations.participants.store', $conversation, absolute: false) : null,
        'participantDestroyUrlTemplate' => ($isBuyerSide && Route::has('conversations.participants.destroy')) ? route('conversations.participants.destroy', ['id' => $convKey, 'participant' => '__PARTICIPANT__'], absolute: false) : null,
        'labels' => [
            'internalNote' => __('negotiation_workspace.timeline.internal_badge'),
            'systemSender' => __('negotiation_workspace.timeline.system_sender'),
            'youBadge' => __('negotiation_workspace.timeline.you_badge'),
            'readReceiptSent' => __('js.chat.sent_unread'),
            'readReceiptRead' => __('js.chat.read'),
            'readReceiptReadAt' => __('js.chat.read_at'),
            'signal' => __('negotiation_workspace.states.sync_signal'),
            'poll' => __('negotiation_workspace.states.sync_poll'),
            'syncConnecting' => __('negotiation_workspace.states.sync_connecting'),
            'syncSyncing' => __('negotiation_workspace.states.sync_syncing'),
            'syncBackoff' => __('negotiation_workspace.states.sync_backoff'),
            'syncOffline' => __('negotiation_workspace.states.sync_offline'),
            'syncPaused' => __('negotiation_workspace.states.sync_paused'),
            'syncStopped' => __('negotiation_workspace.states.sync_stopped'),
            'syncNow' => __('negotiation_workspace.states.sync_now'),
            'syncLastJustNow' => __('negotiation_workspace.states.sync_last_just_now'),
            'syncLastSeconds' => __('negotiation_workspace.states.sync_last_seconds'),
            'syncLastMinutes' => __('negotiation_workspace.states.sync_last_minutes'),
            'turns' => [
                'BUYER' => __('negotiation_workspace.turns.BUYER'),
                'SUPPLIER' => __('negotiation_workspace.turns.SUPPLIER'),
                'APPROVER' => $isSupplierSide ? __('negotiation_workspace.turns.buyer_reviewing') : __('negotiation_workspace.turns.APPROVER'),
                'NONE' => __('negotiation_workspace.turns.NONE'),
            ],
            'compare' => [
                'locale' => app()->getLocale(),
                'title' => __('negotiation_workspace.mounts.comparison_title'),
                'unchanged' => __('negotiation_workspace.compare.unchanged'),
                'added' => __('negotiation_workspace.compare.added'),
                'removed' => __('negotiation_workspace.compare.removed'),
                'updated' => __('negotiation_workspace.compare.updated'),
                'up' => __('negotiation_workspace.compare.up'),
                'down' => __('negotiation_workspace.compare.down'),
                'notSet' => __('negotiation_workspace.compare.not_set'),
                'notAvailable' => __('negotiation_workspace.compare.not_available'),
                'baselineNote' => __('negotiation.baseline'),
                'fromVersion' => __('negotiation_workspace.compare.from_version'),
                'toVersion' => __('negotiation_workspace.compare.to_version'),
                'onlyChanged' => __('negotiation_workspace.compare.only_changed'),
                'termsHeading' => __('negotiation_workspace.compare.terms_heading'),
                'linesHeading' => __('negotiation_workspace.compare.lines_heading'),
                'colField' => __('negotiation_workspace.compare.col_field'),
                'colMaterial' => __('negotiation_workspace.compare.col_material'),
                'colChange' => __('negotiation_workspace.compare.col_change'),
                'colQty' => __('negotiation_workspace.compare.col_qty'),
                'colPrice' => __('negotiation_workspace.compare.col_price'),
                'colAmount' => __('negotiation_workspace.compare.col_amount'),
                'colOld' => __('negotiation_workspace.compare.col_old'),
                'colNew' => __('negotiation_workspace.compare.col_new'),
                'colDelta' => __('negotiation_workspace.compare.col_delta'),
                'noChanges' => __('negotiation_workspace.compare.no_changes'),
                'loading' => __('negotiation_workspace.compare.loading'),
                'error' => __('negotiation_workspace.compare.error'),
                'compareWith' => __('negotiation_workspace.compare.compare_with'),
                'counterTitle' => __('negotiation_workspace.compare.counter_title'),
                'offerTitle' => __('negotiation_workspace.compare.offer_title'),
                'counterAcceptedTitle' => __('negotiation_workspace.compare.counter_accepted_title'),
                'offerHeldTitle' => __('negotiation_workspace.compare.offer_held_title'),
                'baselineTitle' => __('negotiation_workspace.compare.baseline_title'),
                'fromParty' => __('negotiation_workspace.compare.from_party'),
                'previousTotal' => __('negotiation_workspace.compare.previous_total'),
                'newTotal' => __('negotiation_workspace.compare.new_total'),
                'linesChangedSingle' => __('negotiation_workspace.compare.lines_changed_single'),
                'linesChangedPlural' => __('negotiation_workspace.compare.lines_changed_plural'),
                'dueLabel' => __('negotiation_workspace.compare.due_label'),
                'validUntilLabel' => __('negotiation_workspace.compare.valid_until_label'),
                'partyLabels' => __('negotiation_workspace.compare.party_labels'),
                'kindLabels' => __('negotiation_workspace.compare.kind_labels'),
                'termLabels' => [
                    'currency' => __('negotiation_workspace.compare.term_currency'),
                    'payment_terms' => __('negotiation_workspace.compare.term_payment_terms'),
                    'estimated_delivery' => __('negotiation_workspace.compare.term_estimated_delivery'),
                    'validity_period' => __('negotiation_workspace.compare.term_validity_period'),
                    'response_due_date' => __('negotiation_workspace.compare.term_response_due_date'),
                    'total_amount' => __('negotiation_workspace.compare.term_total_amount'),
                    'total_amount_idr' => __('negotiation_workspace.compare.term_total_amount_idr'),
                ],
            ],
            'dialogs' => [
                'locale' => app()->getLocale(),
                'cancel' => __('negotiation_workspace.dialogs.cancel'),
                'close' => __('negotiation_workspace.dialogs.close'),
                'retry' => __('negotiation_workspace.dialogs.retry'),
                'submitting' => __('negotiation_workspace.dialogs.submitting'),
                'offerContext' => __('negotiation_workspace.dialogs.offer_context'),
                'actionRejected' => __('negotiation_workspace.dialogs.action_rejected'),
                'summaryVersion' => __('negotiation_workspace.dialogs.summary_version'),
                'summaryTotal' => __('negotiation_workspace.dialogs.summary_total'),
                'summaryIdrTotal' => __('negotiation_workspace.dialogs.summary_idr_total'),
                'summaryPaymentTerms' => __('negotiation_workspace.dialogs.summary_payment_terms'),
                'summaryEstimatedDelivery' => __('negotiation_workspace.dialogs.summary_estimated_delivery'),
                'summaryValidUntil' => __('negotiation_workspace.dialogs.summary_valid_until'),
                'counterColMaterial' => __('negotiation_workspace.dialogs.counter_col_material'),
                'counterColSupplierQty' => __('negotiation_workspace.dialogs.counter_col_supplier_qty'),
                'counterColCounterQty' => __('negotiation_workspace.dialogs.counter_col_counter_qty'),
                'counterColSupplierPrice' => __('negotiation_workspace.dialogs.counter_col_supplier_price'),
                'counterColCounterPrice' => __('negotiation_workspace.dialogs.counter_col_counter_price'),
                'counterColEstimatedAmount' => __('negotiation_workspace.dialogs.counter_col_estimated_amount'),
                'counterQtyAria' => __('negotiation_workspace.dialogs.counter_qty_aria'),
                'counterPriceAria' => __('negotiation_workspace.dialogs.counter_price_aria'),
                'estimatedTotal' => __('negotiation_workspace.dialogs.estimated_total'),
                'legacyQtyLocked' => __('negotiation_workspace.dialogs.legacy_qty_locked'),
                'notAvailable' => __('negotiation_workspace.compare.not_available'),
                'notSet' => __('negotiation_workspace.compare.not_set'),
                'viewChanges' => __('negotiation_workspace.dialogs.view_changes'),
                'conflictMessage' => __('negotiation_workspace.dialogs.conflict_message'),
                'networkUncertain' => __('negotiation_workspace.dialogs.network_uncertain'),
                'networkSafeToRetry' => __('negotiation_workspace.dialogs.network_safe_to_retry'),
                'networkAlreadyApplied' => __('negotiation_workspace.dialogs.network_already_applied'),
                'rateLimited' => __('negotiation_workspace.dialogs.rate_limited'),
                'reasonRequired' => __('negotiation_workspace.dialogs.reason_required'),
                'actions' => __('negotiation_workspace.dialogs.actions'),
                'confirmAccept' => __('negotiation_workspace.dialogs.confirm_accept'),
                'confirmReject' => __('negotiation_workspace.dialogs.confirm_reject'),
                'confirmCounter' => __('negotiation_workspace.dialogs.confirm_counter'),
                'confirmRevision' => __('negotiation_workspace.dialogs.confirm_revision'),
                'confirmAcceptCounter' => __('negotiation_workspace.dialogs.confirm_accept_counter'),
                'confirmHoldOffer' => __('negotiation_workspace.dialogs.confirm_hold_offer'),
                'confirmApprove' => __('negotiation_workspace.dialogs.confirm_approve'),
                'confirmReturn' => __('negotiation_workspace.dialogs.confirm_return'),
                'confirmWithdraw' => __('negotiation_workspace.dialogs.confirm_withdraw'),
                'titles' => __('negotiation_workspace.dialogs.titles'),
            ],
            'composer' => array_filter([
                'channelLegend' => __('negotiation_workspace.mounts.channel_group_label'),
                'toPartner' => __('negotiation_workspace.composer.to_partner'),
                'internalOption' => $isBuyerSide ? __('negotiation_workspace.composer.internal_option') : null,
                'internalShort' => $isBuyerSide ? __('negotiation_workspace.composer.internal_short') : null,
                'internalBanner' => $isBuyerSide ? __('negotiation_workspace.composer.internal_banner') : null,
                'internalToggleHint' => $isBuyerSide ? __('negotiation_workspace.composer.internal_toggle_hint') : null,
                'internalToggleActiveHint' => $isBuyerSide ? __('negotiation_workspace.composer.internal_toggle_active_hint') : null,
                'sendExternal' => __('negotiation_workspace.composer.send_external'),
                'saveInternal' => $isBuyerSide ? __('negotiation_workspace.composer.save_internal') : null,
                'messageLabel' => __('negotiation_workspace.composer.message_label'),
                'placeholderExternal' => __('negotiation_workspace.composer.placeholder_external'),
                'placeholderExternalPartner' => __('negotiation_workspace.composer.placeholder_external_partner'),
                'placeholderInternal' => $isBuyerSide ? __('negotiation_workspace.composer.placeholder_internal') : null,
                'attachFiles' => __('negotiation_workspace.composer.attach_files'),
                'attachShort' => __('negotiation_workspace.composer.attach_short'),
                'filesAttached' => __('negotiation_workspace.composer.files_attached'),
                'shortcutHint' => __('negotiation_workspace.composer.shortcut_hint'),
                'submitTooltip' => __('negotiation_workspace.composer.submit_tooltip'),
                'removeFile' => __('negotiation_workspace.composer.remove_file'),
                'sending' => __('negotiation_workspace.composer.sending'),
                'notSent' => __('negotiation_workspace.composer.not_sent'),
                'sendAgain' => __('negotiation_workspace.composer.send_again'),
                'fileTooLarge' => __('negotiation_workspace.composer.file_too_large'),
                'tooManyFiles' => __('negotiation_workspace.composer.too_many_files'),
                'readOnly' => __('negotiation_workspace.composer.read_only'),
            ], fn ($v) => $v !== null),
            'participants' => $isBuyerSide ? [
                'title' => __('negotiation_workspace.mounts.participants_title'),
                'empty' => __('negotiation_workspace.mounts.participants_empty'),
                'join' => __('negotiation_workspace.participants.join'),
                'addHeading' => __('negotiation_workspace.participants.add_heading'),
                'selectUser' => __('negotiation_workspace.participants.select_user'),
                'roleLabel' => __('negotiation_workspace.participants.role_label'),
                'canDecide' => __('negotiation_workspace.participants.can_decide'),
                'addButton' => __('negotiation_workspace.participants.add_button'),
                'remove' => __('negotiation_workspace.participants.remove'),
                'confirmRemoveTitle' => __('negotiation_workspace.participants.confirm_remove_title'),
                'confirmRemoveBody' => __('negotiation_workspace.participants.confirm_remove_body'),
                'joinedAt' => __('negotiation_workspace.participants.joined_at'),
                'decisionBadge' => __('negotiation_workspace.participants.decision_badge'),
                'ownerProtected' => __('negotiation_workspace.participants.owner_protected'),
                'countSummary' => __('negotiation_workspace.participants.count_summary'),
                'colName' => __('negotiation_workspace.participants.col_name'),
                'colSide' => __('negotiation_workspace.participants.col_side'),
                'colRole' => __('negotiation_workspace.participants.col_role'),
                'colAccess' => __('negotiation_workspace.participants.col_access'),
                'colJoined' => __('negotiation_workspace.participants.col_joined'),
                'colActions' => __('negotiation_workspace.participants.col_actions'),
                'sideLabels' => __('negotiation_workspace.participants.side_labels'),
                'roleLabels' => __('negotiation_workspace.participants.role_labels'),
                'accessDecide' => __('negotiation_workspace.participants.access_decide'),
                'accessComment' => __('negotiation_workspace.participants.access_comment'),
                'accessReadonly' => __('negotiation_workspace.participants.access_readonly'),
            ] : null,
            'search' => [
                'placeholder' => __('negotiation_workspace.mounts.search_placeholder'),
                'searchAriaLabel' => __('negotiation_workspace.search.aria_label'),
                'prev' => __('negotiation_workspace.search.prev'),
                'next' => __('negotiation_workspace.search.next'),
                'clear' => __('negotiation_workspace.search.clear'),
                'noMatches' => __('negotiation_workspace.search.no_matches'),
                'minChars' => __('negotiation_workspace.search.min_chars'),
                'rateLimited' => __('negotiation_workspace.search.rate_limited'),
                'error' => __('negotiation_workspace.search.error'),
            ],
            'attachments' => [
                'attachmentsTitle' => __('negotiation_workspace.mounts.attachments_title'),
                'filterType' => __('negotiation_workspace.attachments.filter_type'),
                'filterSender' => __('negotiation_workspace.attachments.filter_sender'),
                'filterAll' => __('negotiation_workspace.attachments.filter_all'),
                'filterFrom' => __('negotiation_workspace.attachments.filter_from'),
                'filterTo' => __('negotiation_workspace.attachments.filter_to'),
                'filterApply' => __('negotiation_workspace.attachments.filter_apply'),
                'filterReset' => __('negotiation_workspace.attachments.filter_reset'),
                'loadMore' => __('negotiation_workspace.attachments.load_more'),
                'formatChecked' => __('negotiation.file_format_checked'),
                'download' => __('negotiation_workspace.attachments.download'),
                'viewInChat' => __('negotiation_workspace.attachments.view_in_chat'),
                'noAttachments' => __('negotiation_workspace.attachments.empty'),
                'emptyTitle' => __('negotiation_workspace.attachments.empty_title'),
                'loading' => __('negotiation_workspace.attachments.loading'),
                'attachmentsError' => __('negotiation_workspace.attachments.error'),
                'retry' => __('negotiation_workspace.dialogs.retry'),
                'colName' => __('negotiation_workspace.attachments.col_name'),
                'colType' => __('negotiation_workspace.attachments.col_type'),
                'colSize' => __('negotiation_workspace.attachments.col_size'),
                'colSender' => __('negotiation_workspace.attachments.col_sender'),
                'colDate' => __('negotiation_workspace.attachments.col_date'),
                'colActions' => __('negotiation_workspace.attachments.col_actions'),
            ],
        ],
    ], fn ($v) => $v !== null);
@endphp

@section('title', __('negotiation_workspace.title', ['context' => $chatContext['title'] ?? $conversation->context_label ?? $convKey]))
@section('page-title', $chatContext['title'] ?? $conversation->context_label ?? $convKey)

@section('content')
<x-ui.record-workspace
    id="negotiation-ws"
    :storage-key="'negotiation.'.$convKey"
    :default-ratio="30"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
    :bottom-tabs-label="__('negotiation_workspace.tabs_label')"
    data-negotiation-workspace
    data-conversation-id="{{ $convKey }}"
    :data-negotiation-id="$threadKey"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="neg-actions-menu"
            :title="$chatContext['title'] ?? $conversation->context_label ?? $convKey"
            :eyebrow="$isPurchaseOrder ? __('negotiation_workspace.eyebrow_po') : __('negotiation_workspace.eyebrow_pr')"
            :description="$chatContext['subtitle'] ?? __('negotiation_workspace.summary_fallback')"
        >
            <x-slot:status>
                <span class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5">
                    <x-ui.status-chip :tone="$statusTone" size="sm" data-negotiation-status-badge>
                        {{ $statusLabel }}
                    </x-ui.status-chip>
                    @if($offerVersion !== null)
                        <x-ui.status-chip tone="neutral" size="sm" class="ui-tabular-nums" data-negotiation-version-badge>
                            v{{ $offerVersion }}
                        </x-ui.status-chip>
                    @endif
                </span>
            </x-slot:status>
            <x-slot:references>
                @if(!empty($chatContext['url']))
                    <x-ui.grid-command-item icon="external-link" :href="$chatContext['url']">
                        {{ __('negotiation_workspace.summary.open_reference') }}
                    </x-ui.grid-command-item>
                @endif
            </x-slot:references>
            <x-slot:menu>
                @if($thread && $viewer?->can('evidence', $thread))
                    <li role="none">
                        <button
                            type="submit"
                            form="negEvidenceFormExternal"
                            role="menuitem"
                            class="dropdown-item ui-ag-command-item"
                        >
                            <x-ui.icon name="download" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command-item__label">{{ __('negotiation_workspace.evidence.export_external') }}</span>
                        </button>
                    </li>
                    @if($isBuyerSide)
                        <li role="none">
                            <button
                                type="submit"
                                form="negEvidenceFormInternal"
                                role="menuitem"
                                class="dropdown-item ui-ag-command-item"
                            >
                                <x-ui.icon name="lock" size="xs" aria-hidden="true" />
                                <span class="ui-ag-command-item__label">{{ __('negotiation_workspace.evidence.export_with_internal') }}</span>
                            </button>
                        </li>
                    @endif
                @endif
            </x-slot:menu>
            <x-slot:actions>
                <x-ui.button :href="$backUrl" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                    {{ __('negotiation_workspace.back_to_list') }}
                </x-ui.button>
                <div
                    class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5"
                    role="region"
                    aria-label="{{ __('negotiation_workspace.mounts.actions_region') }}"
                    data-negotiation-actions-mount
                    @if($threadKey) data-negotiation-id="{{ $threadKey }}" @endif
                    @if($offerVersion !== null) data-offer-version="{{ $offerVersion }}" @endif
                ></div>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top summary pane: structured record metadata & turn summary --}}
    <x-ui.record-pane id="negotiation-summary" :active="true">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field
                    :label="__('negotiation_workspace.summary.reference')"
                    :value="$chatContext['title'] ?? $conversation->context_label"
                />
                <x-ui.record-field :label="__('negotiation_workspace.summary.counterparty')">
                    <span class="tw:inline-flex tw:items-center tw:gap-2">
                        <x-ui.avatar :name="$partnerName" :src="$partnerAvatarUrl" size="xs" />
                        <span>{{ $partnerName }}</span>
                    </span>
                </x-ui.record-field>
                @if($hasNegotiationThread && !empty($state['current']['currency']))
                    <x-ui.record-field :label="__('negotiation_workspace.summary.currency')">
                        <span data-negotiation-current-field="currency">{{ $state['current']['currency'] }}</span>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('purchasing.copy.total_quotation')" :numeric="true">
                        <span class="ui-tabular-nums" data-negotiation-current-field="total_amount_display">{{ $state['current']['total_amount_display'] ?? $state['current']['total_amount'] ?? '-' }}</span>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('purchasing.copy.total_idr')" :numeric="true">
                        <span class="ui-tabular-nums" data-negotiation-current-field="total_amount_idr_display">{{ $state['current']['total_amount_idr_display'] ?? $state['current']['total_amount_idr'] ?? '-' }}</span>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('negotiation_workspace.summary.payment_terms')">
                        <span data-negotiation-current-field="payment_terms">{{ $state['current']['payment_terms'] ?? '-' }}</span>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('purchasing.copy.estimated_delivery')">
                        <span data-negotiation-current-field="estimated_delivery_display">{{ $state['current']['estimated_delivery_display'] ?? '-' }}</span>
                    </x-ui.record-field>
                    <x-ui.record-field :label="__('purchasing.copy.valid_until')">
                        <span data-negotiation-current-field="validity_period_display">{{ $state['current']['validity_period_display'] ?? '-' }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('negotiation_workspace.summary.status')">
                    <x-ui.status-chip :tone="$statusTone" size="sm" data-negotiation-status-badge>
                        {{ $statusLabel }}
                    </x-ui.status-chip>
                </x-ui.record-field>
                <x-ui.record-field :label="__('negotiation_workspace.summary.turn')">
                    <span data-negotiation-turn>{{ $turnLabel }}</span>
                </x-ui.record-field>
                @if($offerVersion !== null)
                    <x-ui.record-field :label="__('negotiation_workspace.summary.offer_version')" :numeric="true">
                        <span class="ui-tabular-nums" data-negotiation-version-value>v{{ $offerVersion }}</span>
                    </x-ui.record-field>
                @endif
                @if($deadlineDisplay)
                    <x-ui.record-field :label="__('negotiation_workspace.summary.deadline')" :value="$deadlineDisplay" :numeric="true" />
                @endif
                @if($agreedOfferVersion !== null)
                    <x-ui.record-field :label="__('negotiation_workspace.summary.agreed_version')" :numeric="true">
                        <span class="ui-tabular-nums">v{{ $agreedOfferVersion }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Bottom satellite tabs --}}
    <x-slot:bottom>
        <x-ui.record-pane id="neg-conversation" :active="$bottomActive === 'neg-conversation'" :fill="true" class="neg-pane neg-pane--conversation">
            <div class="neg-pane-alerts">
                @if($isAgreed)
                    <x-ui.alert tone="success" :title="__('negotiation_workspace.states.agreed_title')" data-negotiation-completed-banner>
                        {{ __('negotiation_workspace.states.agreed_body', ['version' => $agreedOfferVersion ?? $offerVersion ?? 1]) }}
                    </x-ui.alert>
                @elseif($isRejected)
                    <x-ui.alert tone="error" :title="__('negotiation_workspace.states.rejected_title')" data-negotiation-completed-banner>
                        {{ __('negotiation_workspace.states.rejected_body') }}
                    </x-ui.alert>
                @endif

                @if($lockReason !== null || $isConversationLocked || $isExpired)
                    @php
                        $lockKey = match (true) {
                            is_string($lockReason) => 'negotiation_workspace.locks.'.$lockReason,
                            $isExpired => 'negotiation_workspace.locks.EXPIRED',
                            $isConversationLocked => 'negotiation_workspace.locks.RESOLVED',
                            default => 'negotiation_workspace.locks.default',
                        };
                        $lockText = \Illuminate\Support\Facades\Lang::has($lockKey)
                            ? __($lockKey)
                            : __('negotiation_workspace.locks.default');
                    @endphp
                    <x-ui.alert tone="warning" :title="__('negotiation_workspace.states.locked_title')" data-negotiation-locked-banner>
                        {{ $lockText }}
                    </x-ui.alert>
                @endif

                <x-ui.alert tone="error" :title="__('negotiation_workspace.states.error_title')" data-negotiation-error-state hidden>
                    <span>{{ __('negotiation_workspace.states.error_body') }}</span>
                    <x-ui.button type="button" variant="outline" size="sm" data-negotiation-retry class="tw:mt-2">
                        <x-slot:leading><x-ui.icon name="refresh-cw" size="sm" /></x-slot:leading>
                        {{ __('negotiation_workspace.states.retry') }}
                    </x-ui.button>
                </x-ui.alert>
            </div>

            <div class="neg-ws__toolbar">
                <div
                    class="neg-ws__search-slot"
                    data-negotiation-search-mount
                    data-search-url="{{ $workspaceConfig['searchUrl'] ?? '' }}"
                >
                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('negotiation_workspace.mounts.search_placeholder') }}</span>
                </div>
                @php
                    $initialSyncState = NegotiationFeatures::realtimeClientReady() ? 'connecting' : 'poll';
                    $initialSyncLabel = $initialSyncState === 'connecting'
                        ? __('negotiation_workspace.states.sync_connecting')
                        : __('negotiation_workspace.states.sync_poll');
                @endphp
                <div class="neg-ws__sync-group">
                    <span
                        class="neg-ws__sync-status"
                        data-negotiation-sync-status
                        data-sync-state="{{ $initialSyncState }}"
                        data-ui-tooltip="{{ $initialSyncLabel }}"
                    >
                        <span class="neg-ws__sync-icon" data-negotiation-sync-icon data-sync-icon="clock" aria-hidden="true">
                            <x-ui.icon name="clock" size="xs" />
                        </span>
                        <span data-negotiation-sync-label>{{ $initialSyncLabel }}</span>
                    </span>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring neg-ws__sync-refresh"
                        data-negotiation-sync-now
                        aria-label="{{ __('negotiation_workspace.states.sync_now') }}"
                        data-ui-tooltip="{{ __('negotiation_workspace.states.sync_now') }}"
                    >
                        <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                    </button>
                    <span class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" data-negotiation-sync-announce></span>
                </div>
            </div>

            <div class="neg-ws__loading" data-negotiation-loading @unless($isLoading ?? false) hidden @endunless>
                <progress
                    class="ui-progress neg-ws__progress"
                    aria-label="{{ __('negotiation_workspace.states.loading_label') }}"
                ></progress>
            </div>

            <div class="neg-timeline-wrap">
                <div
                    class="neg-timeline-log"
                    role="log"
                    aria-label="{{ __('negotiation_workspace.timeline.aria_label') }}"
                    aria-live="polite"
                    tabindex="0"
                    data-negotiation-log
                >
                    @if(!empty($hasMoreMessages))
                        <div class="neg-timeline-older">
                            <x-ui.button type="button" variant="outline" size="sm" data-negotiation-load-older>
                                {{ __('negotiation_workspace.states.load_older') }}
                            </x-ui.button>
                        </div>
                    @endif

                    <div class="neg-pane-empty" data-negotiation-empty-state @if($groupedTimeline->isNotEmpty()) hidden @endif>
                        <x-ui.empty-state
                            icon="message-circle-more"
                            :title="__('negotiation_workspace.states.empty_title')"
                            :description="__('negotiation_workspace.states.empty_body')"
                        />
                    </div>

                    <ol class="neg-timeline-list" data-negotiation-timeline>
                        @foreach($groupedTimeline as $group)
                            <li
                                @class(['neg-timeline-group', 'neg-timeline-group--deferred' => ! $loop->last])
                                data-business-date="{{ $group['date_key'] }}"
                            >
                                <div class="neg-date-divider">
                                    <time datetime="{{ $group['date_key'] }}">{{ $group['date_label'] }}</time>
                                </div>
                                <ol class="neg-timeline-day-messages">
                                    @php
                                        $prevGroupSignature = null;
                                    @endphp
                                    @foreach($group['messages'] as $msg)
                                        @php
                                            $msgVisibility = $msg['visibility'] ?? 'external';
                                        @endphp
                                        @continue($isSupplierSide && $msgVisibility === 'internal')
                                        @php
                                            $msgType = $msg['type'] ?? 'text';
                                            $isSystem = $msgType === 'system';
                                            $isInternalNote = $isBuyerSide && $msgVisibility === 'internal';
                                            $isOwn = ! $isSystem && (int) ($msg['sender_id'] ?? 0) === (int) ($viewer?->id ?? -1);
                                            $senderName = $msg['sender_name'] ?? __('negotiation_workspace.timeline.system_sender');
                                            $senderKey = $msg['sender_key'] ?? ($isSystem ? 'system' : $senderName);
                                            $linkedVersion = ! empty($msg['negotiation_offer_version_id'])
                                                ? $versionsById->get((int) $msg['negotiation_offer_version_id'])
                                                : null;
                                            $basisVer = $linkedVersion?->basis_offer_version
                                                ? $versionsByNumber->get((int) $linkedVersion->basis_offer_version)
                                                : null;
                                            $isPureSystem = $isSystem && ! $linkedVersion;
                                            $groupSignature = ($isSystem || $linkedVersion)
                                                ? null
                                                : ($senderKey.'|'.($isOwn ? 'own' : 'other').'|'.$msgVisibility);
                                            $isGrouped = $groupSignature !== null && $groupSignature === $prevGroupSignature;
                                            $prevGroupSignature = $groupSignature;
                                            $fullTime = ! empty($msg['time'])
                                                ? $msg['time']
                                                : (! empty($msg['created_at']) ? $regionalFormatter->chatTimestamp($msg['created_at']) : '');
                                            $shortTime = ! empty($msg['time_short'])
                                                ? $msg['time_short']
                                                : (! empty($msg['created_at']) ? $regionalFormatter->chatTimeShort($msg['created_at']) : $fullTime);
                                            $isRead = ! empty($msg['is_read']);
                                            $receiptTitle = $isRead
                                                ? (! empty($msg['read_at_display'])
                                                    ? __('js.chat.read_at', ['time' => $msg['read_at_display']])
                                                    : __('js.chat.read'))
                                                : __('js.chat.sent_unread');
                                        @endphp
                                        <li
                                            @class([
                                                'neg-msg-card',
                                                'neg-msg-card--own' => $isOwn,
                                                'neg-msg-card--other' => ! $isOwn && ! $isPureSystem,
                                                'neg-msg-card--system' => $isPureSystem,
                                                'neg-msg-card--internal' => $isInternalNote,
                                                'neg-msg-card--grouped' => $isGrouped,
                                                'neg-msg-card--has-offer' => (bool) $linkedVersion,
                                            ])
                                            data-message-id="{{ $msg['id'] ?? '' }}"
                                            data-sender-key="{{ $senderKey }}"
                                            data-side="{{ $isPureSystem ? 'system' : ($isOwn ? 'own' : 'other') }}"
                                            data-visibility="{{ $msgVisibility }}"
                                            data-msg-type="{{ $msgType }}"
                                            @if($linkedVersion) data-has-offer="1" @endif
                                        >
                                            @if($isPureSystem)
                                                <div class="neg-msg-system-pill">
                                                    <span class="tw:sr-only">{{ __('negotiation_workspace.timeline.system_sender') }}</span>
                                                    <p class="neg-msg-card__body">{{ $msg['body'] ?? '' }}</p>
                                                    @if(!empty($msg['created_at']) || $fullTime !== '')
                                                        <time
                                                            class="neg-msg-card__time ui-tabular-nums"
                                                            @if(!empty($msg['created_at'])) datetime="{{ $msg['created_at'] }}" @endif
                                                            @if($fullTime !== '') data-ui-tooltip="{{ $fullTime }}" aria-label="{{ $fullTime }}" @endif
                                                        >{{ $shortTime }}</time>
                                                    @endif
                                                    @if(!empty($msg['attachments']))
                                                        <div class="neg-msg-attachments">
                                                            @foreach($msg['attachments'] as $attachment)
                                                                <a class="neg-msg-att-link ui-focus-ring" href="{{ $attachment['url'] }}">
                                                                    <x-ui.icon name="paperclip" size="xs" />
                                                                    <span class="neg-msg-att-link__name">{{ $attachment['name'] }}</span>
                                                                </a>
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                </div>
                                            @else
                                                @if(! $isOwn)
                                                    <div class="neg-msg-card__avatar-col" aria-hidden="true">
                                                        <span class="neg-msg-card__avatar-visual" @if($isGrouped) hidden @endif>
                                                            <x-ui.avatar :name="$senderName" :src="$msg['sender_avatar_url'] ?? null" size="xs" />
                                                        </span>
                                                    </div>
                                                @endif
                                                <div class="neg-msg-card__bubble">
                                                    @if($isOwn)
                                                        <span class="tw:sr-only">{{ $senderName }} ({{ __('negotiation_workspace.timeline.you_badge') }})</span>
                                                        @if($isInternalNote)
                                                            <div class="neg-msg-card__meta neg-msg-card__header-visible" @if($isGrouped) hidden @endif>
                                                                <span class="neg-msg-card__internal-label">
                                                                    <x-ui.icon name="lock" size="xs" />
                                                                    <span>{{ __('negotiation_workspace.timeline.internal_badge') }}</span>
                                                                </span>
                                                            </div>
                                                        @endif
                                                    @else
                                                        <span class="tw:sr-only">{{ $senderName }}</span>
                                                        <div class="neg-msg-card__meta neg-msg-card__header-visible" @if($isGrouped && ! $isInternalNote) hidden @endif>
                                                            <span class="neg-msg-card__sender">{{ $senderName }}</span>
                                                            @if($isInternalNote)
                                                                <span class="neg-msg-card__internal-label">
                                                                    <x-ui.icon name="lock" size="xs" />
                                                                    <span>{{ __('negotiation_workspace.timeline.internal_badge') }}</span>
                                                                </span>
                                                            @endif
                                                        </div>
                                                    @endif

                                                    @if(($msg['body'] ?? '') !== '')
                                                        <p class="neg-msg-card__body">{{ $msg['body'] }}</p>
                                                    @endif

                                                    @if($linkedVersion)
                                                        <div class="neg-offer-card" data-negotiation-offer-card="{{ $linkedVersion->offer_version }}">
                                                            <div class="neg-offer-card__head">
                                                                <strong class="neg-offer-card__title">
                                                                    @if($linkedVersion->kind === 'counter')
                                                                        {{ __('negotiation_workspace.compare.counter_title', ['version' => $linkedVersion->offer_version]) }}
                                                                    @elseif($linkedVersion->kind === 'counter_accepted')
                                                                        {{ __('negotiation_workspace.compare.counter_accepted_title', ['version' => $linkedVersion->offer_version]) }}
                                                                    @elseif($linkedVersion->kind === 'offer_held')
                                                                        {{ __('negotiation_workspace.compare.offer_held_title', ['version' => $linkedVersion->offer_version]) }}
                                                                    @elseif($linkedVersion->kind === 'baseline')
                                                                        {{ __('negotiation_workspace.compare.baseline_title', ['version' => $linkedVersion->offer_version]) }}
                                                                    @else
                                                                        {{ __('negotiation_workspace.compare.offer_title', ['version' => $linkedVersion->offer_version]) }}
                                                                    @endif
                                                                </strong>
                                                                @if($linkedVersion->kind === 'baseline')
                                                                    <span class="neg-offer-card__badge">{{ __('negotiation.baseline') }}</span>
                                                                @endif
                                                            </div>
                                                            <dl class="neg-offer-card__metrics">
                                                                @if($basisVer)
                                                                    <div class="neg-offer-card__metric">
                                                                        <dt class="neg-offer-card__metric-label">{{ __('negotiation_workspace.compare.previous_total') }}</dt>
                                                                        <dd class="neg-offer-card__metric-value ui-tabular-nums">{{ $basisVer->currency }} {{ $regionalFormatter->number($basisVer->total_amount) }}</dd>
                                                                    </div>
                                                                @endif
                                                                <div class="neg-offer-card__metric">
                                                                    <dt class="neg-offer-card__metric-label">{{ __('negotiation_workspace.compare.new_total') }}</dt>
                                                                    <dd class="neg-offer-card__metric-value neg-offer-card__metric-value--new ui-tabular-nums">{{ $linkedVersion->currency }} {{ $regionalFormatter->number($linkedVersion->total_amount) }}</dd>
                                                                </div>
                                                            </dl>
                                                            @if($basisVer && $basisVer->offer_version !== $linkedVersion->offer_version)
                                                                <div class="neg-offer-card__footer">
                                                                    @if($linkedVersion->response_due_date)
                                                                        <span class="neg-offer-card__meta-text ui-tabular-nums">
                                                                            {{ __('negotiation_workspace.compare.due_label', ['date' => $regionalFormatter->date($linkedVersion->response_due_date, 'human')]) }}
                                                                        </span>
                                                                    @endif
                                                                    <button
                                                                        type="button"
                                                                        class="ui-button ui-button--outline-primary ui-button--sm neg-offer-card__compare-btn ui-focus-ring"
                                                                        data-negotiation-compare-jump
                                                                        data-compare-from="{{ $basisVer->offer_version }}"
                                                                        data-compare-to="{{ $linkedVersion->offer_version }}"
                                                                    >
                                                                        <x-ui.icon name="git-compare-arrows" size="xs" />
                                                                        <span>{{ __('negotiation_workspace.compare.compare_with', ['version' => $basisVer->offer_version]) }}</span>
                                                                    </button>
                                                                </div>
                                                            @endif
                                                        </div>
                                                    @endif

                                                    @if(!empty($msg['attachments']))
                                                        <div class="neg-msg-attachments">
                                                            @foreach($msg['attachments'] as $attachment)
                                                                <a class="neg-msg-att-link ui-focus-ring" href="{{ $attachment['url'] }}">
                                                                    <x-ui.icon name="paperclip" size="xs" />
                                                                    <span class="neg-msg-att-link__name">{{ $attachment['name'] }}</span>
                                                                </a>
                                                            @endforeach
                                                        </div>
                                                    @endif

                                                    @if(!empty($msg['created_at']) || $fullTime !== '' || ($isOwn && ! $isInternalNote && ! $isSystem))
                                                        <div class="neg-msg-card__footer">
                                                            @if(!empty($msg['created_at']) || $fullTime !== '')
                                                                <time
                                                                    class="neg-msg-card__time ui-tabular-nums"
                                                                    @if(!empty($msg['created_at'])) datetime="{{ $msg['created_at'] }}" @endif
                                                                    @if($fullTime !== '') data-ui-tooltip="{{ $fullTime }}" aria-label="{{ $fullTime }}" @endif
                                                                >{{ $shortTime }}</time>
                                                            @endif
                                                            @if($isOwn && ! $isInternalNote && ! $isSystem)
                                                                <span
                                                                    @class(['neg-msg-card__receipt', 'is-read' => $isRead])
                                                                    data-read-receipt-id="{{ $msg['id'] ?? '' }}"
                                                                    data-ui-tooltip="{{ $receiptTitle }}"
                                                                    aria-label="{{ $receiptTitle }}"
                                                                >
                                                                    <x-ui.icon name="check-check" size="xs" />
                                                                </span>
                                                            @endif
                                                        </div>
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            </li>
                        @endforeach
                    </ol>

                    <button
                        type="button"
                        class="neg-new-indicator ui-focus-ring"
                        data-negotiation-new-indicator
                        aria-label="{{ __('negotiation_workspace.states.jump_latest') }}"
                        hidden
                    >
                        <x-ui.icon name="arrow-down" size="xs" />
                        <span data-negotiation-new-count class="ui-tabular-nums">0</span>
                        <span>{{ __('negotiation_workspace.states.jump_latest') }}</span>
                    </button>

                    <div class="neg-scroll-anchor" data-negotiation-scroll-anchor aria-hidden="true"></div>
                </div>
            </div>

            <div
                class="neg-composer-mount"
                role="region"
                aria-label="{{ __('negotiation_workspace.mounts.composer_label') }}"
                data-negotiation-composer-mount
                data-send-url="{{ $workspaceConfig['sendUrl'] ?? '' }}"
                data-conversation-id="{{ $convKey }}"
            >
                <div class="neg-composer">
                    <div class="neg-composer__shell">
                        <div class="neg-composer__row">
                            <span class="neg-composer__file-trigger" aria-hidden="true">
                                <x-ui.icon name="paperclip" size="md" />
                            </span>
                            <span class="neg-composer__textarea neg-composer__textarea--ssr" aria-hidden="true">
                                {{ $canMessage ? __('negotiation_workspace.composer.placeholder_external_partner', ['name' => $partnerName]) : __('negotiation_workspace.composer.read_only') }}
                            </span>
                            <div class="neg-composer__actions">
                                @if($isBuyerSide && $canNoteInternal)
                                    <button
                                        type="button"
                                        class="neg-channel-toggle ui-focus-ring"
                                        data-negotiation-channel-switch
                                        data-channel-option="internal"
                                        aria-pressed="false"
                                        disabled
                                    >
                                        <x-ui.icon name="lock" size="xs" aria-hidden="true" />
                                        <span class="neg-channel-toggle__label-full">{{ __('negotiation_workspace.composer.internal_option') }}</span>
                                        <span class="neg-channel-toggle__label-short">{{ __('negotiation_workspace.composer.internal_short') }}</span>
                                    </button>
                                @endif
                                <button type="button" class="neg-composer__submit ui-focus-ring" disabled aria-label="{{ __('negotiation_workspace.composer.send_external', ['name' => $partnerName]) }}">
                                    <span class="neg-composer__submit-icon" aria-hidden="true">
                                        <x-ui.icon name="send" size="sm" />
                                    </span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </x-ui.record-pane>

        @if($showComparison)
            <x-ui.record-pane id="neg-comparison" :active="$bottomActive === 'neg-comparison'" :fill="true" class="neg-pane neg-pane--comparison">
                <div
                    class="neg-compare-host"
                    data-negotiation-comparison-mount
                    data-versions-url="{{ $workspaceConfig['versionsUrl'] ?? '' }}"
                    data-compare-url="{{ $workspaceConfig['compareUrl'] ?? '' }}"
                >
                    <div class="neg-pane-header">
                        <h2 class="neg-pane-header__title">{{ __('negotiation_workspace.mounts.comparison_title') }}</h2>
                    </div>
                    @if($versionsCollection->isEmpty())
                        <div class="neg-pane-empty">
                            <x-ui.empty-state
                                icon="git-compare-arrows"
                                :title="__('negotiation_workspace.mounts.comparison_title')"
                                :description="__('negotiation_workspace.mounts.comparison_empty')"
                            />
                        </div>
                    @else
                        <div class="neg-table-scroll neg-table-scroll--flush" role="region" tabindex="0" aria-label="{{ __('negotiation_workspace.mounts.comparison_title') }}">
                            <table class="ui-table neg-compare-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('negotiation_workspace.mounts.comparison_col_version') }}</th>
                                        <th>{{ __('negotiation_workspace.mounts.comparison_col_party') }}</th>
                                        <th>{{ __('negotiation_workspace.mounts.comparison_col_kind') }}</th>
                                        <th class="tw:text-right">{{ __('negotiation_workspace.mounts.comparison_col_total') }}</th>
                                        <th>{{ __('negotiation_workspace.mounts.comparison_col_created') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($versionsCollection as $ver)
                                        @php
                                            $verPartyKey = 'negotiation_workspace.compare.party_labels.'.$ver->party;
                                            $verPartyLabel = \Illuminate\Support\Facades\Lang::has($verPartyKey) ? __($verPartyKey) : $ver->party;
                                            $verKindKey = 'negotiation_workspace.compare.kind_labels.'.$ver->kind;
                                            $verKindLabel = \Illuminate\Support\Facades\Lang::has($verKindKey) ? __($verKindKey) : $ver->kind;
                                        @endphp
                                        <tr>
                                            <td class="ui-tabular-nums tw:font-semibold">v{{ $ver->offer_version }}</td>
                                            <td>{{ $verPartyLabel }}</td>
                                            <td>
                                                <span>{{ $verKindLabel }}</span>
                                                @if($ver->kind === 'baseline')
                                                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ __('negotiation.baseline') }}</span>
                                                @endif
                                            </td>
                                            <td class="tw:text-right ui-tabular-nums">{{ $ver->currency }} {{ $regionalFormatter->number($ver->total_amount) }}</td>
                                            <td class="ui-tabular-nums">{{ $ver->created_at ? BusinessTime::format($ver->created_at) : '' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="neg-attachments" :active="$bottomActive === 'neg-attachments'" :fill="true" class="neg-pane neg-pane--attachments">
            <div
                class="neg-att-host"
                data-negotiation-attachments-mount
                data-attachments-url="{{ $workspaceConfig['attachmentsUrl'] ?? '' }}"
            >
                <div class="neg-pane-header">
                    <h2 class="neg-pane-header__title">{{ __('negotiation_workspace.mounts.attachments_title') }}</h2>
                    <p class="neg-pane-header__note">{{ __('negotiation_workspace.mounts.attachments_note') }}</p>
                </div>
                <form class="neg-att__filters" data-neg-att-filters data-track-unsaved="false">
                    <div class="neg-att__field">
                        <x-ui.date-picker
                            name="att_from"
                            id="neg-att-filter-from"
                            size="sm"
                            label-class="neg-att__field-label"
                            :label="__('negotiation_workspace.attachments.filter_from')"
                            :value="request('att_from')"
                        />
                    </div>
                    <div class="neg-att__field">
                        <x-ui.date-picker
                            name="att_to"
                            id="neg-att-filter-to"
                            size="sm"
                            label-class="neg-att__field-label"
                            :label="__('negotiation_workspace.attachments.filter_to')"
                            :value="request('att_to')"
                        />
                    </div>
                </form>
                <div class="neg-att__list" data-neg-att-list></div>
            </div>
        </x-ui.record-pane>

        @if($isBuyerSide)
            <x-ui.record-pane id="neg-participants" :active="$bottomActive === 'neg-participants'" :fill="true" class="neg-pane neg-pane--participants">
                <div
                    class="neg-participants-host"
                    data-negotiation-participants-mount
                    data-participants-url="{{ $workspaceConfig['participantsUrl'] ?? '' }}"
                >
                    <div class="neg-pane-header">
                        <h2 class="neg-pane-header__title">{{ __('negotiation_workspace.mounts.participants_title') }}</h2>
                        <span class="neg-pane-header__meta ui-tabular-nums">{{ __('negotiation_workspace.participants.count_summary', ['count' => $participantsCollection->count()]) }}</span>
                    </div>
                    @if($participantsCollection->isEmpty())
                        <div class="neg-pane-empty">
                            <x-ui.empty-state
                                icon="users"
                                :title="__('negotiation_workspace.mounts.participants_title')"
                                :description="__('negotiation_workspace.mounts.participants_empty')"
                            />
                        </div>
                    @else
                        <div class="neg-table-scroll neg-table-scroll--flush" role="region" tabindex="0" aria-label="{{ __('negotiation_workspace.mounts.participants_title') }}">
                            <table class="ui-table neg-participants-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('negotiation_workspace.participants.col_name') }}</th>
                                        <th>{{ __('negotiation_workspace.participants.col_side') }}</th>
                                        <th>{{ __('negotiation_workspace.participants.col_role') }}</th>
                                        <th>{{ __('negotiation_workspace.participants.col_access') }}</th>
                                        <th class="tw:text-right">{{ __('negotiation_workspace.participants.col_joined') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($participantsCollection as $member)
                                        @php
                                            $mSideKey = 'negotiation_workspace.participants.side_labels.'.$member->side;
                                            $mSideLabel = \Illuminate\Support\Facades\Lang::has($mSideKey) ? __($mSideKey) : $member->side;
                                            $mRoleKey = 'negotiation_workspace.participants.role_labels.'.$member->role;
                                            $mRoleLabel = \Illuminate\Support\Facades\Lang::has($mRoleKey) ? __($mRoleKey) : $member->role;
                                            $mAccessLabel = $member->can_decide
                                                ? __('negotiation_workspace.participants.access_decide')
                                                : ($member->role === 'AUDITOR'
                                                    ? __('negotiation_workspace.participants.access_readonly')
                                                    : __('negotiation_workspace.participants.access_comment'));
                                        @endphp
                                        <tr>
                                            <td class="ui-col-data-name tw:font-semibold">{{ $member->user?->name ?? '-' }}</td>
                                            <td>{{ $mSideLabel }}</td>
                                            <td>{{ $mRoleLabel }}</td>
                                            <td>{{ $mAccessLabel }}</td>
                                            <td class="tw:text-right ui-tabular-nums">{{ $member->joined_at ? BusinessTime::format($member->joined_at) : '-' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </x-ui.record-pane>
        @endif
    </x-slot:bottom>

    @if($showComparison)
        @include('conversations.partials._negotiation_dialogs')
    @endif

    <aside
        class="neg-drawer-mount"
        data-negotiation-drawer-mount
        data-conversation-id="{{ $convKey }}"
        @if($threadKey) data-negotiation-id="{{ $threadKey }}" @endif
        hidden
    ></aside>

    @if($thread && $viewer?->can('evidence', $thread))
        <form
            id="negEvidenceFormExternal"
            action="{{ route('negotiations.evidence.store', $thread) }}"
            method="POST"
            data-async-export
            data-track-unsaved="false"
            data-export-source-count="1"
            data-export-filtered="false"
            data-export-source-singular="{{ __('negotiation.evidence') }}"
            data-export-source-plural="{{ __('negotiation.evidence') }}"
            data-export-row-label="{{ __('js.export.rows') }}"
            data-export-row-explanation="{{ __('exports.confirmation.rows_help') }}"
            hidden
        >
            @csrf
        </form>
        @if($isBuyerSide)
            <form
                id="negEvidenceFormInternal"
                action="{{ route('negotiations.evidence.store', $thread) }}"
                method="POST"
                data-async-export
                data-track-unsaved="false"
                data-export-source-count="1"
                data-export-filtered="false"
                data-export-source-singular="{{ __('negotiation.evidence') }}"
                data-export-source-plural="{{ __('negotiation.evidence') }}"
                data-export-row-label="{{ __('js.export.rows') }}"
                data-export-row-explanation="{{ __('exports.confirmation.rows_help') }}"
                hidden
            >
                @csrf
                <input type="hidden" name="include_internal" value="1">
            </form>
        @endif
    @endif

    <script type="application/json" data-negotiation-workspace-config>@json($workspaceConfig)</script>
</x-ui.record-workspace>
@endsection

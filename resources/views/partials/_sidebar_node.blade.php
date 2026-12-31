@php
    /**
     * Recursive server-driven sidebar node renderer (levels 1..3).
     *
     * Preserves exact `data-sidebar-group` IDs, active branch SSR expansion,
     * PurchasingNavigation::listUrl fallback, unread chat badges, supplier audit
     * badges/disabled gate, and approval queue pending badges.
     *
     * @var array<string, mixed> $node
     * @var int $level
     */
    $nodeType = $node['type'] ?? 'item';
    $nodeMeta = is_array($node['meta'] ?? null) ? $node['meta'] : [];

    $nodeMatchesActive = static function (array $item): bool {
        $patterns = is_array($item['active_patterns'] ?? null) ? $item['active_patterns'] : [];
        if ($patterns === []) {
            return false;
        }
        $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
        $excludes = is_array($meta['exclude_active_patterns'] ?? null) ? $meta['exclude_active_patterns'] : [];

        return request()->routeIs(...$patterns) && ($excludes === [] || ! request()->routeIs(...$excludes));
    };

    $treeHasActive = static function (array $branch) use (&$treeHasActive, $nodeMatchesActive): bool {
        if (($branch['type'] ?? 'item') !== 'group') {
            return $nodeMatchesActive($branch);
        }
        foreach ($branch['children'] ?? [] as $child) {
            if ($treeHasActive($child)) {
                return true;
            }
        }

        return false;
    };
@endphp

@if($nodeType === 'group')
    @php
        $groupHasActive = $treeHasActive($node);
        $groupExpanded = ! empty($nodeMeta['expanded_default']) || $groupHasActive;
        $groupBadgeKey = $nodeMeta['badge_key'] ?? null;
        $groupBadgeCount = 0;
        $groupBadgeTone = $nodeMeta['badge_tone'] ?? 'primary';

        if ($groupBadgeKey === 'chat') {
            $groupBadgeCount = (int) ($sidebarChatCount ?? 0);
            $groupBadgeTone = 'error';
        } elseif ($groupBadgeKey === 'supplier_audit') {
            $groupBadgeCount = ($supplierAuditPending ?? null) ? 1 : 0;
            $groupBadgeTone = (($supplierAuditPending ?? null) && $supplierAuditPending->isLate()) ? 'error' : 'primary';
        }
    @endphp
    <x-ui.sidebar-group
        :id="$node['slug']"
        :label="__($node['label_key'])"
        :icon="$node['icon'] ?? null"
        :level="$level"
        :expanded="$groupExpanded"
        :has-active="$groupHasActive"
        :badge-count="$groupBadgeCount"
        :badge-tone="$groupBadgeTone"
    >
        @foreach($node['children'] ?? [] as $childNode)
            @include('partials._sidebar_node', [
                'node' => $childNode,
                'level' => $level + 1,
                'sidebarChatCount' => $sidebarChatCount ?? 0,
                'supplierAuditPending' => $supplierAuditPending ?? null,
                'supplierAuditInvoiceBlock' => $supplierAuditInvoiceBlock ?? null,
                'deptHeadPendingCount' => $deptHeadPendingCount ?? 0,
                'gaApprovalPendingCount' => $gaApprovalPendingCount ?? 0,
            ])
        @endforeach
    </x-ui.sidebar-group>
@else
    @php
        $routeName = (string) ($node['route_name'] ?? '');
        $href = $routeName !== ''
            ? \App\Support\PageRegistry::url(
                $routeName,
                ! empty($nodeMeta['purchasing_list']) ? \App\Support\PurchasingNavigation::listUrl($routeName) : null
            )
            : '#';
        $isActive = $nodeMatchesActive($node);
        $baseLabel = __($node['label_key']);
        $visibleText = ! empty($node['short_label_key']) ? __($node['short_label_key']) : $baseLabel;
        $badgeKey = $nodeMeta['badge_key'] ?? null;
        $approvalAttr = $nodeMeta['approval_attr'] ?? null;
        $isDisabled = ($nodeMeta['disabled_gate'] ?? null) === 'supplier_audit_invoice_block'
            && (bool) ($supplierAuditInvoiceBlock ?? null);
        $disabledHint = $isDisabled ? __('supplier_audit.invoice_block.short') : null;

        $itemLabel = ($badgeKey === 'supplier_audit' && ($supplierAuditPending ?? null))
            ? $baseLabel.': '.__('supplier_audit.badge.pending')
            : $baseLabel;
    @endphp
    <li class="sidebar-tree__item" @if($approvalAttr) data-sidebar-approval="{{ $approvalAttr }}" @endif>
        <x-ui.sidebar-item
            :href="$href"
            :icon="$node['icon'] ?? 'file-text'"
            :active="$isActive"
            :label="$itemLabel"
            :disabled="$isDisabled"
            :disabled-hint="$disabledHint"
            :level="$level"
        >
            {{ $visibleText }}

            @if($badgeKey === 'chat')
                <x-slot:trailing>
                    <span class="chat-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-badge-danger tw:px-1.5 tw:text-ui-xs tw:font-semibold tw:text-badge-danger-foreground {{ ($sidebarChatCount ?? 0) > 0 ? '' : 'tw:hidden' }}" aria-label="{{ __('navigation.unread_chats', ['count' => $sidebarChatCount ?? 0]) }}" data-locale-ignore>{{ $sidebarChatCount ?? 0 }}</span>
                </x-slot:trailing>
            @elseif($badgeKey === 'supplier_audit' && ($supplierAuditPending ?? null))
                <x-slot:trailing>
                    <span class="chat-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:text-ui-xs tw:font-semibold {{ $supplierAuditPending->isLate() ? 'tw:bg-badge-danger tw:text-badge-danger-foreground' : 'tw:bg-button-primary tw:text-button-primary-foreground' }}" data-supplier-audit-badge aria-hidden="true">1</span>
                </x-slot:trailing>
            @elseif($badgeKey === 'dept_head_pending' && ($deptHeadPendingCount ?? 0) > 0)
                <x-slot:trailing>
                    <span
                        class="tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-button-primary tw:text-button-primary-foreground ui-tabular-nums"
                        aria-label="{{ __('ga.dept_head.badges.pending_count', ['count' => $deptHeadPendingCount]) }}"
                    >{{ $deptHeadPendingCount }}</span>
                </x-slot:trailing>
            @elseif($badgeKey === 'ga_pending' && ($gaApprovalPendingCount ?? 0) > 0)
                <x-slot:trailing>
                    <span
                        class="tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-button-primary tw:text-button-primary-foreground ui-tabular-nums"
                        aria-label="{{ __('ga.ga_approval.badges.pending_count', ['count' => $gaApprovalPendingCount]) }}"
                    >{{ $gaApprovalPendingCount }}</span>
                </x-slot:trailing>
            @endif
        </x-ui.sidebar-item>
    </li>
@endif

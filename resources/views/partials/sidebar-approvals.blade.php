{{-- Antrean persetujuan lintas role: dirender tepat di bawah Dashboard setiap cabang non-supplier. --}}
@if(($canAccessDeptHeadApprovals ?? false) && ($role ?? null) !== 'supplier')
    <li class="sidebar-tree__item" data-sidebar-approval="dept-head">
        <x-ui.sidebar-item
            :href="\App\Support\PageRegistry::url('dept-head.approvals.index')"
            icon="user-check"
            :active="request()->routeIs('dept-head.approvals.*')"
            :label="__('navigation.dept_head_approvals')"
            :level="1"
        >
            {{ __('navigation.dept_head_approvals') }}
            @if(($deptHeadPendingCount ?? 0) > 0)
                <x-slot:trailing>
                    <span
                        class="tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:bg-warning/20 tw:text-warning ui-tabular-nums"
                        aria-label="{{ __('ga.dept_head.badges.pending_count', ['count' => $deptHeadPendingCount]) }}"
                    >{{ $deptHeadPendingCount }}</span>
                </x-slot:trailing>
            @endif
        </x-ui.sidebar-item>
    </li>
@endif

@if($canAccessGaApprovals ?? false)
    <li class="sidebar-tree__item" data-sidebar-approval="ga">
        <x-ui.sidebar-item
            :href="\App\Support\PageRegistry::url('ga.approvals.index')"
            icon="clipboard-check"
            :active="request()->routeIs('ga.approvals.*')"
            :label="__('navigation.ga_approvals')"
            :level="1"
        >
            {{ __('navigation.ga_approvals') }}
            @if(($gaApprovalPendingCount ?? 0) > 0)
                <x-slot:trailing>
                    <span
                        class="tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:bg-warning/20 tw:text-warning ui-tabular-nums"
                        aria-label="{{ __('ga.ga_approval.badges.pending_count', ['count' => $gaApprovalPendingCount]) }}"
                    >{{ $gaApprovalPendingCount }}</span>
                </x-slot:trailing>
            @endif
        </x-ui.sidebar-item>
    </li>
@endif

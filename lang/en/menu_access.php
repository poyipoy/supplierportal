<?php

return [
    'page_title' => 'Menu Access Management',
    'session_code' => 'admmnu0000m000',
    'subtitle' => 'Configure role baselines and per-account menu access overrides across the portal.',

    'tabs' => [
        'by_role' => 'By Role',
        'by_user' => 'By Account',
    ],

    'profiles' => [
        'admin' => [
            'label' => 'Admin',
            'description' => 'System administration, user management, and master data governance.',
        ],
        'purchasing' => [
            'label' => 'Purchasing',
            'description' => 'Import procurement, local PO/GR, supplier management, and DRP monitoring.',
        ],
        'finance' => [
            'label' => 'Finance',
            'description' => 'Accounts payable, DRP payments, master data, and unified legacy accounting accounts.',
        ],
        'ga' => [
            'label' => 'General Affairs',
            'description' => 'Employee master, GA approval queue, and payment vouchers.',
        ],
        'qc' => [
            'label' => 'Quality Control',
            'description' => 'Material quality inspections and self-service claim vouchers.',
        ],
        'employee' => [
            'label' => 'Employee',
            'description' => 'Self-service claim voucher submission and personal history.',
        ],
        'supplier_import' => [
            'label' => 'Supplier (Import)',
            'description' => 'Material procurement portal for quotations, POs, shipments, and claims.',
        ],
        'supplier_local' => [
            'label' => 'Supplier (Local)',
            'description' => 'Local supplier portal for invoicing, purchase orders, vendor profile, and audits.',
        ],
    ],

    'actions' => [
        'save' => 'Save Changes',
        'saving' => 'Saving...',
        'discard' => 'Discard',
        'history' => 'Audit History',
        'expand_all' => 'Expand All',
        'collapse_all' => 'Collapse All',
        'select_all' => 'Allow All',
        'clear_all' => 'Deny All',
        'reset_to_role' => 'Reset to Role Default',
        'refresh' => 'Refresh',
        'retry' => 'Retry',
        'close' => 'Close',
        'prev_page' => 'Previous',
        'next_page' => 'Next',
        'group_inherit' => 'Inherit Role',
        'group_allow' => 'Allow Branch',
        'group_deny' => 'Deny Branch',
    ],

    'filters' => [
        'search_roles' => 'Filter roles...',
        'search_users' => 'Search name or email...',
        'search_menus' => 'Search menu or session code...',
        'all_roles' => 'All Roles',
        'overrides_only' => 'Overrides only',
        'status_all' => 'All',
        'status_allowed' => 'Allowed',
        'status_denied' => 'Denied',
        'status_overridden' => 'Overridden',
        'clear_search' => 'Clear search',
    ],

    'effects' => [
        'inherit' => 'Inherit',
        'allow' => 'Allow',
        'deny' => 'Deny',
    ],

    'badges' => [
        'inherited_allow' => 'Inherited: Allow',
        'inherited_deny' => 'Inherited: Deny',
        'override_allow' => 'Override: Allow',
        'override_deny' => 'Override: Deny',
        'locked' => 'Locked (Required)',
        'role_allow' => 'Allowed',
        'role_deny' => 'Denied',
        'unsaved_count' => ':count unsaved change|:count unsaved changes',
        'users_count' => ':count user|:count users',
        'active_ratio' => ':allowed / :total active',
        'legacy_accounting_note' => 'Legacy accounting account (inherits Finance role baseline)',
        'dynamic_gate_dept_head' => 'Requires active Department Head eligibility',
        'dynamic_gate_ga_approvals' => 'Requires active GA Approver eligibility',
        'inactive_account' => 'Inactive',
    ],

    'stats' => [
        'allowed' => 'Allowed',
        'denied' => 'Denied',
        'inherited' => 'Inherited',
        'override_allow' => 'Override Allow',
        'override_deny' => 'Override Deny',
    ],

    'status_bar' => [
        'ready' => 'Ready',
        'modified' => 'Modified (:count pending)',
        'saving' => 'Saving changes...',
        'loading' => 'Loading access matrix...',
        'last_saved' => 'Last saved: :time by :actor',
        'never_saved' => 'Baseline defaults active',
    ],

    'empty' => [
        'select_target' => 'Select a role or account from the left pane to inspect and manage its menu access.',
        'no_roles_match' => 'No roles match your search.',
        'no_users_match' => 'No accounts match the current search and filter.',
        'no_menus_match' => 'No menu items match the current search or filter.',
        'no_scopes' => 'This supplier account has no assigned portal scope yet.',
        'no_audit_logs' => 'No menu access changes have been recorded yet.',
        'no_audit_logs_hint' => 'Role baseline updates, per-account overrides, and resets will appear here automatically.',
    ],

    'confirm' => [
        'unsaved_title' => 'Discard unsaved changes?',
        'unsaved_text' => 'You have :count unsaved change(s). Switching now will discard them.',
        'unsaved_confirm' => 'Discard & Switch',
        'unsaved_cancel' => 'Stay Here',
        'reset_title' => 'Reset overrides to role default?',
        'reset_text' => 'All custom Allow/Deny overrides for :name will be removed and replaced by their role baseline.',
        'reset_confirm' => 'Reset Overrides',
        'save_title' => 'Save menu access changes?',
        'save_role_text' => 'Apply :count change(s) to the :target role baseline. Affected users will see updated menus immediately.',
        'save_user_text' => 'Apply :count override change(s) to :target. Changes take effect immediately.',
        'save_confirm' => 'Save Changes',
        'cancel' => 'Cancel',
    ],

    'feedback' => [
        'role_saved' => 'Role menu access updated (:count change(s) saved).',
        'user_saved' => 'Account menu overrides updated (:count change(s) saved).',
        'user_reset' => 'Account overrides reset to role default (:count override(s) cleared).',
        'no_changes' => 'No changes to save.',
        'load_error' => 'Failed to load menu access data. Please retry.',
        'save_error' => 'Failed to save menu access changes.',
    ],

    'audit' => [
        'title' => 'Menu Access Audit History',
        'subtitle_role' => 'Recent changes for role: :target',
        'subtitle_user' => 'Recent changes for account: :target',
        'subtitle_all' => 'Recent menu access changes across all roles and accounts',
        'scope_current' => 'Current Selection',
        'scope_all' => 'All Changes',
        'entries_count' => ':count entry|:count entries',
        'action_role_updated' => 'Role Baseline Updated',
        'action_user_overrides_updated' => 'Account Overrides Updated',
        'action_user_overrides_reset' => 'Account Overrides Reset',
        'columns' => [
            'when' => 'Timestamp',
            'actor' => 'Changed By',
            'target' => 'Target',
            'action' => 'Action',
            'changes' => 'Changes',
        ],
    ],

    'errors' => [
        'route_forbidden' => 'You do not have menu access permission for this page.',
        'invalid_profile' => 'The selected role profile is invalid.',
        'invalid_menu_for_profile' => 'One or more menu items do not belong to the selected role profile.',
        'invalid_menu_for_user' => 'One or more menu items do not belong to this account profile.',
        'invalid_override_effect' => 'Override effect must be inherit, allow, or deny.',
        'admin_lockout_forbidden' => 'Anti-lockout protection: Admin Dashboard and Menu Access Management must remain enabled for Admin.',
        'version_conflict' => 'Permissions were modified by another session. Reloaded latest data so you can review before saving.',
    ],

    'no_access_page' => [
        'title' => 'No Portal Menus Available',
        'description' => 'Your account currently has no active menu access assigned in this portal context.',
        'help' => 'Please contact your system administrator to request menu access. You may still manage your profile or sign out below.',
    ],

    'aria' => [
        'workspace' => 'Menu access management workspace',
        'splitter' => 'Resize role and account list panel',
        'left_pane' => 'Role and account selector',
        'right_pane' => 'Hierarchical menu access tree',
        'tree' => 'Menu access hierarchy',
        'toggle_branch' => 'Toggle :label branch',
        'role_checkbox' => 'Allow access to :label',
        'group_checkbox' => 'Toggle all items under :label',
        'user_effect_group' => 'Access mode for :label',
        'locked_hint' => 'Required for system administration and cannot be disabled.',
        'status_filter' => 'Filter menus by access status',
        'audit_scope' => 'Audit history scope',
        'announced_expanded_all' => 'Expanded all menu branches.',
        'announced_collapsed_all' => 'Collapsed all menu branches.',
        'announced_allowed_all' => 'Marked all unlockable menus as allowed.',
        'announced_denied_all' => 'Marked all unlockable menus as denied.',
        'announced_discarded' => 'Discarded unsaved changes.',
    ],
];

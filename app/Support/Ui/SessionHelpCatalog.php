<?php

namespace App\Support\Ui;

/**
 * Contextual session help descriptions indexed by WorkspaceShell module key.
 * All copy comes from paired lang/{en,id}/shell_chrome.php keys.
 */
final class SessionHelpCatalog
{
    /** @var list<string> */
    private const MODULE_KEYS = [
        'shortcuts',
        'dashboard',
        'requisitions',
        'quotations',
        'comparison',
        'purchase-orders',
        'shipments',
        'inspections',
        'claims',
        'invoices',
        'master-invoices',
        'local-procurement',
        'drp-supplier',
        'drp-ga',
        'drp-paid',
        'payment-vouchers',
        'ga-claims',
        'vendor-master',
        'vendor-profile',
        'supplier-audits',
        'conversations',
        'exports',
        'announcements',
        'profile',
    ];

    /**
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        $items = [
            '_default' => __('shell_chrome.help.modules._default'),
        ];

        foreach (self::MODULE_KEYS as $key) {
            $items[$key] = __('shell_chrome.help.modules.'.$key);
        }

        return $items;
    }
}


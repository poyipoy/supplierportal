<?php

namespace App\Support\Ui;

/**
 * Class strings for the server-rendered tab nav (AdasiServerTabs, `data-server-tabs-nav`).
 *
 * Card surface: the existing segmented pill bar, returned unchanged from the caller's literal
 * so flag-off markup stays byte-identical. Flush surface: an Infor LN underline strip that matches
 * `x-ui.tab-list` (selected = 2px primary underline + bold + on-surface text, keyed on
 * aria-current="page", so the state is not carried by colour alone).
 */
final class ServerTabNav
{
    public const FLUSH_NAV = 'ui-server-tab-nav ui-tab-strip ui-tab-strip-host ui-flush-edge tw:flex tw:w-full tw:min-w-0 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface';

    public const FLUSH_LINK = 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:shrink-0 tw:items-center tw:justify-center tw:gap-2 tw:border-0 tw:border-b-2 tw:border-solid tw:border-transparent tw:px-3 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:text-on-surface tw:not-aria-[current=page]:hover:border-outline tw:aria-[current=page]:border-primary tw:aria-[current=page]:font-bold tw:aria-[current=page]:text-on-surface';

    /** Selected-tab treatment for a count badge inside a flush link (the link has no fill there). */
    public const FLUSH_COUNT_SELECTED = 'tw:group-aria-[current=page]:bg-primary tw:group-aria-[current=page]:text-primary-foreground';

    private const CARD_COUNT_SELECTED = ['tw:group-aria-[current=page]:bg-primary-foreground', 'tw:group-aria-[current=page]:text-primary'];

    public static function linkClass(string $cardClass): string
    {
        return Surface::flush() ? self::FLUSH_LINK : $cardClass;
    }

    public static function countClass(string $cardClass): string
    {
        if (! Surface::flush()) {
            return $cardClass;
        }

        $base = trim((string) preg_replace('/\s+/', ' ', str_replace(self::CARD_COUNT_SELECTED, '', $cardClass)));

        return $base.' '.self::FLUSH_COUNT_SELECTED;
    }
}

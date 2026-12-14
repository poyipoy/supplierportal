<?php

namespace App\Support\Ui;

/**
 * Class strings for the server-rendered tab nav (AdasiServerTabs, `data-server-tabs-nav`).
 *
 * Card surface: the existing segmented pill bar, returned unchanged from the caller's literal
 * so flag-off markup stays byte-identical. Flush surface: an Infor LN underline strip that matches
 * `x-ui.tab-list` (selected = 2.5px primary underline + bold + on-surface text, keyed on
 * aria-current="page", so the state is not carried by colour alone).
 */
final class ServerTabNav
{
    public const FLUSH_NAV = 'ui-server-tab-nav ui-tab-strip ui-tab-strip-host ui-flush-edge tw:flex tw:w-full tw:min-w-0 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface';

    /** Embedded strip (e.g. MMT satellite pane) where the outer container already owns inline padding. */
    public const FLUSH_EMBEDDED_NAV = 'ui-server-tab-nav ui-tab-strip tw:flex tw:min-w-0 tw:flex-1 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface';

    public const FLUSH_LINK = 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[2.625rem] tw:pointer-coarse:min-h-[3.125rem] tw:shrink-0 tw:items-center tw:justify-center tw:gap-2.5 tw:border-0 tw:border-b-[2.5px] tw:border-solid tw:border-transparent tw:px-[0.9375rem] tw:py-[0.4375rem] tw:text-[0.9375rem] tw:leading-tight tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:text-on-surface tw:not-aria-[current=page]:hover:border-outline tw:aria-[current=page]:border-primary tw:aria-[current=page]:font-bold tw:aria-[current=page]:text-on-surface';

    /** Enlarged (+24% net) count badge sizing for flush underline tabs. */
    public const FLUSH_COUNT_SIZE = 'tw:min-w-[1.5625rem] tw:px-[0.4375rem] tw:py-[0.125rem] tw:text-[0.9375rem] tw:leading-none';

    /** Selected-tab treatment for a count badge inside a flush link (the link has no fill there). */
    public const FLUSH_COUNT_SELECTED = 'tw:group-aria-[current=page]:bg-primary tw:group-aria-[current=page]:text-primary-foreground';

    private const CARD_COUNT_SELECTED = ['tw:group-aria-[current=page]:bg-primary-foreground', 'tw:group-aria-[current=page]:text-primary'];

    private const CARD_COUNT_SIZE = ['tw:min-w-5', 'tw:px-1.5', 'tw:px-2', 'tw:py-0.5', 'tw:text-ui-xs', 'tw:leading-none'];

    public static function linkClass(string $cardClass): string
    {
        return Surface::flush() ? self::FLUSH_LINK : $cardClass;
    }

    public static function countClass(string $cardClass): string
    {
        if (! Surface::flush()) {
            return $cardClass;
        }

        $stripped = str_replace([...self::CARD_COUNT_SELECTED, ...self::CARD_COUNT_SIZE], '', $cardClass);
        $base = trim((string) preg_replace('/\s+/', ' ', $stripped));

        return $base.' '.self::FLUSH_COUNT_SIZE.' '.self::FLUSH_COUNT_SELECTED;
    }
}

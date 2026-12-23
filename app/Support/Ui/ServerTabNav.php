<?php

namespace App\Support\Ui;

/**
 * Class strings for the server-rendered tab nav (AdasiServerTabs, `data-server-tabs-nav`).
 *
 * Card surface: the existing segmented pill bar, returned unchanged from the caller's literal
 * so flag-off markup stays byte-identical. Flush surface: an Infor LN underline strip that matches
 * `x-ui.tab-list` (selected = 2px primary underline + primary text + semibold weight, keyed on
 * aria-current="page", so the state is not carried by colour alone).
 */
final class ServerTabNav
{
    public const FLUSH_NAV = 'ui-server-tab-nav ui-tab-strip ui-tab-strip-host ui-flush-edge tw:flex tw:w-full tw:min-w-0 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface';

    /** Embedded strip (e.g. MMT satellite pane) where the outer container already owns inline padding. */
    public const FLUSH_EMBEDDED_NAV = 'ui-server-tab-nav ui-tab-strip tw:flex tw:min-w-0 tw:flex-1 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface';

    public const FLUSH_LINK = 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[2.5rem] tw:pointer-coarse:min-h-[3rem] tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:gap-1.5 tw:whitespace-nowrap tw:border-0 tw:border-b-2 tw:border-solid tw:border-transparent tw:px-3 tw:py-2 tw:text-[0.875rem] tw:leading-tight tw:font-normal tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:text-on-surface tw:not-aria-[current=page]:hover:border-outline tw:aria-[current=page]:border-primary tw:aria-[current=page]:font-semibold';

    /** Quiet inline tabular count sizing for flush underline tabs (styled in flush/components.css). */
    public const FLUSH_COUNT_SIZE = 'ui-tab-strip__count tw:text-ui-xs tw:leading-none';

    /** Selected-tab treatment for a count inside a flush link. */
    public const FLUSH_COUNT_SELECTED = 'ui-tab-strip__count--selected tw:group-aria-[current=page]:font-semibold';

    private const CARD_COUNT_SELECTED = ['tw:group-aria-[current=page]:bg-primary-foreground', 'tw:group-aria-[current=page]:text-primary'];

    private const CARD_COUNT_SIZE = ['tw:min-w-5', 'tw:px-1.5', 'tw:px-2', 'tw:py-0.5', 'tw:text-ui-xs', 'tw:leading-none', 'tw:font-bold', 'tw:rounded-full'];

    private const CARD_COUNT_NEUTRAL_BG = ['tw:bg-surface-container-high', 'tw:bg-surface-container', 'tw:bg-surface-high', 'tw:bg-surface'];

    public static function linkClass(string $cardClass): string
    {
        return Surface::flush() ? self::FLUSH_LINK : $cardClass;
    }

    public static function countClass(string $cardClass): string
    {
        if (! Surface::flush()) {
            return $cardClass;
        }

        $isNeutral = str_contains($cardClass, 'ui-tab-strip__count--neutral')
            || (bool) preg_match('/\btw:bg-surface(?:-(?:container(?:-high)?|high))?(?=\s|$)/', $cardClass);
        $strip = [...self::CARD_COUNT_SELECTED, ...self::CARD_COUNT_SIZE];
        if ($isNeutral) {
            $strip = [...$strip, ...self::CARD_COUNT_NEUTRAL_BG];
        }
        $stripped = str_replace($strip, '', $cardClass);
        $base = trim((string) preg_replace('/\s+/', ' ', $stripped));
        $toneClass = ($isNeutral && ! str_contains($base, 'ui-tab-strip__count--neutral'))
            ? ' ui-tab-strip__count--neutral'
            : '';

        return $base.$toneClass.' '.self::FLUSH_COUNT_SIZE.' '.self::FLUSH_COUNT_SELECTED;
    }
}

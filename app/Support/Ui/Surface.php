<?php

namespace App\Support\Ui;

/**
 * Single source of truth for the page surface mode.
 *
 * "flush" renders pages edge-to-edge inside the workspace panel, the way an
 * Infor LN UI session sits in its application panel. "card" is the previous
 * layout (cards on a grey canvas). Components branch their markup on
 * {@see self::flush()} so the card branch stays byte-identical; CSS only
 * targets html[data-surface="flush"], which layouts.app sets from
 * {@see self::attribute()}. Auth, guest and public-document layouts never set
 * the attribute, so they keep their own design.
 */
final class Surface
{
    public const FLUSH = 'flush';

    public const CARD = 'card';

    public static function flush(): bool
    {
        return (bool) config('ui.flush_layout.enabled', true);
    }

    public static function attribute(): string
    {
        return self::flush() ? self::FLUSH : self::CARD;
    }
}

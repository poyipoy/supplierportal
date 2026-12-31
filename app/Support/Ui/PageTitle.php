<?php

namespace App\Support\Ui;

final class PageTitle
{
    public const PRODUCT = 'ADASI Supplier Portal';

    /** The page's own name: views end it with the product in several spellings ("- ADASI", "| ADASI Portal", "- Portal ADASI"). */
    public static function name(string $title): string
    {
        return trim((string) preg_replace(
            '/(?:^|\s*[–|-]\s*)(?:Portal\s+ADASI|ADASI(?:\s+Supplier)?(?:\s+Portal)?)$/iu',
            '',
            trim(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        ));
    }

    /** The browser tab text: "Page – ADASI Supplier Portal", with the product exactly once. */
    public static function document(string $title): string
    {
        $name = self::name($title);

        return $name === '' ? self::PRODUCT : $name.' – '.self::PRODUCT;
    }
}

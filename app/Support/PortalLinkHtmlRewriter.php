<?php

namespace App\Support;

use App\Models\User;

final class PortalLinkHtmlRewriter
{
    /**
     * Rewrite eligible same-origin `<a href="...">` attributes in rendered HTML into canonical
     * Infor-style context URLs (`session` or `resource`) while skipping raw-text blocks and
     * Alpine/dynamic bindings (`:href`, `x-bind:href`, `data-href`).
     */
    public static function rewriteHtml(
        string $html,
        User $user,
        ?string $activeSupplierScope,
        string $origin,
        string $basePath = ''
    ): string {
        if ($html === '' || (stripos($html, '<a') === false)) {
            return $html;
        }

        $normalizedOrigin = strtolower(rtrim($origin, '/'));
        $options = ['basePath' => $basePath];

        $rewritten = preg_replace_callback(
            '/(<(?:script|style|textarea)\b[^>]*>.*?<\/(?:script|style|textarea)>)|(<a\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>)/is',
            static function (array $matches) use ($user, $activeSupplierScope, $normalizedOrigin, $options): string {
                // Group 1 is a raw-text element (<script>, <style>, <textarea>) — never modify.
                if (isset($matches[1]) && $matches[1] !== '') {
                    return $matches[1];
                }

                $anchorTag = $matches[2] ?? '';
                if ($anchorTag === '' || preg_match('/\bdata-no-link-projection\b/i', $anchorTag) === 1) {
                    return $anchorTag;
                }

                return self::rewriteAnchorTag($anchorTag, $user, $activeSupplierScope, $normalizedOrigin, $options);
            },
            $html
        );

        return is_string($rewritten) ? $rewritten : $html;
    }

    /**
     * @param  array{basePath: string}  $options
     */
    private static function rewriteAnchorTag(
        string $anchorTag,
        User $user,
        ?string $activeSupplierScope,
        string $normalizedOrigin,
        array $options
    ): string {
        $result = preg_replace_callback(
            '/(?<=[\s])(href\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')/i',
            static function (array $m) use ($user, $activeSupplierScope, $normalizedOrigin, $options): string {
                $prefix = $m[1];
                $isDoubleQuoted = isset($m[2]) && ($m[0][strlen($prefix)] ?? '"') === '"';
                $rawAttr = $isDoubleQuoted ? $m[2] : ($m[3] ?? '');
                $quote = $isDoubleQuoted ? '"' : "'";

                $decodedHref = trim(html_entity_decode($rawAttr, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($decodedHref === '' || str_starts_with($decodedHref, '#') || str_starts_with($decodedHref, '//')) {
                    return $m[0];
                }

                if (
                    str_contains($decodedHref, 'signature=')
                    || str_contains($decodedHref, 'favoriteContext=')
                    || preg_match('/\A(?:javascript|mailto|tel|blob|data):/i', $decodedHref) === 1
                ) {
                    return $m[0];
                }

                $candidate = null;
                if (preg_match('/\Ahttps?:\/\//i', $decodedHref) === 1) {
                    $parsed = parse_url($decodedHref);
                    if (! is_array($parsed) || ! isset($parsed['scheme'], $parsed['host'])) {
                        return $m[0];
                    }
                    $hrefOrigin = strtolower(
                        $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '')
                    );
                    if ($hrefOrigin !== $normalizedOrigin) {
                        return $m[0];
                    }
                    $candidate = $decodedHref;
                } elseif (str_starts_with($decodedHref, '/')) {
                    $candidate = $decodedHref;
                } else {
                    return $m[0];
                }

                $projected = PortalContextCodec::projectAny($candidate, $user, $activeSupplierScope, $options);
                if ($projected === null) {
                    return $m[0];
                }

                $encoded = htmlspecialchars($projected, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return $prefix.$quote.$encoded.$quote;
            },
            $anchorTag,
            1
        );

        return is_string($result) ? $result : $anchorTag;
    }
}

<?php

namespace App\Support\Analytics;

use Illuminate\Support\Facades\Cache;

/**
 * CACHE_STORE=file safe integer-versioned cache helper (no Redis tags).
 * Only pass whitelisted enum parameters in $params to keep cPanel inode count bounded.
 */
final class AnalyticsCacheVersion
{
    public static function current(string $domain): int
    {
        $key = self::versionKey($domain);
        $value = Cache::get($key);

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        Cache::forever($key, 1);

        return 1;
    }

    public static function bump(string $domain): int
    {
        $key = self::versionKey($domain);
        if (! Cache::has($key)) {
            Cache::forever($key, 2);

            return 2;
        }

        return (int) Cache::increment($key);
    }

    /**
     * @param  array<string,scalar|null>  $params
     */
    public static function remember(string $domain, array $params, int $ttlSeconds, callable $resolver): mixed
    {
        $params['__locale'] = app()->getLocale();
        ksort($params);
        $version = self::current($domain);
        $digest = sha1(json_encode($params, JSON_THROW_ON_ERROR));
        $cacheKey = "analytics:{$domain}:v{$version}:{$digest}";

        return Cache::remember($cacheKey, max(30, $ttlSeconds), $resolver);
    }

    /**
     * Like remember(), but avoids writing empty results to CACHE_STORE=file for free-text query keys.
     *
     * @param  array<string,scalar|null>  $params
     */
    public static function rememberWhen(
        string $domain,
        array $params,
        int $ttlSeconds,
        callable $resolver,
        callable $shouldCache,
    ): mixed {
        $params['__locale'] = app()->getLocale();
        ksort($params);
        $version = self::current($domain);
        $digest = sha1(json_encode($params, JSON_THROW_ON_ERROR));
        $cacheKey = "analytics:{$domain}:v{$version}:{$digest}";

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $value = $resolver();
        if ($shouldCache($value)) {
            Cache::put($cacheKey, $value, max(30, $ttlSeconds));
        }

        return $value;
    }

    private static function versionKey(string $domain): string
    {
        return "analytics:v:{$domain}";
    }
}

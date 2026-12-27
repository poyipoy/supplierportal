<?php

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Vinkla\Hashids\Facades\Hashids;
use WeakReference;

final class HashidCodec
{
    private const MAX_ENCODE_CACHE_PER_BUCKET = 4096;

    /** @var WeakReference<Container>|null */
    private static ?WeakReference $configContainer = null;

    private static ?ConfigRepository $configRepo = null;

    /** @var array<string, array{signature: string, values: array<int, string>}> */
    private static array $encodeCache = [];

    public static function encode(int $id): string
    {
        $container = Container::getInstance();
        if (self::$configContainer?->get() !== $container || self::$configRepo === null) {
            self::$configContainer = WeakReference::create($container);
            self::$configRepo = $container->make('config');
            self::$encodeCache = [];
        }

        $all = self::$configRepo->all();
        $connection = ! empty($all['portal_urls']['long_hashids']['enabled']) ? 'long' : 'main';
        $cfg = $all['hashids']['connections'][$connection] ?? null;
        $signature = is_array($cfg)
            ? ($cfg['salt'] ?? '').'|'.($cfg['length'] ?? '').'|'.($cfg['alphabet'] ?? '')
            : '';

        $bucket = self::$encodeCache[$connection] ?? null;
        if ($bucket !== null && $bucket['signature'] === $signature) {
            if (isset($bucket['values'][$id])) {
                return $bucket['values'][$id];
            }
            if (count($bucket['values']) >= self::MAX_ENCODE_CACHE_PER_BUCKET) {
                self::$encodeCache[$connection]['values'] = [];
            }
        } else {
            self::$encodeCache[$connection] = ['signature' => $signature, 'values' => []];
        }

        return self::$encodeCache[$connection]['values'][$id] = Hashids::connection($connection)->encode($id);
    }

    public static function clearMemo(): void
    {
        self::$configContainer = null;
        self::$configRepo = null;
        self::$encodeCache = [];
    }

    public static function decode(string $hash): ?int
    {
        if ($hash === '' || ctype_digit($hash)) {
            return null;
        }

        foreach (array_unique([self::activeConnection(), 'main', 'long']) as $name) {
            $connection = Hashids::connection($name);
            $decoded = $connection->decode($hash);
            $id = count($decoded) === 1 ? $decoded[0] : null;
            if (is_int($id) && $id > 0 && $connection->encode($id) === $hash) {
                return $id;
            }
        }

        return null;
    }

    public static function isCanonical(string $hash): bool
    {
        $id = self::decode($hash);

        return $id !== null && self::encode($id) === $hash;
    }

    private static function activeConnection(): string
    {
        return config('portal_urls.long_hashids.enabled', false) ? 'long' : 'main';
    }
}

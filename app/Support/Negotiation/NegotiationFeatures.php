<?php

namespace App\Support\Negotiation;

/**
 * Single reader for negotiation workspace configuration and audit key settings.
 */
final class NegotiationFeatures
{
    public static function workspaceEnabled(): bool
    {
        return (bool) config('negotiation.workspace_enabled', false);
    }

    public static function counterOfferEnabled(): bool
    {
        return (bool) config('negotiation.counter_offer_enabled', false);
    }

    public static function realtimeSignalEnabled(): bool
    {
        return (bool) config('negotiation.realtime_signal_enabled', true);
    }

    /**
     * Public client-safe broadcaster config for Echo (never returns secrets or app_id).
     *
     * @return array<string, mixed>|null
     */
    public static function realtimeTransportConfig(): ?array
    {
        $driver = strtolower(trim((string) config('broadcasting.default', 'null')));
        $connection = config("broadcasting.connections.{$driver}", []);

        if (! is_array($connection)) {
            return null;
        }

        $key = self::nonPlaceholderValue($connection['key'] ?? null);
        $options = is_array($connection['options'] ?? null) ? $connection['options'] : [];

        if ($driver === 'pusher') {
            $cluster = self::nonPlaceholderValue($options['cluster'] ?? null);
            if ($key === null || $cluster === null) {
                return null;
            }

            return [
                'broadcaster' => 'pusher',
                'key' => $key,
                'cluster' => $cluster,
                'forceTLS' => true,
            ];
        }

        if ($driver === 'reverb') {
            $host = self::nonPlaceholderValue($options['host'] ?? null);
            if ($key === null || $host === null) {
                return null;
            }

            $port = (int) ($options['port'] ?? 443);
            $forceTls = array_key_exists('useTLS', $options)
                ? (bool) $options['useTLS']
                : (strtolower((string) ($options['scheme'] ?? 'https')) === 'https');

            return [
                'broadcaster' => 'reverb',
                'key' => $key,
                'wsHost' => $host,
                'wsPort' => $port > 0 ? $port : 443,
                'wssPort' => $port > 0 ? $port : 443,
                'forceTLS' => $forceTls,
            ];
        }

        return null;
    }

    public static function realtimeClientReady(): bool
    {
        return self::realtimeSignalEnabled() && self::realtimeTransportConfig() !== null;
    }

    private static function nonPlaceholderValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || str_starts_with(strtoupper($trimmed), 'CHANGE_ME')) {
            return null;
        }

        return $trimmed;
    }

    public static function defaultResponseDays(): int
    {
        return max(1, (int) config('negotiation.default_response_days', 3));
    }

    public static function queue(): string
    {
        $queue = trim((string) config('negotiation.queue', 'default'));

        return $queue !== '' ? $queue : 'default';
    }

    public static function auditKey(): string
    {
        return trim((string) config('negotiation.audit.key', ''));
    }

    public static function auditKeyId(): string
    {
        return trim((string) config('negotiation.audit.key_id', ''));
    }

    /**
     * @return array<string, string>
     */
    public static function auditKeyRing(): array
    {
        $ring = [];
        $previous = config('negotiation.audit.previous_keys', []);

        if (is_string($previous) && trim($previous) !== '') {
            $trimmed = trim($previous);
            if (str_starts_with($trimmed, '{')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $previous = $decoded;
                }
            } else {
                $parsed = [];
                foreach (explode(',', $trimmed) as $entry) {
                    if (str_contains($entry, ':')) {
                        [$entryId, $entryKey] = explode(':', $entry, 2);
                        $parsed[trim($entryId)] = trim($entryKey);
                    }
                }
                $previous = $parsed;
            }
        }

        if (is_array($previous)) {
            foreach ($previous as $id => $secret) {
                $normalizedId = trim((string) $id);
                $normalizedSecret = trim((string) $secret);
                if ($normalizedId !== '' && $normalizedSecret !== '') {
                    $ring[$normalizedId] = $normalizedSecret;
                }
            }
        }

        $activeId = self::auditKeyId();
        $activeKey = self::auditKey();
        if ($activeId !== '' && $activeKey !== '') {
            $ring[$activeId] = $activeKey;
        }

        return $ring;
    }

    public static function hasValidAuditConfiguration(): bool
    {
        $key = self::auditKey();
        $keyId = self::auditKeyId();

        if ($key === '' || $keyId === '' || strlen($keyId) > 32) {
            return false;
        }

        if (app()->environment('production')) {
            if (strlen(trim($key)) < 32) {
                return false;
            }
            $lowerKey = strtolower($key);
            if (preg_match('/^(?:change[ _-]?me|your[ _-]|synthetic-|negotiation-test-)/', $lowerKey) === 1) {
                return false;
            }
        }

        return true;
    }
}

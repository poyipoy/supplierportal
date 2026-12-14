<?php

namespace App\Support\Queue;

/**
 * Exponential retry delays with jitter, computed once when a job is
 * dispatched (Laravel stores the result in the payload). Jitter spreads jobs
 * that failed together, so their retries do not arrive in lockstep.
 */
final class RetryBackoff
{
    /**
     * @return list<int> one delay in seconds per retry, never decreasing
     */
    public static function delays(int $retries): array
    {
        $config = (array) config('queue.reliability.backoff', []);
        $base = max(1, (int) ($config['base_seconds'] ?? 30));
        $multiplier = max(1.0, (float) ($config['multiplier'] ?? 4));
        $max = max($base, (int) ($config['max_seconds'] ?? 600));
        $jitter = min(0.5, max(0.0, (float) ($config['jitter'] ?? 0.2)));

        $delays = [];
        $previous = 0;
        for ($retry = 0; $retry < $retries; $retry++) {
            $nominal = min($max, $base * ($multiplier ** $retry));
            $factor = 1 + (random_int(-1000, 1000) / 1000) * $jitter;
            $delay = (int) round(min($max, max(1, $nominal * $factor)));
            $previous = $delays[] = max($previous, $delay);
        }

        return $delays;
    }
}

<?php

namespace App\Services\MenuAccess;

use Illuminate\Support\Str;

/**
 * Index the effective menu rules by literal route name or wildcard prefix.
 * Match specificity, exclusions and equal-score allow precedence are identical
 * to the full rule scan. The index contains only the current permission state.
 */
final class MenuRouteAccessIndex
{
    private array $exact = [];

    private array $prefixes = [];

    private array $namespaces = [];

    private array $unscoped = [];

    /**
     * @param  list<array{allowed: bool, patterns: list<string>, exclude_patterns: list<string>}>  $rules
     */
    public function __construct(array $rules, private readonly bool $defaultAllowed = true)
    {
        foreach ($rules as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                $wildcard = strpos($pattern, '*');
                $candidate = [
                    'allowed' => $rule['allowed'],
                    'exclude' => $rule['exclude_patterns'],
                    'score' => $wildcard === false
                        ? 10000 + strlen($pattern)
                        : strlen(str_replace('*', '', $pattern)),
                    'pattern' => $pattern,
                ];

                if ($wildcard === false) {
                    $this->exact[$pattern][] = $candidate;

                    continue;
                }

                $literal = substr($pattern, 0, $wildcard);
                $lastDot = strrpos($literal, '.');
                if ($lastDot === false) {
                    $this->unscoped[] = $candidate;

                    continue;
                }

                $prefix = substr($literal, 0, $lastDot + 1);
                $namespace = substr($prefix, 0, strpos($prefix, '.') + 1);
                $this->namespaces[$namespace] = true;

                // A literal prefix followed by a single asterisk needs no regex.
                // More general wildcard patterns still use Laravel's matcher.
                if ($literal === $prefix && $wildcard === strlen($pattern) - 1 && mb_check_encoding($literal, 'UTF-8')) {
                    $candidate['pattern'] = null;
                }

                $this->prefixes[$prefix][] = $candidate;
            }
        }
    }

    public function allows(string $routeName): bool
    {
        $matches = $this->exact[$routeName] ?? [];
        $dot = strpos($routeName, '.');

        if ($dot !== false && isset($this->namespaces[substr($routeName, 0, $dot + 1)])) {
            $validUtf8 = mb_check_encoding($routeName, 'UTF-8');
            do {
                $prefix = substr($routeName, 0, $dot + 1);
                foreach ($this->prefixes[$prefix] ?? [] as $candidate) {
                    if ($candidate['pattern'] === null ? $validUtf8 : Str::is($candidate['pattern'], $routeName)) {
                        $matches[] = $candidate;
                    }
                }
                $dot = strpos($routeName, '.', $dot + 1);
            } while ($dot !== false);
        }

        foreach ($this->unscoped as $candidate) {
            if (Str::is($candidate['pattern'], $routeName)) {
                $matches[] = $candidate;
            }
        }

        $bestScore = -1;
        $allowed = $this->defaultAllowed;
        foreach ($matches as $candidate) {
            if ($candidate['exclude'] !== [] && Str::is($candidate['exclude'], $routeName)) {
                continue;
            }
            if ($candidate['score'] > $bestScore) {
                $bestScore = $candidate['score'];
                $allowed = $candidate['allowed'];
            } elseif ($candidate['score'] === $bestScore && $candidate['allowed']) {
                $allowed = true;
            }
        }

        return $allowed;
    }
}

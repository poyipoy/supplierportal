<?php

namespace Tests\Unit\Services;

use App\Services\MenuAccess\MenuRouteAccessIndex;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

final class MenuRouteAccessIndexTest extends TestCase
{
    public function test_index_preserves_the_rule_scan_for_exact_wildcard_and_excluded_routes(): void
    {
        $patterns = [
            '*', 'purchasing.*', 'purchasing.purchase-orders.*', 'purchasing.purchase-orders.show',
            '*.show', 'purchasing.*.show', 'purchasing.purchase*', 'purchasing.*.show*',
            'notes', 'notes.*', 'notes.é.*', 'supplier.*', 'supplier.quotations.index',
        ];
        $routes = [
            'purchasing.purchase-orders.show', 'purchasing.purchase-orders.index', 'purchasing.purchase-orders.',
            'purchasing.purchase-orders.show-extra', 'purchasing.requisitions.show', 'purchasing.other',
            'supplier.quotations.index', 'supplier.claims.show', 'finance.invoices.index',
            'notes', 'notes.', 'notes.é.show', 'notes.'.chr(255), "purchasing.purchase-orders.show\nextra", 'unregistered', '',
        ];

        foreach ([true, false] as $defaultAllowed) {
            foreach ($patterns as $left) {
                foreach ($patterns as $right) {
                    $rules = [
                        ['allowed' => false, 'patterns' => [$left, 'finance.*'], 'exclude_patterns' => ['*.index']],
                        ['allowed' => true, 'patterns' => [$right], 'exclude_patterns' => ['notes.é.show']],
                    ];
                    $index = new MenuRouteAccessIndex($rules, $defaultAllowed);
                    foreach ($routes as $routeName) {
                        $this->assertSame(
                            $this->scanRules($rules, $routeName, $defaultAllowed),
                            $index->allows($routeName),
                            sprintf('Rules %s and %s, route %s', $left, $right, $routeName),
                        );
                    }
                }
            }
        }
    }

    private function scanRules(array $rules, string $routeName, bool $defaultAllowed): bool
    {
        $best = -1;
        $allowed = $defaultAllowed;
        foreach ($rules as $rule) {
            if (Str::is($rule['exclude_patterns'], $routeName)) {
                continue;
            }
            $score = -1;
            foreach ($rule['patterns'] as $pattern) {
                if (Str::is($pattern, $routeName)) {
                    $score = max($score, str_contains($pattern, '*')
                        ? strlen(str_replace('*', '', $pattern))
                        : 10000 + strlen($pattern));
                }
            }
            if ($score < 0) {
                continue;
            }
            if ($score > $best) {
                $best = $score;
                $allowed = $rule['allowed'];
            } elseif ($score === $best && $rule['allowed']) {
                $allowed = true;
            }
        }

        return $allowed;
    }
}

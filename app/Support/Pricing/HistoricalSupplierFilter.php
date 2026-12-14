<?php

namespace App\Support\Pricing;

use App\Models\HistoricalBenchmarkLine;
use App\Models\User;

/**
 * Immutable representation of the Historical Price Comparison supplier filter.
 *
 * A supplier filter targets either a portal supplier account (`User` resolved from a
 * validated hashid) or an external vendor imported solely into `historical_benchmark_lines`
 * (`supplier_id IS NULL`, resolved from a server-verified `ext_<20_hex>` token).
 */
final readonly class HistoricalSupplierFilter
{
    public const TYPE_PORTAL = 'portal';

    public const TYPE_EXTERNAL = 'external';

    public const EXTERNAL_PREFIX = 'ext_';

    /**
     * @param  self::TYPE_PORTAL|self::TYPE_EXTERNAL  $type
     * @param  list<string>  $normalizedPortalNames
     */
    private function __construct(
        public string $type,
        public ?User $user,
        public ?int $userId,
        public string $token,
        public string $displayName,
        public string $normalizedName,
        public array $normalizedPortalNames = [],
    ) {}

    public static function portal(User $user): self
    {
        $user->loadMissing('supplier:id,user_id,company_name');
        $company = trim((string) ($user->supplier?->company_name ?? ''));
        $loginName = trim((string) $user->name);
        $displayName = $company !== '' ? $company : $loginName;

        $normalizedNames = array_values(array_unique(array_filter([
            HistoricalBenchmarkLine::normalizeSupplierName($company),
            HistoricalBenchmarkLine::normalizeSupplierName($loginName),
        ], static fn (string $v): bool => $v !== '')));

        return new self(
            type: self::TYPE_PORTAL,
            user: $user,
            userId: (int) $user->getKey(),
            token: (string) $user->getRouteKey(),
            displayName: $displayName,
            normalizedName: HistoricalBenchmarkLine::normalizeSupplierName($displayName),
            normalizedPortalNames: $normalizedNames,
        );
    }

    public static function external(string $supplierName): self
    {
        $clean = trim($supplierName);

        return new self(
            type: self::TYPE_EXTERNAL,
            user: null,
            userId: null,
            token: self::externalTokenFor($clean),
            displayName: $clean,
            normalizedName: HistoricalBenchmarkLine::normalizeSupplierName($clean),
            normalizedPortalNames: [],
        );
    }

    public static function externalTokenFor(string $supplierName): string
    {
        $normalized = HistoricalBenchmarkLine::normalizeSupplierName($supplierName);

        return self::EXTERNAL_PREFIX.substr(hash('sha256', $normalized), 0, 20);
    }

    public static function isExternalToken(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^ext_[a-f0-9]{20}$/', $value);
    }

    public function isPortal(): bool
    {
        return $this->type === self::TYPE_PORTAL;
    }

    public function isExternal(): bool
    {
        return $this->type === self::TYPE_EXTERNAL;
    }
}


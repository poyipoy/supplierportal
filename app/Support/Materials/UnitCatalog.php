<?php

namespace App\Support\Materials;

use App\Models\LocalGoodsReceipt;

/**
 * Canonical Purchase Requisition & Procurement Unit of Measure (UOM) catalog.
 *
 * Synced with {@see LocalGoodsReceipt::UOMS} and exposed in the Infor LN
 * "Units by Unit Set" zoom lookup (`units`).
 */
final class UnitCatalog
{
    public const DEFAULT_UNIT = 'pcs';

    /**
     * Metadata keyed by canonical lowercase code (`yes`/`no` boolean flags mirror Infor LN Unit Set matrix).
     *
     * @var array<string, array{description: string, inventory: string, order_management: string, manufacturing: string, price: string, storage: string}>
     */
    private const DEFINITIONS = [
        'pcs' => [
            'description' => 'Pcs',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'kg' => [
            'description' => 'Kilogram',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'box' => [
            'description' => 'Box',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'No',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'doz' => [
            'description' => 'Dozen',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'No',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'lbr' => [
            'description' => 'Sheet',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'ltr' => [
            'description' => 'Liter',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'mtr' => [
            'description' => 'Meter',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'rim' => [
            'description' => 'Ream',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'No',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'rol' => [
            'description' => 'Roll',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'No',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'set' => [
            'description' => 'Set',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
        'unt' => [
            'description' => 'Unit',
            'inventory' => 'Yes',
            'order_management' => 'Yes',
            'manufacturing' => 'Yes',
            'price' => 'Yes',
            'storage' => 'Yes',
        ],
    ];

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return LocalGoodsReceipt::UOMS;
    }

    public static function isValid(mixed $value): bool
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return false;
        }

        $clean = strtolower(trim((string) $value));

        return in_array($clean, self::codes(), true);
    }

    public static function normalize(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return self::DEFAULT_UNIT;
        }

        $clean = strtolower(trim((string) $value));

        return in_array($clean, self::codes(), true) ? $clean : self::DEFAULT_UNIT;
    }

    /**
     * @return list<array{
     *     code: string,
     *     description: string,
     *     inventory: string,
     *     order_management: string,
     *     manufacturing: string,
     *     price: string,
     *     storage: string,
     * }>
     */
    public static function all(): array
    {
        $items = [];
        foreach (self::codes() as $code) {
            $meta = self::DEFINITIONS[$code] ?? [
                'description' => strtoupper($code),
                'inventory' => 'Yes',
                'order_management' => 'Yes',
                'manufacturing' => 'Yes',
                'price' => 'Yes',
                'storage' => 'Yes',
            ];
            $items[] = [
                'code' => $code,
                'description' => $meta['description'],
                'inventory' => $meta['inventory'],
                'order_management' => $meta['order_management'],
                'manufacturing' => $meta['manufacturing'],
                'price' => $meta['price'],
                'storage' => $meta['storage'],
            ];
        }

        return $items;
    }
}

<?php

namespace Tests\Support;

/** Complete daftar nominatif input for Entertainment Sales claims in tests. */
trait GaNominativeFixtures
{
    /**
     * @return array{entertainment: array<string, string>, relations: list<array<string, string>>}
     */
    protected function nominativePayload(): array
    {
        return [
            'entertainment' => [
                'given_on' => '2026-11-12',
                'type' => 'meal',
                'venue_name' => 'Restoran Nusantara Rasa',
                'venue_address' => 'Jl. Jenderal Sudirman Kav. 52, Jakarta Selatan',
                'business_purpose' => 'Negosiasi perpanjangan kontrak supply 2027',
                'internal_participants' => 'Rina Wulandari',
            ],
            'relations' => [
                ['name' => 'Budi Santoso', 'position' => 'Purchasing Manager', 'company' => 'PT Contoh Maju Otomotif', 'business_type' => 'Manufaktur komponen otomotif'],
            ],
        ];
    }
}

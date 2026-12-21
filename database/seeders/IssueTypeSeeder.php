<?php

namespace Database\Seeders;

use App\Models\IssueType;
use Illuminate\Database\Seeder;

class IssueTypeSeeder extends Seeder
{
    /** @var array<string, string> code => name shown to customers */
    private const TYPES = [
        'returned_breakages' => 'Returned breakages',
        'un_served' => 'Un-served',
        'wrong_sku_delivered' => 'Wrong SKU delivered',
        'underweight' => 'Underweight',
        'others' => 'Others',
    ];

    /**
     * Safe to run twice: only missing types are added, so an admin's rename or deactivation stays.
     */
    public function run(): void
    {
        foreach (self::TYPES as $code => $name) {
            IssueType::firstOrCreate(['code' => $code], ['name' => $name, 'is_active' => true]);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\ReturnReason;
use Illuminate\Database\Seeder;

class ReturnReasonSeeder extends Seeder
{
    /** @var array<string, string> code => the remark, at most 60 characters. Staff can edit the text before sending. */
    private const REASONS = [
        'photo_blurred' => 'The photo is blurred. Please send a clearer one.',
        'dr_unreadable' => "The DR number can't be read. Please send a clearer copy.",
        'quantity_vs_photo' => "The quantity doesn't match the photo. Please check it.",
        'email_mismatch' => "This isn't the email used in Shopify. Please correct it.",
        'dr_quantity' => 'The DR shows a different quantity.',
        'date_mismatch' => "The delivery date doesn't match the DR.",
        'no_delivery' => 'No delivery found for this DR.',
    ];

    /**
     * Safe to run twice: only missing reasons are added, so an admin's rename or deactivation stays.
     */
    public function run(): void
    {
        foreach (self::REASONS as $code => $name) {
            ReturnReason::firstOrCreate(['code' => $code], ['name' => $name, 'is_active' => true]);
        }
        ReturnReason::forgetCached();
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Values admins change without code. Money is stored as a decimal string, never a number.
 */
#[Fillable(['key', 'value', 'updated_by'])]
class Setting extends Model
{
    const CREATED_AT = null;

    /**
     * Starting values, key => value (the seeder adds the missing ones; a job falls back to them).
     * Peso amounts are decimal strings, never floats.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        // the system approves a claim that matches BOS (docs/rules.md, Requests); off: a person approves every claim
        'auto_approve_on' => true,
        'auto_approve_limit' => '0.00',
        // no voucher above this is approved, by a person or the system; and the most pieces one filed request may claim (QA-13)
        'max_voucher_amount' => '20000.00',
        'max_claim_pcs' => 3000,
        // Vouchers, "Needs a look": a Ready voucher at or above this amount is flagged until an admin marks it as checked
        'voucher_flag_amount' => '20000.00',
        'returned_reminder_days' => 14,
        // BOS check (docs/rules.md, BOS): the price-per-piece guard, and when waiting claims are rechecked
        'bos_price_check_on' => true,
        'bos_max_price_per_pc' => '50.00',
        'bos_recheck_times' => ['08:00', '13:00'],
        'bos_recheck_days' => 7,
        // how long an emailed invite or password-reset link works (docs/rules.md, Users)
        'invite_valid_days' => 7,
        // Forgot password (docs/rules.md, Users): how long the emailed code works, the wrong tries it allows, the wait before a new one, codes per email per hour
        'reset_code_minutes' => 10,
        'reset_code_tries' => 5,
        'reset_resend_seconds' => 60,
        'reset_codes_per_hour' => 3,
        // the bell (docs/rules.md, Notifications): how often every open screen looks for new notifications
        'notifications_poll_seconds' => 30,
        // Old Google Sheet sync (docs/rules.md, Old data import): off until the user turns it on
        'sheet_sync_on' => false,
        // and back: what Vouchify does on a Google Form request is written to its row (docs/pilot.md); off until tried on a copy
        'sheet_two_way_on' => false,
        // Shopify order copy for the customer's Orders page (docs/rules.md, Orders): on, and how long to wait between runs
        'orders_sync_on' => true,
        'orders_sync_minutes' => 60,
        // how far back the order copy reaches (slice 34h): months, or every order Shopify has (needs read_all_orders past 60 days)
        'orders_history_months' => 3,
        'orders_history_all' => false,
        // the DRs behind each shipped order, from the BOS remittance API (slice 34c, docs/rules.md, Orders): on
        'drs_sync_on' => true,
        // the customer's Orders page (docs/rules.md, Orders): how long after an order ships Report a problem shows; off = no limit
        'report_window_on' => true,
        'report_window_days' => 7,
        // customer preview (docs/rules.md, Customer preview): off until an admin turns it on; the tester account and the customer it shows
        'preview_on' => false,
        'preview_tester' => 'systembfpartner@bvapcloud.com',
        'preview_customer' => '',
        // test email (docs/rules.md, Test email): while on, every email goes to this one address instead. Off until an admin turns it on
        'test_mail_on' => false,
        'test_mail_to' => '',
    ];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}

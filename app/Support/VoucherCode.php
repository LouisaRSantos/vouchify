<?php

namespace App\Support;

/**
 * The Shopify code of a DR (docs/rules.md, Vouchers): the site letters, then the DR's number padded to 6 digits.
 * MADBDR0000004902 -> MAD004902. One DR gives one code, and two DRs never give the same one.
 */
final class VoucherCode
{
    /** Null when the DR has no usable number, so no code can be made. */
    public static function forDr(string $dr): ?string
    {
        // Letters, then "BDR" or "DR", then the number. A bare DR0000004280 has no site letters: it keeps "DR".
        if (! preg_match('/^([A-Z]*?)B?DR(\d+)$/', strtoupper(trim($dr)), $m)) {
            return null;
        }

        $digits = ltrim($m[2], '0');

        return $digits === '' ? null : ($m[1] === '' ? 'DR' : $m[1]).str_pad($digits, 6, '0', STR_PAD_LEFT);
    }

    /**
     * The delivery a DR names, however it is written (QA-04): its code, so MADBDR0000037690, MADBDR37690 and MADDR37690 are one
     * delivery; a DR with no code is itself, without spaces. A customer claim keeps it as `dr_key`, and as `customer_dr` while it holds the delivery.
     */
    public static function key(string $dr): string
    {
        return self::forDr($dr) ?? strtoupper(preg_replace('/\s+/', '', $dr));
    }
}

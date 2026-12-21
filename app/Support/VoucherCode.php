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
}

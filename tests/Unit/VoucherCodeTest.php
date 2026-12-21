<?php

namespace Tests\Unit;

use App\Support\VoucherCode;
use PHPUnit\Framework\TestCase;

class VoucherCodeTest extends TestCase
{
    public function test_the_site_letters_then_the_number_padded_to_six_digits(): void
    {
        $this->assertSame('MAD004902', VoucherCode::forDr('MADBDR0000004902')); // the live code in Shopify
        $this->assertSame('VIC004363', VoucherCode::forDr('VICBDR0000004363'));
        $this->assertSame('MAD012345', VoucherCode::forDr('MADBDR0000012345'));
        $this->assertSame('ILO000007', VoucherCode::forDr('ILOBDR0000000007'));
        $this->assertSame('MAD123456', VoucherCode::forDr('MADBDR0000123456'));
    }

    public function test_a_dr_without_site_letters_keeps_its_own_prefix(): void
    {
        $this->assertSame('DR004280', VoucherCode::forDr('DR0000004280'));
        $this->assertSame('DDS024662', VoucherCode::forDr('DDSDR0000024662'));
    }

    public function test_spaces_and_case_are_ignored(): void
    {
        $this->assertSame('MAD032439', VoucherCode::forDr('MADBDR0000032439 '));
        $this->assertSame('MAD004902', VoucherCode::forDr(' madbdr0000004902'));
    }

    public function test_a_dr_with_no_usable_number_has_no_code(): void
    {
        foreach (['', 'VICBDR', 'MADBDR0000000000', 'ABC123', 'NOT A DR'] as $dr) {
            $this->assertNull(VoucherCode::forDr($dr), $dr);
        }
    }

    public function test_different_numbers_never_share_a_code(): void
    {
        $codes = [];
        foreach ([1, 12, 123, 1234, 12345, 123456, 4902, 49020] as $n) {
            $codes[] = VoucherCode::forDr('MADBDR'.str_pad((string) $n, 10, '0', STR_PAD_LEFT));
        }
        $this->assertSame($codes, array_unique($codes));
    }
}

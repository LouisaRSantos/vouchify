<?php

namespace Tests\Unit;

use App\Support\DrCheck;
use PHPUnit\Framework\TestCase;

class DrCheckTest extends TestCase
{
    private function row(string $item, string $pcs, string $amount): object
    {
        return (object) ['dr_item_code' => $item, 'dr_ret_pcs' => $pcs, 'dr_ret_amount' => $amount];
    }

    public function test_matching_pieces_validate_and_sum_the_return_amounts(): void
    {
        $r = DrCheck::evaluate(86, [
            $this->row('A', '71.000000', '615.333357'),
            $this->row('B', '15.000000', '127.500000'),
            $this->row('C', '0.000000', '0.000000'), // no return: not a line
        ], '50.00');

        $this->assertSame(['ok', 86, '742.83'], [$r['status'], $r['pcs_erp'], $r['amount']]); // 615.33 + 127.50
        $this->assertCount(2, $r['lines']);
        $this->assertSame('8.6667', $r['lines'][0]['price_per_pc']);
    }

    public function test_a_line_amount_rounds_half_up(): void
    {
        $r = DrCheck::evaluate(1, [$this->row('A', '1', '0.335000')], null);

        $this->assertSame('0.34', $r['amount']);
    }

    public function test_other_pieces_or_no_returns_need_the_as(): void
    {
        $this->assertSame('no_match', DrCheck::evaluate(10, [$this->row('A', '8', '68')], '50.00')['status']);
        $none = DrCheck::evaluate(10, [$this->row('A', '0', '0')], '50.00');
        $this->assertSame(['no_match', 0, '0.00', []], [$none['status'], $none['pcs_erp'], $none['amount'], $none['lines']]);
    }

    public function test_a_dr_with_no_bos_rows_is_no_data_not_zero_pieces(): void
    {
        $r = DrCheck::evaluate(10, [], '50.00');

        $this->assertSame(['no_data', null], [$r['status'], $r['pcs_erp']]);
    }

    public function test_a_price_over_the_cap_is_held_and_the_check_can_be_turned_off(): void
    {
        $tray = [$this->row('A', '15', '3600')]; // 240 a piece

        $this->assertSame('price_check', DrCheck::evaluate(15, $tray, '50.00')['status']);
        $this->assertSame('ok', DrCheck::evaluate(15, $tray, null)['status']);
        $this->assertSame('ok', DrCheck::evaluate(15, [$this->row('A', '15', '750')], '50.00')['status']); // exactly 50: allowed
    }
}

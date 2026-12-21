<?php

namespace App\Support;

/**
 * The BOS check of one claim, as pure maths (docs/rules.md, BOS). Money is a decimal string, never a float: every
 * sum and division goes through bcmath.
 */
final class DrCheck
{
    /**
     * @param  int  $claimed  pieces the customer claims
     * @param  list<object>  $rows  every BOS row of the DR (dr_item_code, dr_ret_pcs, dr_ret_amount)
     * @param  string|null  $cap  highest peso per returned piece that still auto-validates, null = check is off
     * @return array{status: string, pcs_erp: ?int, amount: string, max_per_pc: ?string, lines: list<array{item_code: string, pcs: int, price_per_pc: string, amount: string}>}
     */
    public static function evaluate(int $claimed, array $rows, ?string $cap): array
    {
        if ($rows === []) {
            return ['status' => 'no_data', 'pcs_erp' => null, 'amount' => '0.00', 'max_per_pc' => null, 'lines' => []];
        }

        $pcs = '0';
        $amount = '0.00';
        $max = '0';
        $lines = [];

        foreach ($rows as $row) {
            $retPcs = (string) $row->dr_ret_pcs;
            $retAmount = (string) $row->dr_ret_amount;
            if (bccomp($retPcs, '0', 6) <= 0) {
                continue;
            }

            $perPc = bcadd(bcdiv($retAmount, $retPcs, 8), '0.00005', 4); // half up, 4 decimals
            $lineAmount = bcadd($retAmount, '0.005', 2); // half up, 2 decimals

            $pcs = bcadd($pcs, $retPcs, 6);
            $amount = bcadd($amount, $lineAmount, 2);
            $max = bccomp($perPc, $max, 4) > 0 ? $perPc : $max;
            $lines[] = [
                'item_code' => (string) $row->dr_item_code,
                'pcs' => (int) bcadd($retPcs, '0.5', 0),
                'price_per_pc' => $perPc,
                'amount' => $lineAmount,
            ];
        }

        $pcsErp = (int) bcadd($pcs, '0.5', 0);
        $status = match (true) {
            $pcsErp === 0 || $pcsErp !== $claimed => 'no_match',
            $cap !== null && bccomp($max, $cap, 4) > 0 => 'price_check',
            default => 'ok',
        };

        return ['status' => $status, 'pcs_erp' => $pcsErp, 'amount' => $amount, 'max_per_pc' => $max, 'lines' => $lines];
    }
}

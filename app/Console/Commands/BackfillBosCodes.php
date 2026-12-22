<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Learns each customer's BOS codes from the DRs of their imported requests: the DR's `dr_cust_no` in BOS is the code.
 * Reads BOS only (one query per 200 DRs). Writes `customer_bos_codes` as unconfirmed `history` rows. Safe to re-run.
 * A code that shows under two customers, or a DR with two codes, is reported and not written (docs/rules.md, Customers).
 */
class BackfillBosCodes extends Command
{
    protected $signature = 'vouchify:backfill-bos-codes';

    protected $description = "Fill customer BOS codes from imported requests' DRs (reads BOS, writes customer_bos_codes)";

    public function handle(): int
    {
        $pairs = DB::table('voucher_requests')->where('source', 'import')->where('dr_no', '!=', '')
            ->distinct()->get(['customer_id', 'dr_no']);

        $dr = []; // upper-case DR => customers that filed it
        foreach ($pairs as $p) {
            $dr[strtoupper(trim($p->dr_no))][$p->customer_id] = true;
        }

        $codesByDr = []; // upper-case DR => distinct codes in BOS
        foreach (array_chunk(array_keys($dr), 200) as $chunk) {
            DB::connection('erp')->table('net_delivered')->whereIn('dr_no', $chunk)->distinct()->get(['dr_no', 'dr_cust_no'])
                ->each(function ($row) use (&$codesByDr) {
                    $code = trim((string) $row->dr_cust_no);
                    if ($code !== '') {
                        $codesByDr[strtoupper(trim($row->dr_no))][$code] = true;
                    }
                });
        }

        $stats = ['drs' => count($dr), 'not_in_bos' => 0, 'two_codes' => 0, 'clashes' => 0, 'added' => 0, 'already_there' => 0];
        $owners = []; // code => customers
        foreach ($dr as $no => $customers) {
            if (! isset($codesByDr[$no])) {
                $stats['not_in_bos']++;
            } elseif (count($codesByDr[$no]) > 1) {
                $stats['two_codes']++;
                $this->warn("DR $no has two codes in BOS: ".implode(', ', array_keys($codesByDr[$no])));
            } else {
                foreach ($customers as $id => $_) {
                    $owners[array_key_first($codesByDr[$no])][$id] = true;
                }
            }
        }

        $existing = DB::table('customer_bos_codes')->pluck('customer_id', 'bos_cust_no')->all();
        $rows = [];
        $now = now();
        foreach ($owners as $code => $customers) {
            if (count($customers) > 1) {
                $stats['clashes']++;
                $this->warn("Code $code belongs to customers ".implode(', ', array_keys($customers)).': not written.');
            } elseif (isset($existing[$code])) {
                $stats['already_there']++;
            } else {
                $rows[] = ['customer_id' => array_key_first($customers), 'bos_cust_no' => $code, 'source' => 'history', 'created_at' => $now, 'updated_at' => $now];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('customer_bos_codes')->insertOrIgnore($chunk);
        }
        $stats['added'] = count($rows);

        $this->info(json_encode($stats));

        return self::SUCCESS;
    }
}

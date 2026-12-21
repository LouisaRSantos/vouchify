<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\User;
use App\Support\GoogleSheet;
use App\Support\SheetImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Slice 12a: a dry run of the old-sheet import. Reads the sheet (and BOS, read only) and reports every value in use
 * and every data problem (docs/vouchify-phase1.md, Import mapping). Writes nothing to the database or Shopify.
 */
class ImportSheet extends Command
{
    protected $signature = 'vouchify:import-sheet {--dry-run : Report only, write nothing} {--file= : A CSV export instead of the live sheet}';

    protected $description = 'Import the old Google Sheet as requests (re-runnable), or with --dry-run report its values and problems';

    private const HEADERS = [
        'submission_date', 'ticket_number', 'name', 'email', 'customer_id', 'type_of_concern', 'order_reference', 'si_number',
        'si_date', 'checker_status', 'account_specialist', 'total_egg_in_pcs', 'unit', 'approval_status', 'approved_amount', 'voucher_code',
    ];

    private const VALUES = ['type_of_concern', 'checker_status', 'approval_status', 'unit'];

    public function handle(GoogleSheet $sheet, SheetImporter $importer): int
    {
        try {
            $rows = $this->option('file') ? GoogleSheet::fromCsv($this->option('file')) : $sheet->rows();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(count($rows).' rows read.');
        if (! $this->option('dry-run')) {
            $counts = $importer->import($rows);
            $this->table(['result', 'rows'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());

            return isset($counts['errors']) ? self::FAILURE : self::SUCCESS;
        }
        $missing = array_diff(self::HEADERS, array_keys($rows[0] ?? []));
        if ($missing) {
            $this->warn('Missing headers: '.implode(', ', $missing));
        }

        foreach (self::VALUES as $col) {
            $counts = collect($rows)->pluck($col)->map(fn ($v) => $v ?? '')->countBy()->sortDesc();
            $this->line("\n{$col} (".$counts->count().' distinct)');
            $this->table(['value', 'rows'], $counts->map(fn ($n, $v) => [$v === '' ? '(empty)' : $v, $n])->values()->all());
        }

        $this->line("\naccount_specialist matching no user");
        $staff = User::pluck('email')->map('strtolower')->flip();
        $this->table(['email', 'rows'], collect($rows)->pluck('account_specialist')->map('strtolower')->filter()
            ->reject(fn ($e) => $staff->has($e))->countBy()->sortDesc()->map(fn ($n, $e) => [$e, $n])->values()->all());

        $problems = $this->problems($rows, $staff);
        $summary = collect($problems)->countBy(0)->all();

        $this->line("\nProblems");
        $this->table(['check', 'rows'], collect($summary)->map(fn ($n, $c) => [$c, $n])->values()->all() ?: [['none', 0]]);

        $out = config('sheets.report');
        $h = fopen($out, 'w');
        fputcsv($h, ['check', 'row', 'ticket_number', 'si_number', 'detail'], ',', '"', '');
        foreach ($problems as $p) {
            fputcsv($h, $p, ',', '"', '');
        }
        fclose($h);
        $this->info('Problem rows: '.$out);

        return self::SUCCESS;
    }

    /** @return list<array{string, int, string, string, string}> check, sheet row number, ticket, DR, detail */
    private function problems(array $rows, $staff): array
    {
        $out = [];
        $add = function (string $check, int $i, array $r, string $detail = '') use (&$out) {
            $out[] = [$check, $i + 2, $r['ticket_number'] ?? '', $r['si_number'] ?? '', $detail];
        };

        $emails = Customer::pluck('email')->map('strtolower')->flip();
        $types = IssueType::get(['code', 'name'])->flatMap(fn ($t) => [GoogleSheet::key($t->code), GoogleSheet::key($t->name)])->flip();

        $dr = fn (array $r) => strtoupper(trim($r['si_number'] ?? ''));
        $dupDr = collect($rows)->map($dr)->filter()->countBy()->filter(fn ($n) => $n > 1);
        $dupTicket = collect($rows)->pluck('ticket_number')->filter()->countBy()->filter(fn ($n) => $n > 1);
        $bos = $this->bos(collect($rows)->map($dr)->filter()->unique()->values()->all());

        foreach ($rows as $i => $r) {
            $d = $dr($r);
            if ($d === '') {
                $add('no DR (si_number empty)', $i, $r);
            } elseif (! preg_match('/^[A-Z]*DR\d+$/', $d)) {
                $add('si_number is not a DR number', $i, $r, $d); // old rows hold a plain SI number; typos like VICDBR
                $d = '';
            } elseif ($dupDr->has($d)) {
                $add('DR on more than one row', $i, $r, $dupDr[$d].' rows');
            }
            if (($r['ticket_number'] ?? '') !== '' && $dupTicket->has($r['ticket_number'])) {
                $add('ticket_number on more than one row', $i, $r);
            }
            if (($t = $r['type_of_concern'] ?? '') !== '' && ! $types->has(GoogleSheet::key($t))) {
                $add('type_of_concern matches no issue type', $i, $r, $t);
            }
            if (! $emails->has(strtolower($r['email'] ?? ''))) {
                $add('email not in customers', $i, $r, $r['email'] ?? '');
            }
            if (($a = strtolower($r['account_specialist'] ?? '')) !== '' && ! $staff->has($a)) {
                $add('account specialist matches no user', $i, $r, $a);
            }
            if ($d === '') {
                continue;
            }
            if (! isset($bos[$d])) {
                $add('DR not in BOS', $i, $r);
            } elseif (bccomp($bos[$d]['pcs'], '0', 0) <= 0) {
                $add('DR has no returns in BOS', $i, $r);
            } else {
                $pcs = (string) (int) preg_replace('/[^0-9]/', '', $r['total_egg_in_pcs'] ?? '');
                if (bccomp($pcs, $bos[$d]['pcs'], 0) !== 0) {
                    $add('pieces differ from BOS', $i, $r, "sheet {$pcs}, BOS {$bos[$d]['pcs']}");
                }
                $amt = $this->money($r['approved_amount'] ?? '');
                if (stripos($r['approval_status'] ?? '', 'approved') !== false && $amt !== null && bccomp($amt, $bos[$d]['amount'], 2) !== 0) {
                    $big = bccomp(ltrim(bcsub($amt, $bos[$d]['amount'], 2), '-'), '1', 2) > 0; // under 1 peso is rounding
                    $add($big ? 'approved amount differs from BOS by over 1 peso' : 'approved amount differs from BOS by 1 peso or less', $i, $r, "sheet {$amt}, BOS {$bos[$d]['amount']}");
                }
            }
        }

        return $out;
    }

    /**
     * Returned pieces and amount of each DR, summed over every SKU line (user's rule, 2026-12-21).
     * One BOS read per 200 DRs, aggregated in SQL.
     *
     * @param  list<string>  $drs
     * @return array<string, array{pcs: string, amount: string}>
     */
    private function bos(array $drs): array
    {
        $out = [];
        foreach (array_chunk($drs, 200) as $chunk) {
            $found = DB::connection('erp')->table('net_delivered')->whereIn('dr_no', $chunk)
                ->selectRaw('dr_no, SUM(dr_ret_pcs) as pcs, SUM(dr_ret_amount) as amount')->groupBy('dr_no')->get();
            foreach ($found as $row) {
                $out[strtoupper(trim($row->dr_no))] = ['pcs' => bcadd((string) $row->pcs, '0', 0), 'amount' => bcadd((string) $row->amount, '0', 2)];
            }
        }

        return $out;
    }

    private function money(string $v): ?string
    {
        $n = preg_replace('/[^0-9.\-]/', '', $v);

        return is_numeric($n) ? bcadd($n, '0', 2) : null;
    }
}

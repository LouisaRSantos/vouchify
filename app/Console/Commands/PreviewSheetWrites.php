<?php

namespace App\Console\Commands;

use App\Support\GoogleSheet;
use App\Support\SheetWriter;
use Illuminate\Console\Command;
use RuntimeException;

/** What the two-way sheet sync would write now (docs/pilot.md). Reads the sheet; writes nothing, anywhere. */
class PreviewSheetWrites extends Command
{
    protected $signature = 'vouchify:preview-sheet-writes';

    protected $description = 'Show what Vouchify would write to the old Google Sheet, without writing';

    public function handle(GoogleSheet $sheet, SheetWriter $writer): int
    {
        try {
            $plan = $writer->plan($sheet->rows());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $lines = [];
        foreach ($plan['write'] as $w) {
            foreach ($w['cells'] as $column => $value) {
                $lines[] = [$w['ticket'], $w['row'], $column, $w['now'][$column] ?? '', $value];
            }
        }
        $lines ? $this->table(['Ticket', 'Row', 'Column', 'Now', 'Would be'], $lines) : $this->info('Nothing to write.');
        if ($plan['waiting']) {
            $this->line('Waiting for the sheet copy: '.implode(', ', $plan['waiting']));
        }

        return self::SUCCESS;
    }
}

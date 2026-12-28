<?php

namespace App\Support;

use App\Models\IssueType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes what Vouchify did on a Google Form request back to its row of the old sheet (docs/pilot.md). Only rows that are already
 * there, only the columns of a status, only requests with `sheet_state = due`. Jobs and commands only.
 *
 * A row the importer has not seen yet (its hash differs) is left for the next run, which decides who wins; so is a row whose
 * ticket is gone. Vouchify never takes an approval out of the sheet.
 */
class SheetWriter
{
    /** The old app's words for a second claim on a delivery. */
    public const DUPLICATE = 'Duplicate SI Number';

    /** How the old app's Logistics says no. To be checked in AppSheet before the switch is turned on (docs/pilot.md). */
    private const DISAPPROVED = 'Disapproved';

    /** Columns the sheet must read as a date or a number. The rest is plain text, so nothing a person typed runs as a formula. */
    private const TYPED = ['endorsement_date', 'approval_date', 'discount_created_at', 'activation_date', 'approved_amount', 'si_date', 'qty', 'total_egg_in_pcs'];

    /**
     * What there is to write. Nothing is sent.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{write: list<array{id: int, ticket: string, row: int, stage: string, updated_at: ?string, now: array<string, string>, cells: array<string, string>}>, waiting: list<string>}
     */
    public function plan(array $rows): array
    {
        $plan = ['write' => [], 'waiting' => []];
        $due = DB::table('voucher_requests as r')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->leftJoin('users as a', 'a.id', '=', 'r.approved_by')
            ->where('r.sheet_state', 'due')->whereNull('r.deleted_at')->orderBy('r.id')
            ->get(['r.id', 'r.ticket_no', 'r.stage', 'r.remarks', 'r.row_hash', 'r.endorsed_at', 'r.approved_at', 'r.amount_approved', 'r.updated_at',
                'a.email as approver', 'v.code', 'v.shopify_discount_id', 'v.issued_at',
                'r.sheet_edited', 'r.issue_type_id', 'r.shopify_order_name', 'r.dr_date', 'r.pcs_claimed']);
        if ($due->isEmpty()) {
            return $plan;
        }

        $at = []; // ticket => its first row, as the importer reads it
        foreach ($rows as $i => $row) {
            $at[$row['ticket_number'] ?? ''] ??= $i;
        }

        foreach ($due as $r) {
            $i = $at[$r->ticket_no] ?? null;
            if ($i === null || SheetImporter::hash($rows[$i]) !== $r->row_hash) {
                $plan['waiting'][] = $r->ticket_no;

                continue;
            }
            $plan['write'][] = ['id' => $r->id, 'ticket' => $r->ticket_no, 'row' => $i + 2, 'stage' => $r->stage, 'updated_at' => $r->updated_at,
                'now' => $rows[$i], 'cells' => $this->cells($r, $rows[$i])];
        }

        return $plan;
    }

    /** Reads the sheet again (form rows move), writes, and notes what the rows now say. @return array<string, int> */
    public function write(GoogleSheet $sheet): array
    {
        $plan = $this->plan($sheet->rows());

        $cells = [];
        foreach ($plan['write'] as $w) {
            foreach ($w['cells'] as $column => $value) {
                $cells[] = [$w['row'], $column, $value, in_array($column, self::TYPED, true)];
            }
        }
        $fresh = [];
        if ($cells) {
            // ponytail: rows are found by number; one deleted or sorted between the read and this write would get the cells. Sheets
            // has no write-by-key, so nobody sorts or deletes rows while this is on (docs/pilot.md).
            $sheet->write($cells);
            $fresh = $sheet->rows(); // as the sheet shows them now, so our own write is not read back as a change
        }

        foreach ($plan['write'] as $w) {
            $state = $w['stage'] === 'approved' ? 'due' : 'sent'; // an approval is written once its voucher exists
            $set = [];
            if ($w['cells']) {
                $row = $fresh[$w['row'] - 2] ?? [];
                $text = array_diff_key($w['cells'], array_flip(self::TYPED));
                if (($row['ticket_number'] ?? '') !== $w['ticket'] || array_diff_assoc($text, array_intersect_key($row, $text))) {
                    continue; // somebody changed it meanwhile: the importer decides on the next run
                }
                $set = ['row_hash' => SheetImporter::hash($row)];
            }
            if ($state === 'sent') {
                $set += ['sheet_state' => $state, 'sheet_edited' => false];
            }
            if ($set) { // not if Vouchify moved it again since the read
                DB::table('voucher_requests')->where('id', $w['id'])->where('stage', $w['stage'])->where('updated_at', $w['updated_at'])->update($set);
            }
        }

        return ['written' => count(array_filter($plan['write'], fn ($w) => $w['cells'] !== [])), 'cells' => count($cells), 'waiting' => count($plan['waiting'])];
    }

    /**
     * The cells of one row that differ from what Vouchify says.
     *
     * @param  array<string, string>  $row
     * @return array<string, string>
     */
    private function cells(object $r, array $row): array
    {
        $date = fn (?string $at, string $format = 'n/j/Y G:i:s') => $at ? Carbon::parse($at)->format($format) : '';
        $approved = in_array($r->stage, ['issued', 'used'], true) && $r->shopify_discount_id !== null;
        if (! $approved && SheetImporter::approved($row['approval_status'] ?? '')) {
            return [];
        }

        // the reason of a return is in `rtm_remarks`, Logistics' own (sent back, disapproved) in `remarks`; null leaves the cell alone
        [$checker, $approval, $returned, $logistics] = match (true) {
            $approved => ['Endorse', 'Approved', '', null],
            $r->stage === 'returned' => ['Return To Maker', 'Pending', (string) $r->remarks, null],
            $r->stage === 'covered' => ['Return To Maker', 'Pending', self::DUPLICATE, null],
            $r->stage === 'rejected' => [null, self::DISAPPROVED, '', (string) $r->remarks],
            // To verify with a reason on it: Logistics sent it back to the account specialist. With none (reopened) an old reason is
            // cleared, or the next copy would read it as sent back
            $r->stage === 'filed' => ['Pending', $r->remarks === null ? 'Pending' : 'Return to Maker', '', (string) $r->remarks],
            default => ['Endorse', 'Pending', '', null], // endorsed, and approved while its voucher is not made yet
        };

        $cells = [];
        foreach (['checker_status' => $checker, 'approval_status' => $approval, 'rtm_remarks' => $returned, 'remarks' => $logistics] as $column => $value) {
            if ($value !== null && strcasecmp($row[$column] ?? '', trim($value)) !== 0) {
                $cells[$column] = trim($value);
            }
        }
        if ($r->sheet_edited) {
            $cells += $this->details($r, $row);
        }
        // dates are filled in, never rewritten
        if ($checker !== null && $checker !== 'Pending' && ($row['endorsement_date'] ?? '') === '' && $r->endorsed_at !== null) {
            $cells['endorsement_date'] = $date($r->endorsed_at);
        }
        // the approval's own cells, only when Vouchify is the one approving
        if ($approved && isset($cells['approval_status'])) {
            $cells += [
                'approval_date' => $date($r->approved_at, 'Y-m-d G:i:s'),
                'approver_email' => (string) $r->approver,
                'approved_amount' => bcadd((string) $r->amount_approved, '0', 2),
                'voucher_code' => (string) $r->code,
                'discount_codeid' => (string) $r->shopify_discount_id,
                'discount_created_at' => $date($r->issued_at),
                'activation_date' => $date($r->issued_at), // the old app sets it with the voucher
            ];
        }

        return $cells;
    }

    /**
     * What the account specialist edited, in the old app's words. Its unit is always PC, so both quantity columns take the pieces.
     *
     * @param  array<string, string>  $row
     * @return array<string, string>
     */
    private function details(object $r, array $row): array
    {
        $cells = [];
        $type = mb_strtoupper(array_column(IssueType::cached(), 'name', 'id')[$r->issue_type_id] ?? '');
        if ($type !== '' && GoogleSheet::key($row['type_of_concern'] ?? '') !== GoogleSheet::key($type)) {
            $cells['type_of_concern'] = $type;
        }
        if (strcasecmp($row['order_reference'] ?? '', (string) $r->shopify_order_name) !== 0) {
            $cells['order_reference'] = (string) $r->shopify_order_name;
        }
        $date = Carbon::parse($r->dr_date)->format('n/j/Y');
        if (preg_replace('~\b0~', '', $row['si_date'] ?? '') !== $date) {
            $cells['si_date'] = $date;
        }
        foreach (['qty', 'total_egg_in_pcs'] as $column) {
            if (preg_replace('/\D/', '', $row[$column] ?? '') !== (string) $r->pcs_claimed) {
                $cells[$column] = (string) $r->pcs_claimed;
            }
        }

        return $cells;
    }
}

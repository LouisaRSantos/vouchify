<?php

use App\Support\VoucherCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * QA-04: `customer_dr` holds the delivery (VoucherCode::key) instead of the DR as typed, so its unique index refuses another
 * spelling of a delivery already claimed. Oldest first: when two claims already share a delivery, the newer keeps its old value
 * (it no longer blocks anything) and its ticket is printed for staff to look at.
 */
return new class extends Migration
{
    public function up(): void
    {
        $kept = [];
        DB::table('voucher_requests')->whereNotNull('customer_dr')->orderBy('id')
            ->select('id', 'ticket_no', 'dr_no', 'customer_dr')
            ->chunkById(500, function ($rows) use (&$kept) {
                foreach ($rows as $r) {
                    $key = VoucherCode::key($r->dr_no);
                    if ($key === $r->customer_dr) {
                        continue;
                    }
                    try {
                        DB::table('voucher_requests')->where('id', $r->id)->update(['customer_dr' => $key]);
                    } catch (UniqueConstraintViolationException) {
                        $kept[] = $r->ticket_no;
                    }
                }
            });

        if ($kept) {
            echo '  Same delivery as an older claim, customer_dr left as typed: '.implode(', ', $kept).PHP_EOL;
        }
    }

    public function down(): void
    {
        DB::table('voucher_requests')->whereNotNull('customer_dr')->orderBy('id')->select('id', 'dr_no', 'customer_dr')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    try {
                        DB::table('voucher_requests')->where('id', $r->id)->update(['customer_dr' => $r->dr_no]);
                    } catch (UniqueConstraintViolationException) {
                        // two spellings of one DR as typed: impossible before this migration, so nothing to put back
                    }
                }
            });
    }
};

<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\VoucherRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Fix and resend (docs/rules.md, Requests): staff correct a returned request for the customer and send it again.
 *
 * POST /api/requests/{id}/fix, the same fields and checks as filing: 3 queries (auth, one guarded update, the event).
 * The update only touches a returned request the person may see, so two people cannot both fix it. It goes back to
 * filed, the BOS check starts again (the DR or the pieces may have changed), and the earlier endorsement and the
 * return remarks are cleared. The ticket number stays as the customer first got it. The event keeps the new values
 * (the old ones would cost a fourth query). A DR that is already filed answers 422 after a failed update and one read.
 */
class RequestFixController extends Controller
{
    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $types = array_column(IssueType::cached(), null, 'id');
        $data = $request->validate(RequestController::rules($types), RequestController::MESSAGES);

        $clean = RequestController::normalize($data, $types);
        if (is_string($clean)) {
            return $this->refuse($clean);
        }
        ['dr' => $dr, 'order' => $order, 'notes' => $notes] = $clean;

        $fields = [
            'customer_id' => $data['customer_id'],
            'dr_no' => $dr,
            'customer_dr' => $dr,
            'shopify_order_name' => $order,
            'dr_date' => $data['dr_date'],
            'issue_type_id' => $data['issue_type_id'],
            'pcs_claimed' => $data['pcs_claimed'],
            'account_specialist_id' => $data['account_specialist_id'] ?? null,
            'notes' => $notes ?: null,
        ];

        try {
            $moved = DB::transaction(function () use ($id, $user, $fields) {
                $done = VoucherRequest::whereKey($id)
                    ->where('stage', 'returned')
                    ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where('account_specialist_id', $user->id))
                    ->update([
                        ...$fields,
                        'stage' => 'filed',
                        'remarks' => null,
                        'endorsed_by' => null,
                        'endorsed_at' => null,
                        'erp_status' => 'pending', // CheckDrInErp reads it again within a minute
                        'auto_validated' => false,
                    ]);

                if ($done) {
                    RequestEvent::record($id, 'fixed', 'staff', $user->id, 'returned', 'filed', null, ['now' => $fields]);
                }

                return $done;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = VoucherRequest::withTrashed()->where('customer_dr', $dr)->value('ticket_no');

            return $this->refuse($existing ? "Already filed, see {$existing}." : 'That DR is already used. Ask an admin.');
        } catch (QueryException $e) {
            if (! str_contains(strtolower($e->getMessage()), 'foreign key')) {
                throw $e;
            }

            return $this->refuse('That customer or account specialist no longer exists. Reload the page.');
        }

        if (! $moved) {
            $seen = VoucherRequest::whereKey($id)
                ->when(! $user->hasPermission('requests.view_all'), fn ($q) => $q->where('account_specialist_id', $user->id))
                ->exists();

            return response()->json(
                ['message' => $seen ? 'This request is not waiting for a fix any more. Reload to see where it is now.' : 'That request was not found.'],
                $seen ? 409 : 404,
            );
        }

        return response()->json(['request' => ['id' => $id, 'stage' => 'filed']]);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}

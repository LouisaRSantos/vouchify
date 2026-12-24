<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\VoucherRequest;
use App\Support\Drive;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Proof photos and PDFs (docs/rules.md, Proof photos).
 *
 * DELETE .../photos/{photo} removes one while fixing (slice 4d-3, see destroy()).
 *
 * POST /api/requests/{id}/photos (requests.add, one file a call; a customer posts to /api/my/requests/{id}/photos, slice 33): 2 queries (auth, one guarded INSERT ... SELECT).
 * The insert only happens for a request that is filed or returned, that this person may see or filed themselves,
 * and that has fewer than MAX files; otherwise 0 rows and 409. The file is written first and removed again on a refusal.
 * No request_events row: the photo row keeps who and when.
 *
 * Seeing them (requests.view, same visibility as the request screen: requests.every sees all, otherwise VoucherRequest::mine):
 * GET /api/requests/{id}/photos lists them, 2 queries (auth, the photos joined to the request). A request the person may not see
 * gives an empty list. GET /api/photos/{id} sends the file, 2 queries (auth, the photo joined to the request); reading the file is
 * not a query. Not cached by the browser: the app-wide no-store stays (user's decision).
 *
 * A `drive` row (slice 12c) is an old form photo still in Google Drive, listed with `drive: true`. Its file is Drive's 1,600 px JPEG,
 * kept at proofs/{request}/drive-{file id}.jpg once someone opens it. Not kept yet: 202 "Loading photo…", and Drive is asked after
 * the response (defer, never while the screen waits), one fetch at a time per file; a failed fetch answers 404 for 10 minutes.
 * Still 2 queries; the lock and the failure mark are in the file cache.
 */
class RequestPhotoController extends Controller
{
    public const MAX = 6;

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function store(Request $request, int $id): JsonResponse
    {
        $request->validate(
            ['file' => ['required', 'file', 'max:2048', 'mimetypes:'.implode(',', array_keys(self::TYPES))]],
            [
                'file.required' => 'Choose a photo or PDF.',
                'file.uploaded' => 'That file is too big to upload. 2 MB at most.',
                'file.max' => 'That file is over 2 MB.',
                'file.mimetypes' => 'Add a photo (JPG, PNG or WebP) or a PDF.',
            ],
        );

        $file = $request->file('file');
        $user = $request->user();
        $path = "proofs/{$id}/".Str::random(40).'.'.self::TYPES[$file->getMimeType()];
        $name = Str::limit(preg_replace('/[^\w .()-]+/u', '', basename($file->getClientOriginalName())) ?: 'file', 120, '');

        [$who, $whoArgs, $by] = $this->who($request);

        // the row says whether this person may add it, so nothing is written for anyone else (QA-26); no file, no row
        $added = DB::transaction(function () use ($id, $file, $path, $name, $who, $whoArgs, $by) {
            $added = DB::affectingStatement(
                "insert into request_photos (request_id, source, path, name, mime, uploaded_by, created_at)
                 select r.id, 'upload', ?, ?, ?, ?, ? from voucher_requests r
                 where r.id = ? and r.deleted_at is null and r.stage in ('filed', 'returned') and r.source <> 'import'
                   and (select count(*) from request_photos p where p.request_id = r.id) < ? {$who}",
                [$path, $name, $file->getMimeType(), $by, now()->toDateTimeString(), $id, self::MAX, ...$whoArgs],
            );
            if ($added && ! Storage::disk('local')->putFileAs("proofs/{$id}", $file, basename($path))) {
                throw new RuntimeException('The proof file could not be saved.'); // the disk is full or not writable: a 500, and the form offers Try again
            }

            return $added;
        }, 3); // several photos of one request at once can deadlock

        if (! $added) {
            return response()->json(['message' => 'No more files can be added to this request. It was not found, it is no longer waiting for review, or it already has '.self::MAX.'.'], 409);
        }

        return response()->json(['photo' => ['name' => $name]], 201);
    }

    /**
     * DELETE /api/requests/{id}/photos/{photo} (requests.edit; a customer: /api/my/requests/{id}/photos/{photo}), slice 4d-3:
     * 3 queries (auth, the guarded path, the guarded delete). Only while the request is returned (Fix and resend), and only for
     * someone who may add to it (who()). The path is read first because the file's name is random; the file goes only if the row did.
     */
    public function destroy(Request $request, int $id, int $photo): JsonResponse
    {
        [$who, $whoArgs] = $this->who($request);
        $guard = "exists (select 1 from voucher_requests r where r.id = request_photos.request_id and r.id = ? and r.deleted_at is null
            and r.stage = 'returned' and r.source <> 'import' {$who})";
        $args = [$photo, $id, ...$whoArgs];

        $path = DB::table('request_photos')->where('id', $photo)->where('source', 'upload')->whereRaw($guard, [$id, ...$whoArgs])->value('path');
        if (! $path || ! DB::delete("delete from request_photos where id = ? and {$guard}", $args)) {
            return response()->json(['message' => 'That file cannot be removed. It was not found, or the request is no longer waiting for a fix.'], 404);
        }
        Storage::disk('local')->delete($path);

        return response()->json(['removed' => $photo]);
    }

    /**
     * Who may add or remove files, as SQL on `r` (voucher_requests), its bindings, and the uploaded_by to store. Nobody on an
     * imported request (QA-09): both statements say so themselves.
     * A customer only on their own request (slice 33; uploaded_by stays empty, it points at staff). Staff: everyone who sees
     * every request, the assigned AS (or any AS for an unassigned RA request), and whoever filed it.
     *
     * @return array{0: string, 1: list<int>, 2: int|null}
     */
    private function who(Request $request): array
    {
        $user = $request->user();
        if ($user instanceof Customer) {
            return ['and r.customer_id = ?', [$user->id], null];
        }
        if ($user->hasPermission('requests.every')) {
            return ['', [], $user->id];
        }

        return ["and (r.account_specialist_id = ? or (r.account_specialist_id is null and r.source = 'ra')
            or exists (select 1 from request_events e where e.request_id = r.id and e.action = 'filed' and e.actor_type = 'staff' and e.actor_id = ?))",
            [$user->id, $user->id], $user->id];
    }

    public function index(Request $request, int $id): JsonResponse
    {
        $rows = $this->visible($request)->where('p.request_id', $id)->orderBy('p.id')->get(['p.id', 'p.name', 'p.mime', 'p.source']);

        return response()->json(['photos' => $rows->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'pdf' => $p->mime === 'application/pdf',
            'drive' => $p->source === 'drive',
            'url' => "/api/photos/{$p->id}",
        ])->values()]);
    }

    public function show(Request $request, int $id): JsonResponse|StreamedResponse
    {
        $p = $this->visible($request)->where('p.id', $id)->first(['p.request_id', 'p.source', 'p.path', 'p.name', 'p.mime']);

        if ($p?->source === 'drive') {
            [$file, $p->path, $p->name] = [$p->path, "proofs/{$p->request_id}/drive-{$p->path}.jpg", 'old-form-photo.jpg'];
            if (! Storage::disk('local')->exists($p->path)) {
                return $this->fetch($file, $p->path, $p->request_id);
            }
        }

        if (! $p || ! Storage::disk('local')->exists($p->path)) {
            return response()->json(['message' => 'That file was not found.'], 404);
        }

        // inline, and the browser must not guess another type from the bytes
        return Storage::disk('local')->response($p->path, $p->name, ['Content-Type' => $p->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    /** An old Drive photo nobody has opened yet: answer now, fetch it after the response (slice 12c). */
    private function fetch(string $file, string $path, int $requestId): JsonResponse
    {
        if (Cache::has("drive:failed:{$file}")) {
            return response()->json(['message' => 'Photo unavailable.'], 404);
        }

        defer(function () use ($file, $path, $requestId) {
            $lock = Cache::lock("drive:fetch:{$file}", 60);
            if (! $lock->get()) {
                return; // someone else's open is already fetching it
            }
            try {
                Storage::disk('local')->exists($path) || Storage::disk('local')->put($path, Drive::photo($file, $requestId));
            } catch (Throwable) {
                Cache::put("drive:failed:{$file}", true, now()->addMinutes(10)); // logged in api_logs; not asked again for 10 minutes
            } finally {
                $lock->release();
            }
        });

        return response()->json(['message' => 'Loading photo…'], 202);
    }

    /** The proof files (uploads and old Drive photos) of the requests this person may see. */
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        return DB::table('request_photos as p')
            ->join('voucher_requests as r', 'r.id', '=', 'p.request_id')
            ->whereNull('r.deleted_at')
            ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id, 'r.')));
    }
}

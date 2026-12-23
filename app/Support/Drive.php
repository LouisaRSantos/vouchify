<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The old form photos in Google Drive (slice 12c, docs/rules.md, Proof photos). Read only, with the service account. Never while a
 * screen waits: RequestPhotoController calls it after the response (defer). Every call goes to the API log as system `google`.
 */
class Drive
{
    /** The 1,600 px JPEG Drive keeps of a file (a HEIF photo comes back as a JPEG too). Throws when there is none. */
    public static function photo(string $fileId, ?int $requestId = null): string
    {
        return ApiLog::run('google', 'Drive photo', "drive/v3/files/{$fileId}", ['file' => $fileId], function () use ($fileId) {
            $token = GoogleSheet::token('drive.readonly');
            $meta = Http::withToken($token)->timeout(20)
                ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", ['fields' => 'thumbnailLink', 'supportsAllDrives' => 'true']);
            $link = $meta->json('thumbnailLink') ?: throw new RuntimeException("Drive gave no picture (HTTP {$meta->status()}).");

            $img = Http::withToken($token)->timeout(30)->get(preg_replace('/=s\d+$/', '', $link).'=s1600');
            if ($img->failed() || ! str_starts_with($img->body(), "\xFF\xD8\xFF")) {
                throw new RuntimeException("Drive's picture was not a JPEG (HTTP {$img->status()}).");
            }

            return $img->body();
        }, fn ($jpeg) => ['bytes' => strlen($jpeg)], $requestId);
    }
}

<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads the old Google Sheet (read only) with the service account. Commands and jobs only.
 * Rows come back keyed by a normalised header (`Submission Date` -> `submission_date`), values as shown in the
 * sheet (so a long customer_ID stays text). Errors carry a message that is safe to print (never the key).
 */
class GoogleSheet
{
    /** @return list<array<string, string>> */
    /** @var list<string> the header keys of the last rows() read, in sheet order */
    private array $head = [];

    public function rows(): array
    {
        $id = config('sheets.id') ?: throw new RuntimeException('VOUCHIFY_GOOGLE_SHEET_ID is not set.');
        $range = rawurlencode("'".config('sheets.tab')."'");

        try {
            $r = Http::withToken(self::token())->timeout(60)
                ->get("https://sheets.googleapis.com/v4/spreadsheets/{$id}/values/{$range}", ['majorDimension' => 'ROWS', 'valueRenderOption' => 'FORMATTED_VALUE']);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach Google Sheets.');
        }
        if ($r->failed()) {
            throw new RuntimeException("Google Sheets answered HTTP {$r->status()}".($r->status() === 403 ? ' (share the sheet with the service account)' : '').'.');
        }

        $values = $r->json('values') ?? [];
        $this->head = array_map(self::key(...), $values[0] ?? []);

        return self::keyed($values);
    }

    /**
     * Writes single cells (docs/pilot.md). Columns are found by header in the last rows() read; a column that is missing or there
     * twice stops the whole write before anything is sent. A typed cell is read by the sheet as typed in (a date, a number).
     *
     * @param  list<array{int, string, string, bool}>  $cells  [sheet row number, column key, value, typed]
     */
    public function write(array $cells): void
    {
        $data = [];
        foreach ($cells as [$row, $column, $value, $typed]) {
            $found = array_keys($this->head, $column, true);
            count($found) === 1 || throw new RuntimeException("The sheet needs exactly one column '{$column}'.");
            $data[$typed ? 'USER_ENTERED' : 'RAW'][] = ['range' => "'".config('sheets.tab')."'!".self::letters($found[0]).$row, 'values' => [[$value]]];
        }

        $id = config('sheets.id');
        foreach ($data as $mode => $ranges) {
            try {
                $r = Http::withToken(self::token('spreadsheets'))->timeout(60)
                    ->post("https://sheets.googleapis.com/v4/spreadsheets/{$id}/values:batchUpdate", ['valueInputOption' => $mode, 'data' => $ranges]);
            } catch (ConnectionException) {
                throw new RuntimeException('Could not reach Google Sheets.');
            }
            if ($r->failed()) {
                throw new RuntimeException("Google Sheets refused the write (HTTP {$r->status()})".($r->status() === 403 ? ', share the sheet with the service account as an editor' : '').'.');
            }
        }
    }

    /** 0 -> A, 25 -> Z, 26 -> AA. */
    private static function letters(int $i): string
    {
        return ($i >= 26 ? self::letters(intdiv($i, 26) - 1) : '').chr(65 + $i % 26);
    }

    /** @return list<array<string, string>> rows of a CSV export, same shape as rows() */
    public static function fromCsv(string $path): array
    {
        $h = fopen($path, 'r') ?: throw new RuntimeException("Cannot open {$path}.");
        $lines = [];
        while (($row = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $lines[] = $row;
        }
        fclose($h);

        return self::keyed($lines);
    }

    /** @param list<list<string|null>> $lines the first line is the header */
    private static function keyed(array $lines): array
    {
        $head = array_map(self::key(...), array_shift($lines) ?? []);

        return array_map(fn ($line) => array_combine($head, array_map(fn ($i) => trim((string) ($line[$i] ?? '')), array_keys($head))), $lines);
    }

    public static function key(string $header): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($header)), '_');
    }

    /** A service-account token for one scope (`spreadsheets.readonly`, `spreadsheets` to write, `drive.readonly` for Drive), kept 50 minutes. */
    public static function token(string $scope = 'spreadsheets.readonly'): string
    {
        return Cache::remember("google:token:{$scope}", now()->addMinutes(50), function () use ($scope) {
            $key = json_decode((string) @file_get_contents(config('sheets.key_file')), true);
            if (! isset($key['client_email'], $key['private_key'])) {
                throw new RuntimeException('The service account key file is missing or unreadable.');
            }

            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $in = $b64('{"alg":"RS256","typ":"JWT"}').'.'.$b64(json_encode([
                'iss' => $key['client_email'], 'scope' => "https://www.googleapis.com/auth/{$scope}",
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            openssl_sign($in, $sig, $key['private_key'], OPENSSL_ALGO_SHA256) || throw new RuntimeException('The service account key cannot sign.');

            try {
                $r = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $in.'.'.$b64($sig),
                ]);
            } catch (ConnectionException) {
                throw new RuntimeException('Could not reach Google to sign in.');
            }

            return $r->json('access_token') ?: throw new RuntimeException("Google sign-in failed (HTTP {$r->status()}).");
        });
    }
}

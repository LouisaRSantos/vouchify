<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The API log (slice 24a, docs/rules.md, Logging): one `api_logs` row per call to Shopify, the ERP or email. Jobs only.
 * Everything is masked before it is saved (keys, secrets, tokens, full customer ids) and each side is cut at 4 KB.
 * A row that cannot be written is dropped: logging must never fail the call it describes.
 */
class ApiLog
{
    private const SECRET_KEYS = '/secret|token|password|authorization|client_id|api_key/i';

    private const LIMIT = 4096;

    /** @param array<mixed>|null $request @param array<mixed>|null $response */
    public static function record(string $system, string $call, string $endpoint, ?int $status, int $ms, bool $ok, ?array $request, ?array $response, ?int $requestId = null): void
    {
        try {
            DB::table('api_logs')->insert([
                'system' => $system, 'call' => mb_substr($call, 0, 60), 'endpoint' => mb_substr($endpoint, 0, 255),
                'status_code' => $status, 'duration_ms' => $ms, 'ok' => $ok, 'request_id' => $requestId,
                'request' => self::json($request), 'response' => self::json($response), 'created_at' => now(),
            ]);
        } catch (Throwable) {
            // dropped on purpose, see the class comment
        }
    }

    /**
     * Run a call that is not HTTP (a BOS read, a mail) and log it: ok when it returns, failed when it throws (then it throws again,
     * so the caller behaves as before). A failure keeps only the exception's class: a message can carry a host or a user name.
     *
     * @param  array<mixed>|null  $request
     * @param  (callable(mixed): array<mixed>)|null  $summary  what to keep of the result
     */
    public static function run(string $system, string $call, string $endpoint, ?array $request, callable $fn, ?callable $summary = null, ?int $requestId = null): mixed
    {
        $t = hrtime(true);
        try {
            $out = $fn();
        } catch (Throwable $e) {
            self::record($system, $call, $endpoint, null, self::ms($t), false, $request, ['error' => class_basename($e)], $requestId);

            throw $e;
        }
        self::record($system, $call, $endpoint, null, self::ms($t), true, $request, $summary ? $summary($out) : ['done' => true], $requestId);

        return $out;
    }

    public static function ms(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1e6);
    }

    /** Keys and secrets become •••, a customer's Shopify id loses its digits. */
    public static function mask(mixed $value, string $key = ''): mixed
    {
        if ($key !== '' && $value !== null && preg_match(self::SECRET_KEYS, $key)) {
            return '•••';
        }
        if (is_array($value)) {
            return self::maskEach($value);
        }

        return is_string($value) ? preg_replace(['~(gid://shopify/Customer/)\d+~', '~shpat_\w+~'], ['$1•••', 'shpat_•••'], $value) : $value;
    }

    private static function maskEach(array $value): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::mask($v, (string) $k);
        }

        return $out;
    }

    private static function json(?array $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $json = json_encode(self::mask($value), $flags);

        return strlen($json) > self::LIMIT ? json_encode(['truncated' => true, 'head' => mb_strcut($json, 0, self::LIMIT - 100)], $flags) : $json;
    }
}

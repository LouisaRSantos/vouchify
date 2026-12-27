<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * The settings an admin can change (Settings screen and `vouchify:set-setting`): which keys, and what a value may be.
 * One place, so the screen and the command cannot disagree. Money is a decimal string, never a float.
 */
class SettingRules
{
    public const KEYS = ['auto_approve_on', 'auto_approve_limit', 'max_voucher_amount', 'voucher_flag_amount', 'max_claim_pcs', 'bos_price_check_on', 'bos_max_price_per_pc', 'bos_recheck_times', 'bos_recheck_days', 'sheet_sync_on', 'sheet_two_way_on', 'invite_valid_days',
        'reset_code_minutes', 'reset_code_tries', 'reset_resend_seconds', 'reset_codes_per_hour', 'notifications_poll_seconds', 'orders_sync_on', 'orders_sync_minutes', 'orders_history_months', 'orders_history_all', 'drs_sync_on', 'report_window_on', 'report_window_days', 'preview_on', 'preview_tester', 'preview_customer', 'test_mail_on', 'test_mail_to'];

    /** The whole-number settings: key => [lowest, highest]. */
    public const RANGES = [
        'max_claim_pcs' => [1, 100000], 'bos_recheck_days' => [1, 60], 'invite_valid_days' => [1, 60],
        'reset_code_minutes' => [1, 60], 'reset_code_tries' => [1, 10], 'reset_resend_seconds' => [0, 600], 'reset_codes_per_hour' => [1, 20],
        'notifications_poll_seconds' => [15, 600], 'orders_sync_minutes' => [15, 1440], 'orders_history_months' => [2, 36], 'report_window_days' => [1, 365],
    ];

    private const CACHE = 'settings:editable';

    /** The clean value, or null when $raw is not allowed for $key (or the key is not editable). */
    public static function clean(string $key, mixed $raw): mixed
    {
        $text = is_scalar($raw) ? trim((string) (is_bool($raw) ? ($raw ? 'on' : 'off') : $raw)) : '';

        return match ($key) {
            'auto_approve_on', 'bos_price_check_on', 'sheet_sync_on', 'sheet_two_way_on', 'orders_sync_on', 'orders_history_all', 'drs_sync_on', 'report_window_on', 'preview_on', 'test_mail_on' => in_array(strtolower($text), ['on', 'off'], true) ? strtolower($text) === 'on' : null,
            'auto_approve_limit' => preg_match('/^\d{1,8}(\.\d{1,2})?$/', $text) ? bcadd($text, '0', 2) : null,
            'max_voucher_amount', 'voucher_flag_amount' => preg_match('/^\d{1,8}(\.\d{1,2})?$/', $text) && bccomp($text, '0', 2) > 0 ? bcadd($text, '0', 2) : null,
            'bos_max_price_per_pc' => preg_match('/^\d{1,6}(\.\d{1,2})?$/', $text) && bccomp($text, '0', 2) > 0 ? bcadd($text, '0', 2) : null,
            // an email, or empty (nobody); lower case, as customers.email is matched
            'preview_tester', 'preview_customer', 'test_mail_to' => $text === '' || (strlen($text) <= 190 && filter_var($text, FILTER_VALIDATE_EMAIL)) ? mb_strtolower($text) : null,
            'bos_recheck_times' => self::times(is_array($raw) ? $raw : explode(',', $text)),
            default => isset(self::RANGES[$key]) && ctype_digit($text) && strlen($text) <= 6 && $text >= self::RANGES[$key][0] && $text <= self::RANGES[$key][1] ? (int) $text : null,
        };
    }

    /**
     * The editable settings, key => value, defaults filling any gap. File cache first (0 queries), else 1 query.
     * A cached list missing a key (written before a deploy added one) is rebuilt, never read short.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $cached = Cache::get(self::CACHE);
        if (self::complete($cached)) {
            return $cached;
        }
        $fresh = array_intersect_key(
            [...Setting::DEFAULTS, ...Setting::whereIn('key', self::KEYS)->pluck('value', 'key')->all()],
            array_flip(self::KEYS),
        );
        Cache::forever(self::CACHE, $fresh);

        return $fresh;
    }

    /** One value for a page's request: from the cache, else its default, so a cold cache never costs a query. Not for money. */
    public static function cached(string $key): mixed
    {
        $cached = Cache::get(self::CACHE);

        return self::complete($cached) ? $cached[$key] : Setting::DEFAULTS[$key];
    }

    /** Google Form requests are worked on here only while both sheet switches are on (docs/pilot.md). No query: a cold cache says no. */
    public static function sheetOpen(): bool
    {
        return self::cached('sheet_sync_on') && self::cached('sheet_two_way_on');
    }

    /** True when the next all() costs no query. */
    public static function warm(): bool
    {
        return self::complete(Cache::get(self::CACHE));
    }

    private static function complete(mixed $cached): bool
    {
        return is_array($cached) && ! array_diff(self::KEYS, array_keys($cached));
    }

    /** Keep the cache in step after a save, with no query (the next save then stays warm). */
    public static function put(string $key, mixed $value): void
    {
        Cache::forever(self::CACHE, [...self::all(), $key => $value]);
    }

    /** Whatever changes a setting outside the screen calls this, so the next read is fresh. */
    public static function forget(): void
    {
        Cache::forget(self::CACHE);
    }

    /** @param array<mixed> $list @return list<string>|null sorted, unique HH:MM times (1 to 6), or null */
    private static function times(array $list): ?array
    {
        $times = array_unique(array_map(fn ($t) => is_string($t) ? trim($t) : '', $list));
        foreach ($times as $t) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
                return null;
            }
        }
        sort($times);

        return count($times) >= 1 && count($times) <= 6 ? array_values($times) : null;
    }
}

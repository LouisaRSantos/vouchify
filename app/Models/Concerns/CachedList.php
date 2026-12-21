<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Cache;

/**
 * A short reference list (issue types, return reasons) kept whole in the file cache, so a screen or a write
 * reads it with 0 queries (docs/optimization.md). Writes refresh the cache from data they already hold.
 */
trait CachedList
{
    /**
     * Every row, oldest first, as plain arrays: 0 queries when warm, 1 when cold.
     *
     * @return list<array{id: int, code: string, name: string, is_active: bool}>
     */
    public static function cached(): array
    {
        return Cache::rememberForever(static::cacheKey(), fn () => static::query()->orderBy('id')->get()
            ->map(fn ($row) => ['id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'is_active' => $row->is_active])
            ->all());
    }

    /** The cached list, or null when cold. A write uses this so it never spends a query on a read. */
    public static function cachedOrNull(): ?array
    {
        return Cache::get(static::cacheKey());
    }

    public static function putCached(array $rows): void
    {
        Cache::forever(static::cacheKey(), array_values($rows));
    }

    public static function forgetCached(): void
    {
        Cache::forget(static::cacheKey());
    }

    private static function cacheKey(): string
    {
        return 'list:'.(new static)->getTable();
    }
}

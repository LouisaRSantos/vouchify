<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row per state change of a request: who, what, when, from and to stage (docs/rules.md, Logging).
 * Append-only: rows are never updated or deleted.
 */
class RequestEvent extends Model
{
    public const UPDATED_AT = null;

    // $fillable, never $guarded (docs/optimization.md, Query rules)
    protected $fillable = ['request_id', 'actor_type', 'actor_id', 'action', 'from_stage', 'to_stage', 'note', 'meta'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Request events are never changed.'));
        static::deleting(fn () => throw new LogicException('Request events are never deleted.'));
    }

    /** Write one row (1 query). $actorType is customer, staff or system. */
    public static function record(
        int $requestId,
        string $action,
        string $actorType,
        ?int $actorId = null,
        ?string $from = null,
        ?string $to = null,
        ?string $note = null,
        ?array $meta = null,
    ): self {
        return static::create([
            'request_id' => $requestId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'from_stage' => $from,
            'to_stage' => $to,
            'note' => $note,
            'meta' => $meta,
        ]);
    }
}

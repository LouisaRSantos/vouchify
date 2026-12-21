<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One row per change outside a request: users, roles, permissions, settings, sign-ins.
 * Append-only: rows are never updated or deleted (docs/rules.md, Logging).
 */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    // $fillable, never $guarded: $guarded makes Eloquent read the table's columns (extra queries) in every new process
    protected $fillable = ['actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'ip'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Activity log rows are never changed.'));
        static::deleting(fn () => throw new LogicException('Activity log rows are never deleted.'));
    }

    /**
     * Write one row (1 query). $actorType is user, system or guest.
     */
    public static function record(
        string $action,
        string $actorType,
        ?int $actorId = null,
        ?Model $subject = null,
        ?array $meta = null,
        ?string $ip = null,
    ): self {
        return static::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subject ? strtolower(class_basename($subject)) : null,
            'subject_id' => $subject?->getKey(),
            'meta' => $meta,
            'ip' => $ip,
        ]);
    }
}

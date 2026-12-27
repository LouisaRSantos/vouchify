<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * SQL: the people a request may be assigned to, active and allowed to endorse (one row each); add `and u.id = ?` or `and u.email = ?`.
     * Checked inside the write by filing, Fix and resend (staff and customers) and the RA app (QA-10, QA-11).
     */
    public const ENDORSERS = "from users u join role_permissions rp on rp.role_id = u.role_id
        join permissions pm on pm.id = rp.permission_id where u.is_active = 1 and pm.code = 'requests.endorse'";

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'invite_requested_at' => 'datetime',
            'invite_expires_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** Permission check from the file cache: no query when warm. Code checks permissions, never role names. */
    public function hasPermission(string $code): bool
    {
        return in_array($code, Role::cached($this->role_id)['permissions'], true);
    }

    /**
     * Logistics' side of a claim: approve an endorsed one, send it back, or disapprove it (docs/rules.md, Review actions). An
     * account specialist holds `requests.approve` for RA requests only, and sees only their own.
     */
    public function approvesClaims(): bool
    {
        return $this->hasPermission('requests.approve') && $this->hasPermission('requests.every');
    }

    /** The role's display name, from the same cache. */
    public function roleName(): string
    {
        return Role::cached($this->role_id)['name'];
    }
}

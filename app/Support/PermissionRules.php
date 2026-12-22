<?php

namespace App\Support;

/**
 * The built-in permission rules (docs/rules.md, Roles). Pure string rules, no queries. A code is `page.action`; there is no
 * delete: records are turned off or closed. The server enforces these, never the page.
 *
 *  1. Granting any action of a page also grants the page's View.
 *  2. Revoking a page's View revokes every other action of that page.
 *  3. Nobody loses `requests.view` (everyone keeps their own requests).
 *  4. The Admin role keeps users, roles and settings (view and edit), so the system always has an admin.
 *  5. The Customer role (not staff) can only hold CUSTOMER (slice 22a); the server refuses any other grant.
 */
final class PermissionRules
{
    /** No role can lose these. */
    public const LOCKED = ['requests.view'];

    /** The Admin role cannot lose these. */
    public const LOCKED_ADMIN = ['users.view', 'users.edit', 'roles.view', 'roles.edit', 'settings.view', 'settings.edit'];

    /** The only codes the Customer role may hold: file and fix their own requests, see their own vouchers. */
    public const CUSTOMER = ['requests.view', 'requests.add', 'requests.edit', 'vouchers.view'];

    public static function page(string $code): string
    {
        return explode('.', $code, 2)[0];
    }

    /**
     * Every code a grant writes: the code and its page's View.
     *
     * @return list<string>
     */
    public static function toGrant(string $code): array
    {
        return array_values(array_unique([$code, self::page($code).'.view']));
    }

    /** Does revoking this code revoke the whole page? (Only View does.) */
    public static function revokesPage(string $code): bool
    {
        return str_ends_with($code, '.view');
    }

    /**
     * The codes a role cannot lose.
     *
     * @return list<string>
     */
    public static function locked(bool $isAdmin): array
    {
        return $isAdmin ? [...self::LOCKED, ...self::LOCKED_ADMIN] : self::LOCKED;
    }
}

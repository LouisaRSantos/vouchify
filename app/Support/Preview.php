<?php

namespace App\Support;

use App\Models\Customer;

/**
 * Customer preview (docs/rules.md, Customer preview): an admin pairs one tester account with one real customer in Settings
 * (`preview_on`, `preview_tester`, `preview_customer`). The tester switches it on (POST /api/my/preview), which keeps that customer's
 * id, Shopify id and name in the session; the read-only Orders, Vouchers and Home wallet then show that customer's data. Nothing is
 * ever written as that customer. No query: the session, and the settings from the file cache (only for a session that holds a preview).
 */
class Preview
{
    public const KEY = 'preview';

    /**
     * The customer being shown instead of $me: ['id', 'shopify', 'name', 'email'], or null for their own data. A preview an admin has
     * since turned off or re-paired is dropped here, so the next page shows the tester's own data.
     *
     * @return array{id: int, shopify: string, name: string, email: string}|null
     */
    public static function of(Customer $me): ?array
    {
        $p = session(self::KEY);
        if (! $p) {
            return null;
        }
        if (! self::allowed($me) || $p['email'] !== SettingRules::all()['preview_customer']) {
            session()->forget(self::KEY);

            return null;
        }

        return $p;
    }

    /** May $me use the switch at all: the preview is on and $me is the tester named in Settings. */
    public static function allowed(Customer $me): bool
    {
        $set = SettingRules::all();

        return $set['preview_on'] && $set['preview_tester'] !== '' && mb_strtolower($me->email) === $set['preview_tester'];
    }
}

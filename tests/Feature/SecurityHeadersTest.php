<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What every answer tells the browser (docs/rules.md, Browser safety), and that a test cannot call out by accident. */
class SecurityHeadersTest extends TestCase
{
    public function test_every_answer_refuses_to_be_framed_pages_json_and_errors(): void
    {
        $this->withoutVite();
        foreach (['/login' => 200, '/privacy' => 200, '/api/me' => 401, '/nothing-here' => 404] as $url => $status) {
            $h = $this->getJson($url)->assertStatus($status)->headers;
            $this->assertSame(['DENY', 'nosniff', 'same-origin', null],
                [$h->get('X-Frame-Options'), $h->get('X-Content-Type-Options'), $h->get('Referrer-Policy'), $h->get('Strict-Transport-Security')], $url);
        }
    }

    public function test_only_the_live_site_over_https_says_https_only(): void
    {
        $this->withoutVite();
        $said = fn (string $url) => $this->get($url)->headers->has('Strict-Transport-Security');
        $this->assertFalse($said('https://localhost/login'));

        $this->app->detectEnvironment(fn () => 'production');
        $this->assertSame([true, false], [$said('https://localhost/login'), $said('http://localhost/login')]);
    }

    public function test_the_live_site_sends_the_sign_in_cookie_over_https_only(): void
    {
        $was = $_SERVER['APP_ENV'] ?? null;
        $secure = function (?string $env) {
            $_SERVER['APP_ENV'] = $env;

            return (require config_path('session.php'))['secure'];
        };
        try {
            $this->assertSame([true, false, false], [$secure('production'), $secure('local'), $secure('testing')]);
        } finally {
            $_SERVER['APP_ENV'] = $was;
        }
    }

    public function test_a_test_that_forgets_to_fake_a_call_fails_and_holds_no_live_key(): void
    {
        $this->assertSame(['', '', '', '', ''], array_map(fn ($k) => (string) config($k),
            ['services.shopify.shop', 'services.shopify.client_secret', 'services.azure_ra.key', 'services.google.client_secret', 'ra.api_key']));

        $this->expectException(StrayRequestException::class);
        Http::get('https://example.com');
    }
}

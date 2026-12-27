<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests read the HTML. The real build is checked with `npm run build`.
        $this->withoutVite();
    }

    private function page(): string
    {
        return $this->get('/login')->assertOk()->getContent();
    }

    public function test_the_login_page_costs_no_queries_and_reports_its_timing(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->get('/login'));

        $response->assertOk();
        $this->assertStringContainsString('queries;desc="0"', $response->headers->get('Server-Timing'));
    }

    public function test_the_form_has_labelled_email_and_password_fields(): void
    {
        $html = $this->page();

        $this->assertMatchesRegularExpression('/<label for="email">\s*Email/', $html);
        $this->assertMatchesRegularExpression('/<input id="email" name="email" type="email"[^>]*required/', $html);
        $this->assertMatchesRegularExpression('/<label for="password">\s*Password/', $html);
        $this->assertMatchesRegularExpression('/<input id="password" name="password" :type="show[^>]*required/', $html); // type flips for the show/hide toggle
        $this->assertStringContainsString('Sign in', $html);
    }

    public function test_a_still_egg_is_on_the_page_before_the_3d_one(): void
    {
        $html = $this->page();

        // the picture is in the HTML, and the page starts neither `ready` (3D) nor `flat`
        $this->assertStringContainsString('<div id="eggstill"', $html);
        foreach (['img/egg-login.webp', 'img/egg-login-phone.webp'] as $picture) {
            $this->assertStringContainsString($picture, $html);
            $this->assertFileExists(public_path($picture));
        }
        $this->assertStringContainsString('<canvas id="gl"', $html);
        $this->assertStringContainsString(':class="{ ready, flat }"', $html);
        $this->assertDoesNotMatchRegularExpression('/<section id="login"[^>]*\sclass="/', $html);
    }

    public function test_three_js_is_not_on_the_critical_path(): void
    {
        $html = $this->page();

        // no <script src> for three in the HTML (app.js adds it), only an early low-priority download
        $this->assertDoesNotMatchRegularExpression('/<script[^>]+src="[^"]*three/i', $html);
        preg_match_all('/<link[^>]+href="[^"]*three[^"]*"[^>]*>/i', $html, $links);
        $this->assertCount(1, $links[0]);
        $this->assertStringContainsString('rel="preload" as="script" fetchpriority="low"', $links[0][0]);
        // the loader is told where the self-hosted file is
        $this->assertStringContainsString('/vendor/three-r128/three.min.js', $html);
    }

    public function test_the_page_asks_for_nothing_from_other_hosts(): void
    {
        $html = $this->page();

        preg_match_all('/\b(?:src|href|action)="(https?:\/\/[^"]+)"/i', $html, $matches);
        $outside = array_filter($matches[1], fn (string $url) => parse_url($url, PHP_URL_HOST) !== parse_url(config('app.url'), PHP_URL_HOST));

        $this->assertSame([], array_values($outside), 'The login page must not load anything from another host.');
        $this->assertStringNotContainsString('googleapis', $html);
        $this->assertStringNotContainsString('cdnjs', $html);
    }

    public function test_the_self_hosted_three_js_file_is_r128(): void
    {
        $file = public_path('vendor/three-r128/three.min.js');

        $this->assertFileExists($file);
        $this->assertGreaterThan(500_000, filesize($file));
        $head = file_get_contents($file, false, null, 0, 300);
        $this->assertStringContainsString('Three.js Authors', $head);
        $this->assertFileExists(public_path('vendor/three-r128/LICENSE'));
    }

    public function test_the_invite_page_has_the_same_egg_and_costs_no_queries(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->get('/invite/'.str_repeat('a', 64)));

        $response->assertOk()->assertSee('id="eggstill"', false)->assertSee('rel="preload" as="script"', false);
    }

    public function test_three_js_is_cached_for_a_year_like_the_built_files(): void
    {
        preg_match('/<FilesMatch "([^"]+)">\s*Header set Cache-Control "public, max-age=31536000/', file_get_contents(public_path('.htaccess')), $rule);

        $this->assertMatchesRegularExpression('#'.$rule[1].'#', 'three.min.js');
        $this->assertMatchesRegularExpression('#'.$rule[1].'#', 'app-MPy4dmtB.js');
        $this->assertDoesNotMatchRegularExpression('#'.$rule[1].'#', 'sw.js');
    }

    public function test_the_root_address_redirects_to_home_in_no_queries(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->get('/'));

        $response->assertRedirect('/home');
    }
}

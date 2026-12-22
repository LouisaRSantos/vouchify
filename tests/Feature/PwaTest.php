<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Install on the phone (slice 36): static files only, no route, no query. */
class PwaTest extends TestCase
{
    public function test_the_manifest_is_installable_and_its_icons_exist(): void
    {
        $m = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);

        $this->assertSame('standalone', $m['display']);
        $this->assertSame('/', $m['scope']);
        $this->assertSame('/', $m['id']);
        $this->assertNotEmpty($m['name']);
        $this->assertNotEmpty($m['short_name']);
        $this->assertNotEmpty($m['icons']);
        foreach ($m['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
    }

    public function test_the_service_worker_only_answers_a_failed_page_load(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("mode !== 'navigate'", $sw); // anything but a page load is left alone
        $this->assertStringNotContainsString('/api', $sw);
        $this->assertFileExists(public_path('offline.html'));
        $this->assertStringContainsString("You're offline", file_get_contents(public_path('offline.html')));
    }

    public function test_both_layouts_carry_the_phone_tags(): void
    {
        $this->withoutVite();

        foreach (['/login', '/forgot'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('viewport-fit=cover', false)
                ->assertSee('apple-mobile-web-app-capable', false)
                ->assertSee('rel="manifest"', false);
        }

        $this->assertStringContainsString('viewport-fit=cover', file_get_contents(resource_path('views/layouts/app.blade.php')));
    }
}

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
        $this->assertSame('/home', $m['start_url']); // fix 8: no redirect from / on opening the app
        $this->assertNotEmpty($m['name']);
        $this->assertNotEmpty($m['short_name']);
        $this->assertNotEmpty($m['icons']);
        foreach ($m['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
    }

    // fix 8: it keeps only built files and icons; a page load is passed on (the offline page if it fails), nothing else is touched
    public function test_the_service_worker_keeps_only_built_files_and_icons(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("r.mode === 'navigate'", $sw);
        $this->assertStringContainsString('e.respondWith(fetch(r).catch(() => caches.match(OFFLINE)))', $sw); // a page is never stored
        $this->assertStringContainsString("pathname.startsWith('/build/assets/')", $sw);
        $this->assertSame(1, substr_count($sw, '.put('), 'only keep() stores, and only built files reach it');
        $this->assertStringNotContainsString('/api', $sw);
        $this->assertStringContainsString("importScripts('/build/sw-assets.js')", $sw);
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
                ->assertSee('rel="manifest"', false)
                ->assertSee('<div id="splash" aria-hidden="true">', false);
        }

        $app = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('viewport-fit=cover', $app);
        $this->assertMatchesRegularExpression("/<body>\\s+@include\\('partials.splash'\\)/", $app); // first, so it is in the first paint
    }

    // the still splash: Android draws it from the manifest, iPhone from a picture of exactly its screen's size
    public function test_the_still_splash_is_orange_and_every_picture_has_its_exact_size(): void
    {
        $m = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertSame('#ff9a00', $m['background_color']);
        $this->assertSame('#ff9a00', $m['theme_color']);
        foreach ($m['icons'] as $icon) {
            [$w, $h] = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
        }

        $this->withoutVite();
        $html = $this->get('/login')->assertOk()->getContent();
        preg_match_all('/apple-touch-startup-image" media="\(device-width: (\d+)px\) and \(device-height: (\d+)px\) and \(-webkit-device-pixel-ratio: (\d)\).*?href="([^"]+)"/', $html, $links, PREG_SET_ORDER);
        $this->assertCount(13, $links);
        foreach ($links as [, $w, $h, $ratio, $href]) {
            $this->assertSame([$w * $ratio, $h * $ratio], array_slice(getimagesize(public_path(ltrim($href, '/'))), 0, 2), $href);
        }
        $this->assertStringContainsString("@include('partials.icons')", file_get_contents(resource_path('views/layouts/app.blade.php')));
    }
}

<?php

namespace Tests\Feature\Assets;

use Tests\TestCase;

/**
 * The glass and Vitrina stylesheets point at /images/glass/*.webp. A missing
 * file does not break the page, it silently leaves a flat background, so the
 * files and the skill's weight budget are checked here.
 */
class GlassPhotosTest extends TestCase
{
    /** Skill budget: large <= 186 KB, small (phones) <= 90 KB. */
    private const LIMITS = ['large' => 186 * 1024, 'small' => 90 * 1024];

    /** @return list<string> */
    private function referencedPhotos(): array
    {
        $found = [];
        foreach (glob(resource_path('css/*.css')) as $css) {
            preg_match_all('#/images/glass/([a-z0-9-]+-(large|small)\.webp)#', file_get_contents($css), $matches);
            $found = array_merge($found, $matches[1]);
        }

        return array_values(array_unique($found));
    }

    public function test_every_photo_the_css_references_exists_as_a_real_webp(): void
    {
        $photos = $this->referencedPhotos();
        $this->assertNotEmpty($photos);

        foreach ($photos as $name) {
            $path = public_path('images/glass/'.$name);
            $this->assertFileExists($path, $name.' is referenced by the CSS but missing.');
            $this->assertSame('RIFF', substr(file_get_contents($path, false, null, 0, 4), 0, 4), $name.' is not a WebP file.');
            $this->assertSame('WEBP', file_get_contents($path, false, null, 8, 4), $name.' is not a WebP file.');
        }
    }

    public function test_photos_respect_the_weight_budget(): void
    {
        foreach ($this->referencedPhotos() as $name) {
            $size = preg_match('/-(large|small)\.webp$/', $name, $m) ? $m[1] : null;
            $this->assertLessThanOrEqual(self::LIMITS[$size], filesize(public_path('images/glass/'.$name)), $name.' is over its budget.');
        }
    }
}

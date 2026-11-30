<?php

namespace Tests\Feature\Concerns;

/**
 * Lets page tests render the layout without a local `npm run build`: Vite is
 * pointed at a throwaway public path holding a minimal manifest.
 */
trait FakesViteManifest
{
    private string $fakePublicPath;

    protected function setUpFakeViteManifest(): void
    {
        $this->fakePublicPath = sys_get_temp_dir().'/tracker-apps-public-'.uniqid();
        mkdir($this->fakePublicPath.'/build', 0777, true);
        file_put_contents($this->fakePublicPath.'/build/manifest.json', json_encode([
            'resources/css/app.css' => [
                'file' => 'assets/app-test.css',
                'src' => 'resources/css/app.css',
                'isEntry' => true,
            ],
            'resources/js/header.js' => [
                'file' => 'assets/header-test.js',
                'src' => 'resources/js/header.js',
                'isEntry' => true,
            ],
        ]));

        $this->app->usePublicPath($this->fakePublicPath);
    }

    protected function tearDownFakeViteManifest(): void
    {
        @unlink($this->fakePublicPath.'/build/manifest.json');
        @rmdir($this->fakePublicPath.'/build');
        @rmdir($this->fakePublicPath);
    }
}

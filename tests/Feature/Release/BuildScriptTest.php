<?php

namespace Tests\Feature\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Feature\Release\Concerns\RunsReleaseScripts;

/**
 * scripts/release/build.sh against a tiny fixture repository in a temp directory. composer, npm and php are stubs that
 * record their calls, so nothing is downloaded and the real working tree is never touched.
 */
class BuildScriptTest extends TestCase
{
    use RunsReleaseScripts;

    private string $log;

    protected function tearDown(): void
    {
        $this->cleanReleaseTempDirs();
        parent::tearDown();
    }

    private function script(): string
    {
        return $this->posix($this->releaseRoot().'/scripts/release/build.sh');
    }

    /** A committed repository whose tracked files include decoys that must never reach the archive. */
    private function fixtureRepo(bool $withManifest = true): string
    {
        $repo = $this->releaseTempDir('fixture repo');
        $files = [
            '.gitignore' => "/dist\n/node_modules\n/vendor\n",
            'artisan' => "<?php // artisan\n",
            'composer.json' => "{\"name\":\"fixture/app\"}\n",
            'composer.lock' => "{}\n",
            'package.json' => "{}\n",
            'bootstrap/app.php' => "<?php // app\n",
            'bootstrap/cache/.gitignore' => "*\n!.gitignore\n",
            'bootstrap/cache/config.php' => "<?php // decoy cache\n",
            'app/Foo.php' => "<?php // foo\n",
            'app/.env.local' => "DECOY=1\n",
            'config/app.php' => "<?php return [];\n",
            'database/migrations/0001_x.php' => "<?php // migration\n",
            'database/database.sqlite' => 'decoy',
            'public/index.php' => "<?php // index\n",
            'public/.htaccess' => "# htaccess\n",
            'public/.env' => "DECOY=1\n",
            'public/hot' => 'http://[::1]:5173',
            'resources/views/a.blade.php' => "<p>hi</p>\n",
            'resources/js/app.js' => "// source, build only\n",
            'resources/css/app.css' => "/* source, build only */\n",
            'routes/web.php' => "<?php // routes\n",
            'storage/app/private/.gitignore' => "*\n!.gitignore\n",
            'storage/app/private/secret.txt' => 'decoy',
            'storage/framework/cache/data/.gitignore' => "*\n!.gitignore\n",
            'storage/framework/sessions/.gitignore' => "*\n!.gitignore\n",
            'storage/framework/sessions/sess_abc' => 'decoy',
            'storage/framework/views/.gitignore' => "*\n!.gitignore\n",
            'storage/logs/.gitignore' => "*\n!.gitignore\n",
            'storage/logs/laravel.log' => "decoy log\n",
            'vendor/autoload.php' => "<?php // vendor\n",
            'vendor/pkg/ca.pem' => "third-party certificate bundle\n",
            'app/secret.pem' => "decoy\n",
            'config/signing.key' => "decoy\n",
            'database/dump.sql' => "decoy dump\n",
            'database/schema/mysql-schema.sql' => "-- schema dump that migrate can load\n",
            'auth.json' => "{}\n",
            'public/debug.log' => "decoy\n",
            'tests/ExampleTest.php' => "<?php // test\n",
            'odd/tasks/plan.md' => "plan\n",
            '.atl/skill-registry.md' => "registry\n",
            'node_modules/pkg/index.js' => "// node module\n",
            'dist/old.tar.gz' => 'old',
            'docs/DEPLOY.md' => "# deploy\n",
            '.env' => "APP_KEY=base64:decoy\n",
            '.env.example' => "APP_NAME=Example\n",
            '.env.production' => "APP_ENV=production\n",
        ];
        if ($withManifest) {
            $files['public/build/manifest.json'] = "{}\n";
            $files['public/build/assets/app.css'] = "body{}\n";
        }
        foreach ($files as $path => $content) {
            if (! is_dir(dirname($repo.'/'.$path))) {
                mkdir(dirname($repo.'/'.$path), 0777, true);
            }
            file_put_contents($repo.'/'.$path, $content);
        }
        $this->git($repo, ['init', '-q', '-b', 'main']);
        $this->git($repo, ['add', '-f', '.']);
        $this->git($repo, ['commit', '-q', '-m', 'fixture']);

        return $repo;
    }

    /** Stubs for php, composer and npm that log their calls (the web build writes the manifest, composer a vendor). */
    private function buildStubs(): string
    {
        $this->log = $this->releaseTempDir('calls').'/calls.log';

        return $this->makeStubs(['php', 'composer', 'npm'], $this->log, 0, [
            'php' => 'case "${1:-}" in -v) echo "PHP 8.3.99 (stub)";; esac; exit 0',
            'composer' => 'case "${1:-}" in --version) echo "Composer version 2.99.0 stub";; install) mkdir -p vendor; echo "<?php // composer stub" > vendor/autoload.php;; esac; exit 0',
            'npm' => 'case "${1:-}" in --version) echo "10.0.0";; run) mkdir -p public/build; echo "{}" > public/build/manifest.json;; esac; exit 0',
        ]);
    }

    /** @param  list<string>  $args */
    private function build(string $repo, array $args, ?string $stubs = null): Process
    {
        return $this->runBash($this->script(), $args, $repo, [], $stubs ?? $this->buildStubs());
    }

    /** @return list<string> */
    private function archiveEntries(string $archive): array
    {
        $p = new Process([$this->bashBinary(), '-c', 'tar --force-local -tzf "$1"', '_', $archive]);
        $p->mustRun();
        $entries = array_map(fn ($e) => preg_replace('#^\./#', '', rtrim($e, "\r")), explode("\n", trim($p->getOutput())));

        return array_values(array_filter($entries, fn ($e) => $e !== ''));
    }

    private function onlyArchive(string $repo): string
    {
        $found = glob($repo.'/dist/tracker-apps-*.tar.gz') ?: [];
        $this->assertCount(1, $found, 'exactly one archive expected in dist/');

        return $this->posix($found[0]);
    }

    public function test_the_script_is_valid_bash(): void
    {
        $p = new Process([$this->bashBinary(), '-n', $this->script()]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_help_documents_the_flags(): void
    {
        $repo = $this->fixtureRepo();
        $p = $this->build($repo, ['--help']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        foreach (['--allow-dirty', '--skip-composer', '--skip-npm', '--with-tests', '--out'] as $flag) {
            $this->assertStringContainsString($flag, $p->getOutput());
        }
    }

    public function test_it_refuses_a_dirty_tree_unless_allowed(): void
    {
        $repo = $this->fixtureRepo();
        file_put_contents($repo.'/app/Foo.php', "<?php // edited\n");

        $refused = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertNotSame(0, $refused->getExitCode());
        $this->assertStringContainsString('uncommitted', $refused->getErrorOutput());
        $this->assertSame([], glob($repo.'/dist/tracker-apps-*') ?: []);

        $allowed = $this->build($repo, ['--skip-composer', '--skip-npm', '--allow-dirty']);
        $this->assertSame(0, $allowed->getExitCode(), $allowed->getErrorOutput());

        // The archive carries the working-tree edit, not the committed text, and says it is dirty.
        $extract = $this->releaseTempDir('extract');
        (new Process([$this->bashBinary(), '-c', 'tar --force-local -xzf "$1" -C "$2"', '_', $this->onlyArchive($repo), $extract]))->mustRun();
        $this->assertSame("<?php // edited\n", file_get_contents($extract.'/app/Foo.php'));
        $this->assertStringContainsString('dirty=true', (string) file_get_contents($extract.'/RELEASE_INFO'));
    }

    public function test_an_untracked_file_counts_as_dirty(): void
    {
        $repo = $this->fixtureRepo();
        file_put_contents($repo.'/app/New.php', "<?php\n");

        $this->assertNotSame(0, $this->build($repo, ['--skip-composer', '--skip-npm'])->getExitCode());
    }

    public function test_the_archive_holds_what_production_needs_and_nothing_else(): void
    {
        $repo = $this->fixtureRepo();
        $p = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $archive = $this->onlyArchive($repo);
        $this->assertMatchesRegularExpression('#/tracker-apps-[0-9a-f]{7,40}-\d{8}T\d{6}Z\.tar\.gz$#', $archive);
        $entries = $this->archiveEntries($archive);

        foreach (['artisan', 'composer.json', 'composer.lock', 'app/Foo.php', 'bootstrap/app.php', 'config/app.php',
            'database/migrations/0001_x.php', 'public/index.php', 'public/.htaccess', 'public/build/manifest.json',
            'public/build/assets/app.css', 'resources/views/a.blade.php', 'routes/web.php', 'vendor/autoload.php',
            'storage/logs/.gitignore', 'vendor/pkg/ca.pem', 'database/schema/mysql-schema.sql', 'storage/app/private/.gitignore', 'storage/framework/cache/data/.gitignore',
            'storage/framework/sessions/.gitignore', 'storage/framework/views/.gitignore', 'bootstrap/cache/.gitignore',
            'MANIFEST.sha256', 'RELEASE_INFO'] as $wanted) {
            $this->assertContains($wanted, $entries, "{$wanted} must be in the archive");
        }

        $forbidden = ['.env', '.env.example', '.env.production', 'app/.env.local', 'public/.env', '.git', 'node_modules',
            'tests', 'odd', '.atl', 'dist', 'docs', 'package.json', 'resources/js', 'resources/css', 'public/hot',
            'database/database.sqlite', 'storage/logs/laravel.log', 'storage/app/private/secret.txt',
            'storage/framework/sessions/sess_abc', 'bootstrap/cache/config.php', 'app/secret.pem', 'config/signing.key',
            'database/dump.sql', 'auth.json', 'public/debug.log'];
        foreach ($forbidden as $path) {
            foreach ($entries as $entry) {
                $this->assertFalse($entry === $path || str_starts_with($entry, $path.'/'), "{$path} must not be in the archive (found {$entry})");
            }
        }
        $this->assertSame([], array_values(array_filter($entries, fn ($e) => str_contains($e, '.env') || str_contains($e, '.git/'))));
    }

    public function test_the_manifest_and_the_archive_checksum_verify(): void
    {
        $repo = $this->fixtureRepo();
        $this->assertSame(0, $this->build($repo, ['--skip-composer', '--skip-npm'])->getExitCode());
        $archive = $this->onlyArchive($repo);

        $sidecar = $archive.'.sha256';
        $this->assertFileExists($sidecar);
        $check = new Process([$this->bashBinary(), '-c', 'cd "$1" && sha256sum -c "$2"', '_', dirname($archive), basename($archive).'.sha256']);
        $check->run();
        $this->assertSame(0, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());

        $extract = $this->releaseTempDir('extract');
        (new Process([$this->bashBinary(), '-c', 'tar --force-local -xzf "$1" -C "$2"', '_', $archive, $extract]))->mustRun();
        $manifest = (string) file_get_contents($extract.'/MANIFEST.sha256');
        $this->assertStringNotContainsString('MANIFEST.sha256', $manifest);
        $this->assertStringContainsString('artisan', $manifest);
        $verify = new Process([$this->bashBinary(), '-c', 'cd "$1" && sha256sum -c --quiet MANIFEST.sha256', '_', $extract]);
        $verify->run();
        $this->assertSame(0, $verify->getExitCode(), $verify->getOutput().$verify->getErrorOutput());

        // A modified file is caught by the manifest.
        file_put_contents($extract.'/app/Foo.php', 'tampered');
        $tampered = new Process([$this->bashBinary(), '-c', 'cd "$1" && sha256sum -c --quiet MANIFEST.sha256', '_', $extract]);
        $tampered->run();
        $this->assertNotSame(0, $tampered->getExitCode());
    }

    public function test_release_info_records_the_build(): void
    {
        $repo = $this->fixtureRepo();
        $this->assertSame(0, $this->build($repo, ['--skip-composer', '--skip-npm'])->getExitCode());
        $extract = $this->releaseTempDir('extract');
        (new Process([$this->bashBinary(), '-c', 'tar --force-local -xzf "$1" -C "$2"', '_', $this->onlyArchive($repo), $extract]))->mustRun();
        $info = (string) file_get_contents($extract.'/RELEASE_INFO');

        $this->assertStringContainsString('git_sha='.$this->git($repo, ['rev-parse', '--short=12', 'HEAD']), $info);
        $this->assertStringContainsString('git_branch=main', $info);
        $this->assertStringContainsString('dirty=false', $info);
        $this->assertMatchesRegularExpression('/^build_time_utc=\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/m', $info);
        $this->assertStringContainsString('php_version=PHP 8.3.99', $info);
        $this->assertStringContainsString('composer_version=Composer version 2.99.0', $info);
    }

    public function test_the_working_tree_is_never_altered(): void
    {
        $repo = $this->fixtureRepo();
        unlink($repo.'/vendor/autoload.php');
        $this->git($repo, ['add', '-A']);
        $this->git($repo, ['commit', '-q', '-m', 'drop vendor']);

        $p = $this->build($repo, []);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        // Real composer/npm steps ran, but in a temporary copy: the repo has no vendor and no new manifest.
        $this->assertFileDoesNotExist($repo.'/vendor/autoload.php');
        $this->assertSame('', $this->git($repo, ['status', '--porcelain']));
        $this->assertContains('vendor/autoload.php', $this->archiveEntries($this->onlyArchive($repo)));
    }

    public function test_composer_and_npm_run_with_the_production_flags_in_a_copy(): void
    {
        $repo = $this->fixtureRepo();
        $p = $this->build($repo, []);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringContainsString('composer install --no-dev --optimize-autoloader --no-interaction', $calls);
        $this->assertStringContainsString('npm ci', $calls);
        $this->assertStringContainsString('npm run build', $calls);
        $this->assertStringNotContainsString('artisan test', $calls);
    }

    public function test_the_skip_flags_skip_the_tools_and_with_tests_runs_the_suite_in_the_repo(): void
    {
        $repo = $this->fixtureRepo();
        $p = $this->build($repo, ['--skip-composer', '--skip-npm', '--with-tests']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringNotContainsString('composer install', $calls);
        $this->assertStringNotContainsString('npm ci', $calls);
        $this->assertStringContainsString('artisan test', $calls);
    }

    public function test_a_failing_suite_stops_the_build(): void
    {
        $repo = $this->fixtureRepo();
        $log = $this->releaseTempDir('calls').'/calls.log';
        $this->log = $log;
        $stubs = $this->makeStubs(['php', 'composer', 'npm'], $log, 0, [
            'php' => 'case "${1:-}" in -v) echo "PHP 8.3.99 (stub)"; exit 0;; artisan) exit 1;; esac; exit 0',
        ]);

        $p = $this->build($repo, ['--skip-composer', '--skip-npm', '--with-tests'], $stubs);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertSame([], glob($repo.'/dist/tracker-apps-*') ?: []);
    }

    public function test_skip_npm_refuses_assets_older_than_the_sources_and_records_where_they_came_from(): void
    {
        $repo = $this->fixtureRepo(withManifest: false);
        file_put_contents($repo.'/.gitignore', "/public/build\n", FILE_APPEND);
        $this->git($repo, ['commit', '-q', '-am', 'ignore the build output']);
        mkdir($repo.'/public/build', 0777, true);
        file_put_contents($repo.'/public/build/manifest.json', "{}\n");

        // The built manifest is older than a source file: stale assets are refused.
        touch($repo.'/public/build/manifest.json', time() - 3600);
        touch($repo.'/resources/css/app.css', time());
        $stale = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertNotSame(0, $stale->getExitCode());
        // The script names the first newer source `find` meets, and that order depends on the file system.
        $this->assertStringContainsString('public/build is older than resources/', $stale->getErrorOutput());
        $this->assertSame([], glob($repo.'/dist/tracker-apps-*') ?: []);

        // Fresh assets are accepted and RELEASE_INFO says they came from the working tree.
        touch($repo.'/public/build/manifest.json', time() + 60);
        $ok = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertSame(0, $ok->getExitCode(), $ok->getErrorOutput());
        $extract = $this->releaseTempDir('extract');
        (new Process([$this->bashBinary(), '-c', 'tar --force-local -xzf "$1" -C "$2"', '_', $this->onlyArchive($repo), $extract]))->mustRun();
        $this->assertStringContainsString('public_build=working-tree', (string) file_get_contents($extract.'/RELEASE_INFO'));
    }

    public function test_a_normal_build_records_that_the_assets_were_built_by_npm(): void
    {
        $repo = $this->fixtureRepo();
        $this->assertSame(0, $this->build($repo, [])->getExitCode());
        $extract = $this->releaseTempDir('extract');
        (new Process([$this->bashBinary(), '-c', 'tar --force-local -xzf "$1" -C "$2"', '_', $this->onlyArchive($repo), $extract]))->mustRun();

        $this->assertStringContainsString('public_build=npm', (string) file_get_contents($extract.'/RELEASE_INFO'));
    }

    public function test_a_missing_vite_manifest_stops_the_build(): void
    {
        $repo = $this->fixtureRepo(withManifest: false);

        $p = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('manifest.json', $p->getErrorOutput());
        $this->assertSame([], glob($repo.'/dist/tracker-apps-*') ?: []);
    }

    public function test_skip_npm_reuses_the_assets_already_built_in_the_repo(): void
    {
        $repo = $this->fixtureRepo(withManifest: false);
        file_put_contents($repo.'/.gitignore', "/public/build\n", FILE_APPEND);
        $this->git($repo, ['commit', '-q', '-am', 'ignore the build output']);
        mkdir($repo.'/public/build', 0777, true);
        file_put_contents($repo.'/public/build/manifest.json', "{}\n");

        $p = $this->build($repo, ['--skip-composer', '--skip-npm']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertContains('public/build/manifest.json', $this->archiveEntries($this->onlyArchive($repo)));
    }

    public function test_it_refuses_to_run_outside_a_repo_root(): void
    {
        $repo = $this->fixtureRepo();
        $p = $this->build($repo.'/app', ['--skip-composer', '--skip-npm']);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('repository root', $p->getErrorOutput());
    }

    public function test_built_archives_and_the_local_deploy_config_are_git_ignored(): void
    {
        $root = $this->releaseRoot();
        foreach (['dist/tracker-apps-abc-20260101T000000Z.tar.gz', 'scripts/release/deploy.conf'] as $path) {
            $p = new Process(['git', 'check-ignore', '-q', $path], $root);
            $p->run();
            $this->assertSame(0, $p->getExitCode(), "{$path} must be ignored by git");
        }
        $p = new Process(['git', 'check-ignore', '-q', 'scripts/release/deploy.conf.example'], $root);
        $p->run();
        $this->assertSame(1, $p->getExitCode(), 'the example config must stay tracked');
    }

    public function test_the_script_never_calls_the_network_tools(): void
    {
        $source = (string) file_get_contents($this->releaseRoot().'/scripts/release/build.sh');
        $this->assertDoesNotMatchRegularExpression('/^\s*(ssh|scp|rsync|curl|wget|sftp)\b/m', $source);
        $this->assertStringNotContainsString('eval ', $source);
    }
}

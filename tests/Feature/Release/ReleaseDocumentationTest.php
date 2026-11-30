<?php

namespace Tests\Feature\Release;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/DEPLOY.md is an operational document: a wrong command or a misspelt key costs a failed release. These tests keep
 * it honest against the code: every artisan command it names is registered, every environment key it names is read by
 * the application, the links resolve and no secret-looking value slipped in.
 */
class ReleaseDocumentationTest extends TestCase
{
    /** Names that belong to the release tooling (script variables, archive files), not to the application settings. */
    private const SCRIPT_VARIABLES = [
        'SSH_TARGET', 'REMOTE_BASE', 'PHP_BIN', 'KEEP_RELEASES', 'HEALTH_URL', 'DEPLOY_CONF', 'HEALTH_RETRY_SECONDS', 'HEALTH_WAIT_SECONDS', 'DEPLOY_DIST_DIR', 'RELEASE_INFO',
    ];

    private function doc(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/DEPLOY.md')));
    }

    /** @return list<string> */
    private function artisanCommandsNamed(): array
    {
        preg_match_all('/\bartisan\s+([a-z][a-z0-9:_-]*)/', $this->doc(), $m);

        return array_values(array_unique($m[1]));
    }

    /** @return list<string> */
    private function applicationSource(): array
    {
        $files = [];
        foreach (['config', 'app', 'bootstrap'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $files;
    }

    /** @return list<string> keys named in dotenv fences, in the env tables of section 4 and as inline code anywhere */
    private function keysNamed(): array
    {
        $doc = $this->doc();
        $keys = [];

        preg_match_all('/```dotenv\n(.*?)```/s', $doc, $fences);
        foreach ($fences[1] as $block) {
            preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $block, $m);
            array_push($keys, ...$m[1]);
        }

        if (preg_match('/^## 4\. Server `\.env` reference\n(.*?)^## 5\./ms', $doc, $section)) {
            preg_match_all('/^\| `([A-Z][A-Z0-9_]*)` \|/m', $section[1], $m);
            array_push($keys, ...$m[1]);
        }

        preg_match_all('/`([A-Z][A-Z0-9]*_[A-Z0-9_]+)`/', $doc, $inline);
        array_push($keys, ...$inline[1]);

        return array_values(array_diff(array_unique($keys), self::SCRIPT_VARIABLES));
    }

    public function test_every_artisan_command_named_in_the_runbook_exists(): void
    {
        $named = $this->artisanCommandsNamed();
        $this->assertGreaterThan(15, count($named), 'the parser found suspiciously few commands');

        $registered = array_keys(Artisan::all());
        foreach ($named as $command) {
            $this->assertContains($command, $registered, "docs/DEPLOY.md names `artisan {$command}`, which is not a registered command");
        }

        foreach (['migrate', 'db:seed', 'app:preflight', 'companies:set-tenant', 'users:create-admin', 'identities:approve',
            'config:cache', 'route:cache', 'view:cache', 'event:cache', 'queue:restart', 'queue:work', 'schedule:run', 'down', 'up',
            'key:generate', 'mail:preview', 'digest:send', 'recipients:list', 'mail:flush-outbox'] as $required) {
            $this->assertContains($required, $named, "the runbook should mention `{$required}`");
        }
    }

    public function test_every_environment_key_named_in_the_runbook_is_read_by_the_application(): void
    {
        $keys = $this->keysNamed();
        $this->assertGreaterThan(30, count($keys), 'the parser found suspiciously few keys');

        $source = implode("\n", $this->applicationSource());
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression(
                "/['\"]".preg_quote($key, '/')."['\"]/",
                $source,
                "docs/DEPLOY.md names {$key}, but no file in config/, app/ or bootstrap/ reads it",
            );
        }

        foreach (['APP_KEY', 'APP_URL', 'DB_PASSWORD', 'GRAPH_INBOUND_ENABLED', 'GRAPH_MAIL_ENABLED', 'TRUSTED_PROXIES',
            'SECURITY_HSTS_ENABLED', 'SECURITY_HSTS_MAX_AGE', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', 'DIGEST_TIME',
            'MICROSOFT_REDIRECT_URI', 'MAIL_GRAPH_MAILBOX', 'QUEUE_CONNECTION'] as $required) {
            $this->assertContains($required, $keys);
        }
    }

    public function test_the_runbook_covers_every_key_of_the_application_specific_configuration_files(): void
    {
        $documented = $this->keysNamed();

        foreach (['graph', 'microsoft', 'digest', 'security'] as $file) {
            $php = (string) file_get_contents(base_path("config/{$file}.php"));
            preg_match_all("/env\('([A-Z0-9_]+)'/", $php, $m);
            foreach ($m[1] as $key) {
                $this->assertContains($key, $documented, "config/{$file}.php reads {$key}, which docs/DEPLOY.md does not mention");
            }
        }
    }

    public function test_the_starter_env_only_uses_documented_keys_and_keeps_inbound_off(): void
    {
        $doc = $this->doc();
        preg_match('/### 4\.8 Starter file\n\n```dotenv\n(.*?)```/s', $doc, $block);
        $this->assertNotEmpty($block, 'section 4.8 must hold the starter file');

        preg_match_all('/^([A-Z][A-Z0-9_]*)=(.*)$/m', $block[1], $m, PREG_SET_ORDER);
        $starter = [];
        foreach ($m as $line) {
            $starter[$line[1]] = $line[2];
        }

        $this->assertSame('false', $starter['GRAPH_INBOUND_ENABLED']);
        $this->assertSame('false', $starter['GRAPH_MAIL_ENABLED'], 'mail starts off until a manual test');
        $this->assertSame('production', $starter['APP_ENV']);
        $this->assertSame('false', $starter['APP_DEBUG']);
        $this->assertSame('database', $starter['QUEUE_CONNECTION']);
        $this->assertSame(array_keys($starter), array_values(array_unique(array_keys($starter))), 'a key listed twice: the last one would win');

        preg_match('/^## 4\. Server `\.env` reference\n(.*?)^### 4\.8/ms', $doc, $tables);
        foreach (array_keys($starter) as $key) {
            $this->assertStringContainsString("| `{$key}` |", $tables[1], "{$key} is in the starter file but has no row in the tables");
        }
    }

    public function test_the_runbook_holds_no_real_looking_secret(): void
    {
        $doc = $this->doc();

        $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', $doc, 'a real GUID');
        $this->assertDoesNotMatchRegularExpression('#base64:[A-Za-z0-9+/=]{20,}#', $doc, 'a real app key');
        $this->assertDoesNotMatchRegularExpression('/(password|secret)\s*=\s*(?!<|["\']?<)[^\s<]{6,}/i', $doc, 'a password or secret value');
        $this->assertDoesNotMatchRegularExpression('/mysqldump[^\n]*\s(-p\S|--password)/', $doc, 'a database password on a command line');
    }

    public function test_the_cron_lines_and_the_release_commands_match_the_scripts(): void
    {
        $doc = $this->doc();

        $log = '>> /home/<cpanel-user>/<app-folder>/shared/storage/logs/cron.log 2>&1';
        $schedule = '* * * * * cd /home/<cpanel-user>/<app-folder>/current && /usr/local/bin/ea-php83 artisan schedule:run '.$log;
        $queue = '* * * * * cd /home/<cpanel-user>/<app-folder>/current && /usr/local/bin/ea-php83 artisan queue:work --stop-when-empty --max-time=50 '.$log;
        $this->assertStringContainsString($schedule, $doc);
        $this->assertStringContainsString($queue, $doc);
        $this->assertStringNotContainsString('/dev/null 2>&1', preg_replace('/^- The output goes.*$/m', '', $doc) ?? '', 'the cron output must not be thrown away');

        // The README carries the very same two lines.
        $readme = str_replace("\r\n", "\n", (string) file_get_contents(base_path('README.md')));
        $this->assertStringContainsString($schedule, $readme);
        $this->assertStringContainsString($queue, $readme);
        $this->assertDoesNotMatchRegularExpression('#cd /home/<user>/<app>#', $readme, 'the old cron lines (no current/, output to /dev/null) are gone from the README');
        $this->assertStringNotContainsString('>> /dev/null 2>&1', $readme);

        foreach (['build.sh', 'deploy.sh', 'rollback.sh', 'deploy.conf.example'] as $file) {
            $this->assertFileExists(base_path("scripts/release/{$file}"));
            $this->assertStringContainsString("scripts/release/{$file}", $doc);
        }
        $this->assertStringContainsString('--execute', $doc);
        $this->assertStringContainsString('--archive', $doc);
        $this->assertStringContainsString('--allow-dirty-archive', $doc);
        $this->assertStringContainsString('db:wipe', $doc, 'the restore must start from an emptied database');
        $this->assertStringContainsString('Do not run `rollback.sh`', str_replace('**', '', $doc), 'case A of the failure guide must forbid rollback.sh');
        $this->assertStringContainsString('dry run', strtolower($doc));
        $this->assertStringContainsString('to verify', strtolower($doc));

        // The commands the scripts run on the server are the ones the runbook describes.
        $deploy = (string) file_get_contents(base_path('scripts/release/deploy.sh'));
        foreach (['migrate --force', 'config:cache', 'route:cache', 'view:cache', 'event:cache', 'app:preflight', 'queue:restart', 'mv -T'] as $needle) {
            $this->assertStringContainsString($needle, $deploy.(string) file_get_contents(base_path('scripts/release/common.sh')), "the scripts no longer run `{$needle}`");
            $this->assertStringContainsString($needle, $doc, "the runbook does not mention `{$needle}`");
        }
    }

    public function test_internal_and_readme_links_resolve(): void
    {
        $doc = $this->doc();
        $anchors = $this->anchorsOf($doc);
        $readmeAnchors = $this->anchorsOf((string) file_get_contents(base_path('README.md')));

        preg_match_all('/\]\(#([^)]+)\)/', $doc, $internal);
        $this->assertNotEmpty($internal[1]);
        foreach (array_unique($internal[1]) as $anchor) {
            $this->assertContains($anchor, $anchors, "broken link #{$anchor} in docs/DEPLOY.md");
        }

        preg_match_all('/\]\(\.\.\/README\.md#([^)]+)\)/', $doc, $readme);
        $this->assertNotEmpty($readme[1]);
        foreach (array_unique($readme[1]) as $anchor) {
            $this->assertContains($anchor, $readmeAnchors, "broken link README.md#{$anchor} in docs/DEPLOY.md");
        }
    }

    public function test_the_readme_has_a_release_section_that_links_the_runbook(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        $this->assertMatchesRegularExpression('/^## Release$/m', $readme);
        $this->assertStringContainsString('docs/DEPLOY.md', $readme);
        $this->assertStringContainsString('dry run', strtolower($readme));
        $this->assertStringContainsString('--execute', $readme);
        $this->assertStringNotContainsString('--max-time=55', $readme, 'the cron lines in the README and the runbook must agree');
    }

    /** @return list<string> GitHub-style heading anchors */
    private function anchorsOf(string $markdown): array
    {
        $markdown = preg_replace('/```.*?```/s', '', str_replace("\r\n", "\n", $markdown)) ?? '';
        preg_match_all('/^#{1,6}\s+(.+)$/m', $markdown, $m);

        return array_map(function (string $heading): string {
            $slug = strtolower(trim($heading));
            $slug = str_replace('`', '', $slug);
            $slug = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $slug) ?? '';

            return str_replace(' ', '-', $slug);
        }, $m[1]);
    }
}

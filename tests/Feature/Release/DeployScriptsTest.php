<?php

namespace Tests\Feature\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Feature\Release\Concerns\RunsReleaseScripts;

/**
 * deploy.sh and rollback.sh must never touch a network in their default mode, and must refuse --execute without a
 * complete, non-placeholder configuration. ssh, scp, rsync and curl are replaced by stubs that log the call and fail;
 * every test asserts what that log holds. Nothing here contacts a host.
 */
class DeployScriptsTest extends TestCase
{
    use RunsReleaseScripts;

    private const ARCHIVE_NAME = 'tracker-apps-0123456789ab-20261105T120000Z.tar.gz';

    private const RELEASE_ID = '20261105T120000Z-0123456789ab';

    private string $log;

    protected function tearDown(): void
    {
        $this->cleanReleaseTempDirs();
        parent::tearDown();
    }

    private function scriptPath(string $name): string
    {
        return $this->posix($this->releaseRoot().'/scripts/release/'.$name);
    }

    /** @return array<string, string> */
    private function validConfig(): array
    {
        return [
            'SSH_TARGET' => 'tracker-ci',
            'REMOTE_BASE' => '/home/ci/tracker-apps',
            'PHP_BIN' => '/usr/local/bin/ea-php83',
            'KEEP_RELEASES' => '5',
            'HEALTH_URL' => 'https://tracker.invalid/up',
        ];
    }

    /** @param  array<string, string>  $values */
    private function writeConfig(array $values, ?string $dir = null): string
    {
        $dir ??= $this->releaseTempDir('conf');
        $lines = ['# test configuration'];
        foreach ($values as $k => $v) {
            $lines[] = "{$k}={$v}";
        }
        file_put_contents($dir.'/deploy.conf', implode("\n", $lines)."\n");

        return $dir.'/deploy.conf';
    }

    /** A fake archive with a matching .sha256, in a directory whose name contains a space. */
    private function makeArchive(string $name = self::ARCHIVE_NAME, bool $validChecksum = true): string
    {
        $dir = $this->releaseTempDir('dist dir');
        file_put_contents($dir.'/'.$name, 'not really a tarball');
        $hash = $validChecksum ? hash('sha256', 'not really a tarball') : str_repeat('0', 64);
        file_put_contents($dir.'/'.$name.'.sha256', "{$hash}  {$name}\n");

        return $dir.'/'.$name;
    }

    /** @return string stubs dir; ssh, scp, rsync and curl fail by default and log to $this->log */
    private function stubs(array $bodies = []): string
    {
        $this->log = $this->releaseTempDir('calls').'/calls.log';

        return $this->makeStubs(['ssh', 'scp', 'rsync', 'curl'], $this->log, 97, $bodies);
    }

    /** Stubs that succeed, record the call and the script sent on stdin; ssh fails when $failOn appears in its arguments. */
    private function succeedingStubs(?string $failOn = null): string
    {
        $this->log = $this->releaseTempDir('calls').'/calls.log';
        $stdinLog = dirname($this->log).'/stdin.log';
        $fail = $failOn === null ? '' : 'case "$*" in *"'.$failOn.'"*) exit 1;; esac';

        return $this->makeStubs(['ssh', 'scp', 'rsync', 'curl'], $this->log, 0, [
            'ssh' => $fail."\nif [ ! -t 0 ]; then cat >> ".escapeshellarg($stdinLog)."; fi\ncase \"\$*\" in *'bash -s'*) echo ".self::RELEASE_ID.";; esac\nexit 0",
            'curl' => 'printf 200; exit 0',
            'scp' => 'exit 0',
        ]);
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function runScript(string $script, array $args, ?string $stubs = null, array $env = []): Process
    {
        return $this->runBash($this->scriptPath($script), $args, $this->releaseTempDir('cwd'), $env, $stubs ?? $this->stubs());
    }

    private function assertNothingRemoteRan(): void
    {
        $this->assertSame([], $this->stubCalls($this->log), 'ssh, scp, rsync or curl was called');
    }

    /** @param  list<string>  $needles in the order they must appear */
    private function assertInOrder(string $haystack, array $needles): void
    {
        $offset = 0;
        foreach ($needles as $needle) {
            $pos = strpos($haystack, $needle, $offset);
            $this->assertNotFalse($pos, "'{$needle}' is missing or out of order in:\n{$haystack}");
            $offset = $pos + strlen($needle);
        }
    }

    // --- syntax and hygiene -----------------------------------------------------------------------------------------

    #[DataProvider('scripts')]
    public function test_every_script_is_valid_bash(string $name): void
    {
        $p = new Process([$this->bashBinary(), '-n', $this->scriptPath($name)]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        return ['build' => ['build.sh'], 'common' => ['common.sh'], 'deploy' => ['deploy.sh'], 'rollback' => ['rollback.sh']];
    }

    #[DataProvider('scripts')]
    public function test_scripts_follow_the_shell_safety_rules(string $name): void
    {
        $source = (string) file_get_contents($this->releaseRoot().'/scripts/release/'.$name);

        $this->assertDoesNotMatchRegularExpression('/(^|[\s;&|(`])eval\s/m', $source, 'no eval');
        $this->assertDoesNotMatchRegularExpression('/^\s*(source|\.)\s+"?\$\{?(CONFIG|CONF)/m', $source, 'the config is never sourced');
        $this->assertDoesNotMatchRegularExpression('/--password|MYSQL_PWD|\s-p["\']?\$/', $source, 'no database password on a command line');
        if ($name !== 'common.sh') {
            $this->assertStringContainsString('set -euo pipefail', $source);
        }
    }

    public function test_the_deploy_scripts_do_not_use_rsync_or_sudo(): void
    {
        foreach (['deploy.sh', 'rollback.sh', 'common.sh'] as $name) {
            $source = (string) file_get_contents($this->releaseRoot().'/scripts/release/'.$name);
            $this->assertDoesNotMatchRegularExpression('/^\s*(rsync|sudo|wget)\b/m', $source, $name);
        }
    }

    #[DataProvider('helpable')]
    public function test_help_explains_the_dry_run_default(string $name): void
    {
        $p = $this->runScript($name, ['--help']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('--execute', $p->getOutput());
        $this->assertStringContainsString('DRY RUN BY DEFAULT', $p->getOutput());
        $this->assertNothingRemoteRan();
    }

    /** @return array<string, array{string}> */
    public static function helpable(): array
    {
        return ['deploy' => ['deploy.sh'], 'rollback' => ['rollback.sh']];
    }

    // --- default mode: print the plan, call nothing -----------------------------------------------------------------

    public function test_deploy_default_mode_prints_the_full_plan_and_calls_nothing(): void
    {
        $archive = $this->makeArchive();
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $archive]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertNothingRemoteRan();

        $out = $p->getOutput();
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('DRY RUN COMPLETE: no remote command ran.', $out);
        $this->assertStringNotContainsString('--execute would refuse', $out, 'a complete config must not be flagged');
        $this->assertStringContainsString('checksum OK', $out);

        $this->assertInOrder($out, [
            'sha256sum --check',
            'scp -o BatchMode=yes',
            '/home/ci/tracker-apps/incoming/',
            'sha256sum --check -- '.self::ARCHIVE_NAME.'.sha256',
            'tar -xzf',
            'MANIFEST.sha256',
            'ln -sfn ../../shared/storage',
            'ln -sfn ../../shared/.env',
            'artisan down --retry=60',
            'mysqldump --defaults-extra-file',
            'artisan migrate --force',
            'artisan config:cache',
            'artisan route:cache',
            'artisan view:cache',
            'artisan event:cache',
            'app:preflight',
            'ln -sfn releases/'.self::RELEASE_ID.' current.next && mv -T current.next current',
            'artisan up',
            'artisan queue:restart',
            'curl --silent',
            'https://tracker.invalid/up',
            'removed releases/',
            'rollback.sh --execute',
        ]);

        // Host, base, PHP binary and the release id are substituted.
        $this->assertStringContainsString('tracker-ci', $out);
        $this->assertStringContainsString('/usr/local/bin/ea-php83', $out);
        $this->assertStringContainsString('releases/'.self::RELEASE_ID, $out);
        // The archive lives in a directory with a space: it is shell-quoted in the printed commands.
        $this->assertMatchesRegularExpression('#dist\\\\ dir-[0-9a-f]+/'.preg_quote(self::ARCHIVE_NAME, '#').'#', $out);
    }

    public function test_deploy_plan_never_puts_a_password_on_a_command_line(): void
    {
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()]);
        $out = $p->getOutput();

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringNotContainsString('--password', $out);
        $this->assertStringNotContainsString('MYSQL_PWD', $out);
        $this->assertDoesNotMatchRegularExpression('/mysqldump[^\n]*\s-p\S/', $out);
        $this->assertStringContainsString('defaults-extra-file', $out);
    }

    public function test_deploy_aborts_on_preflight_before_the_switch_in_the_plan(): void
    {
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()]);
        $out = $p->getOutput();

        $this->assertInOrder($out, ['app:preflight', 'mv -T current.next current']);
        $this->assertStringContainsString('a failure aborts BEFORE the switch', $out);
    }

    public function test_deploy_flags_adjust_the_plan(): void
    {
        $archive = $this->makeArchive();
        $conf = $this->writeConfig($this->validConfig());

        $first = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $archive, '--first-install'])->getOutput();
        $this->assertStringContainsString('Mode: first install', $first);
        $this->assertStringContainsString('company_tenant', $first);
        $this->assertStringContainsString('Health check skipped (first install)', $first);
        $this->assertStringNotContainsString('curl --silent', $first);

        $skip = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $archive, '--skip-backup'])->getOutput();
        $this->assertStringContainsString('SKIPPED', $skip);
        $this->assertStringNotContainsString('mysqldump --defaults-extra-file', $skip);

        $normal = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $archive])->getOutput();
        $this->assertStringNotContainsString('Mode: first install', $normal);
    }

    public function test_deploy_dry_run_notes_what_would_stop_a_real_run_but_still_exits_zero(): void
    {
        $archive = $this->makeArchive();
        $conf = $this->writeConfig(['SSH_TARGET' => '<ssh-alias>'] + $this->validConfig());

        $p = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $archive]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('--execute would refuse to start', $p->getOutput());
        $this->assertStringContainsString('SSH_TARGET still looks like a placeholder', $p->getOutput());
        $this->assertNothingRemoteRan();
    }

    public function test_deploy_reads_the_configuration_from_the_environment_and_the_environment_wins(): void
    {
        $archive = $this->makeArchive();
        $conf = $this->writeConfig(['SSH_TARGET' => 'from-file-host'] + $this->validConfig());

        $p = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $archive], null, ['SSH_TARGET' => 'from-env-host']);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('from-env-host', $p->getOutput());
        $this->assertStringNotContainsString('from-file-host', $p->getOutput());

        $onlyEnv = $this->runScript('deploy.sh', ['--archive', $archive, '--config', $this->releaseTempDir('empty').'/none.conf'], null, $this->validConfig());
        $this->assertNotSame(0, $onlyEnv->getExitCode(), 'a --config that does not exist is an error, not a silent skip');

        $viaVar = $this->runScript('deploy.sh', ['--archive', $archive], null, $this->validConfig() + ['DEPLOY_CONF' => $this->releaseTempDir('empty').'/none.conf']);
        $this->assertSame(0, $viaVar->getExitCode(), $viaVar->getErrorOutput());
        $this->assertStringContainsString('tracker-ci', $viaVar->getOutput());
        $this->assertNothingRemoteRan();
    }

    public function test_the_release_id_comes_from_the_archive_name(): void
    {
        $ok = $this->makeArchive('tracker-apps-abcdef0123456789-dirty-20270102T030405Z.tar.gz');
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $ok]);
        $this->assertStringContainsString('releases/20270102T030405Z-abcdef0123456789-dirty', $p->getOutput());

        $bad = $this->makeArchive('whatever.tar.gz');
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $bad]);
        $this->assertSame(0, $p->getExitCode());
        $this->assertStringContainsString('the archive name must look like', $p->getOutput());
    }

    public function test_rollback_default_mode_prints_the_plan_and_calls_nothing(): void
    {
        $p = $this->runScript('rollback.sh', ['--config', $this->writeConfig($this->validConfig())]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertNothingRemoteRan();
        $out = $p->getOutput();
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertInOrder($out, [
            'readlink current',
            'ln -sfn releases/PREVIOUS_RELEASE current.next && mv -T current.next current',
            'artisan up',
            'artisan queue:restart',
            'curl --silent',
        ]);
        $this->assertStringContainsString('NOT changed', $out);
    }

    public function test_rollback_to_a_named_release_and_its_validation(): void
    {
        $conf = $this->writeConfig($this->validConfig());
        $p = $this->runScript('rollback.sh', ['--config', $conf, '--to', '20261104T010203Z-aaaaaaaaaaaa']);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('releases/20261104T010203Z-aaaaaaaaaaaa current.next', $p->getOutput());

        foreach (['../../etc', 'current', '20261104T010203Z-aaaaaaaaaaaa; rm -rf /', ''] as $bad) {
            $p = $this->runScript('rollback.sh', ['--config', $conf, '--to', $bad]);
            $this->assertNotSame(0, $p->getExitCode(), "--to '{$bad}' must be refused");
        }
        $this->assertNothingRemoteRan();
    }

    // --- --execute refuses incomplete configuration ------------------------------------------------------------------

    public function test_execute_without_any_configuration_refuses_and_calls_nothing(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--archive', $this->makeArchive(), '--config', $this->releaseTempDir('e').'/missing.conf']);
        $this->assertNotSame(0, $p->getExitCode());

        $p = $this->runScript('deploy.sh', ['--execute', '--archive', $this->makeArchive()], null, ['DEPLOY_CONF' => $this->releaseTempDir('e').'/missing.conf']);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('SSH_TARGET is missing', $p->getErrorOutput());
        $this->assertStringContainsString('REMOTE_BASE is missing', $p->getErrorOutput());
        $this->assertStringContainsString('Nothing was run', $p->getErrorOutput());
        $this->assertNothingRemoteRan();

        $p = $this->runScript('rollback.sh', ['--execute'], null, ['DEPLOY_CONF' => $this->releaseTempDir('e').'/missing.conf']);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertNothingRemoteRan();
    }

    /** @return array<string, array{string, string}> */
    public static function badValues(): array
    {
        return [
            'placeholder ssh target' => ['SSH_TARGET', '<ssh-alias>'],
            'example host' => ['SSH_TARGET', 'cpanel.example.com'],
            'option injection' => ['SSH_TARGET', '-oProxyCommand=touch'],
            'shell metacharacters in the target' => ['SSH_TARGET', 'host;reboot'],
            'placeholder base' => ['REMOTE_BASE', '/home/<cpanel-user>/<app-folder>'],
            'parent directory in the base' => ['REMOTE_BASE', '/home/ci/../root'],
            'base inside public_html' => ['REMOTE_BASE', '/home/ci/public_html/tracker'],
            'base inside www' => ['REMOTE_BASE', 'www/tracker'],
            'space in the base' => ['REMOTE_BASE', '/home/ci/my app'],
            'command substitution in the base' => ['REMOTE_BASE', '/home/ci/$(id)'],
            'placeholder php' => ['PHP_BIN', '/usr/local/bin/<ea-php83-or-your-binary>'],
            'changeme php' => ['PHP_BIN', 'changeme'],
            'php with arguments' => ['PHP_BIN', 'php -d memory_limit=1'],
            'keep one release' => ['KEEP_RELEASES', '1'],
            'keep not a number' => ['KEEP_RELEASES', 'many'],
            'keep too many' => ['KEEP_RELEASES', '500'],
            'placeholder health url' => ['HEALTH_URL', 'https://<app-host>/up'],
            'plain http health url' => ['HEALTH_URL', 'http://tracker.invalid/up'],
            'health url with credentials' => ['HEALTH_URL', 'https://user:pw@tracker.invalid/up'],
            'health url with a query' => ['HEALTH_URL', 'https://tracker.invalid/up?x=1'],
        ];
    }

    #[DataProvider('badValues')]
    public function test_execute_refuses_a_bad_or_placeholder_value_and_calls_nothing(string $key, string $value): void
    {
        $conf = $this->writeConfig([$key => $value] + $this->validConfig());

        $deploy = $this->runScript('deploy.sh', ['--execute', '--config', $conf, '--archive', $this->makeArchive()]);
        $this->assertNotSame(0, $deploy->getExitCode());
        $this->assertStringContainsString($key, $deploy->getErrorOutput());
        $this->assertStringContainsString('Nothing was run', $deploy->getErrorOutput());
        $this->assertNothingRemoteRan();

        $rollback = $this->runScript('rollback.sh', ['--execute', '--config', $conf]);
        $this->assertNotSame(0, $rollback->getExitCode());
        $this->assertNothingRemoteRan();
    }

    public function test_the_shipped_example_is_refused_untouched(): void
    {
        $example = $this->releaseRoot().'/scripts/release/deploy.conf.example';
        $this->assertFileExists($example);
        $content = (string) file_get_contents($example);
        foreach (['SSH_TARGET', 'REMOTE_BASE', 'PHP_BIN', 'KEEP_RELEASES', 'HEALTH_URL'] as $key) {
            $this->assertMatchesRegularExpression('/^'.$key.'=/m', $content);
        }

        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->posix($example), '--archive', $this->makeArchive()]);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('placeholder', $p->getErrorOutput());
        $this->assertNothingRemoteRan();
    }

    public function test_execute_refuses_a_missing_or_corrupt_archive_before_any_remote_call(): void
    {
        $conf = $this->writeConfig($this->validConfig());

        $p = $this->runScript('deploy.sh', ['--execute', '--config', $conf, '--archive', $this->releaseTempDir('d').'/'.self::ARCHIVE_NAME]);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('no archive', $p->getErrorOutput());

        $corrupt = $this->makeArchive(validChecksum: false);
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $conf, '--archive', $corrupt]);
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('does not match', $p->getErrorOutput());

        $dry = $this->runScript('deploy.sh', ['--config', $conf, '--archive', $corrupt]);
        $this->assertSame(0, $dry->getExitCode());
        $this->assertStringContainsString('does not match', $dry->getOutput());
        $this->assertNothingRemoteRan();
    }

    public function test_a_config_file_is_text_and_is_never_executed(): void
    {
        $marker = $this->releaseTempDir('marker').'/pwned';
        $dir = $this->releaseTempDir('conf');
        file_put_contents($dir.'/deploy.conf', "SSH_TARGET=\$(touch {$marker})\nREMOTE_BASE=`touch {$marker}`\nPHP_BIN=/usr/local/bin/ea-php83\nKEEP_RELEASES=5\nHEALTH_URL=https://tracker.invalid/up\n");

        $p = $this->runScript('deploy.sh', ['--execute', '--config', $dir.'/deploy.conf', '--archive', $this->makeArchive()]);

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertFileDoesNotExist($marker);
        $this->assertNothingRemoteRan();
    }

    public function test_conflicting_mode_flags_and_unknown_options_are_refused(): void
    {
        $this->assertNotSame(0, $this->runScript('deploy.sh', ['--execute', '--dry-run'])->getExitCode());
        $this->assertNotSame(0, $this->runScript('deploy.sh', ['--nope'])->getExitCode());
        $this->assertNotSame(0, $this->runScript('rollback.sh', ['--execute', '--dry-run'])->getExitCode());
        $this->assertNothingRemoteRan();
    }

    // --- --execute with stubs: order, arguments, abort behaviour ----------------------------------------------------

    public function test_execute_stops_at_the_first_failing_remote_call(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()]);

        $this->assertNotSame(0, $p->getExitCode());
        $calls = $this->stubCalls($this->log);
        $this->assertCount(1, $calls, implode("\n", $calls));
        $this->assertStringStartsWith('ssh -o BatchMode=yes', $calls[0]);
        $this->assertStringContainsString('bash -s -- acquire /home/ci/tracker-apps deploy-'.self::RELEASE_ID, $calls[0], 'the lock is the first remote step');
        $this->assertStringNotContainsString('rsync', implode("\n", $calls));
    }

    public function test_execute_runs_every_step_in_order_with_key_only_ssh(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs());

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());
        $calls = implode("\n", $this->stubCalls($this->log));

        foreach (array_filter(explode("\n", $calls), fn ($l) => preg_match('/^(ssh|scp) /', $l)) as $line) {
            $this->assertStringStartsWith(explode(' ', $line)[0].' -o BatchMode=yes ', $line, 'every ssh and scp call is key-only');
        }
        $this->assertStringNotContainsString('rsync', $calls);
        $this->assertInOrder($calls, [
            'bash -s -- acquire /home/ci/tracker-apps deploy-'.self::RELEASE_ID,
            'bash -s -- /home/ci/tracker-apps /usr/local/bin/ea-php83 strict',
            'scp -o BatchMode=yes',
            'sha256sum --check',
            'bash -s -- /home/ci/tracker-apps '.self::RELEASE_ID.' '.self::ARCHIVE_NAME,
            'artisan down --retry=60',
            'bash -s -- /home/ci/tracker-apps '.self::RELEASE_ID.' /usr/local/bin/ea-php83 pre-migrate-'.self::RELEASE_ID.'-',
            'migrate --force',
            'config:cache',
            'route:cache',
            'view:cache',
            'event:cache',
            'bash -s -- /home/ci/tracker-apps '.self::RELEASE_ID.' /usr/local/bin/ea-php83 strict',
            'mv -T current.next current',
            'artisan up',
            'readlink current',
            'about --only=environment',
            'queue:restart',
            'curl --silent',
            'bash -s -- /home/ci/tracker-apps 5 '.self::ARCHIVE_NAME,
            'bash -s -- release /home/ci/tracker-apps deploy-'.self::RELEASE_ID,
        ]);
        $this->assertStringContainsString('release '.self::RELEASE_ID.' is live', $p->getOutput());

        // The scripts sent on stdin never hold a password, and the backup reads the credentials on the server.
        $stdin = (string) file_get_contents(dirname($this->log).'/stdin.log');
        $this->assertStringContainsString('defaults-extra-file', $stdin);
        $this->assertStringNotContainsString('--password', $stdin);
        $this->assertStringNotContainsString('MYSQL_PWD', $stdin);
    }

    public function test_first_install_executes_without_the_health_check(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--first-install', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs());

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());
        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringContainsString('mv -T current.next current', $calls);
        $this->assertStringContainsString('first-install', $calls);
        $this->assertStringNotContainsString('curl', $calls);
    }

    public function test_the_deploy_lock_is_released_when_a_step_fails(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: self::RELEASE_ID.' /usr/local/bin/ea-php83 strict'));

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('bash -s -- release /home/ci/tracker-apps deploy-'.self::RELEASE_ID, implode("\n", $this->stubCalls($this->log)));
    }

    public function test_a_second_deploy_stops_at_the_lock_and_touches_nothing(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: 'acquire'));

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertCount(1, $this->stubCalls($this->log), 'only the failed lock call; the lock is not ours, so nothing is released or cleaned');
    }

    public function test_a_failing_preflight_aborts_before_the_switch_and_lifts_maintenance_mode(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: self::RELEASE_ID.' /usr/local/bin/ea-php83 strict'));

        $this->assertNotSame(0, $p->getExitCode());
        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringNotContainsString('mv -T', $calls, 'the symlink must not be switched');
        $this->assertStringNotContainsString('curl', $calls);
        $this->assertStringContainsString('artisan down', $calls);
        // After the failure the site is brought back up from the new release directory.
        $this->assertGreaterThan(strrpos($calls, 'ea-php83 strict'), strrpos($calls, 'artisan up'));
        $this->assertStringContainsString('maintenance mode is off again', $p->getErrorOutput());
        $this->assertStringContainsString('`current` was not switched', $p->getErrorOutput());
        $this->assertStringContainsString('cleanup-guard', (string) file_get_contents(dirname($this->log).'/stdin.log'), 'the guarded cleanup of the unused release ran');
    }

    public function test_a_failing_backup_lifts_maintenance_mode_because_no_migration_ran(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: 'pre-migrate-'));

        $this->assertNotSame(0, $p->getExitCode());
        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringNotContainsString('migrate --force', $calls);
        $this->assertStringContainsString('maintenance mode is off again', $p->getErrorOutput());
        $this->assertStringNotContainsString('STILL IN MAINTENANCE MODE', $p->getErrorOutput());
    }

    public function test_a_failing_migration_leaves_the_site_down_and_says_exactly_how_to_proceed(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: 'migrate --force'));

        $this->assertNotSame(0, $p->getExitCode());
        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertStringNotContainsString('config:cache', $calls);
        $this->assertStringNotContainsString('mv -T', $calls);
        $this->assertStringNotContainsString('artisan up', $calls, 'the old code must not be brought back against a half-migrated schema');
        $err = $p->getErrorOutput();
        $this->assertStringContainsString('STILL IN MAINTENANCE MODE', $err);
        $this->assertStringContainsString('cd -- /home/ci/tracker-apps/current && /usr/local/bin/ea-php83 artisan up', $err);
        $this->assertMatchesRegularExpression('#/home/ci/tracker-apps/backups/pre-migrate-'.self::RELEASE_ID.'-\d{6}-\d+\.sql\.gz#', $err);
        $this->assertStringContainsString('forward fix', $err);
        // The unused release is still removed, through the guarded cleanup.
        $this->assertStringContainsString('cleanup-guard', (string) file_get_contents(dirname($this->log).'/stdin.log'));
    }

    public function test_a_connection_lost_during_the_switch_never_deletes_the_release(): void
    {
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->succeedingStubs(failOn: 'mv -T'));

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringNotContainsString('cleanup-guard', (string) file_get_contents(dirname($this->log).'/stdin.log'), 'no cleanup may run once the switch was attempted');
        $this->assertStringContainsString('NOT removed', $p->getErrorOutput());
        $this->assertStringContainsString('readlink /home/ci/tracker-apps/current', $p->getErrorOutput());
    }

    public function test_a_failing_health_check_leaves_the_release_live_and_says_how_to_roll_back(): void
    {
        $stubs = $this->succeedingStubs();
        file_put_contents($stubs.'/curl', "#!/usr/bin/env bash\nprintf 'curl %s\\n' \"\$*\" >> ".escapeshellarg($this->log)."\nprintf 503\nexit 0\n");
        $p = $this->runBash($this->scriptPath('deploy.sh'), ['--execute', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], $this->releaseTempDir('cwd'), [], $stubs);

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('health check did NOT pass', $p->getErrorOutput());
        $this->assertStringContainsString('rollback.sh --execute', $p->getErrorOutput());
        $this->assertStringNotContainsString('cleanup-guard', (string) file_get_contents(dirname($this->log).'/stdin.log'), 'a live release is never cleaned up');
    }

    public function test_rollback_execute_flips_the_symlink_and_lifts_maintenance_mode(): void
    {
        $p = $this->runScript('rollback.sh', ['--execute', '--config', $this->writeConfig($this->validConfig())], $this->succeedingStubs());

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());
        $calls = implode("\n", $this->stubCalls($this->log));
        $this->assertInOrder($calls, [
            'bash -s -- acquire /home/ci/tracker-apps rollback-',
            'bash -s -- /home/ci/tracker-apps',
            'ln -sfn releases/'.self::RELEASE_ID.' current.next',
            'artisan up',
            'queue:restart',
            'curl',
            'bash -s -- release /home/ci/tracker-apps rollback-',
        ]);
        $this->assertStringNotContainsString('rsync', $calls);
    }

    // --- H2: which archive is deployed ------------------------------------------------------------------------------

    /** @param  list<string>  $names */
    private function distDir(array $names): string
    {
        $dir = $this->releaseTempDir('dist dir');
        foreach ($names as $name) {
            file_put_contents($dir.'/'.$name, 'archive '.$name);
            file_put_contents($dir.'/'.$name.'.sha256', hash('sha256', 'archive '.$name).'  '.$name."\n");
        }

        return $dir;
    }

    private function newestOf(string $dir): string
    {
        $p = new Process([$this->bashBinary(), '-c', '. "$1"; newest_archive "$2"', '_', $this->scriptPath('common.sh'), $dir]);
        $p->mustRun();

        return basename(trim($p->getOutput()));
    }

    public function test_the_newest_archive_is_chosen_by_its_utc_stamp_not_by_its_name(): void
    {
        $older = 'tracker-apps-9f3a1c2d4e5f-20261101T090000Z.tar.gz';   // a bigger sha sorts later by name
        $newer = 'tracker-apps-1b2c3d4e5f60-20261105T090000Z.tar.gz';
        $dir = $this->distDir([$older, $newer]);

        $this->assertSame($newer, $this->newestOf($dir), 'must follow the stamp, not the sha that comes first in the name');
    }

    public function test_the_newest_archive_ignores_malformed_names_and_handles_dirty_and_equal_stamps(): void
    {
        $dir = $this->distDir([
            'tracker-apps-latest.tar.gz',
            'tracker-apps-abc-20271231T000000Z.tar.gz',          // sha too short
            'tracker-apps-0123456789ab-2027.tar.gz',
            'tracker-apps-0123456789ab-20261102T000000Z.tar.gz.bak',
            'tracker-apps-aaaaaaaaaaaa-20261102T000000Z.tar.gz',
            'tracker-apps-bbbbbbbbbbbb-dirty-20261103T000000Z.tar.gz',
        ]);
        $this->assertSame('tracker-apps-bbbbbbbbbbbb-dirty-20261103T000000Z.tar.gz', $this->newestOf($dir), 'a dirty archive is a candidate when it is the newest');

        $tie = $this->distDir(['tracker-apps-aaaaaaaaaaaa-20261105T000000Z.tar.gz', 'tracker-apps-cccccccccccc-20261105T000000Z.tar.gz']);
        $this->assertSame('tracker-apps-cccccccccccc-20261105T000000Z.tar.gz', $this->newestOf($tie), 'equal stamps: deterministic, by name');

        $this->assertSame('', $this->newestOf($this->releaseTempDir('empty')));
        $this->assertSame('', $this->newestOf($this->distDir(['tracker-apps-latest.tar.gz'])));
    }

    public function test_a_dry_run_without_archive_picks_the_newest_by_stamp_and_says_a_real_run_needs_archive(): void
    {
        $dir = $this->distDir(['tracker-apps-9f3a1c2d4e5f-20261101T090000Z.tar.gz', 'tracker-apps-1b2c3d4e5f60-20261105T090000Z.tar.gz']);
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig())], null, ['DEPLOY_DIST_DIR' => $dir]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('releases/20261105T090000Z-1b2c3d4e5f60', $p->getOutput());
        $this->assertStringNotContainsString('releases/20261101T090000Z-9f3a1c2d4e5f', $p->getOutput());
        $this->assertStringContainsString('newest by UTC stamp 20261105T090000Z', $p->getOutput());
        $this->assertStringContainsString('--execute needs an explicit --archive', $p->getOutput());
        $this->assertNothingRemoteRan();
    }

    public function test_execute_never_picks_an_archive_by_itself(): void
    {
        $dir = $this->distDir(['tracker-apps-1b2c3d4e5f60-20261105T090000Z.tar.gz']);
        $p = $this->runScript('deploy.sh', ['--execute', '--config', $this->writeConfig($this->validConfig())], null, ['DEPLOY_DIST_DIR' => $dir]);

        $this->assertNotSame(0, $p->getExitCode());
        $err = $p->getErrorOutput();
        $this->assertStringContainsString('needs an explicit --archive', $err);
        $this->assertStringContainsString('stamp 20261105T090000Z', $err);
        $this->assertStringContainsString(hash('sha256', 'archive tracker-apps-1b2c3d4e5f60-20261105T090000Z.tar.gz'), $err);
        $this->assertStringContainsString('Nothing was run', $err);
        $this->assertNothingRemoteRan();
    }

    public function test_a_dirty_archive_needs_an_explicit_flag_to_be_deployed(): void
    {
        $dirty = $this->makeArchive('tracker-apps-0123456789ab-dirty-20261105T120000Z.tar.gz');
        $conf = $this->writeConfig($this->validConfig());

        $refused = $this->runScript('deploy.sh', ['--execute', '--config', $conf, '--archive', $dirty]);
        $this->assertNotSame(0, $refused->getExitCode());
        $this->assertStringContainsString('--allow-dirty-archive', $refused->getErrorOutput());
        $this->assertNothingRemoteRan();

        $allowed = $this->runScript('deploy.sh', ['--execute', '--config', $conf, '--archive', $dirty, '--allow-dirty-archive']);
        $this->assertNotSame(0, $allowed->getExitCode(), 'the stub ssh fails');
        $this->assertCount(1, $this->stubCalls($this->log), 'past the refusal: the first remote call was attempted');
    }

    public function test_the_dry_run_states_what_the_health_check_does_and_does_not_prove(): void
    {
        $p = $this->runScript('deploy.sh', ['--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()], null, ['HEALTH_WAIT_SECONDS' => '120']);

        $out = $p->getOutput();
        $this->assertStringContainsString('first waits 120 s', $out);
        $this->assertStringContainsString('does NOT prove the new release is the one answering', $out);
        $this->assertStringContainsString('readlink current', $out);
        $this->assertStringContainsString('about --only=environment', $out);
        $this->assertMatchesRegularExpression('/pre-migrate-'.self::RELEASE_ID.'-\d{6}-\d+\.sql\.gz/', $out, 'unique backup name');
    }

    public function test_first_install_is_guarded_on_the_server_side_in_the_plan(): void
    {
        $out = $this->runScript('deploy.sh', ['--first-install', '--config', $this->writeConfig($this->validConfig()), '--archive', $this->makeArchive()])->getOutput();

        $this->assertStringContainsString('first-install refused', $out);
        $this->assertStringContainsString('bash -s -- /home/ci/tracker-apps /usr/local/bin/ea-php83 first-install', $out);
    }

    // --- repository wiring ------------------------------------------------------------------------------------------

    public function test_the_local_configuration_is_git_ignored_and_the_example_is_not(): void
    {
        foreach (['scripts/release/deploy.conf' => 0, 'scripts/release/deploy.conf.example' => 1] as $path => $expected) {
            $p = new Process(['git', 'check-ignore', '-q', $path], $this->releaseRoot());
            $p->run();
            $this->assertSame($expected, $p->getExitCode(), $path);
        }
    }
}

<?php

namespace Tests\Feature\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Feature\Release\Concerns\RunsReleaseScripts;

/**
 * The scripts in scripts/release/remote run on the server. Here they run LOCALLY against a temporary directory tree, with
 * shims for php, mysqldump and readlink in front of the PATH, so their behaviour is tested and not only their text.
 * `readlink` is shimmed because Git Bash on Windows cannot create real symlinks.
 */
class RemoteScriptsTest extends TestCase
{
    use RunsReleaseScripts;

    private const OLD = '20261101T010101Z-1111111111aa';

    private const MID = '20261103T010101Z-2222222222bb';

    private const NEW = '20261105T010101Z-3333333333cc';

    private string $log;

    protected function tearDown(): void
    {
        $this->cleanReleaseTempDirs();
        parent::tearDown();
    }

    private function remoteScript(string $name): string
    {
        return $this->posix($this->releaseRoot().'/scripts/release/remote/'.$name.'.sh');
    }

    /** @return array<string, array{string}> */
    public static function remoteScripts(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 3).'/scripts/release/remote/*.sh') ?: [] as $file) {
            $names[basename($file)] = [basename($file, '.sh')];
        }

        return $names;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function remote(string $script, array $args, string $cwd, array $env = [], ?string $stubs = null): Process
    {
        return $this->runBash($this->remoteScript($script), $args, $cwd, $env, $stubs ?? $this->shims());
    }

    /** Shims: php (fake artisan and config reader), mysqldump, readlink driven by FAKE_CURRENT. */
    private function shims(): string
    {
        $this->log = $this->releaseTempDir('calls').'/calls.log';

        return $this->makeStubs(['php', 'mysqldump', 'readlink'], $this->log, 0, [
            'php' => 'case "${1:-}" in'."\n"
                .'  artisan) [ -n "${FAKE_PREFLIGHT_JSON:-}" ] && printf "%s" "$FAKE_PREFLIGHT_JSON"; exit "${FAKE_PREFLIGHT_RC:-0}";;'."\n"
                .'  -r) if [ -n "${CNF_PATH:-}" ]; then printf "[client]\nuser=\"u\"\n" > "$CNF_PATH"; printf "tracker_db"; exit 0; fi; exec "$REAL_PHP" "$@";;'."\n"
                .'esac; exit 0',
            'mysqldump' => 'if [ "${1:-}" = "--help" ]; then echo "  --no-tablespaces  --column-statistics"; exit 0; fi'."\n"
                .'if [ "${FAKE_DUMP_FAIL:-}" = 1 ]; then echo "-- half a dump"; exit 3; fi'."\n"
                .'echo "-- fake dump"; echo "CREATE TABLE t (id int);"; exit 0',
            'readlink' => 'if [ -n "${FAKE_CURRENT:-}" ] && [ "${1:-}" = current ]; then printf "%s\n" "$FAKE_CURRENT"; exit 0; fi; exit 1',
        ]);
    }

    private function realPhp(): string
    {
        return $this->posix(PHP_BINARY);
    }

    /** A server tree: releases (with the files rollback requires), backups, incoming, shared. */
    private function tree(array $releases = []): string
    {
        $base = $this->releaseTempDir('base');
        foreach (['releases', 'backups', 'incoming', 'shared'] as $d) {
            mkdir($base.'/'.$d, 0777, true);
        }
        foreach ($releases as $id) {
            mkdir($base.'/releases/'.$id.'/vendor', 0777, true);
            file_put_contents($base.'/releases/'.$id.'/vendor/autoload.php', '<?php');
            file_put_contents($base.'/releases/'.$id.'/.env', 'x');
        }

        return $base;
    }

    /** @return list<string> */
    private function names(string $dir): array
    {
        $found = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        sort($found);

        return $found;
    }

    // --- every remote script parses ---------------------------------------------------------------------------------

    #[DataProvider('remoteScripts')]
    public function test_every_remote_script_is_valid_bash_and_never_calls_the_network_tools(string $name): void
    {
        $p = new Process([$this->bashBinary(), '-n', $this->remoteScript($name)]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $source = (string) file_get_contents($this->releaseRoot().'/scripts/release/remote/'.$name.'.sh');
        $this->assertStringContainsString('set -', $source);
        $this->assertDoesNotMatchRegularExpression('/^\s*(ssh|scp|rsync|curl|wget|sudo)\b/m', $source);
        $this->assertDoesNotMatchRegularExpression('/--password|MYSQL_PWD|(^|[\s;&|(`])eval\s/', $source);
    }

    public function test_the_stub_canary_resolves_every_network_tool_to_the_stub(): void
    {
        $stubs = $this->makeStubs(['ssh', 'scp', 'rsync', 'curl'], $this->releaseTempDir('calls').'/c.log');
        $p = $this->runBash('-c', ['command -v ssh scp rsync curl'], $this->releaseTempDir('cwd'), [], $stubs);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $lines = array_values(array_filter(explode("\n", trim($p->getOutput()))));
        $this->assertCount(4, $lines);
        foreach ($lines as $line) {
            $this->assertStringContainsString(basename($stubs), $line, 'a network tool resolved outside the stub directory');
        }
    }

    // --- H1: the pre-migrate backup is never overwritten or deleted --------------------------------------------------

    private function backupArgs(string $base, string $name = 'pre-migrate-'.self::NEW.'-120000-123.sql.gz'): array
    {
        return [$base, self::NEW, 'php', $name];
    }

    private function backupTree(): string
    {
        $base = $this->tree([self::NEW]);
        file_put_contents($base.'/backups/pre-migrate-'.self::NEW.'-110000-1.sql.gz', 'PRECIOUS CLEAN DUMP');

        return $base;
    }

    public function test_a_backup_is_written_under_a_unique_name_and_leaves_earlier_dumps_alone(): void
    {
        $base = $this->backupTree();
        $p = $this->remote('backup', $this->backupArgs($base), $base.'/releases/'.self::NEW, ['REAL_PHP' => $this->realPhp()]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertSame('PRECIOUS CLEAN DUMP', file_get_contents($base.'/backups/pre-migrate-'.self::NEW.'-110000-1.sql.gz'));
        $this->assertFileExists($base.'/backups/pre-migrate-'.self::NEW.'-120000-123.sql.gz');
        $this->assertSame(['pre-migrate-'.self::NEW.'-110000-1.sql.gz', 'pre-migrate-'.self::NEW.'-120000-123.sql.gz'], $this->names($base.'/backups'), 'no .partial may be left');

        $check = new Process([$this->bashBinary(), '-c', 'gzip -t "$1" && gzip -dc "$1"', '_', $base.'/backups/pre-migrate-'.self::NEW.'-120000-123.sql.gz']);
        $check->mustRun();
        $this->assertStringContainsString('CREATE TABLE t', $check->getOutput());
    }

    public function test_the_dump_command_has_the_defaults_file_first_and_no_password_anywhere(): void
    {
        $base = $this->backupTree();
        $tmp = $this->releaseTempDir('tmp');
        $p = $this->remote('backup', $this->backupArgs($base), $base.'/releases/'.self::NEW, ['REAL_PHP' => $this->realPhp(), 'TMPDIR' => $tmp]);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());

        $calls = array_values(array_filter($this->stubCalls($this->log), fn ($l) => str_starts_with($l, 'mysqldump ') && ! str_contains($l, '--help')));
        $this->assertCount(1, $calls);
        $this->assertMatchesRegularExpression('/^mysqldump --defaults-extra-file=\S+ /', $calls[0]);
        foreach (['--single-transaction', '--routines', '--triggers', '--events', '--no-tablespaces', '--column-statistics=0', 'tracker_db'] as $needle) {
            $this->assertStringContainsString($needle, $calls[0]);
        }
        $this->assertStringNotContainsString('password', strtolower($calls[0]));
        $this->assertSame([], $this->names($tmp), 'the private option file is removed');
    }

    public function test_a_backup_name_that_already_exists_is_refused_and_untouched(): void
    {
        $base = $this->backupTree();
        $existing = 'pre-migrate-'.self::NEW.'-110000-1.sql.gz';
        $p = $this->remote('backup', $this->backupArgs($base, $existing), $base.'/releases/'.self::NEW, ['REAL_PHP' => $this->realPhp()]);

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('refusing to touch', $p->getErrorOutput());
        $this->assertSame('PRECIOUS CLEAN DUMP', file_get_contents($base.'/backups/'.$existing));
    }

    public function test_a_failing_dump_removes_only_its_own_partial_and_keeps_every_other_file(): void
    {
        $base = $this->backupTree();
        file_put_contents($base.'/backups/pre-migrate-'.self::NEW.'-090000-9.sql.gz.partial', 'someone elses partial');
        $p = $this->remote('backup', $this->backupArgs($base), $base.'/releases/'.self::NEW, ['REAL_PHP' => $this->realPhp(), 'FAKE_DUMP_FAIL' => '1']);

        $this->assertNotSame(0, $p->getExitCode());
        $this->assertSame([
            'pre-migrate-'.self::NEW.'-090000-9.sql.gz.partial',
            'pre-migrate-'.self::NEW.'-110000-1.sql.gz',
        ], $this->names($base.'/backups'));
        $this->assertSame('PRECIOUS CLEAN DUMP', file_get_contents($base.'/backups/pre-migrate-'.self::NEW.'-110000-1.sql.gz'));
    }

    #[DataProvider('unsafeBackupNames')]
    public function test_an_unsafe_backup_name_is_refused(string $name): void
    {
        $base = $this->backupTree();
        $p = $this->remote('backup', $this->backupArgs($base, $name), $base.'/releases/'.self::NEW, ['REAL_PHP' => $this->realPhp()]);

        $this->assertSame(35, $p->getExitCode());
    }

    /** @return array<string, array{string}> */
    public static function unsafeBackupNames(): array
    {
        return ['parent dir' => ['../x.sql.gz'], 'wrong prefix' => ['dump.sql.gz'], 'subfolder' => ['pre-migrate-a/b.sql.gz'], 'wrong suffix' => ['pre-migrate-a.sql']];
    }

    // --- M1: the cleanup guard never deletes the live release --------------------------------------------------------

    public function test_cleanup_keeps_the_release_that_current_points_to(): void
    {
        $base = $this->tree([self::OLD, self::NEW]);
        $p = $this->remote('cleanup', [$base, self::NEW], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertDirectoryExists($base.'/releases/'.self::NEW);
        $this->assertStringContainsString('NOT removing', $p->getErrorOutput());
    }

    public function test_cleanup_removes_an_unused_release_when_current_points_elsewhere(): void
    {
        $base = $this->tree([self::OLD, self::NEW]);
        $p = $this->remote('cleanup', [$base, self::NEW], $base, ['FAKE_CURRENT' => 'releases/'.self::OLD]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertDirectoryDoesNotExist($base.'/releases/'.self::NEW);
        $this->assertDirectoryExists($base.'/releases/'.self::OLD);
    }

    public function test_cleanup_removes_the_release_of_a_first_install_that_never_switched(): void
    {
        $base = $this->tree([self::NEW]);
        $p = $this->remote('cleanup', [$base, self::NEW], $base);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertDirectoryDoesNotExist($base.'/releases/'.self::NEW);
    }

    public function test_cleanup_leaves_the_release_when_it_cannot_tell_what_current_is(): void
    {
        $base = $this->tree([self::NEW]);
        mkdir($base.'/current');
        $p = $this->remote('cleanup', [$base, self::NEW], $base);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertDirectoryExists($base.'/releases/'.self::NEW);
        $this->assertStringContainsString('not a readable symlink', $p->getErrorOutput());
    }

    public function test_cleanup_refuses_an_unsafe_id(): void
    {
        $base = $this->tree([self::NEW]);

        $this->assertSame(2, $this->remote('cleanup', [$base, '../releases'], $base)->getExitCode());
        $this->assertDirectoryExists($base.'/releases/'.self::NEW);
    }

    // --- prune ------------------------------------------------------------------------------------------------------

    public function test_prune_keeps_the_newest_releases_and_the_current_one(): void
    {
        $ids = ['20261101T000000Z-aaaaaaa', '20261102T000000Z-bbbbbbb', '20261103T000000Z-ccccccc', '20261104T000000Z-ddddddd', '20261105T000000Z-eeeeeee'];
        $base = $this->tree($ids);
        mkdir($base.'/releases/notes');
        file_put_contents($base.'/incoming/a.tar.gz', 'x');
        file_put_contents($base.'/incoming/a.tar.gz.sha256', 'x');
        file_put_contents($base.'/incoming/other.tar.gz', 'x');

        $p = $this->remote('prune', [$base, '2', 'a.tar.gz'], $base, ['FAKE_CURRENT' => 'releases/'.$ids[4]]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertSame(['20261104T000000Z-ddddddd', '20261105T000000Z-eeeeeee', 'notes'], $this->names($base.'/releases'));
        $this->assertSame(['other.tar.gz'], $this->names($base.'/incoming'));
    }

    public function test_prune_also_keeps_the_rollback_target_after_a_rollback(): void
    {
        $ids = ['20261101T000000Z-aaaaaaa', '20261102T000000Z-bbbbbbb', '20261103T000000Z-ccccccc', '20261104T000000Z-ddddddd', '20261105T000000Z-eeeeeee'];
        $base = $this->tree($ids);

        // current was rolled back to the third release: the two newest, the current and its predecessor survive.
        $p = $this->remote('prune', [$base, '2', 'x.tar.gz'], $base, ['FAKE_CURRENT' => 'releases/'.$ids[2]]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertSame([$ids[1], $ids[2], $ids[3], $ids[4]], $this->names($base.'/releases'));
    }

    public function test_prune_never_removes_anything_when_there_are_fewer_releases_than_the_limit(): void
    {
        $base = $this->tree([self::OLD, self::NEW]);
        $p = $this->remote('prune', [$base, '5', 'x.tar.gz'], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW]);

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertSame([self::OLD, self::NEW], $this->names($base.'/releases'));
    }

    // --- rollback target --------------------------------------------------------------------------------------------

    public function test_rollback_resolves_the_release_before_the_current_one(): void
    {
        $base = $this->tree([self::OLD, self::MID, self::NEW]);

        $p = $this->remote('resolve', [$base, ''], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW]);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertSame(self::MID, trim($p->getOutput()));

        $p = $this->remote('resolve', [$base, ''], $base, ['FAKE_CURRENT' => 'releases/'.self::MID]);
        $this->assertSame(self::OLD, trim($p->getOutput()));

        $p = $this->remote('resolve', [$base, ''], $base, ['FAKE_CURRENT' => 'releases/'.self::OLD]);
        $this->assertSame(40, $p->getExitCode(), 'nothing before the oldest release');
    }

    public function test_rollback_with_two_releases_and_with_one(): void
    {
        $two = $this->tree([self::MID, self::NEW]);
        $p = $this->remote('resolve', [$two, ''], $two, ['FAKE_CURRENT' => 'releases/'.self::NEW]);
        $this->assertSame(self::MID, trim($p->getOutput()));

        $one = $this->tree([self::NEW]);
        $p = $this->remote('resolve', [$one, ''], $one, ['FAKE_CURRENT' => 'releases/'.self::NEW]);
        $this->assertSame(40, $p->getExitCode());
    }

    public function test_rollback_to_a_named_release_checks_it_is_complete_and_not_current(): void
    {
        $base = $this->tree([self::OLD, self::NEW]);
        mkdir($base.'/releases/'.self::MID);

        $ok = $this->remote('resolve', [$base, self::OLD], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW]);
        $this->assertSame(self::OLD, trim($ok->getOutput()));
        $this->assertSame(42, $this->remote('resolve', [$base, self::MID], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW])->getExitCode());
        $this->assertSame(41, $this->remote('resolve', [$base, self::NEW], $base, ['FAKE_CURRENT' => 'releases/'.self::NEW])->getExitCode());
    }

    // --- M3: preflight parsing ---------------------------------------------------------------------------------------

    /** @param  list<array{string, string}>  $checks [id, status] */
    private function report(array $checks): string
    {
        return json_encode([
            'ok' => ! in_array('fail', array_column($checks, 1), true),
            'counts' => ['pass' => 0, 'warn' => 0, 'fail' => 0],
            'checks' => array_map(fn ($c) => ['id' => $c[0], 'status' => $c[1], 'label' => 'label '.$c[0], 'detail' => ''], $checks),
        ], JSON_THROW_ON_ERROR);
    }

    private function preflight(string $mode, string $json, int $rc): Process
    {
        $base = $this->tree([self::NEW]);

        return $this->remote('preflight', [$base, self::NEW, 'php', $mode], $base, ['REAL_PHP' => $this->realPhp(), 'FAKE_PREFLIGHT_JSON' => $json, 'FAKE_PREFLIGHT_RC' => (string) $rc]);
    }

    public function test_strict_preflight_passes_only_a_clean_report_with_exit_zero(): void
    {
        $this->assertSame(0, $this->preflight('strict', $this->report([['app_key', 'pass'], ['graph_inbound', 'warn']]), 0)->getExitCode());
        $this->assertSame(1, $this->preflight('strict', $this->report([['app_key', 'pass'], ['database', 'fail']]), 1)->getExitCode());
        $this->assertSame(1, $this->preflight('strict', $this->report([['company_tenant', 'fail']]), 1)->getExitCode(), 'strict mode allows no FAIL');
        $this->assertSame(1, $this->preflight('strict', $this->report([['app_key', 'pass']]), 255)->getExitCode(), 'a non-zero exit aborts even with a clean-looking report');
    }

    public function test_first_install_allows_only_the_tenant_and_admin_checks_to_fail(): void
    {
        $allowed = $this->preflight('first-install', $this->report([['app_key', 'pass'], ['company_tenant', 'fail'], ['admin_signin', 'fail']]), 1);
        $this->assertSame(0, $allowed->getExitCode(), $allowed->getErrorOutput());
        $this->assertStringContainsString('FAIL  company_tenant', $allowed->getOutput());

        $other = $this->preflight('first-install', $this->report([['company_tenant', 'fail'], ['database', 'fail']]), 1);
        $this->assertSame(1, $other->getExitCode());
        $this->assertStringContainsString('database', $other->getErrorOutput());
    }

    #[DataProvider('brokenReports')]
    public function test_first_install_aborts_on_a_crash_or_a_report_it_cannot_trust(string $json, int $rc): void
    {
        $p = $this->preflight('first-install', $json, $rc);

        $this->assertSame(1, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
    }

    /** @return array<string, array{string, int}> */
    public static function brokenReports(): array
    {
        return [
            'crash with no output' => ['', 255],
            'fatal error text' => ['PHP Fatal error: Uncaught Error', 255],
            'garbage with exit 1' => ['not json at all', 1],
            'garbage with exit 0' => ['<html>', 0],
            'empty checks' => ['{"ok":true,"checks":[]}', 0],
            'no checks key' => ['{"ok":false}', 1],
            'checks of the wrong type' => ['{"checks":"fail"}', 1],
            'a check without an id' => ['{"checks":[{"status":"pass"}]}', 0],
            'an unknown status' => ['{"checks":[{"id":"x","status":"maybe"}]}', 0],
            'a clean report but a crash exit code' => ['{"checks":[{"id":"x","status":"pass"}]}', 255],
        ];
    }

    // --- prepare and lock ---------------------------------------------------------------------------------------------

    public function test_first_install_is_refused_when_current_already_exists(): void
    {
        $base = $this->tree();
        file_put_contents($base.'/shared/.env', 'APP_ENV=production');
        mkdir($base.'/current');

        $p = $this->remote('prepare', [$base, $this->realPhp(), 'first-install'], $base);

        $this->assertSame(24, $p->getExitCode());
        $this->assertStringContainsString('not a first install', $p->getErrorOutput());
    }

    public function test_the_server_check_needs_shared_env_but_not_in_a_way_that_depends_on_current(): void
    {
        $base = $this->tree();
        $p = $this->remote('prepare', [$base, $this->realPhp(), 'first-install'], $base);

        $this->assertSame(20, $p->getExitCode(), 'no current and no shared/.env: stops at the missing .env');
    }

    public function test_the_deploy_lock_admits_one_holder_at_a_time(): void
    {
        $base = $this->tree();

        $this->assertSame(0, $this->remote('lock', ['acquire', $base, 'deploy-1'], $base)->getExitCode());
        $second = $this->remote('lock', ['acquire', $base, 'deploy-2'], $base);
        $this->assertSame(25, $second->getExitCode());
        $this->assertStringContainsString('deploy-1', $second->getErrorOutput());

        $this->remote('lock', ['release', $base, 'deploy-2'], $base);
        $this->assertDirectoryExists($base.'/.deploy.lock', 'only the holder may release it');

        $this->assertSame(0, $this->remote('lock', ['release', $base, 'deploy-1'], $base)->getExitCode());
        $this->assertDirectoryDoesNotExist($base.'/.deploy.lock');
        $this->assertSame(0, $this->remote('lock', ['acquire', $base, 'deploy-3'], $base)->getExitCode());
    }
}

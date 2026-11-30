<?php

namespace Tests\Feature\Release\Concerns;

use Symfony\Component\Process\Process;

/**
 * Helpers to run the bash scripts of scripts/release from PHPUnit.
 *
 * Nothing here ever reaches a network: ssh, scp and rsync are replaced by stubs that log the call and fail, and the
 * tests assert that the log stayed empty. Bash is looked up explicitly because on Windows `bash` on the PATH can be the
 * WSL launcher; the tests are skipped when no usable bash exists.
 */
trait RunsReleaseScripts
{
    /** @var list<string> */
    private array $releaseTempDirs = [];

    protected function releaseRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    protected function bashBinary(): string
    {
        $candidates = [];
        if (is_string($env = getenv('RELEASE_TEST_BASH')) && $env !== '') {
            $candidates[] = $env;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ([getenv('ProgramFiles'), getenv('ProgramFiles(x86)'), getenv('LOCALAPPDATA').'\\Programs'] as $base) {
                if (is_string($base) && $base !== '') {
                    $candidates[] = $base.'\\Git\\bin\\bash.exe';
                    $candidates[] = $base.'\\Git\\usr\\bin\\bash.exe';
                }
            }
        } else {
            $candidates[] = '/bin/bash';
            $candidates[] = '/usr/bin/bash';
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $this->markTestSkipped('No usable bash found (set RELEASE_TEST_BASH).');
    }

    protected function posix(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    protected function releaseTempDir(string $prefix = 'rel'): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(5));
        mkdir($dir, 0777, true);
        $this->releaseTempDirs[] = $dir;

        return $this->posix($dir);
    }

    protected function cleanReleaseTempDirs(): void
    {
        foreach ($this->releaseTempDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->releaseTempDirs = [];
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($path);
            } elseif (! @unlink($path)) {
                @chmod($path, 0666);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Runs `bash <script> <args>` with the fake binaries of $fakeBin in front of the PATH.
     *
     * The directory goes through the FAKE_BIN variable and is put in front of the PATH inside bash, so the tests do not
     * depend on how the host spells and cases its own PATH variable.
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    protected function runBash(string $script, array $args, string $cwd, array $env = [], ?string $fakeBin = null, ?string $input = null): Process
    {
        // Canary: every stub in the directory must be what the shell resolves, otherwise a real binary could run.
        $wrapper = 'if [ -n "${FAKE_BIN:-}" ]; then d=$FAKE_BIN; if command -v cygpath >/dev/null 2>&1; then d=$(cygpath -u "$FAKE_BIN"); fi; PATH="$d:$PATH"; export PATH;'
            .' for f in "$d"/*; do n=${f##*/}; p=$(command -v "$n" || true); case "$p" in "$d"/*) ;; *) echo "STUB CANARY: $n resolves to \'$p\', not to the stub" >&2; exit 99 ;; esac; done; fi; exec bash "$@"';

        // Hermetic: nothing from the developer's environment may configure or redirect a release script.
        $clean = array_fill_keys(['SSH_TARGET', 'REMOTE_BASE', 'DEPLOY_CONF', 'PHP_BIN', 'KEEP_RELEASES', 'HEALTH_URL', 'DEPLOY_DIST_DIR'], false);

        $process = new Process(
            [$this->bashBinary(), '-c', $wrapper, '_', $script, ...$args],
            $cwd,
            array_merge($clean, ['HEALTH_RETRY_SECONDS' => '0', 'HEALTH_WAIT_SECONDS' => '0'], $env, $fakeBin === null ? [] : ['FAKE_BIN' => $fakeBin]),
            $input,
            120,
        );
        $process->run();

        return $process;
    }

    /**
     * Creates executable stubs named $names in a new directory. A stub appends "<name> <arguments>" to $log and exits
     * with $exitCode, except for the optional per-name bodies in $bodies (the body replaces the default behaviour).
     *
     * @param  list<string>  $names
     * @param  array<string, string>  $bodies
     */
    protected function makeStubs(array $names, string $log, int $exitCode = 97, array $bodies = []): string
    {
        $dir = $this->releaseTempDir('stubs');
        foreach ($names as $name) {
            $body = $bodies[$name] ?? "exit {$exitCode}";
            file_put_contents(
                $dir.'/'.$name,
                "#!/usr/bin/env bash\nprintf '%s %s\\n' ".escapeshellarg($name).' "$*" >> '.escapeshellarg($log)."\n".$body."\n",
            );
            chmod($dir.'/'.$name, 0755);
        }

        return $dir;
    }

    /** @return list<string> lines of the stub call log (empty when nothing was called) */
    protected function stubCalls(string $log): array
    {
        if (! is_file($log)) {
            return [];
        }

        return array_values(array_filter(array_map('rtrim', file($log) ?: []), fn ($l) => $l !== ''));
    }

    /** @param  list<string>  $args */
    protected function git(string $cwd, array $args): string
    {
        $process = new Process(
            ['git', '-c', 'user.name=Release Test', '-c', 'user.email=release-test@invalid.test', '-c', 'commit.gpgsign=false',
                '-c', 'core.autocrlf=false', '-c', 'core.safecrlf=false', ...$args],
            $cwd,
            ['GIT_CONFIG_NOSYSTEM' => '1'],
        );
        $process->mustRun();

        return trim($process->getOutput());
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Preflight\Check;
use App\Support\Preflight\Preflight;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Production readiness report: one PASS / WARN / FAIL line per check and a non-zero exit when anything FAILs (a warning
 * does not fail it). Read only; it never prints a secret value (see App\Support\Preflight\Preflight). Run it on the
 * server after every deploy and before turning mail on.
 */
#[Signature('app:preflight {--json : Print the result as JSON (ok, counts, checks) instead of text}')]
#[Description('Check that the settings, database and files are ready for production (read only)')]
class AppPreflight extends Command
{
    public function handle(Preflight $preflight): int
    {
        $checks = $preflight->run();
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0];

        foreach ($checks as $check) {
            $counts[$check->status]++;
        }

        if ($this->option('json')) {
            $this->output->write(json_encode([
                'ok' => $counts['fail'] === 0,
                'counts' => $counts,
                'checks' => array_map(fn (Check $check) => $check->toArray(), $checks),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL, false, OutputInterface::OUTPUT_RAW);

            return $counts['fail'] === 0 ? self::SUCCESS : self::FAILURE;
        }

        foreach ($checks as $check) {
            $colour = ['pass' => 'green', 'warn' => 'yellow', 'fail' => 'red'][$check->status];
            $this->output->writeln(sprintf(
                '<fg=%s>%s</>  %-22s %s',
                $colour,
                strtoupper($check->status),
                $check->id,
                OutputFormatter::escape($check->label.($check->detail === '' ? '' : ' - '.$check->detail)),
            ));
        }

        $this->newLine();
        $this->line(sprintf(
            '%d passed, %d %s, %d failed',
            $counts['pass'],
            $counts['warn'],
            $counts['warn'] === 1 ? 'warning' : 'warnings',
            $counts['fail'],
        ));

        if ($counts['fail'] > 0) {
            $this->error('Not ready for production: fix every FAIL line above.');
        }

        return $counts['fail'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

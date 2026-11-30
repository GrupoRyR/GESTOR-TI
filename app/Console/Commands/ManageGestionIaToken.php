<?php

namespace App\Console\Commands;

use App\Models\GestionIaToken as Token;
use App\Models\TrackedApp;
use App\Support\Audit\AuditContext;
use Illuminate\Console\Command;

/**
 * Makes or revokes a token of the Gestión IA API: a project token for one app, or (G3, `--bridge`) the hub's bridge token.
 *
 * - Making: the token is printed ONCE and only its SHA-256 is stored. Whoever runs this hands it to its holder (the app's
 *   office coordinator, or the hub's bridge), who keeps it where the user decides; it is never written to a file, ticket
 *   or log by this command.
 * - There is at most ONE active bridge token: a second one is refused until the first is revoked.
 * - Revoking (`--revoke=<id>`): only a token of the named app, or with `--bridge` only a bridge token; the row stays, with
 *   `revoked_at`, for the audit trail.
 */
class ManageGestionIaToken extends Command
{
    protected $signature = 'gestion-ia:token
        {app-code? : Code of the app, for example APP-05 (not with --bridge)}
        {--bridge : Make or revoke the hub\'s bridge token instead of a project token}
        {--name= : A label for the token (who holds it)}
        {--revoke= : Id of a token to revoke instead of making one}';

    protected $description = 'Make a Gestión IA token (a project token for an app, or the bridge token; printed once) or revoke one';

    public function handle(): int
    {
        $bridge = (bool) $this->option('bridge');
        $code = $this->argument('app-code');

        if ($bridge && $code !== null) {
            $this->components->error('The bridge token belongs to no app: leave out the app code.');

            return self::FAILURE;
        }

        if (! $bridge && ($code === null || trim((string) $code) === '')) {
            $this->components->error('Name an app (for example APP-05), or use --bridge for the hub\'s bridge token.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?? ($bridge ? 'Puente' : 'Coordinador')));
        $revoke = $this->option('revoke');

        return $bridge ? $this->bridge($name, $revoke) : $this->project(strtoupper(trim((string) $code)), $name, $revoke);
    }

    private function project(string $code, string $name, mixed $revoke): int
    {
        $app = TrackedApp::query()->where('code', $code)->first();

        if ($app === null) {
            $this->components->error("There is no app with the code {$code}.");

            return self::FAILURE;
        }

        if ($revoke !== null && $revoke !== '') {
            $token = ctype_digit((string) $revoke)
                ? Token::query()->where('app_id', $app->getKey())->where('scope', Token::SCOPE_PROJECT)->find((int) $revoke)
                : null;

            return $this->revoke($token, "{$app->code} has no token with the id {$revoke}.", (string) $app->code);
        }

        if (! $this->validName($name)) {
            return self::FAILURE;
        }

        [$plain, $token] = AuditContext::using(AuditContext::CONSOLE, null, fn () => Token::issueForApp($app, $name));

        $this->components->warn('Copy the token now: it is not stored and cannot be shown again.');
        $this->line("Token {$token->id} for {$app->code} ({$token->name}): {$plain}");
        $this->components->info('Give it to the coordinator of the app\'s office. To revoke it: php artisan gestion-ia:token '.$app->code.' --revoke='.$token->id);

        return self::SUCCESS;
    }

    private function bridge(string $name, mixed $revoke): int
    {
        if ($revoke !== null && $revoke !== '') {
            $token = ctype_digit((string) $revoke)
                ? Token::query()->where('scope', Token::SCOPE_BRIDGE)->whereNull('app_id')->find((int) $revoke)
                : null;

            return $this->revoke($token, "There is no bridge token with the id {$revoke}.", 'the bridge');
        }

        if (! $this->validName($name)) {
            return self::FAILURE;
        }

        $active = Token::query()->where('scope', Token::SCOPE_BRIDGE)->whereNull('revoked_at')->value('id');
        if ($active !== null) {
            $this->components->error("There is already an active bridge token (id {$active}). Revoke it first: php artisan gestion-ia:token --bridge --revoke={$active}");

            return self::FAILURE;
        }

        [$plain, $token] = AuditContext::using(AuditContext::CONSOLE, null, fn () => Token::issueBridge($name));

        $this->components->warn('Copy the token now: it is not stored and cannot be shown again.');
        $this->line("Bridge token {$token->id} ({$token->name}): {$plain}");
        $this->components->info('Give it to the hub\'s bridge. It reads and studies requests; it can never authorize. To revoke it: php artisan gestion-ia:token --bridge --revoke='.$token->id);

        return self::SUCCESS;
    }

    private function validName(string $name): bool
    {
        if ($name === '' || mb_strlen($name) > Token::MAX_NAME) {
            $this->components->error('The name must have 1 to '.Token::MAX_NAME.' characters.');

            return false;
        }

        return true;
    }

    private function revoke(?Token $token, string $missing, string $owner): int
    {
        if ($token === null) {
            $this->components->error($missing);

            return self::FAILURE;
        }

        AuditContext::using(AuditContext::CONSOLE, null, fn () => $token->revoke());
        $this->components->info("Token {$token->id} of {$owner} ({$token->name}) is revoked.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Makes a token for the Panel API. The token is printed once and stored nowhere; the server keeps only its hash, in the
 * environment variable PANEL_API_TOKEN_HASH. Rotating is running this again, replacing the hash and the Panel's copy.
 */
class PanelApiToken extends Command
{
    protected $signature = 'panel-api:token';

    protected $description = 'Make a token for the Panel API and print it once, with the hash the server keeps';

    public function handle(): int
    {
        $token = 'trk_'.rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        $this->components->warn('Copy the token now: it is not stored and cannot be shown again.');
        $this->line('Token (for the Panel, in its own environment variable): '.$token);
        $this->line('PANEL_API_TOKEN_HASH='.hash('sha256', $token));
        $this->components->info('Put the hash line in the server environment, then clear the config cache.');

        return self::SUCCESS;
    }
}

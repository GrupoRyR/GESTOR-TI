<?php

namespace App\Console\Commands;

use App\Mail\GestionIa\GiaMail;
use App\Mail\GestionIa\GiaPreview;
use App\Mail\NewApp\NewAppEmail;
use App\Models\AuditEntry;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the HTML of an e-mail, to check it by eye (redirect it to a file and open it in a browser): `new-app` for a real
 * app, and each Gestión IA notice (`gia-*`) from invented data made in memory (GiaPreview), so those need no app and
 * ignore the code. Read-only: it queues nothing, writes no row and calls no network.
 */
#[Signature('mail:preview {kind=new-app : Which e-mail: new-app or a gia-* kind (an unknown kind lists them)} {code? : App code for new-app, e.g. APP-05 (default: the first app)}')]
#[Description('Print the HTML of an e-mail without sending it or writing anything')]
class PreviewMail extends Command
{
    private const KINDS = ['new-app', ...GiaPreview::KINDS];

    public function handle(): int
    {
        $kind = (string) $this->argument('kind');

        if (! in_array($kind, self::KINDS, true)) {
            $this->error("Unknown kind \"{$kind}\". Available: ".implode(', ', self::KINDS).'.');

            return self::FAILURE;
        }

        if (in_array($kind, GiaPreview::KINDS, true)) {
            // Raw on purpose, like new-app below.
            $this->output->write(GiaPreview::html($kind, GiaMail::base()), true, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $code = $this->argument('code');
        $query = TrackedApp::query()->orderBy('id');

        if ($code !== null) {
            $app = $query->where('code', (string) $code)->first();

            if ($app === null) {
                $this->error("No app with code \"{$code}\".");

                return self::FAILURE;
            }
        } elseif (($app = $query->first()) === null) {
            $this->error('There are no apps to preview.');

            return self::FAILURE;
        }

        // Raw on purpose: the console formatter would eat backslashes and anything that looks like a <tag>.
        $this->output->write(NewAppEmail::build($app, $this->creatorName($app))->html, true, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * Who created the app according to the audit log; null (shown as "Sistema") when unknown.
     */
    private function creatorName(TrackedApp $app): ?string
    {
        $userId = AuditEntry::query()
            ->where('auditable_type', $app->getMorphClass())
            ->where('auditable_id', $app->getKey())
            ->where('event', 'created')
            ->value('user_id');

        return $userId === null ? null : User::query()->whereKey($userId)->value('name');
    }
}

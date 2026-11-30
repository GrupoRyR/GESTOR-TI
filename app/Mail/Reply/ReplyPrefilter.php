<?php

namespace App\Mail\Reply;

use App\Mail\Graph\InboxRef;
use App\Mail\Support\MailAddress;
use App\Models\TrackedApp;

/**
 * The cheap checks that need no body: they run on what the LISTING shows (the subject and the From address)
 * and decide, before anything is fetched, that a message can never become a comment. Anonymous mail, which is
 * nearly all the mail a public mailbox gets, is therefore recorded without a single fetch and without using
 * the run's fetch budget; only mail that carries a valid reply tag for its own sender costs a fetch.
 *
 * It is an optimisation, never the authority: the processor runs every gate again on the full message.
 * It gives the same reason codes as the processor for the gates it shares (`no_sender`, `self`, `no_token`,
 * `app_not_found`, `bad_token`), in the same order.
 */
final class ReplyPrefilter
{
    /** @var array<string, int|null> app code => app id (null: no such app), for the length of one run */
    private array $apps = [];

    /**
     * The reason code why the message is ignored, or null when it has to be fetched and judged in full.
     */
    public function check(InboxRef $ref): ?string
    {
        $from = $ref->fromAddress === null ? null : MailAddress::normalize($ref->fromAddress);

        if ($from === null) {
            return ReplyReasons::NO_SENDER;
        }

        $mailbox = MailAddress::normalize((string) config('graph.mailbox'));
        if ($mailbox !== '' && $from === $mailbox) {
            return ReplyReasons::SELF;
        }

        $tag = ReplyToken::parse((string) $ref->subject);
        if ($tag === null) {
            return ReplyReasons::NO_TOKEN;
        }

        $appId = $this->appId($tag[0]);
        if ($appId === null) {
            return ReplyReasons::APP_NOT_FOUND;
        }

        try {
            return ReplyToken::verify($appId, $from, $tag[1]) ? null : ReplyReasons::BAD_TOKEN;
        } catch (ReplyTokenConfigurationException) {
            // Cannot judge: let the processor meet the same problem and record it for that message.
            return null;
        }
    }

    private function appId(string $code): ?int
    {
        if (! array_key_exists($code, $this->apps)) {
            $id = TrackedApp::query()->where('code', $code)->value('id');
            $this->apps[$code] = $id === null ? null : (int) $id;
        }

        return $this->apps[$code];
    }
}

<?php

namespace App\Mail\Reply;

use App\Mail\Graph\InboundEnvelope;
use App\Mail\Support\MailAddress;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides what happens to one message of the service mailbox and, if it passes every gate, turns it
 * into a comment. A reply ONLY creates a comment: it never touches the app's status, priority,
 * progress, owner or any other field.
 *
 * Everything in the message is untrusted (anyone can mail the mailbox and the From header can be
 * forged), so a comment needs ALL of these, checked in this order; the first that fails ends it with a
 * reason code in the ledger:
 *
 *   duplicate        the message is already in the ledger (nothing is written)
 *   no_sender, self  no valid From address (it is required and is never replaced by Sender) / the sender is the
 *                    service mailbox itself
 *   auto_reply       automatic mail or a bounce
 *   no_token, app_not_found, sender_mismatch, bad_token
 *                    the subject carries the reply tag of an existing app and its token belongs to
 *                    (that app, that From address); a Sender header, when present, must be the same address
 *   auth_failed      the receiving server did not vouch for the From address: a DMARC pass for ITS domain
 *                    (see HeaderAuthentication)
 *   auth_temperror   the receiving server could not check just now (`dmarc=temperror`). Nothing is recorded: the message
 *                    is looked at once more on the next run (AuthDeferrals) and settles with this reason on its second run or
 *                    after 30 minutes. It is never accepted on the way.
 *   unknown_sender, ambiguous_sender, forbidden
 *                    the address belongs to exactly one known user, who may comment on the app
 *   rate_limited     that user already wrote the allowed number of e-mail comments this hour
 *   empty_body       nothing is left after removing quotes and signatures
 *
 * It creates no user, identity or identity request. No message body is ever stored in the ledger or
 * written to a log, and logs name a domain, never an address.
 *
 * An unexpected failure on ONE message is recorded as an `error` outcome (the exception class as
 * reason) so that a message that always fails is not retried every minute; a lost database
 * connection is not recorded and is rethrown, so the message is retried.
 */
final class ReplyProcessor
{
    /** Tries per message when the database reports a deadlock or a lock timeout. */
    private const ATTEMPTS = 3;

    private const BACKOFF_MICROSECONDS = 25_000;

    public function __construct(private readonly SenderResolver $senders) {}

    /**
     * @param  bool  $dryRun  classify only: nothing is written, and a message that would become a comment is reported as `commented` without an id
     *
     * @throws Throwable only when the database itself failed (a lost connection, or a deadlock or lock timeout that
     *                   persisted through every attempt): nothing is recorded, so the message is retried next run
     */
    public function process(InboundEnvelope $envelope, bool $dryRun = false): ReplyOutcome
    {
        $key = InboundMessage::keyFor($envelope->internetMessageId, $envelope->graphId);

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->decide($envelope, $key, $dryRun);
            } catch (Throwable $e) {
                // A deadlock or a lock timeout says nothing about the message: repeat it, and if it persists
                // give up WITHOUT recording anything, so the message is tried again on the next run.
                if (DatabaseFailure::isConcurrency($e) && ! DatabaseFailure::isLostConnection($e)) {
                    if ($attempt >= self::ATTEMPTS) {
                        throw $e;
                    }

                    usleep(self::BACKOFF_MICROSECONDS * $attempt);

                    continue;
                }

                if (DatabaseFailure::isInfrastructure($e)) {
                    throw $e;
                }

                return $this->recordError($envelope, $key, $e, $dryRun);
            }
        }
    }

    private function decide(InboundEnvelope $envelope, string $key, bool $dryRun): ReplyOutcome
    {
        if (InboundMessage::query()->where('internet_message_id', $key)->exists()) {
            return ReplyOutcome::duplicate();
        }

        $decision = $this->evaluate($envelope);

        if ($decision instanceof ReplyOutcome) {
            if ($decision->outcome === ReplyOutcome::DEFERRED) {
                return $dryRun ? $decision : $this->postpone($envelope, $key, $decision);
            }

            return $dryRun ? $decision : $this->recordIgnored($envelope, $key, $decision);
        }

        [$user, $app, $body] = $decision;

        return $dryRun ? ReplyOutcome::commented() : $this->comment($envelope, $key, $user, $app, $body);
    }

    /**
     * The gates. Returns the reason the message is ignored, or what is needed to comment.
     *
     * @return ReplyOutcome|array{0: User, 1: TrackedApp, 2: string}
     */
    private function evaluate(InboundEnvelope $envelope): ReplyOutcome|array
    {
        $from = self::address($envelope->fromAddress);
        $sender = self::address($envelope->senderAddress);

        // The From address is the one identity of the message and it is REQUIRED. It is never replaced by the
        // Sender header: a From this app cannot read (or no From at all) next to a victim's address in Sender
        // would otherwise skip both the agreement check below and the DMARC alignment.
        if ($from === null) {
            return ReplyOutcome::ignored(ReplyReasons::NO_SENDER);
        }

        $address = $from;

        $mailbox = self::address((string) config('graph.mailbox'));
        if ($mailbox !== null && ($from === $mailbox || $sender === $mailbox)) {
            return ReplyOutcome::ignored(ReplyReasons::SELF);
        }

        if (AutoReplyDetector::detect($envelope) !== null) {
            return ReplyOutcome::ignored(ReplyReasons::AUTO_REPLY);
        }

        $tag = ReplyToken::parse((string) $envelope->subject);
        if ($tag === null) {
            return ReplyOutcome::ignored(ReplyReasons::NO_TOKEN);
        }

        $app = TrackedApp::query()->where('code', $tag[0])->first();
        if ($app === null) {
            return ReplyOutcome::ignored(ReplyReasons::APP_NOT_FOUND);
        }

        // Sending on behalf of somebody else is not accepted: the token and the user are for one address. A Sender
        // header that is present but unreadable counts as a different address.
        if (($sender !== null || $envelope->rawSender !== null) && $sender !== $from) {
            return ReplyOutcome::ignored(ReplyReasons::SENDER_MISMATCH);
        }

        if (! ReplyToken::verify((int) $app->getKey(), $address, $tag[1])) {
            return ReplyOutcome::ignored(ReplyReasons::BAD_TOKEN);
        }

        // Fail closed: only an explicit false switches the check off.
        if (config('graph.inbound.require_authentication') !== false) {
            $verdict = HeaderAuthentication::check($envelope->headers, $from);

            if ($verdict === HeaderAuthentication::TEMPERROR) {
                return ReplyOutcome::deferred(ReplyReasons::AUTH_TEMPERROR);
            }

            if ($verdict !== HeaderAuthentication::PASS) {
                Log::warning('Reply refused: the message headers do not vouch for the sender.', ['reason' => ReplyReasons::AUTH_FAILED, 'sender_domain' => self::domain($address)]);

                return ReplyOutcome::ignored(ReplyReasons::AUTH_FAILED);
            }
        }

        $user = $this->senders->resolve($address);
        if (is_string($user)) {
            return ReplyOutcome::ignored($user);
        }

        if (! Gate::forUser($user)->allows('comment', $app)) {
            return ReplyOutcome::ignored(ReplyReasons::FORBIDDEN);
        }

        if ($this->overLimit($user)) {
            return ReplyOutcome::ignored(ReplyReasons::RATE_LIMITED);
        }

        $body = ReplyBody::clean($envelope->bodyText);
        if ($body === '') {
            return ReplyOutcome::ignored(ReplyReasons::EMPTY_BODY);
        }

        return [$user, $app, $body];
    }

    private function overLimit(User $user): bool
    {
        $limit = (int) config('graph.inbound.max_comments_per_sender_per_hour', 20);

        return Comment::query()
            ->where('user_id', $user->getKey())
            ->where('kind', Comment::KIND_EMAIL)
            ->where('created_at', '>=', now()->subHour())
            ->count() >= $limit;
    }

    /**
     * The comment and its ledger row in ONE transaction, audited as an e-mail change made by the sender.
     */
    private function comment(InboundEnvelope $envelope, string $key, User $user, TrackedApp $app, string $body): ReplyOutcome
    {
        $sender = $envelope->fromAddress;

        try {
            $id = DB::transaction(fn () => AuditContext::using('email', $user, function () use ($envelope, $key, $user, $app, $body, $sender): int {
                // Explicit assignment, like the web controller: only the text is mass-assigned.
                $comment = new Comment(['body' => $body]);
                $comment->app_id = $app->getKey();
                $comment->user_id = $user->getKey();
                $comment->kind = Comment::KIND_EMAIL;
                $comment->source_message_id = $key;
                $comment->save();

                $recorded = InboundMessage::remember(
                    $envelope->internetMessageId, $envelope->receivedAt, InboundMessage::OUTCOME_COMMENTED, null,
                    $sender, $envelope->subject, $envelope->graphId, (int) $comment->getKey(),
                );

                if (! $recorded) {
                    throw new DuplicateReplyException;
                }

                return (int) $comment->getKey();
            }));
        } catch (DuplicateReplyException) {
            return ReplyOutcome::duplicate();
        } catch (UniqueConstraintViolationException $e) {
            // A comment for this message exists but the ledger does not know it (the row was deleted, or
            // an earlier run died between the two): repair the ledger instead of failing every minute.
            $existing = Comment::query()->where('source_message_id', $key)->value('id');

            if ($existing === null) {
                throw $e;
            }

            InboundMessage::remember(
                $envelope->internetMessageId, $envelope->receivedAt, InboundMessage::OUTCOME_COMMENTED, null,
                $sender, $envelope->subject, $envelope->graphId, (int) $existing,
            );

            return ReplyOutcome::duplicate();
        }

        return ReplyOutcome::commented($id);
    }

    /**
     * A message whose sender the receiving server could not verify YET: leave it for a later run, up to AuthDeferrals'
     * limits, and then settle it as ignored with its own reason. Never accepted on the way.
     */
    private function postpone(InboundEnvelope $envelope, string $key, ReplyOutcome $decision): ReplyOutcome
    {
        $state = AuthDeferrals::record($key);
        $domain = self::domain((string) MailAddress::normalize((string) $envelope->fromAddress));

        if (! AuthDeferrals::exhausted($state)) {
            Log::warning('Reply postponed: the receiving server could not verify the sender yet.', [
                'reason' => ReplyReasons::AUTH_TEMPERROR, 'sender_domain' => $domain, 'run' => $state[0],
            ]);

            return $decision;
        }

        Log::warning('Reply refused: the receiving server still could not verify the sender.', [
            'reason' => ReplyReasons::AUTH_TEMPERROR, 'sender_domain' => $domain, 'runs' => $state[0], 'seconds' => $state[1],
        ]);
        AuthDeferrals::clear($key);

        return $this->recordIgnored($envelope, $key, ReplyOutcome::ignored(ReplyReasons::AUTH_TEMPERROR));
    }

    private function recordIgnored(InboundEnvelope $envelope, string $key, ReplyOutcome $decision): ReplyOutcome
    {
        $recorded = InboundMessage::remember(
            $envelope->internetMessageId, $envelope->receivedAt, InboundMessage::OUTCOME_IGNORED, $decision->reason,
            $envelope->fromAddress, $envelope->subject, $envelope->graphId,
        );

        return $recorded ? $decision : ReplyOutcome::duplicate();
    }

    private function recordError(InboundEnvelope $envelope, string $key, Throwable $e, bool $dryRun): ReplyOutcome
    {
        $reason = mb_substr(class_basename($e), 0, 64);

        // Class only: the message of an exception can carry data from the mail or the database.
        Log::warning('A reply could not be processed; it is recorded as an error and skipped.', ['exception' => $e::class]);

        if (! $dryRun) {
            try {
                InboundMessage::remember(
                    $envelope->internetMessageId, $envelope->receivedAt, InboundMessage::OUTCOME_ERROR, $reason,
                    $envelope->fromAddress, $envelope->subject, $envelope->graphId,
                );
            } catch (Throwable $inner) {
                if (DatabaseFailure::isInfrastructure($inner)) {
                    throw $inner;
                }

                Log::error('The error outcome of a reply could not be recorded.', ['exception' => $inner::class]);
            }
        }

        return ReplyOutcome::error($reason);
    }

    private static function address(?string $address): ?string
    {
        $address = MailAddress::normalize((string) $address);

        return $address === '' ? null : $address;
    }

    private static function domain(string $address): string
    {
        $domain = preg_replace('/[^a-z0-9.-]/', '', substr($address, (int) strrpos($address, '@') + 1));

        return $domain === '' ? '(none)' : substr($domain, 0, 100);
    }
}

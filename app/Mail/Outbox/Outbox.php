<?php

namespace App\Mail\Outbox;

use App\Jobs\SendOutboundEmail;
use App\Mail\Graph\GraphMessage;
use App\Models\OutboundEmail;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Entry point of the transactional outbox.
 *
 * A producer calls enqueue() inside the same transaction as the change that causes the
 * e-mail. The row commits or rolls back with that change, and the sender job is queued
 * only after the commit (never for a rolled-back change). The unique key
 * (kind, dedupe_key, recipient) makes a retried producer harmless.
 */
final class Outbox
{
    private const MAX_KEY = 120;

    private const MAX_RECIPIENT = 190;

    private const MAX_SUBJECT = 255;

    /**
     * Stores one message for one recipient and queues its delivery.
     *
     * @param  array<string, string>  $headers  custom "X-..." headers
     * @return OutboundEmail|null the new row, or null when this message already existed
     *
     * @throws InvalidArgumentException when the kind, key, recipient or headers are not acceptable
     */
    public function enqueue(string $kind, string $dedupeKey, string $recipient, string $subject, string $html, array $headers = []): ?OutboundEmail
    {
        if (! in_array($kind, OutboundEmail::KINDS, true)) {
            throw new InvalidArgumentException("Unknown outbound e-mail kind \"{$kind}\".");
        }

        if ($dedupeKey === '' || mb_strlen($dedupeKey) > self::MAX_KEY) {
            throw new InvalidArgumentException('The dedupe key must be 1 to '.self::MAX_KEY.' characters.');
        }

        $recipient = mb_strtolower(trim($recipient));
        if (mb_strlen($recipient) > self::MAX_RECIPIENT) {
            throw new InvalidArgumentException('The recipient address is too long.');
        }

        // Building the message validates the recipient, the subject and the headers now,
        // inside the caller's transaction, instead of failing later in a worker.
        $message = new GraphMessage($recipient, $subject, $html, $headers);

        if ($this->exists($kind, $dedupeKey, $recipient)) {
            return null;
        }

        $row = new OutboundEmail([
            'kind' => $kind,
            'dedupe_key' => $dedupeKey,
            'recipient' => $recipient,
            'subject' => mb_substr($message->subject, 0, self::MAX_SUBJECT),
            'body_html' => $html,
            'headers' => $headers === [] ? null : $headers,
        ]);
        $row->status = OutboundEmail::STATUS_PENDING;
        $row->attempts = 0;

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent producer inserted the same message between the check and the insert.
            return null;
        }

        // Queued after the surrounding transaction commits (the job is flagged afterCommit),
        // so a rolled-back producer never leaves a job behind.
        SendOutboundEmail::dispatch($row->id);

        return $row;
    }

    /**
     * enqueue() for a list of recipients taken from the database, for producers (the new-app e-mail,
     * the daily digest) that run inside a transaction which must never roll back because of a typo in
     * `notification_recipients`: an invalid or over-long address is skipped, not thrown.
     *
     * One warning per call lists how many were skipped and their domains only (never the local part).
     * A bad kind, key, subject or header is still a programming error and throws, as in enqueue().
     *
     * $subject is either one string for everybody, or a closure called once per acceptable recipient with
     * that recipient's normalized (trimmed, lower-cased) address that returns the recipient's own subject
     * (the new-app e-mail puts a different reply tag in each). The closure is never called for a skipped address.
     *
     * @param  iterable<mixed>  $recipientEmails
     * @param  string|Closure(string): string  $subject
     * @param  array<string, string>  $headers
     * @return list<OutboundEmail> the rows created now (recipients that already had the message are not included)
     *
     * @throws InvalidArgumentException for a bad kind, key, subject or header
     */
    public function enqueueForRecipients(string $kind, string $dedupeKey, iterable $recipientEmails, string|Closure $subject, string $html, array $headers = []): array
    {
        $created = [];
        $skippedDomains = [];

        foreach ($recipientEmails as $email) {
            if (! is_string($email) || ! self::isAcceptableRecipient($email)) {
                $skippedDomains[] = self::domainOf($email);

                continue;
            }

            $recipientSubject = $subject;
            if ($subject instanceof Closure) {
                $recipientSubject = $subject(mb_strtolower(trim($email)));

                if (! is_string($recipientSubject)) {
                    throw new InvalidArgumentException('A subject callable must return a string.');
                }
            }

            $row = $this->enqueue($kind, $dedupeKey, $email, $recipientSubject, $html, $headers);

            if ($row !== null) {
                $created[] = $row;
            }
        }

        if ($skippedDomains !== []) {
            Log::warning('Skipped notification recipients with an invalid address.', [
                'kind' => $kind,
                'skipped' => count($skippedDomains),
                'domains' => array_values(array_unique($skippedDomains)),
            ]);
        }

        return $created;
    }

    /**
     * Whether enqueue() would accept this address as a recipient.
     */
    public static function isAcceptableRecipient(string $email): bool
    {
        $email = mb_strtolower(trim($email));

        return mb_strlen($email) <= self::MAX_RECIPIENT && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Only the domain part, reduced to safe characters, so a log line never shows who the address belongs to.
     */
    private static function domainOf(mixed $email): string
    {
        if (! is_string($email) || ! str_contains($email, '@')) {
            return '(none)';
        }

        $domain = preg_replace('/[^A-Za-z0-9.-]/', '', substr($email, (int) strrpos($email, '@') + 1));

        return $domain === '' ? '(none)' : substr($domain, 0, 100);
    }

    private function exists(string $kind, string $dedupeKey, string $recipient): bool
    {
        return OutboundEmail::query()
            ->where('kind', $kind)
            ->where('dedupe_key', $dedupeKey)
            ->where('recipient', $recipient)
            ->exists();
    }
}

<?php

namespace App\Mail\Reply;

use App\Mail\Graph\InboundEnvelope;

/**
 * Recognizes automatic mail (out-of-office answers, bounces, mailing lists) so it never becomes a
 * comment: those carry our reply tag too, because they answer our e-mail.
 *
 * Every signal is a header or a subject convention of RFC 3834 / common mail servers. A human reply
 * has none of them.
 */
final class AutoReplyDetector
{
    /** Subject starts (after "RE:", "RV:", "FW:"...) that automatic mail uses. */
    private const SUBJECTS = [
        'automatic reply', 'respuesta automática', 'respuesta automatica', 'autoreply', 'auto-reply',
        'out of office', 'fuera de la oficina', 'undeliverable', 'no se puede entregar',
        'delivery status notification', 'mail delivery failed', 'returned mail', 'non remis',
    ];

    /**
     * The name of the first signal found, or null for ordinary mail.
     */
    public static function detect(InboundEnvelope $envelope): ?string
    {
        $headers = $envelope->headers;

        $autoSubmitted = self::values($headers, 'auto-submitted');
        foreach ($autoSubmitted as $value) {
            if (strtolower($value) !== 'no') {
                return 'auto-submitted';
            }
        }

        foreach (['x-auto-response-suppress', 'x-autoreply', 'x-autorespond', 'list-id', 'list-unsubscribe'] as $name) {
            if (isset($headers[$name])) {
                return $name;
            }
        }

        foreach (self::values($headers, 'precedence') as $value) {
            if (in_array(strtolower($value), ['bulk', 'junk', 'list', 'auto_reply'], true)) {
                return 'precedence';
            }
        }

        foreach (self::values($headers, 'return-path') as $value) {
            if ($value === '<>') {
                return 'return-path';
            }
        }

        foreach (self::values($headers, 'content-type') as $value) {
            if (preg_match('#multipart/report|report-type\s*=\s*"?delivery-status#i', $value) === 1) {
                return 'delivery-report';
            }
        }

        foreach (array_filter([$envelope->fromAddress, $envelope->senderAddress]) as $address) {
            $local = strtolower(strstr($address, '@', true) ?: '');
            if ($local === 'mailer-daemon' || $local === 'postmaster') {
                return 'mailer-daemon';
            }
        }

        return self::automaticSubject((string) $envelope->subject) ? 'subject' : null;
    }

    private static function automaticSubject(string $subject): bool
    {
        // Strip any number of "RE:", "RV:", "FW:", "FWD:", "AW:" prefixes.
        $subject = preg_replace('/^\s*(?:(?:re|rv|fw|fwd|aw)\s*:\s*)+/iu', '', $subject) ?? $subject;
        $subject = mb_strtolower(trim($subject));

        foreach (self::SUBJECTS as $start) {
            if (str_starts_with($subject, $start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return list<string> the trimmed values of one header
     */
    private static function values(array $headers, string $name): array
    {
        return array_map('trim', $headers[$name] ?? []);
    }
}

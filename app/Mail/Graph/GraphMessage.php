<?php

namespace App\Mail\Graph;

use InvalidArgumentException;

/**
 * One outgoing message for one recipient. Immutable.
 *
 * Graph's sendMail sends a single body, so this is HTML only. Graph accepts only
 * custom headers whose name starts with "X-", so nothing else is allowed here.
 */
final class GraphMessage
{
    private const MAX_HEADER_VALUE = 900;

    public readonly string $subject;

    /**
     * @param  array<string, string>  $headers  custom "X-..." headers (name => value)
     */
    public function __construct(
        public readonly string $to,
        string $subject,
        public readonly string $html,
        public readonly array $headers = [],
    ) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The recipient is not a valid e-mail address.');
        }

        // A subject is one line: flatten any line break instead of rejecting a title that has one.
        $this->subject = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $subject));

        foreach ($headers as $name => $value) {
            // \D: without it "$" also matches before a trailing line break.
            if (! is_string($name) || preg_match('/^X-[A-Za-z0-9-]+$/Di', $name) !== 1) {
                throw new InvalidArgumentException('Only custom headers named "X-..." are allowed.');
            }

            // Printable ASCII only (0x20-0x7E): no line breaks, no control characters, no accents.
            if (! is_string($value) || strlen($value) > self::MAX_HEADER_VALUE || preg_match('/\A[\x20-\x7E]*\z/', $value) !== 1) {
                throw new InvalidArgumentException('A header value must be printable ASCII of at most '.self::MAX_HEADER_VALUE.' characters.');
            }
        }
    }
}

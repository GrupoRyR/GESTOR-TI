<?php

namespace App\Mail\Graph;

use Carbon\CarbonImmutable;

/**
 * One message of the service mailbox, as the inbox reader hands it over. Immutable.
 *
 * Every value is data from the outside world: nothing here is trusted. Fields Graph did not send
 * (or sent in a shape that cannot be used) are null; only `receivedAt` is always present.
 *
 * `fromAddress` and `senderAddress` are the addresses that passed validation (lower-cased); `rawFrom` and
 * `rawSender` are the header strings as Graph gave them, kept ONLY to tell "no header" from "a header this
 * app cannot read" (for example a non-ASCII address). A raw string is never an identity: nothing may compare
 * it, look it up or sign it.
 */
final class InboundEnvelope
{
    /** The most body characters kept; a reply that long is cut, never rejected. */
    public const MAX_BODY = 50_000;

    /**
     * @param  array<string, list<string>>  $headers  lower-cased header name => its values, in order
     */
    public function __construct(
        public readonly ?string $graphId,
        public readonly ?string $internetMessageId,
        public readonly ?string $subject,
        public readonly ?string $fromAddress,
        public readonly ?string $senderAddress,
        public readonly CarbonImmutable $receivedAt,
        public readonly string $bodyText,
        public readonly bool $hasAttachments,
        public readonly array $headers,
        public readonly ?string $rawFrom = null,
        public readonly ?string $rawSender = null,
    ) {}
}

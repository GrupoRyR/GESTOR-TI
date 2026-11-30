<?php

namespace App\Mail\Graph;

use App\Models\InboundMessage;
use Carbon\CarbonImmutable;

/**
 * A light reference to a message of the mailbox: just enough to decide whether the ledger already knows it,
 * to run the cheap pre-filter on it (its subject and the validated From address) and to fetch it. No body, no
 * headers. Immutable. Both extra values are untrusted text from the outside; the full message is judged again.
 */
final class InboxRef
{
    public function __construct(
        public readonly string $graphId,
        public readonly ?string $internetMessageId,
        public readonly CarbonImmutable $receivedAt,
        public readonly ?string $subject = null,
        public readonly ?string $fromAddress = null,
    ) {}

    /**
     * The ledger key of this message.
     */
    public function key(): string
    {
        return InboundMessage::keyFor($this->internetMessageId, $this->graphId);
    }
}

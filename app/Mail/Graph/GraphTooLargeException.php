<?php

namespace App\Mail\Graph;

/**
 * A single-message response bigger than GraphInboxReader::MAX_RESPONSE_BYTES, refused before it was decoded. Retrying
 * cannot make a message smaller, so it is final for that message, but it says nothing about the mailbox or the
 * credentials, so it is not a failure of the run either.
 */
final class GraphTooLargeException extends GraphMailException
{
    public function __construct(public readonly ?int $declaredBytes = null)
    {
        parent::__construct('The Graph message response is too large to read.');
    }
}

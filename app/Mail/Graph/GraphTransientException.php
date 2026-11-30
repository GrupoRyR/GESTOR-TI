<?php

namespace App\Mail\Graph;

use Throwable;

/**
 * A failure that may go away on its own: network error, timeout, 408, 429 or 5xx.
 * The caller should retry later; $retryAfterSeconds carries the server's hint, if any.
 */
final class GraphTransientException extends GraphMailException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $graphCode = null,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

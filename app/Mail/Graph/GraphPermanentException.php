<?php

namespace App\Mail\Graph;

use Throwable;

/**
 * A failure retrying cannot fix: a rejected request (400, 403, 404...), rejected
 * credentials, or a response that is not what Graph documents.
 */
final class GraphPermanentException extends GraphMailException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $graphCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

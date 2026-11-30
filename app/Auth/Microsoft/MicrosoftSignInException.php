<?php

namespace App\Auth\Microsoft;

use RuntimeException;

/**
 * A sign-in that must be refused. The message is a short machine reason that
 * is safe to log: it never carries a token, a code or a secret.
 */
final class MicrosoftSignInException extends RuntimeException
{
    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }
}

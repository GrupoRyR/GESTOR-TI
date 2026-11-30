<?php

namespace App\Mail\Support;

/**
 * The ONE way an e-mail address is normalized for comparison: the reply token, the processor and the
 * identity lookup all use it, so they can never disagree about whether two addresses are the same.
 *
 * It trims and lower-cases and does nothing else, on purpose: plus-addressing ("ana+x@..."), a trailing dot
 * in the domain and internationalized forms stay different addresses, and a difference fails closed
 * (the token does not match, or the sender is not found).
 */
final class MailAddress
{
    public static function normalize(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}

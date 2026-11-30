<?php

namespace App\Mail\Reply;

use RuntimeException;

/**
 * Thrown inside the comment transaction when the ledger already has the message (another poller got there
 * first): it rolls the comment back, and the processor reports a duplicate.
 */
final class DuplicateReplyException extends RuntimeException {}

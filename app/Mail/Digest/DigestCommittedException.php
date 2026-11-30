<?php

namespace App\Mail\Digest;

use RuntimeException;

/**
 * The digest transaction committed (outbox rows and watermark are saved) but queueing the sender
 * jobs after the commit failed. Nothing is lost: mail:flush-outbox delivers the pending rows.
 */
final class DigestCommittedException extends RuntimeException {}

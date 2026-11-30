<?php

namespace App\Mail\Reply;

/**
 * What the processor decided about one message. Immutable.
 *
 * `reason` is a machine code (never free text, never message content); `commentId` is set only when a comment was created.
 */
final class ReplyOutcome
{
    public const COMMENTED = 'commented';

    public const IGNORED = 'ignored';

    public const DUPLICATE = 'duplicate';

    public const ERROR = 'error';

    /** Not decided yet: nothing is recorded and the message is looked at again on a later run. */
    public const DEFERRED = 'deferred';

    private function __construct(
        public readonly string $outcome,
        public readonly ?string $reason = null,
        public readonly ?int $commentId = null,
    ) {}

    /**
     * @param  int|null  $commentId  null in a dry run, which creates nothing
     */
    public static function commented(?int $commentId = null): self
    {
        return new self(self::COMMENTED, null, $commentId);
    }

    public static function ignored(string $reason): self
    {
        return new self(self::IGNORED, $reason);
    }

    public static function duplicate(): self
    {
        return new self(self::DUPLICATE);
    }

    public static function error(string $reason): self
    {
        return new self(self::ERROR, $reason);
    }

    public static function deferred(string $reason): self
    {
        return new self(self::DEFERRED, $reason);
    }

    /**
     * The counter this outcome belongs to in a summary: `commented`, `duplicate`, `ignored:no_token`, `error:RuntimeException`, `deferred:auth_temperror`.
     */
    public function key(): string
    {
        return $this->reason === null ? $this->outcome : $this->outcome.':'.$this->reason;
    }
}

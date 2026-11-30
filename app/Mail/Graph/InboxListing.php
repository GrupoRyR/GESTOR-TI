<?php

namespace App\Mail\Graph;

/**
 * What one listing of the mailbox returned. Immutable.
 *
 * `truncated` means matching messages were left out (the page cap was reached or a next link was
 * refused): the caller must not treat the position after the last reference as fully read.
 */
final class InboxListing
{
    /**
     * @param  list<InboxRef>  $refs  oldest first, as the server ordered them
     * @param  int  $skipped  items that could not be read as a reference (malformed)
     * @param  int  $refusedLinks  next links refused because they pointed outside the configured Graph host
     */
    public function __construct(
        public readonly array $refs,
        public readonly int $skipped,
        public readonly int $refusedLinks,
        public readonly bool $truncated,
        public readonly int $pages,
    ) {}
}

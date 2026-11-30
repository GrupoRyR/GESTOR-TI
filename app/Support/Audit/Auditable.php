<?php

namespace App\Support\Audit;

/**
 * For models whose changes are recorded by an observer.
 *
 * The observer writes the audit row while the model event fires, which is
 * inside `save()` / `delete()`. Wrapping those two calls in a transaction
 * makes the change and its audit row one unit even when the caller has not
 * opened a transaction: if the audit row cannot be written the exception
 * propagates and the change is rolled back. Inside a caller's transaction
 * (the controllers, SetAppPriority) it is a savepoint of that transaction.
 *
 * Not covered, by design of Eloquent: `saveQuietly()`, `withoutEvents()` and
 * query-builder writes fire no model events and therefore record nothing.
 */
trait Auditable
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = [])
    {
        return $this->getConnection()->transaction(fn () => parent::save($options));
    }

    public function delete()
    {
        return $this->getConnection()->transaction(fn () => parent::delete());
    }
}

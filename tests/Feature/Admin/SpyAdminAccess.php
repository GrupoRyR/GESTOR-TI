<?php

namespace Tests\Feature\Admin;

use App\Actions\AdminAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Records, for every read made through AdminAccess::get(), the table and the lock flag the builder has once the read
 * ran (null when `lockForUpdate()` is missing). SQLite omits `for update` from its SQL, so this is how the tests prove a
 * decision read is a locking read. Not a test itself (the name does not end in "Test").
 */
class SpyAdminAccess extends AdminAccess
{
    /** @var list<array{string, bool|string|null}> */
    public array $seen = [];

    public function get(Builder $query, array $columns = ['*']): Collection
    {
        $rows = parent::get($query, $columns);
        $this->seen[] = [$query->getQuery()->from, $query->getQuery()->lock];

        return $rows;
    }
}

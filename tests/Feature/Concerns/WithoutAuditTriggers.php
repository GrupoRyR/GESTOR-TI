<?php

namespace Tests\Feature\Concerns;

use App\Support\Hardening\AuditTriggers;

/**
 * The suite runs with the audit_log append-only triggers installed, so any code that updates or deletes an audit row
 * fails its test. A few tests set up their state by clearing or rewriting the table with raw queries (to isolate the
 * rows they assert on); they call this first. The drop happens inside the test's transaction, which SQLite rolls
 * back, so the next test has the triggers again. Do not use it to make production code pass.
 */
trait WithoutAuditTriggers
{
    protected function withoutAuditTriggers(): void
    {
        app(AuditTriggers::class)->drop();
    }
}

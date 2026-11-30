<?php

namespace Tests\Feature\Admin;

use App\Actions\AdminAccess;
use App\Actions\RetryOutboundEmail;
use App\Jobs\SendOutboundEmail;
use App\Models\AuditEntry;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Support\Audit\AuditContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RetryOutboundEmailActionTest extends TestCase
{
    use RefreshDatabase;

    private function refusal(callable $callback): string
    {
        try {
            $callback();
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }

    public function test_it_resets_a_failed_row_and_queues_the_sender(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $row = OutboundEmail::factory()->failed()->create(['attempts' => 6, 'kind' => 'new_app']);

        AuditContext::using('web', $admin, fn () => app(RetryOutboundEmail::class)->handle($row->id));

        $row->refresh();
        $this->assertSame(['pending', 0, null], [$row->status, $row->attempts, $row->last_error]);
        $this->assertNotNull($row->available_at);
        Queue::assertPushed(SendOutboundEmail::class, 1);
        $entry = AuditEntry::sole();
        $this->assertSame('outbox_retried', $entry->event);
        $this->assertSame((new OutboundEmail)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($row->id, $entry->auditable_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame([], $entry->old_values);
        // The kind and how many attempts the row had used: a high count hints at a message Graph may have accepted.
        $this->assertSame(['kind' => 'new_app', 'previous_attempts' => 6], $entry->new_values);
    }

    public function test_it_refuses_a_row_that_is_not_failed_and_records_nothing(): void
    {
        Queue::fake();
        $pending = OutboundEmail::factory()->create();

        $this->assertSame(RetryOutboundEmail::NOT_FAILED, $this->refusal(fn () => app(RetryOutboundEmail::class)->handle($pending->id)));

        $this->assertSame(0, AuditEntry::count());
        Queue::assertNothingPushed();
    }

    public function test_it_refuses_a_row_that_no_longer_exists(): void
    {
        $this->assertSame(RetryOutboundEmail::ROW_GONE, $this->refusal(fn () => app(RetryOutboundEmail::class)->handle(999)));
    }

    public function test_a_second_retry_of_the_same_row_is_refused_because_it_is_pending_now(): void
    {
        Queue::fake();
        $row = OutboundEmail::factory()->failed()->create();

        app(RetryOutboundEmail::class)->handle($row->id);

        $this->assertSame(RetryOutboundEmail::NOT_FAILED, $this->refusal(fn () => app(RetryOutboundEmail::class)->handle($row->id)));
        Queue::assertPushed(SendOutboundEmail::class, 1);
    }

    public function test_the_row_is_read_with_a_lock_and_without_its_body(): void
    {
        Queue::fake();
        $spy = new SpyAdminAccess;
        $this->app->instance(AdminAccess::class, $spy);
        $row = OutboundEmail::factory()->failed()->create(['body_html' => '<p>cuerpo</p>']);
        $base = DB::transactionLevel();
        $selects = [];
        DB::listen(function ($query) use (&$selects, $base) {
            if (DB::transactionLevel() > $base && preg_match('/^select .* from "outbound_emails"/i', $query->sql) === 1) {
                $selects[] = $query->sql;
            }
        });

        app(RetryOutboundEmail::class)->handle($row->id);

        $this->assertSame([['outbound_emails', true]], $spy->seen);
        $this->assertCount(1, $selects);
        // Named columns, never `select *` (that would load the body and the headers).
        $this->assertStringNotContainsString('select *', $selects[0]);
        $this->assertStringNotContainsString('body_html', $selects[0]);
        $this->assertStringContainsString('"last_error"', $selects[0]);
    }
}

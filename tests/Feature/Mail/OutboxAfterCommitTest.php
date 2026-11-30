<?php

namespace Tests\Feature\Mail;

use App\Mail\Outbox\Outbox;
use App\Models\OutboundEmail;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The sender job is queued only after the surrounding transaction commits.
 *
 * Queue::fake() ignores the after-commit setting (it records a push at once), so this
 * class uses the real `database` queue and counts rows in `jobs`. DatabaseMigrations (no
 * wrapping test transaction) makes the transaction opened here the outermost one.
 */
class OutboxAfterCommitTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
    }

    private function enqueue(string $key = 'app:42'): ?OutboundEmail
    {
        return app(Outbox::class)->enqueue('new_app', $key, 'elena.ramos@segurex.com', 'Subject', '<p>x</p>');
    }

    public function test_the_job_is_queued_only_once_the_transaction_commits(): void
    {
        DB::transaction(function (): void {
            $this->enqueue();

            $this->assertSame(1, OutboundEmail::query()->count());
            $this->assertSame(0, DB::table('jobs')->count(), 'Nothing may be queued before the commit.');
        });

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringContainsString('SendOutboundEmail', (string) DB::table('jobs')->value('payload'));
    }

    public function test_a_rolled_back_transaction_queues_nothing_and_stores_nothing(): void
    {
        try {
            DB::transaction(function (): void {
                $this->enqueue();

                throw new RuntimeException('the producer failed after enqueueing');
            });
            $this->fail('The transaction must propagate the failure.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_outside_a_transaction_the_job_is_queued_at_once(): void
    {
        $this->enqueue();

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_retried_producer_does_not_queue_a_second_job(): void
    {
        DB::transaction(function (): void {
            $this->enqueue();
            $this->enqueue();
        });

        $this->assertSame(1, OutboundEmail::query()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }
}

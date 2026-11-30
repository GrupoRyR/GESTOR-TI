<?php

namespace Tests\Feature\Mail;

use App\Models\DigestRun;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\BuildsAuditFixtures;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * digest:send end to end through the real (sync) queue and the Graph client, faked at the HTTP layer.
 * DatabaseMigrations (no wrapping test transaction) makes the command's transaction the outermost
 * one, so the sender job runs only after it commits, as in production.
 */
class DigestDeliveryTest extends TestCase
{
    use BuildsAuditFixtures;
    use DatabaseMigrations;
    use FakesGraph;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test', 'queue.default' => 'sync']);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
        $this->digestRecipients('elena.ramos@segurex.com', 'jorge.cano@segurex.com');
        NotificationRecipient::factory()->create(['email' => 'off@segurex.com', 'kind' => 'daily_digest', 'active' => false]);
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
    }

    public function test_with_graph_enabled_one_send_mail_per_recipient_is_posted(): void
    {
        $this->configureGraph();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202), Http::response('', 202)]);

        $this->assertSame(0, Artisan::call('digest:send'));

        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->count());
        $sends = $this->recordedTo(self::GRAPH_SEND_URL);
        $this->assertCount(2, $sends);
        $addresses = array_map(fn ($request) => $request->data()['message']['toRecipients'][0]['emailAddress']['address'], $sends);
        sort($addresses);
        $this->assertSame(['elena.ramos@segurex.com', 'jorge.cano@segurex.com'], $addresses);
        foreach ($sends as $request) {
            $message = $request->data()['message'];
            $this->assertSame('Resumen diario · 6 nov 2026 · 1 cambio', $message['subject']);
            $this->assertSame('HTML', $message['body']['contentType']);
            $this->assertStringContainsString('Gestor Cartera', $message['body']['content']);
            $this->assertSame([['name' => 'X-Tracker-Kind', 'value' => 'daily_digest']], $message['internetMessageHeaders']);
        }
    }

    public function test_while_graph_is_disabled_the_rows_wait_and_nothing_is_sent(): void
    {
        config(['graph.enabled' => false]);
        Http::fake();

        $this->assertSame(0, Artisan::call('digest:send'));

        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_PENDING)->count());
        $this->assertSame(1, DigestRun::query()->count());
        Http::assertNothingSent();
    }

    public function test_the_jobs_are_queued_only_after_the_commit(): void
    {
        config(['queue.default' => 'database']);
        $jobsBeforeCommit = null;
        DigestRun::created(function () use (&$jobsBeforeCommit): void {
            // The run row is the last write of the transaction: the outbox rows exist, nothing is queued yet.
            $jobsBeforeCommit = [OutboundEmail::query()->count(), DB::table('jobs')->count()];
        });

        try {
            $this->assertSame(0, Artisan::call('digest:send'));
        } finally {
            DigestRun::flushEventListeners();
        }

        $this->assertSame([2, 0], $jobsBeforeCommit);
        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertSame(1, DigestRun::query()->count());
    }

    public function test_a_failure_after_the_enqueue_and_before_the_run_row_leaves_nothing_behind(): void
    {
        config(['queue.default' => 'database']);
        $seen = null;
        DigestRun::creating(function () use (&$seen): void {
            $seen = OutboundEmail::query()->count();   // the outbox rows are already written here

            throw new RuntimeException('failed after the enqueue');
        });

        try {
            $this->assertSame(1, Artisan::call('digest:send'));
        } finally {
            DigestRun::flushEventListeners();
        }

        $this->assertSame(2, $seen);
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DigestRun::query()->count());

        // Nothing moved, so the next run sends the same window.
        $this->assertSame(0, Artisan::call('digest:send'));
        $this->assertSame([2, 2, 1], [OutboundEmail::query()->count(), DB::table('jobs')->count(), DigestRun::query()->count()]);
    }

    public function test_when_the_dispatch_after_the_commit_fails_the_message_says_the_digest_was_kept(): void
    {
        config(['queue.default' => 'database']);
        Schema::drop('jobs');
        $logs = $this->captureLogs();

        $this->assertSame(1, Artisan::call('digest:send'));

        $output = Artisan::output();
        $this->assertStringContainsString('committed', $output);
        $this->assertStringContainsString('mail:flush-outbox', $output);
        $this->assertStringNotContainsString('nothing was kept', $output);
        // The digest and its outbox rows are in the database; delivery recovers through the flush command.
        $this->assertSame(1, DigestRun::query()->count());
        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_PENDING)->count());
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('committed', $errors[0]);

        // Nothing is resent by the next scheduled digest: the window is covered.
        $this->assertSame(0, Artisan::call('digest:send'));
        $this->assertSame(1, DigestRun::query()->count());
    }
}

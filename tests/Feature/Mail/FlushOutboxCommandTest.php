<?php

namespace Tests\Feature\Mail;

use App\Jobs\SendOutboundEmail;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakesGraph;
use Tests\TestCase;

class FlushOutboxCommandTest extends TestCase
{
    use FakesGraph;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureGraph();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00:00'));
        Queue::fake();
    }

    /**
     * @return list<int>
     */
    private function dispatchedIds(): array
    {
        return Queue::pushed(SendOutboundEmail::class)
            ->map(fn (SendOutboundEmail $job) => $job->outboundEmailId)
            ->sort()
            ->values()
            ->all();
    }

    public function test_it_dispatches_only_pending_rows_that_are_due(): void
    {
        $never = OutboundEmail::factory()->create(['available_at' => null]);
        $past = OutboundEmail::factory()->create(['available_at' => now()->subMinute()]);
        $exactlyNow = OutboundEmail::factory()->create(['available_at' => now()]);
        OutboundEmail::factory()->create(['available_at' => now()->addMinute()]);
        OutboundEmail::factory()->sent()->create();
        OutboundEmail::factory()->failed()->create();
        OutboundEmail::factory()->sending()->create();

        $this->artisan('mail:flush-outbox')
            ->expectsOutputToContain('3')
            ->assertExitCode(0);

        $this->assertSame([$never->id, $past->id, $exactlyNow->id], $this->dispatchedIds());
    }

    public function test_limit_caps_the_batch_and_takes_the_oldest_first(): void
    {
        $rows = OutboundEmail::factory()->count(5)->create();

        $this->artisan('mail:flush-outbox', ['--limit' => 2])->assertExitCode(0);

        $this->assertSame([$rows[0]->id, $rows[1]->id], $this->dispatchedIds());
    }

    public function test_a_limit_that_is_not_a_positive_integer_is_refused(): void
    {
        OutboundEmail::factory()->create();

        foreach (['0', '-3', 'abc', '1.5'] as $limit) {
            $this->artisan('mail:flush-outbox', ['--limit' => $limit])->assertExitCode(1);
        }

        Queue::assertNothingPushed();
    }

    public function test_nothing_pending_is_not_an_error(): void
    {
        $this->artisan('mail:flush-outbox')
            ->expectsOutputToContain('0')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_while_graph_is_disabled_it_dispatches_nothing_and_says_why(): void
    {
        $this->configureGraph(['enabled' => false]);
        OutboundEmail::factory()->count(2)->create();

        $this->artisan('mail:flush-outbox')
            ->expectsOutputToContain('disabled')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_while_graph_is_misconfigured_it_dispatches_nothing_and_names_the_setting(): void
    {
        $this->configureGraph(['client_secret' => null]);
        OutboundEmail::factory()->count(2)->create();

        $this->artisan('mail:flush-outbox')
            ->expectsOutputToContain('GRAPH_CLIENT_SECRET')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_it_warns_about_rows_stuck_in_sending(): void
    {
        OutboundEmail::factory()->sending()->create(['updated_at' => now()->subMinutes(45)]);
        OutboundEmail::factory()->sending()->create(['updated_at' => now()->subMinutes(2)]);

        $this->artisan('mail:flush-outbox')
            ->expectsOutputToContain('1 row(s) have been in "sending" for more than 30 minutes')
            ->assertExitCode(0);
    }
}

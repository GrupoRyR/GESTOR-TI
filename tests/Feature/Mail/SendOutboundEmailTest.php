<?php

namespace Tests\Feature\Mail;

use App\Jobs\SendOutboundEmail;
use App\Mail\Graph\GraphMailClient;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\FakesGraph;
use Tests\TestCase;

class SendOutboundEmailTest extends TestCase
{
    use FakesGraph;
    use RefreshDatabase;

    private const NOW = '2026-11-06 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureGraph();
        $this->travelTo(CarbonImmutable::parse(self::NOW));
        Queue::fake();
    }

    private function runJob(OutboundEmail $row): void
    {
        (new SendOutboundEmail($row->id))->handle(app(GraphMailClient::class));
    }

    private function email(array $attributes = []): OutboundEmail
    {
        return OutboundEmail::factory()->create(array_merge([
            'recipient' => 'elena.ramos@segurex.com',
            'subject' => 'Nueva aplicación: APP-42',
            'body_html' => '<p>Hola</p>',
            'headers' => ['X-Tracker-Kind' => 'new_app', 'X-Tracker-Key' => 'app:42'],
        ], $attributes));
    }

    private function throttled(string $retryAfter = ''): mixed
    {
        return Http::response(['error' => ['code' => 'ApplicationThrottled', 'message' => 'Slow down']], 429, $retryAfter === '' ? [] : ['Retry-After' => $retryAfter]);
    }

    public function test_a_pending_row_is_sent_and_marked_sent(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame(self::NOW, $row->sent_at->format('Y-m-d H:i:s'));
        $this->assertNull($row->last_error);

        $payload = $this->recordedTo(self::GRAPH_SEND_URL)[0]->data();
        $this->assertSame('Nueva aplicación: APP-42', $payload['message']['subject']);
        $this->assertSame('<p>Hola</p>', $payload['message']['body']['content']);
        $this->assertSame('elena.ramos@segurex.com', $payload['message']['toRecipients'][0]['emailAddress']['address']);
        $this->assertSame('X-Tracker-Key', $payload['message']['internetMessageHeaders'][1]['name']);
    }

    public function test_running_the_job_twice_sends_once(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);

        $this->runJob($row);
        $this->runJob($row);

        $this->assertCount(1, $this->recordedTo(self::GRAPH_SEND_URL));
        $this->assertSame(1, $row->fresh()->attempts);
    }

    public function test_a_second_worker_loses_the_claim_while_the_first_is_sending(): void
    {
        $row = $this->email();

        // While the first worker is inside the HTTP call, a duplicate dispatch runs.
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            self::GRAPH_SEND_URL => function () use ($row) {
                $this->assertSame(OutboundEmail::STATUS_SENDING, $row->fresh()->status);
                $this->runJob($row);

                return Http::response('', 202);
            },
        ]);

        $this->runJob($row);

        $this->assertCount(1, $this->recordedTo(self::GRAPH_SEND_URL));
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->fresh()->status);
    }

    public function test_rows_that_are_not_pending_are_left_alone(): void
    {
        Http::fake();

        foreach (['sent', 'sending', 'failed'] as $state) {
            $row = OutboundEmail::factory()->{$state}()->create();
            $before = $row->fresh()->attributesToArray();

            $this->runJob($row);

            $this->assertSame($before, $row->fresh()->attributesToArray(), "A {$state} row must not change.");
        }

        Http::assertNothingSent();
    }

    public function test_a_missing_row_is_a_no_op(): void
    {
        Http::fake();

        (new SendOutboundEmail(9999))->handle(app(GraphMailClient::class));

        Http::assertNothingSent();
    }

    public function test_a_row_that_is_not_due_yet_is_not_sent(): void
    {
        $row = $this->email(['available_at' => now()->addMinutes(5)]);
        Http::fake();

        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame(0, $row->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_a_row_that_became_due_is_sent(): void
    {
        $row = $this->email(['available_at' => now()->subSecond()]);
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);

        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->fresh()->status);
    }

    public function test_while_graph_is_disabled_nothing_is_sent_and_the_row_stays_pending(): void
    {
        $this->configureGraph(['enabled' => false]);
        $row = $this->email();
        Http::fake();
        $logs = $this->captureLogs();

        $this->runJob($row);

        $fresh = $row->fresh();
        $this->assertSame(OutboundEmail::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, $fresh->attempts);
        $this->assertNull($fresh->last_error);
        Http::assertNothingSent();

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString((string) $row->id, $lines[0]);
        $this->assertStringNotContainsString('elena.ramos', $lines[0]);
        $this->assertStringNotContainsString('Nueva aplicación', $lines[0]);
        $this->assertStringNotContainsString('Hola', $lines[0]);
    }

    public function test_enabling_graph_later_flushes_the_row(): void
    {
        $this->configureGraph(['enabled' => false]);
        $row = $this->email();
        Http::fake();
        $this->runJob($row);

        $this->configureGraph();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);
        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->fresh()->status);
    }

    public function test_a_transient_failure_schedules_a_retry_and_counts_the_attempt(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 503)]);

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame('2026-11-06 10:01:00', $row->available_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($row->last_error);
        $this->assertNull($row->sent_at);

        Queue::assertPushed(SendOutboundEmail::class, function (SendOutboundEmail $job) use ($row) {
            return $job->outboundEmailId === $row->id
                && $job->delay !== null
                && CarbonImmutable::instance($job->delay)->equalTo($row->available_at);
        });
    }

    public function test_the_backoff_grows_1_5_15_60_60_minutes(): void
    {
        $row = $this->email();
        // The access token lasts an hour and these retries span more than that.
        $this->fakeGraph(array_fill(0, 4, Http::response($this->tokenBody())), array_fill(0, 5, Http::response('', 500)));

        $expected = [1, 5, 15, 60, 60];
        foreach ($expected as $index => $minutes) {
            $startedAt = now();
            $this->runJob($row);

            $row->refresh();
            $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status, 'attempt '.($index + 1));
            $this->assertSame($index + 1, $row->attempts);
            $this->assertSame($startedAt->copy()->addMinutes($minutes)->format('Y-m-d H:i:s'), $row->available_at->format('Y-m-d H:i:s'));

            // Not due yet: another run changes nothing.
            $this->runJob($row);
            $this->assertSame($index + 1, $row->fresh()->attempts);

            $this->travelTo($row->available_at);
        }
    }

    public function test_retry_after_wins_when_it_is_longer_than_the_backoff(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [$this->throttled('900')]);

        $this->runJob($row);

        $this->assertSame('2026-11-06 10:15:00', $row->fresh()->available_at->format('Y-m-d H:i:s'));
    }

    public function test_the_backoff_wins_when_retry_after_is_shorter(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [$this->throttled('5')]);

        $this->runJob($row);

        $this->assertSame('2026-11-06 10:01:00', $row->fresh()->available_at->format('Y-m-d H:i:s'));
    }

    public function test_a_huge_retry_after_is_capped_at_one_hour(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [$this->throttled('999999')]);

        $this->runJob($row);

        $this->assertSame('2026-11-06 11:00:00', $row->fresh()->available_at->format('Y-m-d H:i:s'));
    }

    public function test_the_sixth_transient_failure_marks_the_row_failed(): void
    {
        $row = $this->email();
        $this->fakeGraph(array_fill(0, 4, Http::response($this->tokenBody())), array_fill(0, 6, Http::response('', 502)));

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->runJob($row);
            $row->refresh();
            if ($attempt < 6) {
                $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
                $this->travelTo($row->available_at);
            }
        }

        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->status);
        $this->assertSame(6, $row->attempts);
        $this->assertNull($row->sent_at);
        $this->assertStringContainsString('502', (string) $row->last_error);
        Queue::assertPushed(SendOutboundEmail::class, 5);

        // A failed row is final: nothing sends it again.
        $this->runJob($row);
        $this->assertCount(6, $this->recordedTo(self::GRAPH_SEND_URL));
    }

    public function test_a_connection_failure_is_retried_like_any_transient_failure(): void
    {
        $row = $this->email();
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            self::GRAPH_SEND_URL => Http::failedConnection('cURL error 28: Operation timed out'),
        ]);

        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame(1, $row->fresh()->attempts);
    }

    public function test_a_permanent_failure_marks_the_row_failed_at_once(): void
    {
        $row = $this->email();
        $this->fakeGraph(
            [Http::response($this->tokenBody())],
            [Http::response(['error' => ['code' => 'ErrorSendAsDenied', 'message' => 'Not allowed to send as this mailbox']], 403)],
        );

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('403', $row->last_error);
        $this->assertStringContainsString('ErrorSendAsDenied', $row->last_error);
        Queue::assertNothingPushed();
    }

    public function test_missing_configuration_holds_the_row_without_claiming_it(): void
    {
        $this->configureGraph(['client_secret' => null]);
        $row = $this->email();
        Http::fake();
        $logs = $this->captureLogs();

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->available_at);
        $this->assertNull($row->last_error);
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('warning', $lines[0]);
        $this->assertStringContainsString('GRAPH_CLIENT_SECRET', $lines[0]);
        $this->assertStringNotContainsString(self::GRAPH_CLIENT_ID, $lines[0]);
        $this->assertStringNotContainsString(self::GRAPH_TENANT, $lines[0]);
        $this->assertStringNotContainsString('elena.ramos', $lines[0]);
    }

    public function test_a_held_row_is_sent_once_the_configuration_is_fixed(): void
    {
        $this->configureGraph(['mailbox' => 'not-an-address']);
        $row = $this->email();
        Http::fake();
        $this->runJob($row);

        $this->configureGraph();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);
        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->fresh()->status);
        $this->assertSame(1, $row->fresh()->attempts);
    }

    public function test_rejected_client_credentials_hold_the_row_for_six_hours(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response([
            'error' => 'invalid_client',
            'error_description' => 'AADSTS7000215: Invalid client secret provided: '.self::GRAPH_SECRET,
        ], 401)], []);
        $logs = $this->captureLogs();

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        $this->assertSame(0, $row->attempts, 'A held row does not use up an attempt.');
        $this->assertSame('2026-11-06 16:00:00', $row->available_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('invalid_client', (string) $row->last_error);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, (string) $row->last_error);

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('error', $lines[0]);
        $this->assertStringContainsString('invalid_client', $lines[0]);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $lines[0]);
        $this->assertStringNotContainsString('elena.ramos', $lines[0]);

        // Not due again for six hours.
        $this->runJob($row);
        $this->assertCount(1, $this->recordedTo(self::GRAPH_TOKEN_URL));
    }

    public function test_a_401_that_survives_the_token_refresh_holds_the_row_for_six_hours(): void
    {
        $row = $this->email();
        $unauthorized = Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'bad']], 401);
        $this->fakeGraph(
            [Http::response($this->tokenBody('one')), Http::response($this->tokenBody('two'))],
            [$unauthorized, $unauthorized],
        );
        $logs = $this->captureLogs();

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertSame('2026-11-06 16:00:00', $row->available_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('InvalidAuthenticationToken', implode("\n", $logs->getArrayCopy()));
        Queue::assertPushed(SendOutboundEmail::class, 1);
    }

    public function test_a_403_is_still_a_permanent_failure(): void
    {
        $row = $this->email();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'x']], 403)]);

        $this->runJob($row);

        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->fresh()->status);
    }

    public function test_a_permanent_failure_is_logged_with_ids_and_codes_only(): void
    {
        $row = $this->email(['kind' => OutboundEmail::KIND_DAILY_DIGEST]);
        $this->fakeGraph(
            [Http::response($this->tokenBody('graph-access-token-1'))],
            [Http::response(['error' => ['code' => 'ErrorSendAsDenied', 'message' => 'echo graph-access-token-1 Nueva aplicación Hola']], 403)],
        );
        $logs = $this->captureLogs();

        $this->runJob($row);

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('error', $lines[0]);
        $this->assertStringContainsString((string) $row->id, $lines[0]);
        $this->assertStringContainsString('daily_digest', $lines[0]);
        $this->assertStringContainsString('403', $lines[0]);
        $this->assertStringContainsString('ErrorSendAsDenied', $lines[0]);
        foreach (['elena.ramos', 'Nueva aplicación', 'Hola', 'graph-access-token-1', self::GRAPH_SECRET] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $lines[0]);
        }
    }

    public function test_exhausted_retries_are_logged_too(): void
    {
        $row = $this->email();
        $row->forceFill(['attempts' => 5])->save();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 502)]);
        $logs = $this->captureLogs();

        $this->runJob($row);

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('502', $lines[0]);
        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->fresh()->status);
    }

    public function test_an_unexpected_error_fails_the_row_and_is_rethrown(): void
    {
        $row = $this->email();
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            self::GRAPH_SEND_URL => fn () => throw new RuntimeException('boom with '.self::GRAPH_SECRET),
        ]);

        try {
            $this->runJob($row);
            $this->fail('The unexpected error must be rethrown.');
        } catch (RuntimeException) {
        }

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->status);
        $this->assertStringContainsString('RuntimeException', $row->last_error);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $row->last_error);
    }

    public function test_last_error_never_holds_the_secret_or_the_token(): void
    {
        $row = $this->email();
        $this->fakeGraph(
            [Http::response($this->tokenBody('graph-access-token-1'))],
            [Http::response(['error' => ['code' => 'ErrorX', 'message' => 'echo graph-access-token-1 '.self::GRAPH_SECRET.str_repeat('y', 900)]], 400)],
        );

        $this->runJob($row);

        $row->refresh();
        $this->assertStringNotContainsString('graph-access-token-1', $row->last_error);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $row->last_error);
        $this->assertLessThanOrEqual(500, mb_strlen($row->last_error));
    }

    public function test_the_failed_hook_logs_the_row_id_and_error_class_only(): void
    {
        $logs = $this->captureLogs();

        (new SendOutboundEmail(77))->failed(new RuntimeException('secret recipient elena.ramos@segurex.com '.self::GRAPH_SECRET));

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('77', $lines[0]);
        $this->assertStringContainsString('RuntimeException', $lines[0]);
        $this->assertStringNotContainsString('elena.ramos', $lines[0]);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $lines[0]);
    }

    public function test_the_failed_hook_re_queues_a_row_that_is_still_pending_once(): void
    {
        $row = $this->email();

        (new SendOutboundEmail($row->id))->failed(new RuntimeException('worker killed'));

        Queue::assertPushed(SendOutboundEmail::class, 1);
        Queue::assertPushed(SendOutboundEmail::class, function (SendOutboundEmail $job) use ($row) {
            return $job->outboundEmailId === $row->id
                && $job->redispatched === true
                && $job->delay !== null;
        });

        // The re-queued copy dying too does not loop.
        (new SendOutboundEmail($row->id, redispatched: true))->failed(new RuntimeException('worker killed again'));
        Queue::assertPushed(SendOutboundEmail::class, 1);
    }

    public function test_the_failed_hook_only_logs_for_rows_in_other_states(): void
    {
        foreach (['sent', 'sending', 'failed'] as $state) {
            $row = OutboundEmail::factory()->{$state}()->create();

            (new SendOutboundEmail($row->id))->failed(new RuntimeException('x'));
        }

        Queue::assertNothingPushed();
    }

    public function test_the_job_is_queued_after_commit_and_does_not_retry_on_its_own(): void
    {
        $job = new SendOutboundEmail(1);

        $this->assertTrue($job->afterCommit);
        $this->assertSame(1, $job->tries);
    }
}

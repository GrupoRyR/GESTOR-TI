<?php

namespace Tests\Feature\Mail;

use App\Jobs\SendOutboundEmail;
use App\Mail\Outbox\Outbox;
use App\Models\OutboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Support\FakesGraph;
use Tests\TestCase;

class OutboxTest extends TestCase
{
    use FakesGraph;
    use RefreshDatabase;

    private function enqueue(string $key = 'app:42', string $recipient = 'elena.ramos@segurex.com', string $kind = OutboundEmail::KIND_NEW_APP): ?OutboundEmail
    {
        return app(Outbox::class)->enqueue(
            $kind,
            $key,
            $recipient,
            'Nueva aplicación: APP-42',
            '<p>Hola</p>',
            ['X-Tracker-Kind' => 'new_app', 'X-Tracker-Key' => $key],
        );
    }

    public function test_enqueue_stores_a_pending_row_and_dispatches_the_sender(): void
    {
        Queue::fake();

        $row = $this->enqueue();

        $this->assertNotNull($row);
        $stored = OutboundEmail::query()->sole();
        $this->assertTrue($stored->is($row));
        $this->assertSame('new_app', $stored->kind);
        $this->assertSame('app:42', $stored->dedupe_key);
        $this->assertSame('elena.ramos@segurex.com', $stored->recipient);
        $this->assertSame('Nueva aplicación: APP-42', $stored->subject);
        $this->assertSame('<p>Hola</p>', $stored->body_html);
        $this->assertSame(['X-Tracker-Kind' => 'new_app', 'X-Tracker-Key' => 'app:42'], $stored->headers);
        $this->assertSame(OutboundEmail::STATUS_PENDING, $stored->status);
        $this->assertSame(0, $stored->attempts);
        $this->assertNull($stored->available_at);
        $this->assertNull($stored->sent_at);
        $this->assertNull($stored->last_error);

        Queue::assertPushed(SendOutboundEmail::class, 1);
        Queue::assertPushed(SendOutboundEmail::class, fn (SendOutboundEmail $job) => $job->outboundEmailId === $stored->id);
    }

    public function test_enqueueing_the_same_message_twice_keeps_one_row_and_returns_null(): void
    {
        Queue::fake();

        $first = $this->enqueue();
        $second = $this->enqueue();

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, OutboundEmail::query()->count());
        Queue::assertPushed(SendOutboundEmail::class, 1);
    }

    public function test_the_recipient_is_compared_case_insensitively(): void
    {
        Queue::fake();

        $this->enqueue(recipient: 'Elena.Ramos@Segurex.com');
        $second = $this->enqueue(recipient: 'elena.ramos@segurex.com');

        $this->assertNull($second);
        $this->assertSame('elena.ramos@segurex.com', OutboundEmail::query()->sole()->recipient);
    }

    public function test_the_same_key_for_another_recipient_or_kind_is_a_different_message(): void
    {
        Queue::fake();

        $this->enqueue();
        $this->enqueue(recipient: 'jorge.cano@segurex.com');
        $this->enqueue(kind: OutboundEmail::KIND_DAILY_DIGEST);

        $this->assertSame(3, OutboundEmail::query()->count());
        Queue::assertPushed(SendOutboundEmail::class, 3);
    }

    public function test_an_unknown_kind_is_refused_and_nothing_is_stored(): void
    {
        Queue::fake();

        try {
            $this->enqueue(kind: 'spam');
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0, OutboundEmail::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_bad_recipient_or_a_bad_key_or_a_bad_header_is_refused(): void
    {
        Queue::fake();
        $outbox = app(Outbox::class);

        $cases = [
            'recipient' => fn () => $outbox->enqueue('new_app', 'app:1', 'nobody', 's', '<p>x</p>'),
            'long recipient' => fn () => $outbox->enqueue('new_app', 'app:1', str_repeat('a', 185).'@example.test', 's', '<p>x</p>'),
            'empty key' => fn () => $outbox->enqueue('new_app', '', 'a@example.test', 's', '<p>x</p>'),
            'long key' => fn () => $outbox->enqueue('new_app', str_repeat('k', 121), 'a@example.test', 's', '<p>x</p>'),
            'header' => fn () => $outbox->enqueue('new_app', 'app:1', 'a@example.test', 's', '<p>x</p>', ['Bcc' => 'x@example.test']),
        ];

        foreach ($cases as $name => $call) {
            try {
                $call();
                $this->fail("Expected an InvalidArgumentException for {$name}.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, OutboundEmail::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_very_long_subject_is_cut_to_the_column_size(): void
    {
        Queue::fake();

        $row = app(Outbox::class)->enqueue('new_app', 'app:1', 'a@example.test', str_repeat('s', 400), '<p>x</p>');

        $this->assertSame(255, mb_strlen($row->subject));
    }

    public function test_losing_a_race_to_a_concurrent_producer_returns_null_and_keeps_the_transaction_usable(): void
    {
        Queue::fake();
        $rivalInserted = false;
        OutboundEmail::creating(function () use (&$rivalInserted): void {
            if (! $rivalInserted) {
                $rivalInserted = true;
                // Another producer commits the same message between our check and our insert.
                DB::table('outbound_emails')->insert([
                    'kind' => 'new_app', 'dedupe_key' => 'app:42', 'recipient' => 'elena.ramos@segurex.com',
                    'subject' => 'rival', 'body_html' => '<p>rival</p>', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        try {
            $result = DB::transaction(function () {
                $first = $this->enqueue();
                $other = $this->enqueue('app:43');   // the transaction must still accept statements

                return [$first, $other];
            });
        } finally {
            OutboundEmail::flushEventListeners();
        }

        $this->assertNull($result[0]);
        $this->assertNotNull($result[1]);
        $this->assertSame(2, OutboundEmail::query()->count());
        $this->assertSame('rival', OutboundEmail::query()->where('dedupe_key', 'app:42')->value('subject'));
        Queue::assertPushed(SendOutboundEmail::class, 1);
    }

    public function test_the_lenient_helper_skips_bad_recipients_with_one_redacted_warning(): void
    {
        Queue::fake();
        $logs = $this->captureLogs();

        $rows = app(Outbox::class)->enqueueForRecipients(
            OutboundEmail::KIND_NEW_APP,
            'app:42',
            [
                'elena.ramos@segurex.com',
                'typo-without-at-sign',
                'secret.person@bad domain.test',
                str_repeat('a', 185).'@long.example.test',
                'Jorge.Cano@Segurex.com',
                'elena.ramos@segurex.com',
            ],
            'Nueva aplicación: APP-42',
            '<p>Hola</p>',
            ['X-Tracker-Kind' => 'new_app'],
        );

        $this->assertCount(2, $rows);
        $this->assertContainsOnlyInstancesOf(OutboundEmail::class, $rows);
        $this->assertEqualsCanonicalizing(
            ['elena.ramos@segurex.com', 'jorge.cano@segurex.com'],
            array_map(fn (OutboundEmail $row) => $row->recipient, $rows),
        );
        $this->assertSame(2, OutboundEmail::query()->count());
        Queue::assertPushed(SendOutboundEmail::class, 2);

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines, 'One warning per call, not one per bad address.');
        $this->assertStringContainsString('warning', $lines[0]);
        $this->assertStringContainsString('long.example.test', $lines[0]);
        $this->assertStringNotContainsString('secret.person', $lines[0]);
        $this->assertStringNotContainsString('typo-without-at-sign', $lines[0]);
        $this->assertStringNotContainsString('aaaaaaaa', $lines[0]);
    }

    public function test_the_lenient_helper_never_throws_for_recipients_and_is_silent_when_all_are_fine(): void
    {
        Queue::fake();
        $logs = $this->captureLogs();

        $this->assertSame([], app(Outbox::class)->enqueueForRecipients('new_app', 'app:1', ['nope', ''], 's', '<p>x</p>'));
        $this->assertCount(1, $logs->getArrayCopy());

        $logs->exchangeArray([]);
        $rows = app(Outbox::class)->enqueueForRecipients('new_app', 'app:2', ['a@example.test'], 's', '<p>x</p>');
        $this->assertCount(1, $rows);
        $this->assertCount(0, $logs->getArrayCopy());
    }

    public function test_the_lenient_helper_still_refuses_a_bad_kind_key_or_header(): void
    {
        Queue::fake();
        $outbox = app(Outbox::class);

        foreach ([
            fn () => $outbox->enqueueForRecipients('spam', 'app:1', ['a@example.test'], 's', '<p>x</p>'),
            fn () => $outbox->enqueueForRecipients('new_app', '', ['a@example.test'], 's', '<p>x</p>'),
            fn () => $outbox->enqueueForRecipients('new_app', 'app:1', ['a@example.test'], 's', '<p>x</p>', ['Bcc' => 'x']),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected an InvalidArgumentException.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_status_and_attempts_are_not_mass_assignable(): void
    {
        $row = new OutboundEmail(['status' => 'sent', 'attempts' => 5, 'sent_at' => now(), 'last_error' => 'x', 'subject' => 's']);

        $this->assertSame('s', $row->subject);
        $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->sent_at);
        $this->assertNull($row->last_error);
    }

    public function test_the_factory_builds_valid_rows_in_each_state(): void
    {
        $this->assertModelExists(OutboundEmail::factory()->create());
        $this->assertSame(OutboundEmail::STATUS_SENT, OutboundEmail::factory()->sent()->create()->status);
        $this->assertSame(OutboundEmail::STATUS_FAILED, OutboundEmail::factory()->failed()->create()->status);
        $this->assertSame(OutboundEmail::STATUS_SENDING, OutboundEmail::factory()->sending()->create()->status);
    }
}

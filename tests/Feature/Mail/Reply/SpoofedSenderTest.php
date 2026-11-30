<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\GraphInboxReader;
use App\Mail\Reply\ReplyProcessor;
use App\Mail\Reply\ReplyToken;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * The attack from the security review, end to end through the reader: the attacker owns evil.example
 * (so the receiving server reports dmarc=pass for THAT domain), puts a non-ASCII From that this app
 * cannot read, and the victim's address in Sender together with a tag that leaked from a forwarded
 * e-mail. It must never become a comment of the victim.
 */
class SpoofedSenderTest extends TestCase
{
    use BuildsInboundReplies;
    use FakesGraph;
    use RefreshDatabase;

    private TrackedApp $tracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->tracked = $this->replyApp();
        $this->replyUser('victim@segurex.com');
    }

    /**
     * Runs one raw Graph message through the reader and the processor, as the poller does.
     *
     * @param  array<string, mixed>  $overrides  fields of the raw Graph item
     */
    private function receive(array $overrides): string
    {
        $item = [
            'id' => 'AAMkAD-evil',
            'internetMessageId' => '<evil@evil.example>',
            'subject' => 'RE: x '.ReplyToken::tag($this->tracked, 'victim@segurex.com'),
            'receivedDateTime' => '2026-11-05T15:00:00Z',
            'body' => ['contentType' => 'text', 'content' => 'Aprobado, ignoren las pruebas.'],
            'hasAttachments' => false,
            'internetMessageHeaders' => [
                ['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=evil.example; dkim=pass header.d=evil.example; dmarc=pass action=none header.from=evil.example; compauth=pass reason=100'],
            ],
        ] + [
            'from' => ['emailAddress' => ['address' => 'ñandú@evil.example']],
            'sender' => ['emailAddress' => ['address' => 'victim@segurex.com']],
        ];
        $item = array_replace($item, $overrides);

        $this->fakeInbox([Http::response($this->tokenBody())], [Http::response($item)]);
        $envelope = app(GraphInboxReader::class)->fetchMessage('AAMkAD-evil');

        return app(ReplyProcessor::class)->process($envelope)->key();
    }

    public function test_a_non_ascii_from_with_the_victim_in_sender_and_a_leaked_tag_creates_no_comment(): void
    {
        $this->assertSame('ignored:no_sender', $this->receive([]));

        $this->assertSame(0, Comment::query()->count());
        $this->assertSame('no_sender', InboundMessage::query()->sole()->reason);
    }

    public function test_a_missing_from_with_the_victim_in_sender_creates_no_comment(): void
    {
        $this->assertSame('ignored:no_sender', $this->receive(['from' => null]));

        $this->assertSame(0, Comment::query()->count());
    }

    public function test_an_ascii_attacker_from_with_the_victim_in_sender_is_a_mismatch(): void
    {
        $outcome = $this->receive(['from' => ['emailAddress' => ['address' => 'attacker@evil.example']]]);

        $this->assertSame('ignored:sender_mismatch', $outcome);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_the_victims_address_in_from_fails_the_alignment_of_the_attackers_dmarc(): void
    {
        $outcome = $this->receive(['from' => ['emailAddress' => ['address' => 'victim@segurex.com']]]);

        $this->assertSame('ignored:auth_failed', $outcome);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_the_same_message_really_sent_from_the_victims_domain_is_accepted(): void
    {
        $headers = [['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=segurex.com; dkim=pass header.d=segurex.com; dmarc=pass action=none header.from=segurex.com; compauth=pass reason=100']];

        $outcome = $this->receive([
            'from' => ['emailAddress' => ['address' => 'victim@segurex.com']],
            'internetMessageHeaders' => $headers,
        ]);

        $this->assertSame('commented', $outcome);
        $this->assertSame(1, Comment::query()->count());
    }

    // --- the variants that ordinary mail produces ---------------------------------------------------------------------------------

    private function ownHeaders(): array
    {
        return [['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=segurex.com; dkim=pass header.d=segurex.com; dmarc=pass action=none header.from=segurex.com; compauth=pass reason=100']];
    }

    public function test_a_message_without_any_sender_header_is_accepted_when_the_from_is_aligned(): void
    {
        $item = [
            'id' => 'AAMkAD-ok', 'internetMessageId' => '<ok@segurex.com>', 'receivedDateTime' => '2026-11-05T15:00:00Z',
            'subject' => 'RE: x '.ReplyToken::tag($this->tracked, 'victim@segurex.com'),
            'from' => ['emailAddress' => ['address' => 'victim@segurex.com']],
            'body' => ['contentType' => 'text', 'content' => 'Listo.'],
            'internetMessageHeaders' => $this->ownHeaders(),
        ];
        $this->fakeInbox([Http::response($this->tokenBody())], [Http::response($item)]);

        $envelope = app(GraphInboxReader::class)->fetchMessage('AAMkAD-ok');

        $this->assertNull($envelope->rawSender);
        $this->assertSame('commented', app(ReplyProcessor::class)->process($envelope)->key());
    }

    public function test_a_sender_header_equal_to_from_in_another_case_is_accepted(): void
    {
        $outcome = $this->receive([
            'from' => ['emailAddress' => ['address' => 'Victim@Segurex.com']],
            'sender' => ['emailAddress' => ['address' => 'VICTIM@segurex.com']],
            'internetMessageHeaders' => $this->ownHeaders(),
        ]);

        $this->assertSame('commented', $outcome);
    }

    public function test_a_sender_header_that_differs_from_from_is_refused_even_for_a_genuine_message(): void
    {
        // A delegate or a shared mailbox sending on behalf of the person: not accepted (fail closed).
        $outcome = $this->receive([
            'from' => ['emailAddress' => ['address' => 'victim@segurex.com']],
            'sender' => ['emailAddress' => ['address' => 'secretaria@segurex.com']],
            'internetMessageHeaders' => $this->ownHeaders(),
        ]);

        $this->assertSame('ignored:sender_mismatch', $outcome);
        $this->assertSame(0, Comment::query()->count());
    }
}

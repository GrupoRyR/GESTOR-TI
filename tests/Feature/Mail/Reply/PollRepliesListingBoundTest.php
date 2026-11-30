<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\InboxCursor;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\Support\FakesMailbox;
use Tests\TestCase;

/**
 * The bound the README states for a HELD cursor: while a message is not settled the cursor stays at the oldest of them,
 * and every run lists at most `page_size` x `max_pages` (100 x 20 = 2,000) references starting there. Newer mail beyond
 * those 2,000 is not reached until the held message is settled; it is then crossed 2,000 at a time.
 */
class PollRepliesListingBoundTest extends TestCase
{
    use BuildsInboundReplies;
    use FakesGraph;
    use FakesMailbox;
    use RefreshDatabase;

    private TrackedApp $tracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));
        $this->tracked = $this->replyApp();
        $this->replyUser();
        $this->fakeMailbox();
    }

    private function at(int $minutes, int $seconds = 0): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC')->addMinutes($minutes)->addSeconds($seconds);
    }

    private function putReply(int $minute, string $graphId): void
    {
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', [
            'receivedAt' => $this->at($minute), 'internetMessageId' => "<$graphId@mail.example.test>", 'graphId' => $graphId, 'bodyText' => "Respuesta $graphId",
        ]);
        $this->putInMailbox($this->graphItem($envelope));
    }

    public function test_a_held_cursor_lists_two_thousand_references_per_run_and_does_not_reach_newer_mail_beyond_them(): void
    {
        InboxCursor::put($this->at(0));
        $this->putReply(1, 'HELD');
        $this->failMessage('HELD', 503);
        foreach (range(1, 2100) as $n) {
            $this->putInMailbox([
                'id' => "O$n", 'internetMessageId' => "<o$n@spam.example>", 'receivedDateTime' => $this->at(1, $n)->format('Y-m-d\TH:i:s\Z'),
                'subject' => 'Oferta', 'from' => ['emailAddress' => ['address' => 'spam@spam.example']],
            ]);
        }
        $this->putReply(60, 'LATE');

        // While HELD is not settled, every run lists the same first 2,000 references from it: HELD and 1,999 messages that
        // the first run settled from the listing alone. The late reply is the 2,102nd.
        foreach (range(1, 4) as $run) {
            Artisan::call('mail:poll-replies');

            $this->assertSame(0, Comment::query()->count(), "run $run: nothing was commented");
            $this->assertSame(1999, InboundMessage::query()->count(), "run $run: the ledger knows the 1,999 messages behind HELD that were listed, and no more");
            $this->travel(31)->minutes();   // HELD's cool-down is over
        }
        $this->assertEquals($this->at(1), InboxCursor::get(), 'The cursor is still at HELD.');

        // HELD gets through: it is settled, and the cursor moves to the end of what was listed.
        unset($this->messageFailures['HELD']);
        Artisan::call('mail:poll-replies');
        $this->assertSame(['Respuesta HELD'], Comment::query()->pluck('body')->all());
        $this->assertSame(0, Comment::query()->where('body', 'Respuesta LATE')->count(), 'Still not reached in the run that settled HELD.');
        $this->assertEquals($this->at(1, 1999), InboxCursor::get());

        // The next run starts there and crosses the rest.
        Artisan::call('mail:poll-replies');
        $this->assertSame(['Respuesta HELD', 'Respuesta LATE'], Comment::query()->orderBy('id')->pluck('body')->all());
        $this->assertEquals($this->at(60), InboxCursor::get());
    }
}

<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\GraphInboxReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * listSince() takes an optional deadline: it never starts a page after it, so a slow Graph cannot keep a listing going for
 * longer than the caller allows. The first page is always read.
 */
class GraphInboxReaderDeadlineTest extends TestCase
{
    use FakesGraph;

    private int $requests = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => function () {
                $this->requests++;

                return Http::response([
                    'value' => [['id' => 'A'.$this->requests, 'internetMessageId' => '<a'.$this->requests.'@x.test>', 'receivedDateTime' => '2026-11-05T14:30:00Z']],
                    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users/tracker@example.test/mailFolders/inbox/messages?page='.$this->requests,
                ]);
            },
        ]);
    }

    private function reader(): GraphInboxReader
    {
        return app(GraphInboxReader::class);
    }

    public function test_without_a_deadline_it_pages_up_to_the_page_cap(): void
    {
        $listing = $this->reader()->listSince(now()->subDay());

        $this->assertSame(20, $listing->pages);
        $this->assertTrue($listing->truncated);
    }

    public function test_a_deadline_that_has_passed_still_reads_the_first_page_and_says_the_list_is_cut(): void
    {
        $listing = $this->reader()->listSince(now()->subDay(), null, now()->subSecond());

        $this->assertSame(1, $listing->pages);
        $this->assertCount(1, $listing->refs);
        $this->assertTrue($listing->truncated);
    }

    public function test_a_deadline_in_the_future_does_not_cut_anything(): void
    {
        $listing = $this->reader()->listSince(now()->subDay(), null, now()->addHour());

        $this->assertSame(20, $listing->pages);
    }

    public function test_a_deadline_reached_in_the_middle_stops_at_the_next_page(): void
    {
        $deadline = now()->addSeconds(10);
        Http::fake([
            'https://graph.microsoft.com/*' => function () {
                $this->requests++;
                $this->travelTo(now()->addSeconds(4));

                return Http::response([
                    'value' => [['id' => 'A'.$this->requests, 'receivedDateTime' => '2026-11-05T14:30:00Z']],
                    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users/tracker@example.test/mailFolders/inbox/messages?page='.$this->requests,
                ]);
            },
        ]);

        $listing = $this->reader()->listSince(now()->subDay(), null, $deadline);

        $this->assertSame(3, $listing->pages, 'Pages answered at 4 s, 8 s and 12 s: the fourth is not asked for.');
        $this->assertTrue($listing->truncated);
    }
}

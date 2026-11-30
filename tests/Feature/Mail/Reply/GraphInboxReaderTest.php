<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\GraphInboxReader;
use App\Mail\Graph\GraphMailClient;
use App\Mail\Graph\GraphMailConfigurationException;
use App\Mail\Graph\GraphPermanentException;
use App\Mail\Graph\GraphTransientException;
use App\Mail\Graph\InboundEnvelope;
use App\Mail\Graph\InboxRef;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * The reader works in two steps: listSince() returns only light references (id, Message-ID, date) and
 * fetchMessage() returns ONE full message. Everything it reads is untrusted.
 */
class GraphInboxReaderTest extends TestCase
{
    use FakesGraph;

    private const BASE = 'https://graph.microsoft.com/v1.0/users/tracker@example.test';

    private const INBOX_URL = self::BASE.'/mailFolders/inbox/messages';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
    }

    private function reader(): GraphInboxReader
    {
        return app(GraphInboxReader::class);
    }

    public function since(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-05 09:00:00.123456', 'America/Bogota');
    }

    /**
     * @return array<string, mixed>
     */
    private function ref(int $n): array
    {
        return [
            'id' => "AAMkAD-$n",
            'internetMessageId' => "<msg-$n@mail.example.test>",
            'receivedDateTime' => '2026-11-05T14:30:0'.($n % 10).'Z',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(int $n = 1, array $overrides = []): array
    {
        return array_replace_recursive($this->ref($n) + [
            'subject' => 'RE: Nueva aplicación APP-24 · X [#APP-24-0123456789abcdef]',
            'from' => ['emailAddress' => ['name' => 'Ana', 'address' => 'Ana@Example.test']],
            'sender' => ['emailAddress' => ['name' => 'Ana', 'address' => 'ana@example.test']],
            'body' => ['contentType' => 'text', 'content' => "Gracias, lo reviso. ($n)"],
            'bodyPreview' => 'Gracias',
            'hasAttachments' => false,
            'internetMessageHeaders' => [['name' => 'Authentication-Results', 'value' => 'spf=pass']],
        ], $overrides);
    }

    /**
     * @param  list<mixed>  $items
     */
    private function page(array $items, ?string $next = null): mixed
    {
        $body = ['value' => $items];
        if ($next !== null) {
            $body['@odata.nextLink'] = $next;
        }

        return Http::response($body);
    }

    /**
     * @return array<string, string> the decoded query of a request
     */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param  list<mixed>  $inbox
     */
    private function fake(array $inbox): void
    {
        $this->fakeInbox([Http::response($this->tokenBody())], $inbox);
    }

    // --- listing: request shape -------------------------------------------------------------------

    public function test_the_listing_asks_only_for_light_fields_in_the_exact_shape(): void
    {
        $this->fake([$this->page([])]);

        $this->reader()->listSince($this->since());

        $requests = $this->inboxRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0]->method());
        $this->assertSame(self::INBOX_URL, explode('?', $requests[0]->url())[0]);
        $this->assertSame('Bearer graph-access-token-1', $requests[0]->header('Authorization')[0]);
        // 09:00 in Bogota (UTC-5) is 14:00 UTC; seconds precision, "Z" suffix.
        $this->assertSame([
            '$filter' => 'receivedDateTime ge 2026-11-05T14:00:00Z',
            '$orderby' => 'receivedDateTime asc',
            '$top' => '100',
            '$select' => 'id,internetMessageId,receivedDateTime,subject,from',
        ], $this->queryOf($requests[0]->url()));
        $this->assertStringContainsString('?$filter=', $requests[0]->url(), 'OData option names are sent with a literal $.');
        $this->assertStringNotContainsString('body', $requests[0]->url());
    }

    public function test_an_upper_bound_is_added_to_the_filter(): void
    {
        $this->fake([$this->page([])]);

        $this->reader()->listSince($this->since(), $this->since()->addHour());

        $this->assertSame(
            'receivedDateTime ge 2026-11-05T14:00:00Z and receivedDateTime lt 2026-11-05T15:00:00Z',
            $this->queryOf($this->inboxRequests()[0]->url())['$filter'],
        );
    }

    public function test_the_page_size_comes_from_the_configuration(): void
    {
        $this->configureInbox(['page_size' => 7]);
        $this->fake([$this->page([])]);

        $this->reader()->listSince($this->since());

        $this->assertSame('7', $this->queryOf($this->inboxRequests()[0]->url())['$top']);
    }

    public function test_the_mailbox_and_the_folder_are_url_encoded(): void
    {
        $this->configureInbox(['folder' => 'AAMkAD=_-x']);
        $this->configureGraph(['mailbox' => 'a/b+c@example.test']);
        $this->fake([$this->page([])]);

        $this->reader()->listSince($this->since());

        $this->assertSame(
            'https://graph.microsoft.com/v1.0/users/a%2Fb%2Bc@example.test/mailFolders/AAMkAD%3D_-x/messages',
            explode('?', $this->inboxRequests()[0]->url())[0],
        );
    }

    // --- listing: result -------------------------------------------------------------------------------

    public function test_a_listing_is_a_list_of_light_references(): void
    {
        $this->fake([$this->page([$this->ref(1), $this->ref(2)])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(2, $listing->refs);
        $this->assertContainsOnlyInstancesOf(InboxRef::class, $listing->refs);
        $this->assertSame('AAMkAD-1', $listing->refs[0]->graphId);
        $this->assertSame('<msg-1@mail.example.test>', $listing->refs[0]->internetMessageId);
        $this->assertSame('2026-11-05T14:30:01+00:00', $listing->refs[0]->receivedAt->toIso8601String());
        $this->assertSame('UTC', $listing->refs[0]->receivedAt->getTimezone()->getName());
        $this->assertSame(0, $listing->skipped);
        $this->assertFalse($listing->truncated);
        $this->assertSame(1, $listing->pages);
    }

    public function test_a_listing_ignores_any_extra_field_graph_sends(): void
    {
        $this->fake([$this->page([$this->item(1)])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(1, $listing->refs);
        $this->assertObjectNotHasProperty('bodyText', $listing->refs[0]);
    }

    public function test_a_reference_without_a_message_id_is_kept_and_one_without_an_id_or_date_is_skipped(): void
    {
        $noMessageId = $this->ref(1);
        unset($noMessageId['internetMessageId']);
        $this->fake([$this->page([
            'a string', 42, [], $noMessageId,
            ['internetMessageId' => '<x@y.test>', 'receivedDateTime' => '2026-11-05T14:30:00Z'],
            ['id' => 'AAMkAD-3', 'receivedDateTime' => 'not a date'],
            ['id' => 'AAMkAD-4', 'receivedDateTime' => ['2026']],
            ['id' => ['x'], 'receivedDateTime' => '2026-11-05T14:30:00Z'],
        ])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(1, $listing->refs);
        $this->assertNull($listing->refs[0]->internetMessageId);
        $this->assertSame(7, $listing->skipped);
    }

    // --- listing: pagination ---------------------------------------------------------------------------------

    public function test_it_follows_the_next_link_on_the_graph_host_until_the_end(): void
    {
        $next = self::INBOX_URL.'?$skiptoken=abc';
        $this->fake([$this->page([$this->ref(1), $this->ref(2)], $next), $this->page([$this->ref(3)])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertSame(['AAMkAD-1', 'AAMkAD-2', 'AAMkAD-3'], array_map(fn (InboxRef $r) => $r->graphId, $listing->refs));
        $requests = $this->inboxRequests();
        $this->assertCount(2, $requests);
        $this->assertSame($next, $requests[1]->url());
        $this->assertSame('Bearer graph-access-token-1', $requests[1]->header('Authorization')[0]);
        $this->assertFalse($listing->truncated);
        $this->assertSame(2, $listing->pages);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function foreignLinks(): array
    {
        return [
            'other host' => ['https://evil.example.test/v1.0/users/tracker@example.test/messages?$skiptoken=abc'],
            'lookalike suffix' => ['https://graph.microsoft.com.evil.example.test/v1.0/messages?x=1'],
            'userinfo trick' => ['https://graph.microsoft.com@evil.example.test/v1.0/messages'],
            'plain http' => ['http://graph.microsoft.com/v1.0/users/tracker@example.test/messages?x=1'],
            'other port' => ['https://graph.microsoft.com:8443/v1.0/messages?x=1'],
            'other path' => ['https://graph.microsoft.com/beta/users/tracker@example.test/messages?x=1'],
            'relative' => ['/v1.0/users/tracker@example.test/messages?x=1'],
            'not a url' => ['javascript:alert(1)'],
        ];
    }

    #[DataProvider('foreignLinks')]
    public function test_a_next_link_outside_graph_is_refused_and_counted(string $link): void
    {
        $this->fake([$this->page([$this->ref(1)], $link)]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(1, $this->inboxRequests(), 'Nothing is requested from the refused link.');
        $this->assertCount(1, $listing->refs, 'What was read before the refusal is kept.');
        $this->assertSame(1, $listing->refusedLinks);
        $this->assertTrue($listing->truncated);
    }

    public function test_the_page_cap_stops_the_walk_and_says_so(): void
    {
        $this->configureInbox(['max_pages' => 2]);
        $next = self::INBOX_URL.'?$skiptoken=abc';
        $this->fake([$this->page([$this->ref(1)], $next), $this->page([$this->ref(2)], $next), $this->page([$this->ref(3)])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(2, $this->inboxRequests());
        $this->assertCount(2, $listing->refs);
        $this->assertTrue($listing->truncated);
    }

    public function test_a_full_last_page_without_a_next_link_is_not_truncated(): void
    {
        $this->configureInbox(['max_pages' => 1]);
        $this->fake([$this->page([$this->ref(1), $this->ref(2)])]);

        $this->assertFalse($this->reader()->listSince($this->since())->truncated);
    }

    // --- one message ---------------------------------------------------------------------------------------------

    public function test_one_message_is_requested_by_its_encoded_id_with_the_full_select_and_the_text_preference(): void
    {
        $this->fake([Http::response($this->item(1))]);

        $this->reader()->fetchMessage('AAMk/AD=+x y');

        $requests = $this->inboxRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0]->method());
        $this->assertSame(self::BASE.'/messages/AAMk%2FAD%3D%2Bx%20y', explode('?', $requests[0]->url())[0]);
        $this->assertSame(['$select' => 'id,internetMessageId,subject,from,sender,receivedDateTime,body,bodyPreview,hasAttachments,internetMessageHeaders'], $this->queryOf($requests[0]->url()));
        $this->assertSame('outlook.body-content-type="text"', $requests[0]->header('Prefer')[0]);
        $this->assertSame('Bearer graph-access-token-1', $requests[0]->header('Authorization')[0]);
    }

    public function test_a_message_becomes_an_immutable_envelope(): void
    {
        $this->fake([Http::response($this->item(1, [
            'hasAttachments' => true,
            'internetMessageHeaders' => [
                ['name' => 'Authentication-Results', 'value' => 'spf=pass; dkim=pass'],
                ['name' => 'RECEIVED', 'value' => 'from a'],
                ['name' => 'received', 'value' => 'from b'],
            ],
        ]))]);

        $envelope = $this->reader()->fetchMessage('AAMkAD-1');

        $this->assertInstanceOf(InboundEnvelope::class, $envelope);
        $this->assertSame('AAMkAD-1', $envelope->graphId);
        $this->assertSame('<msg-1@mail.example.test>', $envelope->internetMessageId);
        $this->assertSame('RE: Nueva aplicación APP-24 · X [#APP-24-0123456789abcdef]', $envelope->subject);
        $this->assertSame('ana@example.test', $envelope->fromAddress);
        $this->assertSame('Ana@Example.test', $envelope->rawFrom);
        $this->assertSame('ana@example.test', $envelope->senderAddress);
        $this->assertSame('2026-11-05T14:30:01+00:00', $envelope->receivedAt->toIso8601String());
        $this->assertSame('Gracias, lo reviso. (1)', $envelope->bodyText);
        $this->assertTrue($envelope->hasAttachments);
        $this->assertSame(['authentication-results' => ['spf=pass; dkim=pass'], 'received' => ['from a', 'from b']], $envelope->headers);
    }

    public function test_missing_fields_are_tolerated_as_null(): void
    {
        $this->fake([Http::response(['id' => 'AAMkAD-9', 'receivedDateTime' => '2026-11-05T14:30:00Z'])]);

        $envelope = $this->reader()->fetchMessage('AAMkAD-9');

        $this->assertNull($envelope->internetMessageId);
        $this->assertNull($envelope->subject);
        $this->assertNull($envelope->fromAddress);
        $this->assertNull($envelope->rawFrom);
        $this->assertNull($envelope->senderAddress);
        $this->assertNull($envelope->rawSender);
        $this->assertSame('', $envelope->bodyText);
        $this->assertFalse($envelope->hasAttachments);
        $this->assertSame([], $envelope->headers);
    }

    public function test_an_address_that_is_not_valid_becomes_null_but_the_raw_header_is_kept_to_tell_it_from_a_missing_one(): void
    {
        $this->fake([Http::response($this->item(1, [
            'from' => ['emailAddress' => ['address' => 'ñandú@evil.example']],
            'sender' => ['emailAddress' => ['address' => 'not an address']],
        ]))]);

        $envelope = $this->reader()->fetchMessage('AAMkAD-1');

        $this->assertNull($envelope->fromAddress);
        $this->assertSame('ñandú@evil.example', $envelope->rawFrom);
        $this->assertNull($envelope->senderAddress);
        $this->assertSame('not an address', $envelope->rawSender);
    }

    public function test_an_address_of_the_wrong_type_is_neither_valid_nor_raw(): void
    {
        $this->fake([Http::response($this->item(1, ['from' => ['emailAddress' => ['address' => ['x']]]]))]);

        $envelope = $this->reader()->fetchMessage('AAMkAD-1');

        $this->assertNull($envelope->fromAddress);
        $this->assertNull($envelope->rawFrom);
    }

    public function test_odd_header_entries_are_ignored_and_names_are_lower_cased(): void
    {
        $odd = $this->item(1);
        $odd['internetMessageHeaders'] = [
            ['name' => 'Authentication-Results', 'value' => 'a'], 'junk', ['name' => '', 'value' => 'x'],
            ['name' => 'X-No-Value'], ['name' => ['array'], 'value' => 'x'], ['name' => ' X-Spaced ', 'value' => '  v  '],
        ];
        $notAList = $this->item(2);
        $notAList['internetMessageHeaders'] = 'x';
        $this->fake([Http::response($odd), Http::response($notAList)]);

        $this->assertSame(['authentication-results' => ['a'], 'x-spaced' => ['v']], $this->reader()->fetchMessage('AAMkAD-1')->headers);
        $this->assertSame([], $this->reader()->fetchMessage('AAMkAD-2')->headers);
    }

    public function test_the_body_is_cut_to_50000_characters(): void
    {
        $this->fake([Http::response($this->item(1, ['body' => ['content' => str_repeat('ñ', 60000)]]))]);

        $body = $this->reader()->fetchMessage('AAMkAD-1')->bodyText;

        $this->assertSame(50000, mb_strlen($body));
        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
    }

    public function test_an_html_body_is_reduced_to_text_when_graph_ignores_the_prefer_header(): void
    {
        $this->fake([Http::response($this->item(1, ['body' => ['contentType' => 'html', 'content' => '<html><STYLE type="text/css">p{color:red}</STYLE><body><p>Hola &amp; gracias</p><script>alert(1)</script>fin<br>ok</body></html>']]))]);

        $body = $this->reader()->fetchMessage('AAMkAD-1')->bodyText;

        $this->assertStringContainsString('Hola & gracias', $body);
        $this->assertStringContainsString('fin', $body);
        $this->assertStringNotContainsString('alert', $body);
        $this->assertStringNotContainsString('color', $body);
        $this->assertStringNotContainsString('<', $body);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function adversarialHtml(): array
    {
        return [
            'unterminated script openers' => [str_repeat('<script ', 40000)],
            'script openers with a start tag end' => [str_repeat('<script>', 40000)],
            'style openers' => [str_repeat('<style x="', 40000)],
            'many unterminated elements' => [str_repeat('<script>a', 30000)],
            'closing tags only' => [str_repeat('</script>', 40000)],
            'angle brackets' => [str_repeat('<', 200000)],
            'br without end' => [str_repeat('<br ', 50000)],
            'nested garbage' => [str_repeat('<style><script></style>', 20000)],
        ];
    }

    #[DataProvider('adversarialHtml')]
    public function test_html_conversion_takes_linear_time_on_adversarial_input(string $content): void
    {
        $this->fake([Http::response($this->item(1, ['body' => ['contentType' => 'html', 'content' => substr($content, 0, 200000)]]))]);
        $reader = $this->reader();

        $start = microtime(true);
        $envelope = $reader->fetchMessage('AAMkAD-1');
        $elapsed = microtime(true) - $start;

        $this->assertInstanceOf(InboundEnvelope::class, $envelope);
        $this->assertLessThan(0.5, $elapsed, 'took '.round($elapsed, 2).' s');
        $this->assertLessThanOrEqual(50000, mb_strlen($envelope->bodyText));
    }

    public function test_a_message_that_was_deleted_meanwhile_is_null(): void
    {
        $this->fake([Http::response(['error' => ['code' => 'ErrorItemNotFound', 'message' => 'gone']], 404), Http::response('', 410)]);

        $this->assertNull($this->reader()->fetchMessage('AAMkAD-1'));
        $this->assertNull($this->reader()->fetchMessage('AAMkAD-2'));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedMessages(): array
    {
        return [
            'not json' => ['<html>proxy page</html>'],
            'empty body' => [''],
            'a list' => [[['id' => 'x']]],
            'no date' => [['id' => 'x']],
            'bad date' => [['id' => 'x', 'receivedDateTime' => 'yesterday']],
            'no identity' => [['receivedDateTime' => '2026-11-05T14:30:00Z']],
        ];
    }

    #[DataProvider('malformedMessages')]
    public function test_a_message_that_cannot_be_read_is_a_permanent_failure(mixed $body): void
    {
        $this->fake([Http::response($body)]);

        $this->expectException(GraphPermanentException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_one_message_with_a_blank_id_is_refused_without_a_request(): void
    {
        $this->fake([]);

        try {
            $this->reader()->fetchMessage('  ');
            $this->fail('Expected a failure.');
        } catch (GraphPermanentException) {
        }

        Http::assertNothingSent();
    }

    // --- authentication and failures (both calls) ----------------------------------------------------------------------

    /**
     * @return array<string, array{0: callable(GraphInboxReader, self): mixed}>
     */
    public static function calls(): array
    {
        return [
            'listing' => [fn (GraphInboxReader $r, self $t) => $r->listSince($t->since())],
            'one message' => [fn (GraphInboxReader $r, self $t) => $r->fetchMessage('AAMkAD-1')],
        ];
    }

    /**
     * @return array<string, array{0: callable(GraphInboxReader, self): mixed, 1: array<string, mixed>}>
     */
    public static function callsWithTheirAnswer(): array
    {
        $listing = ['value' => [['id' => 'AAMkAD-1', 'internetMessageId' => '<m@x.test>', 'receivedDateTime' => '2026-11-05T14:30:00Z']]];
        $message = ['id' => 'AAMkAD-1', 'internetMessageId' => '<m@x.test>', 'receivedDateTime' => '2026-11-05T14:30:00Z'];

        return [
            'listing' => [fn (GraphInboxReader $r, self $t) => $r->listSince($t->since()), $listing],
            'one message' => [fn (GraphInboxReader $r, self $t) => $r->fetchMessage('AAMkAD-1'), $message],
        ];
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('callsWithTheirAnswer')]
    public function test_a_401_refreshes_the_token_once_and_retries(callable $call, array $answer): void
    {
        $this->fakeInbox(
            [Http::response($this->tokenBody('stale')), Http::response($this->tokenBody('fresh'))],
            [Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'expired']], 401), Http::response($answer)],
        );

        $call($this->reader(), $this);

        $requests = $this->inboxRequests();
        $this->assertCount(2, $requests);
        $this->assertSame('Bearer stale', $requests[0]->header('Authorization')[0]);
        $this->assertSame('Bearer fresh', $requests[1]->header('Authorization')[0]);
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_a_second_401_is_permanent(callable $call): void
    {
        $unauthorized = Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'bad']], 401);
        $this->fakeInbox([Http::response($this->tokenBody('one')), Http::response($this->tokenBody('two'))], [$unauthorized, $unauthorized]);

        try {
            $call($this->reader(), $this);
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame(401, $e->status);
        }

        $this->assertCount(2, $this->inboxRequests());
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_a_403_drops_the_cached_token_so_the_next_call_mints_a_fresh_one(callable $call): void
    {
        $denied = Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']], 403);
        $this->fakeInbox([Http::response($this->tokenBody('first')), Http::response($this->tokenBody('second'))], [$denied, $denied]);

        foreach ([1, 2] as $_) {
            try {
                $call($this->reader(), $this);
                $this->fail('Expected a permanent failure.');
            } catch (GraphPermanentException $e) {
                $this->assertSame(403, $e->status);
                $this->assertSame('ErrorAccessDenied', $e->graphCode);
            }
        }

        $this->assertCount(2, $this->recordedTo(self::GRAPH_TOKEN_URL));
        $requests = $this->inboxRequests();
        $this->assertSame('Bearer first', $requests[0]->header('Authorization')[0]);
        $this->assertSame('Bearer second', $requests[1]->header('Authorization')[0]);
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_throttling_is_transient_and_exposes_retry_after(callable $call): void
    {
        $this->fake([Http::response(['error' => ['code' => 'ApplicationThrottled', 'message' => 'Slow down']], 429, ['Retry-After' => '30'])]);

        try {
            $call($this->reader(), $this);
            $this->fail('Expected a transient failure.');
        } catch (GraphTransientException $e) {
            $this->assertSame(30, $e->retryAfterSeconds);
            $this->assertSame(429, $e->status);
            $this->assertSame('ApplicationThrottled', $e->graphCode);
        }
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_server_errors_and_timeouts_are_transient(callable $call): void
    {
        foreach ([408, 500, 502, 503, 504] as $status) {
            $this->fake([Http::response(['error' => ['code' => 'Oops', 'message' => 'x']], $status)]);
            try {
                $call($this->reader(), $this);
                $this->fail("Expected a transient failure for $status.");
            } catch (GraphTransientException $e) {
                $this->assertSame($status, $e->status);
            }
        }
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_other_client_errors_are_permanent(callable $call): void
    {
        foreach ([400, 405] as $status) {
            $this->fake([Http::response(['error' => ['code' => 'ErrorX', 'message' => 'No']], $status)]);
            try {
                $call($this->reader(), $this);
                $this->fail("Expected a permanent failure for $status.");
            } catch (GraphPermanentException $e) {
                $this->assertSame($status, $e->status);
                $this->assertSame('ErrorX', $e->graphCode);
            }
        }
    }

    public function test_a_listing_that_fails_on_a_later_page_throws_instead_of_returning_half_a_listing(): void
    {
        $this->fake([$this->page([$this->ref(1)], self::INBOX_URL.'?$skiptoken=abc'), Http::response('', 503)]);

        $this->expectException(GraphTransientException::class);

        $this->reader()->listSince($this->since());
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_a_redirect_is_permanent_and_not_followed(callable $call): void
    {
        $this->fake([Http::response('', 307, ['Location' => 'https://elsewhere.example.test/'])]);

        try {
            $call($this->reader(), $this);
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame(307, $e->status);
        }

        $this->assertSame(2, $this->graphRequestCount());
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_a_connection_failure_is_transient(callable $call): void
    {
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => Http::failedConnection('cURL error 28: Operation timed out'),
        ]);

        $this->expectException(GraphTransientException::class);

        $call($this->reader(), $this);
    }

    public function test_a_malformed_listing_page_is_permanent(): void
    {
        foreach (['<html>proxy page</html>', ['items' => []], ['value' => 'x'], ''] as $body) {
            $this->fake([Http::response($body)]);
            try {
                $this->reader()->listSince($this->since());
                $this->fail('Expected a permanent failure.');
            } catch (GraphPermanentException $e) {
                $this->assertStringContainsString('malformed', $e->getMessage());
            }
        }
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_rejected_credentials_are_permanent_and_leak_nothing(callable $call): void
    {
        $this->fakeInbox([Http::response([
            'error' => 'invalid_client',
            'error_description' => 'AADSTS7000215: Invalid client secret provided: '.self::GRAPH_SECRET,
        ], 401)], []);
        $logs = $this->captureLogs();

        try {
            $call($this->reader(), $this);
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame('invalid_client', $e->graphCode);
            $this->assertStringNotContainsString(self::GRAPH_SECRET, (string) $e);
        }

        $this->assertStringNotContainsString(self::GRAPH_SECRET, implode("\n", $logs->getArrayCopy()));
        $this->assertSame([], $this->inboxRequests());
    }

    /**
     * @param  callable(GraphInboxReader, self): mixed  $call
     */
    #[DataProvider('calls')]
    public function test_neither_the_token_nor_the_secret_reach_an_exception_or_a_log(callable $call): void
    {
        $this->fakeInbox([Http::response($this->tokenBody('graph-access-token-1'))], [Http::response(['error' => [
            'code' => 'ErrorX',
            'message' => "bad\r\nrequest graph-access-token-1 ".self::GRAPH_SECRET.' '.str_repeat('x', 1000),
        ]], 400)]);
        $logs = $this->captureLogs();

        try {
            $call($this->reader(), $this);
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            foreach (['graph-access-token-1', self::GRAPH_SECRET] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, (string) $e);
            }
            $this->assertStringNotContainsString("\n", $e->getMessage());
            $this->assertLessThan(400, strlen($e->getMessage()));
        }

        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringNotContainsString('graph-access-token-1', $all);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $all);
    }

    // --- configuration (fail closed, no HTTP) ---------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function badInboxSettings(): array
    {
        return [
            'drafts folder' => [['folder' => 'drafts'], 'GRAPH_INBOUND_FOLDER'],
            'sent items folder' => [['folder' => 'sentitems'], 'GRAPH_INBOUND_FOLDER'],
            'path trick' => [['folder' => '../inbox'], 'GRAPH_INBOUND_FOLDER'],
            'space' => [['folder' => 'in box'], 'GRAPH_INBOUND_FOLDER'],
            'slash' => [['folder' => 'a/b'], 'GRAPH_INBOUND_FOLDER'],
            'empty folder' => [['folder' => ''], 'GRAPH_INBOUND_FOLDER'],
            'folder not a string' => [['folder' => 5], 'GRAPH_INBOUND_FOLDER'],
            'zero page size' => [['page_size' => 0], 'graph.inbound.page_size'],
            'huge page size' => [['page_size' => 5000], 'graph.inbound.page_size'],
            'page size not a number' => [['page_size' => 'many'], 'graph.inbound.page_size'],
            'zero pages' => [['max_pages' => 0], 'graph.inbound.max_pages'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('badInboxSettings')]
    public function test_an_unacceptable_listing_setting_fails_closed_before_any_request(array $overrides, string $setting): void
    {
        $this->configureInbox($overrides);
        $this->fake([$this->page([])]);

        try {
            $this->reader()->listSince($this->since());
            $this->fail('Expected a configuration failure.');
        } catch (GraphMailConfigurationException $e) {
            $this->assertSame($setting, $e->setting);
        }

        Http::assertNothingSent();
    }

    public function test_a_well_known_inbox_and_a_graph_folder_id_are_accepted(): void
    {
        foreach (['inbox', 'AAMkADQ3Y2Q4=_-x'] as $folder) {
            $this->configureInbox(['folder' => $folder]);
            $this->fake([$this->page([])]);

            $this->assertSame([], $this->reader()->listSince($this->since())->refs);
        }
    }

    public function test_missing_credentials_fail_closed_naming_the_setting_not_the_value(): void
    {
        $this->configureGraph(['client_secret' => '']);
        $this->fake([]);

        foreach ([fn () => $this->reader()->listSince($this->since()), fn () => $this->reader()->fetchMessage('AAMkAD-1')] as $call) {
            try {
                $call();
                $this->fail('Expected a configuration failure.');
            } catch (GraphMailConfigurationException $e) {
                $this->assertSame('GRAPH_CLIENT_SECRET', $e->setting);
            }
        }

        Http::assertNothingSent();
    }

    public function test_graph_mail_being_off_does_not_stop_the_reader_which_has_its_own_switch(): void
    {
        $this->configureGraph(['enabled' => false]);
        $this->configureInbox();
        $this->fake([$this->page([$this->ref(1)])]);

        $this->assertCount(1, $this->reader()->listSince($this->since())->refs);
    }

    public function test_a_non_https_graph_base_is_refused(): void
    {
        config(['graph.graph_base' => 'http://graph.microsoft.com/v1.0']);
        $this->fake([]);

        $this->expectException(GraphMailConfigurationException::class);

        $this->reader()->listSince($this->since());
    }

    // --- shared token -----------------------------------------------------------------------------------------------------------------

    public function test_the_mail_client_and_the_reader_share_one_cached_token(): void
    {
        $this->fakeInbox([Http::response($this->tokenBody('shared'))], [$this->page([])]);

        $this->assertSame('shared', app(GraphMailClient::class)->accessToken());
        $this->reader()->listSince($this->since());

        $this->assertCount(1, $this->recordedTo(self::GRAPH_TOKEN_URL));
        $this->assertSame('Bearer shared', $this->inboxRequests()[0]->header('Authorization')[0]);
        $this->assertSame(app(GraphMailClient::class)->cacheKey(), app(GraphInboxReader::class)->cacheKey());
        $this->assertTrue(Cache::has(app(GraphInboxReader::class)->cacheKey()));
    }

    // --- the listing now carries what the cheap pre-filter needs ---------------------------------------------------------

    public function test_a_reference_carries_the_subject_and_the_validated_from_but_nothing_else(): void
    {
        $this->fake([$this->page([$this->item(1, ['from' => ['emailAddress' => ['address' => 'Ana@Example.test']]])])]);

        $ref = $this->reader()->listSince($this->since())->refs[0];

        $this->assertSame('RE: Nueva aplicación APP-24 · X [#APP-24-0123456789abcdef]', $ref->subject);
        $this->assertSame('ana@example.test', $ref->fromAddress);
        $this->assertObjectNotHasProperty('bodyText', $ref);
    }

    public function test_a_reference_without_a_subject_or_with_an_unreadable_from_has_nulls(): void
    {
        $this->fake([$this->page([
            ['id' => 'A', 'receivedDateTime' => '2026-11-05T14:30:00Z'],
            ['id' => 'B', 'receivedDateTime' => '2026-11-05T14:30:00Z', 'subject' => 'x', 'from' => ['emailAddress' => ['address' => 'ñandú@evil.example']]],
            ['id' => 'C', 'receivedDateTime' => '2026-11-05T14:30:00Z', 'subject' => ['x'], 'from' => 'ana@x.test'],
        ])]);

        $refs = $this->reader()->listSince($this->since())->refs;

        $this->assertNull($refs[0]->subject);
        $this->assertNull($refs[0]->fromAddress);
        $this->assertSame('x', $refs[1]->subject);
        $this->assertNull($refs[1]->fromAddress);
        $this->assertNull($refs[2]->subject);
        $this->assertNull($refs[2]->fromAddress);
    }

    // --- only a missing MESSAGE is gone -----------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: array<string, mixed>|string}>
     */
    public static function notAMissingMessage(): array
    {
        return [
            'mailbox not found' => [['error' => ['code' => 'MailboxNotFound', 'message' => 'x']]],
            'invalid user' => [['error' => ['code' => 'ErrorInvalidUser', 'message' => 'x']]],
            'not enabled for rest' => [['error' => ['code' => 'MailboxNotEnabledForRESTAPI', 'message' => 'x']]],
            'resource not found' => [['error' => ['code' => 'ResourceNotFound', 'message' => 'x']]],
            'no code' => [['error' => ['message' => 'x']]],
            'html page' => ['<html>Not found</html>'],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    #[DataProvider('notAMissingMessage')]
    public function test_a_404_that_is_not_item_not_found_is_a_permanent_failure_not_a_deleted_message(mixed $body): void
    {
        $this->fake([Http::response($body, 404)]);

        try {
            $this->reader()->fetchMessage('AAMkAD-1');
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function test_the_item_not_found_code_is_what_makes_a_404_a_deleted_message(): void
    {
        $this->fake([Http::response(['error' => ['code' => 'ErrorItemNotFound', 'message' => 'The specified object was not found in the store.']], 404)]);

        $this->assertNull($this->reader()->fetchMessage('AAMkAD-1'));
    }

    // --- paging that never ends ---------------------------------------------------------------------------------------------------

    public function test_a_next_link_that_points_to_itself_stops_at_the_page_cap(): void
    {
        $this->configureInbox(['max_pages' => 3]);
        $loop = self::INBOX_URL.'?$skiptoken=same';
        $this->fake([$this->page([$this->ref(1)], $loop), $this->page([$this->ref(2)], $loop), $this->page([$this->ref(3)], $loop), $this->page([$this->ref(4)], $loop)]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(3, $this->inboxRequests());
        $this->assertSame(3, $listing->pages);
        $this->assertTrue($listing->truncated);
    }

    public function test_an_empty_page_with_a_next_link_is_followed(): void
    {
        $this->fake([$this->page([], self::INBOX_URL.'?$skiptoken=1'), $this->page([], self::INBOX_URL.'?$skiptoken=2'), $this->page([$this->ref(1)])]);

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(1, $listing->refs);
        $this->assertSame(3, $listing->pages);
        $this->assertFalse($listing->truncated);
    }

    public function test_endless_empty_pages_with_next_links_are_cut_by_the_page_cap(): void
    {
        $this->configureInbox(['max_pages' => 4]);
        $next = self::INBOX_URL.'?$skiptoken=x';
        $this->fake(array_fill(0, 6, $this->page([], $next)));

        $listing = $this->reader()->listSince($this->since());

        $this->assertCount(4, $this->inboxRequests());
        $this->assertSame([], $listing->refs);
        $this->assertTrue($listing->truncated);
    }

    public function test_the_reader_keeps_at_most_200_headers_of_at_most_2000_characters(): void
    {
        $headers = [];
        foreach (range(1, 250) as $n) {
            $headers[] = ['name' => "X-H$n", 'value' => str_repeat('v', 3000)];
        }
        $this->fake([Http::response($this->item(1, ['internetMessageHeaders' => $headers]))]);

        $parsed = $this->reader()->fetchMessage('AAMkAD-1')->headers;

        $this->assertCount(200, $parsed);
        $this->assertSame(2000, strlen($parsed['x-h1'][0]));
    }
}

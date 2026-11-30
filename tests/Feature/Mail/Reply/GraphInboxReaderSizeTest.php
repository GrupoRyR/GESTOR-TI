<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\GraphInboxReader;
use App\Mail\Graph\GraphPermanentException;
use App\Mail\Graph\GraphTooLargeException;
use App\Mail\Graph\GraphTransientException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * A single message is refused when its response is larger than GraphInboxReader::MAX_RESPONSE_BYTES, BEFORE the body is
 * decoded (the decoded array is several times the size of the JSON text, and the poller has a memory_limit).
 */
class GraphInboxReaderSizeTest extends TestCase
{
    use FakesGraph;

    private const MESSAGE_URL = 'https://graph.microsoft.com/v1.0/users/tracker@example.test/messages/*';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
    }

    private function reader(): GraphInboxReader
    {
        return app(GraphInboxReader::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $content = 'Gracias'): array
    {
        return [
            'id' => 'AAMkAD-1', 'internetMessageId' => '<m1@mail.example.test>', 'receivedDateTime' => '2026-11-05T14:30:00Z',
            'subject' => 'RE: x', 'from' => ['emailAddress' => ['address' => 'ana@example.test']],
            'body' => ['contentType' => 'text', 'content' => $content],
        ];
    }

    private function fakeMessage(callable $answer): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()), self::MESSAGE_URL => $answer]);
    }

    public function test_the_limit_is_one_mebibyte(): void
    {
        $this->assertSame(1_048_576, GraphInboxReader::MAX_RESPONSE_BYTES);
    }

    public function test_a_response_just_under_the_limit_is_read(): void
    {
        $this->fakeMessage(fn () => Http::response($this->message(str_repeat('a', 900_000))));

        $envelope = $this->reader()->fetchMessage('AAMkAD-1');

        $this->assertNotNull($envelope);
        $this->assertSame(50_000, mb_strlen($envelope->bodyText), 'The body is still cut to its own limit.');
    }

    public function test_a_response_over_the_limit_is_refused_before_it_is_decoded(): void
    {
        // Not even JSON: had the reader decoded it first, the answer would be "malformed" (a permanent failure), not "too large".
        $this->fakeMessage(fn () => Http::response(str_repeat('x', GraphInboxReader::MAX_RESPONSE_BYTES + 1), 200, ['Content-Type' => 'application/json']));

        try {
            $this->reader()->fetchMessage('AAMkAD-1');
            $this->fail('A response over the limit must be refused.');
        } catch (GraphTooLargeException $e) {
            $this->assertStringNotContainsString('xxxx', $e->getMessage(), 'No content of the message in the exception.');
            $this->assertStringContainsString('too large', strtolower($e->getMessage()));
        }
    }

    public function test_exactly_the_limit_is_still_read(): void
    {
        $this->fakeMessage(fn () => Http::response(str_repeat(' ', GraphInboxReader::MAX_RESPONSE_BYTES - 2).'{}', 200));

        $this->expectException(GraphPermanentException::class);   // an empty object is "malformed", which proves it was decoded

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_the_declared_length_is_checked_as_soon_as_the_headers_arrive(): void
    {
        $abortedBeforeTheBody = false;

        $this->fakeMessage(function (Request $request, array $options) use (&$abortedBeforeTheBody) {
            $this->assertIsCallable($options['on_headers'] ?? null, 'The reader asks the HTTP client to look at the headers first.');

            try {
                $options['on_headers'](new PsrResponse(200, ['Content-Length' => (string) (GraphInboxReader::MAX_RESPONSE_BYTES + 1)]));
            } catch (\Throwable $e) {
                $abortedBeforeTheBody = true;

                // Like the HTTP client: the transfer is aborted and a ConnectionException comes out of the call.
                throw new ConnectionException('An error was encountered during the on_headers event', 0, $e);
            }

            return Http::response($this->message());
        });

        $this->expectException(GraphTooLargeException::class);

        try {
            $this->reader()->fetchMessage('AAMkAD-1');
        } finally {
            $this->assertTrue($abortedBeforeTheBody);
        }
    }

    public function test_an_abort_from_the_headers_check_is_still_too_large_when_the_client_hands_back_a_response(): void
    {
        // Laravel turns a transfer error that carries a response into a response; the reader must not take it for a message.
        $this->fakeMessage(function (Request $request, array $options) {
            try {
                $options['on_headers'](new PsrResponse(200, ['Content-Length' => '99999999']));
            } catch (\Throwable) {
            }

            return Http::response('', 200);
        });

        $this->expectException(GraphTooLargeException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_a_declared_length_within_the_limit_or_missing_does_not_abort(): void
    {
        foreach (['', '1000', (string) GraphInboxReader::MAX_RESPONSE_BYTES, 'not a number'] as $declared) {
            $this->fakeMessage(function (Request $request, array $options) use ($declared) {
                $options['on_headers'](new PsrResponse(200, $declared === '' ? [] : ['Content-Length' => $declared]));

                return Http::response($this->message());
            });

            $this->assertNotNull($this->reader()->fetchMessage('AAMkAD-1'), "Content-Length: '$declared'");
        }
    }

    /**
     * Guzzle 8 / Laravel: when the abort happens on an ERROR response (4xx/5xx) the client has a response to hand over, so what
     * comes out of the call is a RequestException, not a ConnectionException. The declared length still says what happened.
     *
     * @return array<string, array{0: int}>
     */
    public static function errorStatuses(): array
    {
        return ['a 500' => [500], 'a 503' => [503], 'a 429' => [429], 'a 403' => [403], 'a 404' => [404]];
    }

    #[DataProvider('errorStatuses')]
    public function test_an_oversized_error_response_is_too_large_not_an_unhandled_request_exception(int $status): void
    {
        $this->fakeMessage(function (Request $request, array $options) use ($status) {
            $error = new PsrResponse($status, ['Content-Length' => (string) (GraphInboxReader::MAX_RESPONSE_BYTES + 1)]);

            try {
                $options['on_headers']($error);
            } catch (\Throwable) {
            }

            throw new RequestException(new Response($error));
        });

        $this->expectException(GraphTooLargeException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_a_request_exception_on_a_response_that_was_not_oversized_is_left_alone(): void
    {
        $this->fakeMessage(function () {
            throw new RequestException(new Response(new PsrResponse(500, ['Content-Length' => '10'])));
        });

        $this->expectException(RequestException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_an_ordinary_network_error_is_still_transient(): void
    {
        $this->fakeMessage(function (Request $request, array $options) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->expectException(GraphTransientException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_an_error_page_is_not_mistaken_for_a_too_large_message(): void
    {
        $this->fakeMessage(fn () => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'x']], 403));

        $this->expectException(GraphPermanentException::class);

        $this->reader()->fetchMessage('AAMkAD-1');
    }

    public function test_the_listing_does_not_ask_for_the_headers_check(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $seen = [];
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => function (Request $request, array $options) use (&$seen) {
                $seen[] = array_key_exists('on_headers', $options);

                return Http::response(['value' => []]);
            },
        ]);

        $this->reader()->listSince(now()->subDay());

        $this->assertSame([false], $seen);
    }
}

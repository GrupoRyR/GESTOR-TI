<?php

namespace Tests\Support;

use App\Models\OutboundEmail;
use ArrayObject;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Configures the Microsoft Graph mail client for a test and fakes its two HTTP
 * endpoints (token and sendMail). No request ever leaves the machine.
 *
 * The values are obviously fake; the secret is long and distinctive so a test
 * can assert it never shows up in a log line or an exception message.
 */
trait FakesGraph
{
    protected const GRAPH_TENANT = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    protected const GRAPH_CLIENT_ID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    protected const GRAPH_SECRET = 'fake-graph-secret-9f3a7c1e5d2b';

    protected const GRAPH_MAILBOX = 'tracker@example.test';

    protected const GRAPH_TOKEN_URL = 'https://login.microsoftonline.com/aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa/oauth2/v2.0/token';

    protected const GRAPH_SEND_URL = 'https://graph.microsoft.com/v1.0/users/tracker@example.test/sendMail';

    /**
     * @param  array<string, mixed>  $overrides  config keys under "graph." that replace the defaults
     */
    protected function configureGraph(array $overrides = []): void
    {
        $values = array_merge([
            'enabled' => true,
            'tenant_id' => self::GRAPH_TENANT,
            'client_id' => self::GRAPH_CLIENT_ID,
            'client_secret' => self::GRAPH_SECRET,
            'mailbox' => self::GRAPH_MAILBOX,
        ], $overrides);

        foreach ($values as $key => $value) {
            config(['graph.'.$key => $value]);
        }
    }

    /**
     * Replaces the HTTP factory with one that answers the token endpoint and the
     * sendMail endpoint from the given sequences. A request beyond the end of a
     * sequence fails the test (the sequence throws), which catches extra calls.
     *
     * @param  list<mixed>  $tokenResponses  Http::response() instances, in order
     * @param  list<mixed>  $sendResponses  Http::response() instances, in order
     */
    protected function fakeGraph(array $tokenResponses, array $sendResponses): void
    {
        // Http::fake() appends stubs and the first match wins: start clean.
        Http::swap(new HttpFactory);

        $token = Http::sequence();
        foreach ($tokenResponses as $response) {
            $token->pushResponse($response);
        }

        $send = Http::sequence();
        foreach ($sendResponses as $response) {
            $send->pushResponse($response);
        }

        Http::fake([
            self::GRAPH_TOKEN_URL => $token,
            self::GRAPH_SEND_URL => $send,
        ]);
    }

    /**
     * Turns the inbound reader on with the shipped defaults (any key can be overridden), on top of
     * configureGraph(). Config only; no HTTP.
     *
     * @param  array<string, mixed>  $overrides  keys under "graph.inbound."
     */
    protected function configureInbox(array $overrides = []): void
    {
        $this->configureGraph();

        config(['graph.inbound' => array_merge([
            'enabled' => true,
            'folder' => 'inbox',
            'page_size' => 100,
            'max_pages' => 20,
            'max_messages_per_run' => 25,
            'overlap_minutes' => 60,
            'require_authentication' => true,
            'max_comments_per_sender_per_hour' => 20,
            'time_budget_seconds' => 200,
        ], $overrides)]);
    }

    /**
     * Fakes the token endpoint and every Graph "users/..." URL (the first page and any next link on
     * the Graph host) from two ordered sequences. Any other host fails the test instead of leaving the machine.
     *
     * @param  list<mixed>  $tokenResponses  Http::response() instances
     * @param  list<mixed>  $inboxResponses  Http::response() instances
     */
    protected function fakeInbox(array $tokenResponses, array $inboxResponses): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();

        $token = Http::sequence();
        foreach ($tokenResponses as $response) {
            $token->pushResponse($response);
        }

        $inbox = Http::sequence();
        foreach ($inboxResponses as $response) {
            $inbox->pushResponse($response);
        }

        Http::fake([
            self::GRAPH_TOKEN_URL => $token,
            'https://graph.microsoft.com/*' => $inbox,
        ]);
    }

    /**
     * The requests made to the Graph host (not the token endpoint), in order.
     *
     * @return list<Request>
     */
    protected function inboxRequests(): array
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://graph.microsoft.com/'))
            ->map(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function tokenBody(string $token = 'graph-access-token-1', int $expiresIn = 3599): array
    {
        return ['token_type' => 'Bearer', 'expires_in' => $expiresIn, 'access_token' => $token];
    }

    /**
     * @return list<Request>
     */
    protected function recordedTo(string $url): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === $url)
            ->map(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }

    protected function graphRequestCount(): int
    {
        return Http::recorded()->count();
    }

    /**
     * Collects every log record written from now on, whatever the channel.
     *
     * @return ArrayObject<int, string> one "level message {context-json}" string per record
     */
    protected function captureLogs(): ArrayObject
    {
        $records = new ArrayObject;

        Event::listen(MessageLogged::class, function (MessageLogged $event) use ($records): void {
            $records[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });

        return $records;
    }

    protected function pendingEmail(array $attributes = []): OutboundEmail
    {
        return OutboundEmail::factory()->create($attributes);
    }
}

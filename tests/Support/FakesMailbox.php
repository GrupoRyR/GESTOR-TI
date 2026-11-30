<?php

namespace Tests\Support;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * A fake service mailbox behind the Graph URLs: it answers the token endpoint, the light listing (filter by
 * receivedDateTime, ordered, paged with next links) and the single-message GET, and records every request.
 * Add messages as raw Graph items (see BuildsInboundReplies::graphItem); make one fail with failMessage().
 */
trait FakesMailbox
{
    /** @var list<array<string, mixed>> raw Graph items, in arrival order */
    protected array $mailbox = [];

    /** @var list<string> what happened, in order: "fetch <id>" for every single-message GET (tests add their own) */
    protected array $trace = [];

    /** @var array<string, array{0: int, 1: string}> graph id => [HTTP status, Graph error code] the single-message GET answers with */
    protected array $messageFailures = [];

    /** Seconds the (fake) clock advances on every single-message GET; 0 leaves it alone. */
    protected int $clockStep = 0;

    protected function putInMailbox(array $item): void
    {
        $this->mailbox[] = $item;
    }

    protected function failMessage(string $graphId, int $status, string $code = 'Failed'): void
    {
        $this->messageFailures[$graphId] = [$status, $code];
    }

    protected function fakeMailbox(): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($url === self::GRAPH_TOKEN_URL) {
                return Http::response($this->tokenBody());
            }

            return str_contains($url, '/mailFolders/') ? $this->answerListing($url) : $this->answerMessage($url);
        });
    }

    private function answerListing(string $url): mixed
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $filter = (string) ($query['$filter'] ?? '');
        preg_match('/ge (\S+)/', $filter, $from);
        preg_match('/lt (\S+)/', $filter, $until);

        $items = array_values(array_filter($this->mailbox, fn (array $item) => $item['receivedDateTime'] >= ($from[1] ?? '')
            && (! isset($until[1]) || $item['receivedDateTime'] < $until[1])));
        usort($items, fn (array $a, array $b) => $a['receivedDateTime'] <=> $b['receivedDateTime']);

        $top = (int) ($query['$top'] ?? 100);
        $offset = (int) ($query['$skiptoken'] ?? 0);
        $page = array_slice($items, $offset, $top);
        $body = ['value' => array_map(fn (array $i) => array_intersect_key($i, array_flip(['id', 'internetMessageId', 'receivedDateTime', 'subject', 'from'])), $page)];

        if ($offset + $top < count($items)) {
            $query['$skiptoken'] = $offset + $top;
            $body['@odata.nextLink'] = explode('?', $url)[0].'?'.http_build_query($query);
        }

        return Http::response($body);
    }

    private function answerMessage(string $url): mixed
    {
        $id = rawurldecode((string) preg_replace('#^.*/messages/([^?]*).*$#', '$1', $url));
        $this->trace[] = 'fetch '.$id;

        if ($this->clockStep > 0) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->clockStep));
        }

        if (isset($this->messageFailures[$id])) {
            [$status, $code] = $this->messageFailures[$id];

            return Http::response(['error' => ['code' => $code, 'message' => 'x']], $status);
        }

        foreach ($this->mailbox as $item) {
            if ($item['id'] === $id) {
                return Http::response($item);
            }
        }

        return Http::response(['error' => ['code' => 'ErrorItemNotFound', 'message' => 'gone']], 404);
    }

    /**
     * @return list<Request> the listing requests, in order
     */
    protected function listingRequests(): array
    {
        return array_values(array_filter($this->inboxRequests(), fn (Request $r) => str_contains($r->url(), '/mailFolders/')));
    }

    /**
     * @return list<Request> the single-message requests, in order
     */
    protected function messageRequests(): array
    {
        return array_values(array_filter($this->inboxRequests(), fn (Request $r) => ! str_contains($r->url(), '/mailFolders/')));
    }

    /**
     * @return list<string> the Graph ids fetched one by one, in order
     */
    protected function fetchedIds(): array
    {
        return array_map(fn (Request $r) => rawurldecode((string) preg_replace('#^.*/messages/([^?]*).*$#', '$1', $r->url())), $this->messageRequests());
    }

    protected function filterOfListing(int $index): string
    {
        parse_str((string) parse_url($this->listingRequests()[$index]->url(), PHP_URL_QUERY), $query);

        return $query['$filter'];
    }
}

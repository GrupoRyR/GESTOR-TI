<?php

namespace App\Mail\Graph;

use App\Mail\Support\MailAddress;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Reads the service mailbox through Microsoft Graph with the application permission Mail.Read
 * (the same OAuth2 client-credentials token as GraphMailClient, shared through GraphConnection).
 *
 * It works in two steps so that a flood of mail can neither exhaust memory nor hide a later message:
 *
 *  - listSince(): ONLY light references (id, Message-ID, date), oldest first, paged to the page cap.
 *    A listing never carries a body, a subject or an address.
 *  - fetchMessage(): ONE full message by id, with its body and headers. The caller fetches only the
 *    messages its ledger does not know, one at a time.
 *
 * Read-only on purpose: it never marks a message as read, moves or deletes it. Which messages were
 * already handled is the `inbound_messages` ledger's business.
 *
 * Everything it returns is untrusted data from the internet (anyone can mail the mailbox, and the From
 * header can be forged). An item that cannot be read is skipped and counted in a listing and is a
 * permanent failure for a single message; missing fields are null. It does one request per page and
 * never retries on its own except for one token refresh after a 401; failures are classified as transient
 * or permanent and thrown, with messages that carry no secret, no token and no message content.
 *
 * It does not look at GRAPH_INBOUND_ENABLED: the caller (the poller command) asks isEnabled() first and
 * reads nothing while it is false.
 */
final class GraphInboxReader
{
    /**
     * The largest single-message response that is read: 1 MiB. The processor keeps at most 50,000 characters of the body,
     * and the decoded JSON is several times the size of its text, so a bigger answer (a huge body, or a header bomb) is
     * refused BEFORE it is decoded instead of exhausting the memory of the process. A message that is refused is
     * recorded as an error and never fetched again.
     */
    public const MAX_RESPONSE_BYTES = 1_048_576;

    private const LIST_SELECT = 'id,internetMessageId,receivedDateTime,subject,from';

    private const MESSAGE_SELECT = 'id,internetMessageId,subject,from,sender,receivedDateTime,body,bodyPreview,hasAttachments,internetMessageHeaders';

    /** Asks Graph for plain-text bodies; if it answers HTML anyway, the text is extracted here. */
    private const PREFER = 'outlook.body-content-type="text"';

    /** Folder names Graph knows by name; only `inbox` may be polled by name. */
    private const OTHER_WELL_KNOWN_FOLDERS = [
        'archive', 'clutter', 'conflicts', 'conversationhistory', 'deleteditems', 'drafts', 'junkemail',
        'localfailures', 'msgfolderroot', 'outbox', 'recoverableitemsdeletions', 'scheduled', 'searchfolders',
        'sentitems', 'serverfailures', 'syncissues',
    ];

    private const DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D';

    private const MAX_SUBJECT = 1000;

    private const MAX_HEADERS = 200;

    private const MAX_HEADER_VALUE = 2000;

    private const MAX_ADDRESS = 254;

    private readonly GraphConnection $connection;

    /**
     * @param  array<string, mixed>  $config  the "graph" config array
     */
    public function __construct(private readonly array $config)
    {
        $this->connection = new GraphConnection($config);
    }

    /**
     * Whether GRAPH_INBOUND_ENABLED is on. Strictly the boolean true: any other value counts as off.
     */
    public function isEnabled(): bool
    {
        $inbound = $this->config['inbound'] ?? null;

        return is_array($inbound) && ($inbound['enabled'] ?? false) === true;
    }

    public function cacheKey(): string
    {
        return $this->connection->cacheKey();
    }

    /**
     * How many full messages one run may fetch (`max_messages_per_run`).
     *
     * @throws GraphMailConfigurationException
     */
    public function messageBudget(): int
    {
        return $this->limit('max_messages_per_run', 1000);
    }

    /**
     * Light references to the messages received from $from (inclusive) until $until (exclusive, when given),
     * oldest first, up to `max_pages` pages of `page_size`.
     *
     * @param  CarbonInterface|null  $deadline  no page is started once this moment has passed (the first page is always read):
     *                                          a slow Graph cannot keep a listing going for longer than the caller allows. The
     *                                          listing is then reported as truncated, like when the page cap is reached.
     *
     * @throws GraphTransientException when trying again later may work
     * @throws GraphPermanentException when it never will
     * @throws GraphMailConfigurationException when a setting is missing or unacceptable
     */
    public function listSince(CarbonInterface $from, ?CarbonInterface $until = null, ?CarbonInterface $deadline = null): InboxListing
    {
        $this->connection->assertCredentials();
        $folder = $this->folder();
        $pageSize = $this->limit('page_size', 100);
        $maxPages = $this->limit('max_pages', 20);

        // The only part of the query that is not a constant is generated here, never from message data.
        $filter = 'receivedDateTime ge '.self::utc($from);
        if ($until !== null) {
            $filter .= ' and receivedDateTime lt '.self::utc($until);
        }

        $url = $this->connection->mailboxUrl().'/mailFolders/'.rawurlencode($folder).'/messages?'.implode('&', [
            '$filter='.rawurlencode($filter),
            '$orderby='.rawurlencode('receivedDateTime asc'),
            '$top='.$pageSize,
            '$select='.self::LIST_SELECT,
        ]);

        $refs = [];
        $skipped = 0;
        $refused = 0;
        $truncated = false;
        $pages = 0;

        while (true) {
            [$response, $token] = $this->get($url, false);

            if ($response->status() !== 200) {
                throw $this->failed($response, $token);
            }

            $pages++;
            $body = $response->json();
            $items = is_array($body) ? ($body['value'] ?? null) : null;

            if (! is_array($items) || ! array_is_list($items)) {
                throw new GraphPermanentException('The Graph inbox response is malformed.', $response->status());
            }

            foreach ($items as $item) {
                $ref = is_array($item) ? $this->ref($item) : null;

                if ($ref === null) {
                    $skipped++;
                } else {
                    $refs[] = $ref;
                }
            }

            $next = $body['@odata.nextLink'] ?? null;
            if (! is_string($next) || $next === '') {
                break;
            }

            if ($pages >= $maxPages || ($deadline !== null && now()->greaterThanOrEqualTo($deadline))) {
                $truncated = true;
                break;
            }

            // SSRF guard: the next link comes from a response, so it is followed only when it stays on
            // the configured Graph host (the bearer token is sent with it).
            if (! $this->isGraphLink($next)) {
                $refused++;
                $truncated = true;
                break;
            }

            $url = $next;
        }

        return new InboxListing($refs, $skipped, $refused, $truncated, $pages);
    }

    /**
     * One full message, or null when it no longer exists (404/410: deleted or moved since it was listed).
     *
     * @throws GraphTransientException when trying again later may work
     * @throws GraphPermanentException when it never will, including a response that is not a readable message
     * @throws GraphTooLargeException when the response is bigger than MAX_RESPONSE_BYTES (nothing of it was decoded)
     * @throws GraphMailConfigurationException when a setting is missing or unacceptable
     */
    public function fetchMessage(string $graphId): ?InboundEnvelope
    {
        $this->connection->assertCredentials();

        if (trim($graphId) === '') {
            throw new GraphPermanentException('A message id is required.');
        }

        [$response, $token] = $this->get(
            $this->connection->mailboxUrl().'/messages/'.rawurlencode($graphId).'?$select='.self::MESSAGE_SELECT,
            true,
        );

        // 410 says the resource is gone. A 404 says so only when Graph names the missing ITEM: the same status
        // also answers a missing mailbox, an invalid user or a mailbox without REST access, which are
        // configuration problems and must never be recorded as a deleted message. (ResourceNotFound is not
        // accepted: it is not documented for a message and would also cover a wrong URL.)
        if ($response->status() === 410) {
            return null;
        }

        if ($response->status() !== 200) {
            $failure = $this->failed($response, $token);

            if ($response->status() === 404 && $failure instanceof GraphPermanentException && $failure->graphCode === 'ErrorItemNotFound') {
                return null;
            }

            throw $failure;
        }

        // The size check comes first: decoding is what multiplies the memory a response needs.
        $size = $response->toPsrResponse()->getBody()->getSize() ?? strlen($response->body());
        if ($size > self::MAX_RESPONSE_BYTES) {
            throw new GraphTooLargeException($size);
        }

        $item = $response->json();
        $envelope = is_array($item) && ($item === [] || ! array_is_list($item)) ? $this->envelope($item, trim($graphId)) : null;

        if ($envelope === null) {
            throw new GraphPermanentException('The Graph message response is malformed.', $response->status());
        }

        return $envelope;
    }

    /**
     * One GET with the bearer token; a 401 drops the cached token and is retried once with a fresh one.
     *
     * @return array{0: Response, 1: string} the response and the token it was made with
     */
    private function get(string $url, bool $single): array
    {
        $token = $this->connection->accessToken();
        $response = $this->send($token, $url, $single);

        // The cached token may have been revoked or expired early.
        if ($response->status() === 401) {
            $this->connection->forgetToken();
            $token = $this->connection->accessToken();
            $response = $this->send($token, $url, $single);
        }

        return [$response, $token];
    }

    /**
     * @param  bool  $single  a single-message GET: it asks for plain text and refuses an oversized answer
     *
     * @throws GraphTooLargeException when the headers declare a body over MAX_RESPONSE_BYTES
     * @throws GraphTransientException
     */
    private function send(string $token, string $url, bool $single): Response
    {
        $oversized = null;

        try {
            $request = $this->connection->http()->withToken($token);

            if ($single) {
                // The declared length is checked as soon as the headers arrive, before the body is downloaded: throwing
                // from this callback aborts the transfer. Whatever the HTTP client makes of the abort (an exception, or a
                // response with an empty body), $oversized says what really happened.
                $request = $request->withHeaders(['Prefer' => self::PREFER])->withOptions([
                    'on_headers' => function (ResponseInterface $response) use (&$oversized): void {
                        $declared = trim($response->getHeaderLine('Content-Length'));

                        if (ctype_digit($declared) && (int) $declared > self::MAX_RESPONSE_BYTES) {
                            $oversized = (int) $declared;

                            throw new GraphTooLargeException($oversized);
                        }
                    },
                ]);
            }

            $response = $request->get($url);
        } catch (ConnectionException $e) {
            if ($oversized !== null) {
                throw new GraphTooLargeException($oversized);
            }

            throw new GraphTransientException('Graph is unreachable (network error or timeout).', previous: $e);
        } catch (RequestException $e) {
            // An oversized ERROR response (4xx/5xx): the client has a response to hand over, so the abort comes out as a
            // RequestException instead of a ConnectionException. The declared length says what really happened. Anything
            // else is none of this method's business and goes on unchanged.
            if ($oversized !== null) {
                throw new GraphTooLargeException($oversized);
            }

            throw $e;
        }

        if ($oversized !== null) {
            throw new GraphTooLargeException($oversized);
        }

        return $response;
    }

    private function failed(Response $response, string $token): GraphMailException
    {
        // A 403 right after a permission change may only mean it has not propagated yet.
        if ($response->status() === 403) {
            $this->connection->forgetToken();
        }

        return $this->connection->failure($response, 'inbox', $token);
    }

    private static function utc(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Same scheme, host and port as the configured Graph base, under its path, and no credentials in the URL.
     */
    private function isGraphLink(string $link): bool
    {
        if (preg_match('/[\x00-\x20\x7F]/', $link) === 1) {
            return false;
        }

        $url = parse_url($link);
        $base = parse_url($this->connection->graphBase());

        if (! is_array($url) || ! is_array($base) || isset($url['user']) || isset($url['pass'])) {
            return false;
        }

        $basePath = rtrim((string) ($base['path'] ?? ''), '/').'/';

        return ($url['scheme'] ?? null) === 'https'
            && isset($url['host'], $base['host'])
            && strcasecmp($url['host'], $base['host']) === 0
            && ($url['port'] ?? 443) === ($base['port'] ?? 443)
            && str_starts_with((string) ($url['path'] ?? ''), $basePath);
    }

    /**
     * @param  array<mixed>  $item
     */
    private function ref(array $item): ?InboxRef
    {
        $graphId = $this->text($item['id'] ?? null);
        $at = $this->date($item['receivedDateTime'] ?? null);

        if ($graphId === null || $at === null) {
            return null;
        }

        $subject = $this->text($item['subject'] ?? null);

        return new InboxRef(
            $graphId,
            $this->text($item['internetMessageId'] ?? null),
            $at,
            $subject === null ? null : mb_substr($subject, 0, self::MAX_SUBJECT),
            $this->validAddress($this->rawAddress($item['from'] ?? null)),
        );
    }

    /**
     * A message as an envelope, or null when it is too broken to use (nothing identifies it, or it has no usable date).
     *
     * @param  array<mixed>  $item
     * @param  string  $requestedId  the id the message was asked for: it is the id the poller listed it under, so the ledger key
     *                               it files the message under is the same one the listing gave (only matters when the Message-ID is unusable)
     */
    private function envelope(array $item, string $requestedId): ?InboundEnvelope
    {
        $messageId = $this->text($item['internetMessageId'] ?? null);
        $receivedAt = $this->date($item['receivedDateTime'] ?? null);

        // The response has to identify the message itself (an id or a Message-ID); the id the envelope carries is the requested one.
        if (($this->text($item['id'] ?? null) === null && $messageId === null) || $receivedAt === null) {
            return null;
        }

        $subject = $this->text($item['subject'] ?? null);
        $rawFrom = $this->rawAddress($item['from'] ?? null);
        $rawSender = $this->rawAddress($item['sender'] ?? null);

        return new InboundEnvelope(
            $requestedId,
            $messageId,
            $subject === null ? null : mb_substr($subject, 0, self::MAX_SUBJECT),
            $this->validAddress($rawFrom),
            $this->validAddress($rawSender),
            $receivedAt,
            $this->bodyText($item['body'] ?? null),
            ($item['hasAttachments'] ?? false) === true,
            $this->headers($item['internetMessageHeaders'] ?? null),
            $rawFrom,
            $rawSender,
        );
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match(self::DATE, $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * The address string of a Graph recipient object exactly as given (trimmed, bounded), or null when the
     * header is missing. It may be anything: it is kept only to tell "missing" from "unreadable".
     */
    private function rawAddress(mixed $recipient): ?string
    {
        $email = is_array($recipient) ? ($recipient['emailAddress'] ?? null) : null;
        $address = is_array($email) ? ($email['address'] ?? null) : null;

        $address = $this->text($address);

        return $address === null ? null : mb_substr($address, 0, self::MAX_ADDRESS + 1);
    }

    /**
     * The normalized address when the raw one is a plain, valid e-mail address (ASCII, no display name), else null.
     */
    private function validAddress(?string $raw): ?string
    {
        if ($raw === null || strlen($raw) > self::MAX_ADDRESS) {
            return null;
        }

        $address = MailAddress::normalize($raw);

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }

    private function bodyText(mixed $body): string
    {
        if (! is_array($body) || ! is_string($body['content'] ?? null)) {
            return '';
        }

        // Cut BEFORE any other work, so a huge message never costs more than a bounded amount of it.
        $content = mb_substr($body['content'], 0, InboundEnvelope::MAX_BODY);

        if (is_string($body['contentType'] ?? null) && strtolower($body['contentType']) === 'html') {
            $content = $this->htmlToText($content);
        }

        return mb_substr($content, 0, InboundEnvelope::MAX_BODY);
    }

    /**
     * Linear in the size of the input: no regular expression can backtrack over an unterminated element.
     */
    private function htmlToText(string $html): string
    {
        $html = $this->withoutScriptsAndStyles($html);
        $html = preg_replace('#<br\s*/?>|</(?:p|div|li|tr|h[1-6])>#i', "\n", $html) ?? $html;

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Drops every <script> and <style> element with its content; one that is never closed takes the rest of the input with it.
     */
    private function withoutScriptsAndStyles(string $html): string
    {
        $out = '';
        $pos = 0;
        $length = strlen($html);

        while ($pos < $length && preg_match('/<(script|style)\b/i', $html, $match, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = $match[0][1];
            $out .= substr($html, $pos, $start - $pos).' ';

            $close = stripos($html, '</'.$match[1][0], $start + strlen($match[0][0]));
            if ($close === false) {
                return $out;
            }

            $end = strpos($html, '>', $close);
            if ($end === false) {
                return $out;
            }

            $pos = $end + 1;
        }

        return $out.substr($html, $pos);
    }

    /**
     * @return array<string, list<string>> lower-cased name => values, in the order they came
     */
    private function headers(mixed $headers): array
    {
        if (! is_array($headers)) {
            return [];
        }

        $result = [];

        foreach (array_slice($headers, 0, self::MAX_HEADERS) as $header) {
            $name = is_array($header) ? $this->text($header['name'] ?? null) : null;
            $value = is_array($header) ? $this->text($header['value'] ?? null) : null;

            if ($name === null || $value === null) {
                continue;
            }

            $result[mb_strtolower($name)][] = mb_substr($value, 0, self::MAX_HEADER_VALUE);
        }

        return $result;
    }

    /**
     * @throws GraphMailConfigurationException
     */
    private function folder(): string
    {
        $inbound = $this->inbound();
        $folder = $inbound['folder'] ?? null;

        if (! is_string($folder)
            || preg_match('/^[A-Za-z0-9=_-]+$/D', $folder) !== 1
            || in_array(strtolower($folder), self::OTHER_WELL_KNOWN_FOLDERS, true)) {
            throw new GraphMailConfigurationException('Inbound mail is not configured: GRAPH_INBOUND_FOLDER must be "inbox" or a Graph folder id.', 'GRAPH_INBOUND_FOLDER');
        }

        return $folder;
    }

    /**
     * @throws GraphMailConfigurationException
     */
    private function limit(string $key, int $max): int
    {
        $value = filter_var($this->inbound()[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        if ($value === false) {
            throw new GraphMailConfigurationException("Inbound mail is not configured: graph.inbound.{$key} must be a whole number from 1 to {$max}.", "graph.inbound.{$key}");
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GraphMailConfigurationException
     */
    private function inbound(): array
    {
        $inbound = $this->config['inbound'] ?? null;

        if (! is_array($inbound)) {
            throw new GraphMailConfigurationException('Inbound mail is not configured: graph.inbound is missing.', 'graph.inbound');
        }

        return $inbound;
    }
}

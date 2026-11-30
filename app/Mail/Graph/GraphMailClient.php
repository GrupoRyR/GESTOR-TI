<?php

namespace App\Mail\Graph;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Sends mail through Microsoft Graph as the service mailbox, using the
 * application permission Mail.Send (OAuth2 client-credentials flow).
 *
 * It does one thing per call and never retries on its own except for the single
 * token refresh after a 401: deciding when to try again is the outbox's job, so
 * every failure is classified as transient or permanent and thrown.
 *
 * The token, the HTTP client and the failure classification are GraphConnection's,
 * shared with GraphInboxReader. Nothing secret is ever logged or put in a message.
 */
final class GraphMailClient
{
    private readonly GraphConnection $connection;

    /**
     * @param  array<string, mixed>  $config  the "graph" config array
     */
    public function __construct(private readonly array $config)
    {
        $this->connection = new GraphConnection($config);
    }

    /**
     * The cache key of the access token. It names the tenant and the client but never the secret.
     */
    public function cacheKey(): string
    {
        return $this->connection->cacheKey();
    }

    /**
     * A valid access token for Graph: from the cache, or a fresh one from the token endpoint.
     *
     * @throws GraphMailException
     */
    public function accessToken(): string
    {
        $this->assertConfigured();

        return $this->connection->accessToken();
    }

    /**
     * Sends one message. Returns only on success (HTTP 202).
     *
     * @throws GraphTransientException when trying again later may work
     * @throws GraphPermanentException when it never will
     * @throws GraphMailConfigurationException when Graph mail is off or not fully configured
     */
    public function sendMail(GraphMessage $message): void
    {
        $this->assertConfigured();

        $payload = $this->payload($message);
        $token = $this->accessToken();
        $response = $this->post($token, $payload);

        // The cached token may have been revoked or expired early: get one fresh token and try once more.
        if ($response->status() === 401) {
            $this->connection->forgetToken();
            $token = $this->accessToken();
            $response = $this->post($token, $payload);
        }

        if ($response->status() === 202) {
            return;
        }

        // A 403 right after an Application Access Policy change may only mean it has not propagated yet
        // (it can take a while). Drop the cached token so the next attempt mints a fresh one.
        if ($response->status() === 403) {
            $this->connection->forgetToken();
        }

        throw $this->connection->failure($response, 'sendMail', $token);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(GraphMessage $message): array
    {
        $mailbox = (string) ($this->config['mailbox'] ?? '');

        $graphMessage = [
            'subject' => $message->subject,
            'body' => ['contentType' => 'HTML', 'content' => $message->html],
            'toRecipients' => [['emailAddress' => ['address' => $message->to]]],
            'replyTo' => [['emailAddress' => ['address' => $mailbox]]],
        ];

        if ($message->headers !== []) {
            $graphMessage['internetMessageHeaders'] = array_map(
                fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                array_keys($message->headers),
                array_values($message->headers),
            );
        }

        return ['message' => $graphMessage, 'saveToSentItems' => true];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function post(string $token, array $payload): Response
    {
        try {
            return $this->connection->http()
                ->withToken($token)
                ->asJson()
                ->post($this->connection->mailboxUrl().'/sendMail', $payload);
        } catch (ConnectionException $e) {
            throw new GraphTransientException('Graph is unreachable (network error or timeout).', previous: $e);
        }
    }

    /**
     * Fails closed: Graph mail must be switched on and every value present and plausible.
     * The messages name the setting, never its value.
     *
     * @throws GraphMailConfigurationException
     */
    public function assertConfigured(): void
    {
        if (($this->config['enabled'] ?? false) !== true) {
            throw new GraphMailConfigurationException('Graph mail is disabled (GRAPH_MAIL_ENABLED is not true).', 'GRAPH_MAIL_ENABLED');
        }

        $this->connection->assertCredentials();
    }
}

<?php

namespace App\Mail\Graph;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * What the Graph mail client and the inbox reader share: the OAuth2 client-credentials token
 * (cached encrypted, under one key for both, so a token minted by either serves the other), the
 * hardened HTTP client, the credential checks and the classification of failures.
 *
 * Nothing secret is ever logged or put in a message: no token, no client secret, no response body
 * (only a sanitized Graph error code and message).
 */
final class GraphConnection
{
    private const SCOPE = 'https://graph.microsoft.com/.default';

    /** Seconds before the real expiry at which a cached token is considered gone. */
    private const EXPIRY_MARGIN = 60;

    /** Used when the token response does not say how long the token lives. */
    private const DEFAULT_TOKEN_LIFETIME = 300;

    private const MAX_DETAIL_LENGTH = 200;

    /**
     * @param  array<string, mixed>  $config  the "graph" config array
     */
    public function __construct(private readonly array $config) {}

    /**
     * The cache key of the access token. It names the tenant and the client but never the secret.
     */
    public function cacheKey(): string
    {
        return 'graph.token.'.hash('sha256', $this->setting('tenant_id').'|'.$this->setting('client_id'));
    }

    /**
     * A valid access token for Graph: from the cache, or a fresh one from the token endpoint.
     *
     * @throws GraphMailException
     */
    public function accessToken(): string
    {
        $this->assertCredentials();

        $cached = Cache::get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                // Encrypted with another APP_KEY: treat as a miss and fetch a new one.
            }
        }

        return $this->requestToken();
    }

    /**
     * Drops the cached token: it may have been revoked, or a permission change may not have propagated yet.
     */
    public function forgetToken(): void
    {
        Cache::forget($this->cacheKey());
    }

    public function http(): PendingRequest
    {
        return Http::acceptJson()
            ->withoutRedirecting()
            ->timeout((int) ($this->config['timeout'] ?? 10))
            ->connectTimeout((int) ($this->config['connect_timeout'] ?? 5));
    }

    /**
     * The Graph base without a trailing slash.
     */
    public function graphBase(): string
    {
        return rtrim((string) $this->setting('graph_base'), '/');
    }

    /**
     * The URL of the service mailbox: `{graph_base}/users/{mailbox}`, the mailbox encoded as a path segment.
     */
    public function mailboxUrl(): string
    {
        return $this->graphBase().'/users/'.str_replace('%40', '@', rawurlencode((string) $this->setting('mailbox')));
    }

    /**
     * Classifies a failed response. The message holds the status plus a sanitized
     * error code and message from Graph's error object; never the raw body.
     */
    public function failure(Response $response, string $what, ?string $token = null): GraphMailException
    {
        $status = $response->status();
        [$code, $detail] = $this->errorDetails($response, $token);

        $message = "Graph {$what} request failed with HTTP {$status}"
            .($code !== null ? " ({$code})" : '')
            .($detail !== null ? ": {$detail}" : '');

        if ($status === 408 || $status === 429 || $status >= 500) {
            return new GraphTransientException($message, $status, $code, $this->retryAfter($response));
        }

        return new GraphPermanentException($message, $status, $code);
    }

    /**
     * Fails closed: every credential and URL must be present and plausible. The messages name the
     * setting, never its value. It does not look at any on/off switch: each user of the connection has its own.
     *
     * @throws GraphMailConfigurationException
     */
    public function assertCredentials(): void
    {
        $required = [
            'tenant_id' => 'GRAPH_TENANT_ID',
            'client_id' => 'GRAPH_CLIENT_ID',
            'client_secret' => 'GRAPH_CLIENT_SECRET',
            'mailbox' => 'MAIL_GRAPH_MAILBOX',
            'login_base' => 'graph.login_base',
            'graph_base' => 'graph.graph_base',
        ];

        foreach ($required as $key => $name) {
            $value = $this->setting($key);

            if (! is_string($value) || trim($value) === '') {
                throw new GraphMailConfigurationException("Graph mail is not configured: {$name} is missing.", $name);
            }
        }

        // The tenant id goes into a URL path: a GUID or a domain name, nothing that can change the path.
        if (preg_match('/^[A-Za-z0-9.-]+$/D', $this->setting('tenant_id')) !== 1) {
            throw new GraphMailConfigurationException('Graph mail is not configured: GRAPH_TENANT_ID is not valid.', 'GRAPH_TENANT_ID');
        }

        if (filter_var($this->setting('mailbox'), FILTER_VALIDATE_EMAIL) === false) {
            throw new GraphMailConfigurationException('Graph mail is not configured: MAIL_GRAPH_MAILBOX is not an e-mail address.', 'MAIL_GRAPH_MAILBOX');
        }

        foreach (['login_base', 'graph_base'] as $key) {
            if (! str_starts_with($this->setting($key), 'https://')) {
                throw new GraphMailConfigurationException("Graph mail is not configured: {$required[$key]} must be an https URL.", $required[$key]);
            }
        }
    }

    private function requestToken(): string
    {
        $url = rtrim((string) $this->setting('login_base'), '/').'/'.rawurlencode((string) $this->setting('tenant_id')).'/oauth2/v2.0/token';

        try {
            $response = $this->http()->asForm()->post($url, [
                'grant_type' => 'client_credentials',
                'scope' => self::SCOPE,
                'client_id' => $this->setting('client_id'),
                'client_secret' => $this->setting('client_secret'),
            ]);
        } catch (ConnectionException $e) {
            throw new GraphTransientException('The Graph token endpoint is unreachable (network error or timeout).', previous: $e);
        }

        if (! $response->successful()) {
            throw $this->failure($response, 'token');
        }

        $body = $response->json();
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            throw new GraphPermanentException('The Graph token response is malformed.', $response->status());
        }

        $lifetime = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : self::DEFAULT_TOKEN_LIFETIME;
        $ttl = $lifetime - self::EXPIRY_MARGIN;

        // A token that lives less than the margin is used once and never cached.
        if ($ttl > 0) {
            Cache::put($this->cacheKey(), Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    /**
     * @return array{0: ?string, 1: ?string} the error code and a short detail, both safe to store
     */
    private function errorDetails(Response $response, ?string $token): array
    {
        $json = $response->json();
        $error = is_array($json) ? ($json['error'] ?? null) : null;

        // Graph: {"error": {"code": "...", "message": "..."}}
        if (is_array($error)) {
            return [
                $this->cleanCode($error['code'] ?? null),
                $this->cleanText($error['message'] ?? null, $token),
            ];
        }

        // Entra ID token endpoint: {"error": "invalid_client", "error_description": "AADSTS7000215: ..."}
        // The description can echo input, so only its AADSTS code is kept.
        if (is_string($error)) {
            $description = is_array($json) && is_string($json['error_description'] ?? null) ? $json['error_description'] : '';
            $aadsts = preg_match('/AADSTS\d{1,8}/', $description, $match) === 1 ? $match[0] : null;

            return [$this->cleanCode($error), $aadsts];
        }

        return [null, null];
    }

    private function cleanCode(mixed $code): ?string
    {
        if (! is_string($code) || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $code) !== 1) {
            return null;
        }

        return $code;
    }

    private function cleanText(mixed $text, ?string $token): ?string
    {
        if (! is_string($text)) {
            return null;
        }

        foreach ([(string) $this->setting('client_secret'), (string) $token] as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        $text = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, self::MAX_DETAIL_LENGTH);
    }

    /**
     * The Retry-After header as seconds (it is either a number or an HTTP date).
     */
    private function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at === false ? null : max(0, $at - time());
    }

    public function setting(string $key): mixed
    {
        return $this->config[$key] ?? null;
    }
}

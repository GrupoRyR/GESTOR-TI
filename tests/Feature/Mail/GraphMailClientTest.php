<?php

namespace Tests\Feature\Mail;

use App\Mail\Graph\GraphMailClient;
use App\Mail\Graph\GraphMailConfigurationException;
use App\Mail\Graph\GraphMessage;
use App\Mail\Graph\GraphPermanentException;
use App\Mail\Graph\GraphTransientException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGraph;
use Tests\TestCase;

class GraphMailClientTest extends TestCase
{
    use FakesGraph;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureGraph();
    }

    private function client(): GraphMailClient
    {
        return app(GraphMailClient::class);
    }

    private function message(array $headers = ['X-Tracker-Kind' => 'new_app', 'X-Tracker-Key' => 'app:42']): GraphMessage
    {
        return new GraphMessage('elena.ramos@segurex.com', 'Nueva aplicación: APP-42', '<p>Hola</p>', $headers);
    }

    // --- token ----------------------------------------------------------

    public function test_the_token_is_requested_with_the_client_credentials_grant(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], []);

        $this->assertSame('graph-access-token-1', $this->client()->accessToken());

        $requests = $this->recordedTo(self::GRAPH_TOKEN_URL);
        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]->method());
        $this->assertSame([
            'grant_type' => 'client_credentials',
            'scope' => 'https://graph.microsoft.com/.default',
            'client_id' => self::GRAPH_CLIENT_ID,
            'client_secret' => self::GRAPH_SECRET,
        ], $requests[0]->data());
    }

    public function test_the_token_is_cached_between_calls_and_between_client_instances(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202), Http::response('', 202)]);

        $this->client()->sendMail($this->message());
        app()->forgetInstance(GraphMailClient::class);
        $this->client()->sendMail($this->message());

        $this->assertCount(1, $this->recordedTo(self::GRAPH_TOKEN_URL));
        $this->assertCount(2, $this->recordedTo(self::GRAPH_SEND_URL));
    }

    public function test_a_token_that_expires_within_the_safety_margin_is_not_cached(): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody('short-1', 60)), Http::response($this->tokenBody('short-2', 60))],
            [Http::response('', 202), Http::response('', 202)],
        );

        $this->client()->sendMail($this->message());
        $this->client()->sendMail($this->message());

        $this->assertCount(2, $this->recordedTo(self::GRAPH_TOKEN_URL));
    }

    public function test_the_cached_token_expires_a_minute_before_the_real_expiry(): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody('first', 3600)), Http::response($this->tokenBody('second', 3600))],
            [],
        );

        $this->assertSame('first', $this->client()->accessToken());
        $this->travel(3539)->seconds();
        $this->assertSame('first', $this->client()->accessToken());
        $this->travel(2)->seconds();
        $this->assertSame('second', $this->client()->accessToken());
    }

    public function test_the_cache_key_does_not_contain_the_secret(): void
    {
        $key = $this->client()->cacheKey();

        $this->assertStringNotContainsString(self::GRAPH_SECRET, $key);
        $this->assertStringContainsString('graph', $key);
    }

    public function test_a_401_on_send_mail_refreshes_the_token_once_and_retries(): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody('stale')), Http::response($this->tokenBody('fresh'))],
            [Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'expired']], 401), Http::response('', 202)],
        );

        $this->client()->sendMail($this->message());

        $sends = $this->recordedTo(self::GRAPH_SEND_URL);
        $this->assertCount(2, $sends);
        $this->assertSame('Bearer stale', $sends[0]->header('Authorization')[0]);
        $this->assertSame('Bearer fresh', $sends[1]->header('Authorization')[0]);
        $this->assertCount(2, $this->recordedTo(self::GRAPH_TOKEN_URL));

        // The fresh token replaced the stale one in the cache.
        $this->assertSame('fresh', $this->client()->accessToken());
    }

    public function test_a_second_401_after_a_refresh_is_permanent(): void
    {
        $unauthorized = Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'bad token']], 401);
        $this->fakeGraph(
            [Http::response($this->tokenBody('one')), Http::response($this->tokenBody('two'))],
            [$unauthorized, $unauthorized],
        );

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('InvalidAuthenticationToken', $e->graphCode);
        }

        $this->assertCount(2, $this->recordedTo(self::GRAPH_SEND_URL));
    }

    public function test_the_token_endpoint_rejecting_the_credentials_is_permanent_and_leaks_nothing(): void
    {
        $this->fakeGraph([Http::response([
            'error' => 'invalid_client',
            'error_description' => 'AADSTS7000215: Invalid client secret provided: '.self::GRAPH_SECRET,
        ], 401)], []);
        $logs = $this->captureLogs();

        try {
            $this->client()->accessToken();
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame('invalid_client', $e->graphCode);
            $this->assertStringNotContainsString(self::GRAPH_SECRET, $e->getMessage());
            $this->assertStringNotContainsString(self::GRAPH_SECRET, (string) $e);
        }

        $this->assertStringNotContainsString(self::GRAPH_SECRET, implode("\n", $logs->getArrayCopy()));
    }

    public function test_the_token_endpoint_failing_server_side_is_transient(): void
    {
        $this->fakeGraph([Http::response('upstream down', 503, ['Retry-After' => '45'])], []);

        try {
            $this->client()->accessToken();
            $this->fail('Expected a transient failure.');
        } catch (GraphTransientException $e) {
            $this->assertSame(45, $e->retryAfterSeconds);
        }
    }

    #[DataProvider('malformedTokenResponses')]
    public function test_a_malformed_token_response_is_permanent_and_leaks_nothing(mixed $body, int $status): void
    {
        $this->fakeGraph([Http::response($body, $status)], []);
        $logs = $this->captureLogs();

        try {
            $this->client()->accessToken();
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertStringNotContainsString('leaky-token-value', $e->getMessage());
            $this->assertStringNotContainsString(self::GRAPH_SECRET, $e->getMessage());
        }

        $this->assertStringNotContainsString('leaky-token-value', implode("\n", $logs->getArrayCopy()));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function malformedTokenResponses(): array
    {
        return [
            'empty body' => ['', 200],
            'not json' => ['<html>proxy page</html>', 200],
            'json without a token' => [['token_type' => 'Bearer', 'expires_in' => 3599, 'secret_field' => 'leaky-token-value'], 200],
            'token that is not a string' => [['access_token' => ['leaky-token-value'], 'expires_in' => 3599], 200],
            'empty token' => [['access_token' => '', 'expires_in' => 3599], 200],
        ];
    }

    public function test_neither_the_token_nor_the_secret_is_ever_logged(): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody('graph-access-token-1'))],
            [Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']], 403)],
        );
        $logs = $this->captureLogs();

        try {
            $this->client()->sendMail($this->message());
        } catch (GraphPermanentException) {
        }

        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringNotContainsString('graph-access-token-1', $all);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $all);
    }

    // --- sendMail -------------------------------------------------------

    public function test_send_mail_posts_the_expected_json_to_the_mailbox(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);

        $this->client()->sendMail($this->message());

        $sends = $this->recordedTo(self::GRAPH_SEND_URL);
        $this->assertCount(1, $sends);
        $request = $sends[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame('Bearer graph-access-token-1', $request->header('Authorization')[0]);
        $this->assertTrue($request->isJson());
        $this->assertSame([
            'message' => [
                'subject' => 'Nueva aplicación: APP-42',
                'body' => ['contentType' => 'HTML', 'content' => '<p>Hola</p>'],
                'toRecipients' => [['emailAddress' => ['address' => 'elena.ramos@segurex.com']]],
                'replyTo' => [['emailAddress' => ['address' => self::GRAPH_MAILBOX]]],
                'internetMessageHeaders' => [
                    ['name' => 'X-Tracker-Kind', 'value' => 'new_app'],
                    ['name' => 'X-Tracker-Key', 'value' => 'app:42'],
                ],
            ],
            'saveToSentItems' => true,
        ], $request->data());
    }

    public function test_send_mail_omits_the_header_list_when_there_are_no_headers(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202)]);

        $this->client()->sendMail($this->message([]));

        $this->assertArrayNotHasKey('internetMessageHeaders', $this->recordedTo(self::GRAPH_SEND_URL)[0]->data()['message']);
    }

    public function test_the_mailbox_is_url_encoded_in_the_path(): void
    {
        $this->configureGraph(['mailbox' => 'a/b+c@example.test']);
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/v1.0/users/a%2Fb%2Bc@example.test/sendMail' => Http::response('', 202),
        ]);

        $this->client()->sendMail($this->message());

        $this->assertCount(1, $this->recordedTo('https://graph.microsoft.com/v1.0/users/a%2Fb%2Bc@example.test/sendMail'));
    }

    public function test_a_message_refuses_headers_graph_would_reject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->message(['Reply-To' => 'attacker@example.test']);
    }

    public function test_a_message_refuses_line_breaks_in_a_header_value(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->message(['X-Tracker-Key' => "app:1\r\nBcc: attacker@example.test"]);
    }

    public function test_a_message_refuses_an_invalid_recipient(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GraphMessage('not-an-address', 'Subject', '<p>x</p>');
    }

    public function test_a_message_flattens_line_breaks_in_the_subject(): void
    {
        $message = new GraphMessage('a@example.test', "Nueva\r\naplicación", '<p>x</p>');

        $this->assertSame('Nueva aplicación', $message->subject);
    }

    public function test_any_status_other_than_202_is_not_a_success(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 200)]);

        $this->expectException(GraphPermanentException::class);

        $this->client()->sendMail($this->message());
    }

    public function test_throttling_is_transient_and_exposes_retry_after(): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody())],
            [Http::response(['error' => ['code' => 'ApplicationThrottled', 'message' => 'Slow down']], 429, ['Retry-After' => '30'])],
        );

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a transient failure.');
        } catch (GraphTransientException $e) {
            $this->assertSame(30, $e->retryAfterSeconds);
            $this->assertSame(429, $e->status);
            $this->assertSame('ApplicationThrottled', $e->graphCode);
        }
    }

    public function test_throttling_without_retry_after_has_no_hint(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 429)]);

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a transient failure.');
        } catch (GraphTransientException $e) {
            $this->assertNull($e->retryAfterSeconds);
        }
    }

    #[DataProvider('transientStatuses')]
    public function test_these_statuses_are_transient(int $status): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response(['error' => ['code' => 'Oops', 'message' => 'x']], $status)]);

        $this->expectException(GraphTransientException::class);

        $this->client()->sendMail($this->message());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function transientStatuses(): array
    {
        return ['408' => [408], '429' => [429], '500' => [500], '502' => [502], '503' => [503], '504' => [504]];
    }

    #[DataProvider('permanentStatuses')]
    public function test_these_statuses_are_permanent(int $status): void
    {
        $this->fakeGraph(
            [Http::response($this->tokenBody())],
            [Http::response(['error' => ['code' => 'ErrorX', 'message' => 'Not allowed']], $status)],
        );

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame($status, $e->status);
            $this->assertSame('ErrorX', $e->graphCode);
        }
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function permanentStatuses(): array
    {
        return ['400' => [400], '403' => [403], '404' => [404], '413' => [413], '422' => [422]];
    }

    public function test_a_redirect_is_permanent_and_not_followed(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 307, ['Location' => 'https://elsewhere.example.test/'])]);

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertSame(307, $e->status);
        }

        $this->assertSame(2, $this->graphRequestCount());
    }

    public function test_a_connection_failure_on_send_is_transient(): void
    {
        Http::swap(new Factory);
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            self::GRAPH_SEND_URL => Http::failedConnection('cURL error 28: Operation timed out'),
        ]);

        $this->expectException(GraphTransientException::class);

        $this->client()->sendMail($this->message());
    }

    public function test_a_connection_failure_on_the_token_call_is_transient(): void
    {
        Http::swap(new Factory);
        Http::fake([self::GRAPH_TOKEN_URL => Http::failedConnection('cURL error 6: Could not resolve host')]);

        $this->expectException(GraphTransientException::class);

        $this->client()->accessToken();
    }

    public function test_an_error_message_is_sanitized_and_bounded(): void
    {
        $long = str_repeat('x', 1000);
        $this->fakeGraph(
            [Http::response($this->tokenBody('graph-access-token-1'))],
            [Http::response(['error' => [
                'code' => 'ErrorX',
                'message' => "bad\r\nrequest graph-access-token-1 ".self::GRAPH_SECRET.' '.$long,
            ]], 400)],
        );

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertStringNotContainsString("\n", $e->getMessage());
            $this->assertStringNotContainsString('graph-access-token-1', $e->getMessage());
            $this->assertStringNotContainsString(self::GRAPH_SECRET, $e->getMessage());
            $this->assertLessThan(400, strlen($e->getMessage()));
            $this->assertStringContainsString('ErrorX', $e->getMessage());
        }
    }

    public function test_a_403_drops_the_cached_token_so_the_next_send_mints_a_fresh_one(): void
    {
        $denied = Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']], 403);
        $this->fakeGraph(
            [Http::response($this->tokenBody('first')), Http::response($this->tokenBody('second'))],
            [$denied, $denied],
        );

        foreach ([1, 2] as $_) {
            try {
                $this->client()->sendMail($this->message());
                $this->fail('Expected a permanent failure.');
            } catch (GraphPermanentException $e) {
                $this->assertSame(403, $e->status);
            }
        }

        $this->assertCount(2, $this->recordedTo(self::GRAPH_TOKEN_URL));
        $sends = $this->recordedTo(self::GRAPH_SEND_URL);
        $this->assertSame('Bearer first', $sends[0]->header('Authorization')[0]);
        $this->assertSame('Bearer second', $sends[1]->header('Authorization')[0]);
    }

    public function test_a_header_name_with_a_trailing_line_break_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->message(["X-Foo\n" => 'bar']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unacceptableHeaderValues(): array
    {
        return [
            'accented letter' => ['Aplicación'],
            'tab' => ["a\tb"],
            'delete character' => ["a\x7Fb"],
            'control character' => ["a\x01b"],
            'trailing line break' => ["app:1\n"],
            'too long' => [str_repeat('a', 901)],
        ];
    }

    #[DataProvider('unacceptableHeaderValues')]
    public function test_a_header_value_must_be_short_printable_ascii(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->message(['X-Tracker-Key' => $value]);
    }

    public function test_a_header_value_of_900_printable_characters_is_accepted(): void
    {
        $value = str_repeat('a', 897).' ~!';
        $message = $this->message(['X-Tracker-Key' => $value]);

        $this->assertSame($value, $message->headers['X-Tracker-Key']);
    }

    public function test_a_tenant_id_with_a_trailing_line_break_is_refused(): void
    {
        $this->configureGraph(['tenant_id' => self::GRAPH_TENANT."\n"]);
        Http::fake();

        try {
            $this->client()->accessToken();
            $this->fail('Expected a configuration failure.');
        } catch (GraphMailConfigurationException $e) {
            $this->assertSame('GRAPH_TENANT_ID', $e->setting);
        }

        Http::assertNothingSent();
    }

    public function test_an_error_code_with_a_trailing_line_break_is_dropped(): void
    {
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response(['error' => ['code' => "ErrorX\n", 'message' => 'm']], 400)]);

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a permanent failure.');
        } catch (GraphPermanentException $e) {
            $this->assertNull($e->graphCode);
        }
    }

    public function test_a_configuration_failure_names_the_setting_in_a_property(): void
    {
        $this->configureGraph(['client_secret' => null]);

        try {
            $this->client()->assertConfigured();
            $this->fail('Expected a configuration failure.');
        } catch (GraphMailConfigurationException $e) {
            $this->assertSame('GRAPH_CLIENT_SECRET', $e->setting);
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function enabledSwitchValues(): array
    {
        return [
            'off' => ['off', false],
            'no' => ['no', false],
            'disabled' => ['disabled', false],
            'zero' => ['0', false],
            'false' => ['false', false],
            'empty' => ['', false],
            'space' => [' ', false],
            'true' => ['true', true],
            'one' => ['1', true],
            'on' => ['on', true],
            'yes' => ['yes', true],
        ];
    }

    /**
     * Only true-ish values switch Graph mail on: "off" or "no" must never fail open.
     */
    #[DataProvider('enabledSwitchValues')]
    public function test_the_enabled_switch_reads_the_environment_as_a_boolean(string $value, bool $expected): void
    {
        $_SERVER['GRAPH_MAIL_ENABLED'] = $value;

        try {
            $config = require config_path('graph.php');
        } finally {
            unset($_SERVER['GRAPH_MAIL_ENABLED']);
        }

        $this->assertSame($expected, $config['enabled']);
    }

    // --- configuration --------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function brokenConfigurations(): array
    {
        return [
            'no tenant' => ['tenant_id', null],
            'empty tenant' => ['tenant_id', ''],
            'tenant with a slash' => ['tenant_id', 'a/../b'],
            'no client id' => ['client_id', null],
            'no secret' => ['client_secret', null],
            'empty secret' => ['client_secret', ''],
            'no mailbox' => ['mailbox', null],
            'mailbox that is not an address' => ['mailbox', 'not-an-address'],
            'no login base' => ['login_base', ''],
            'no graph base' => ['graph_base', ''],
        ];
    }

    #[DataProvider('brokenConfigurations')]
    public function test_enabled_with_a_missing_or_invalid_value_fails_closed_before_any_request(string $key, mixed $value): void
    {
        $this->configureGraph([$key => $value]);
        Http::fake();

        foreach ([fn () => $this->client()->accessToken(), fn () => $this->client()->sendMail($this->message())] as $call) {
            try {
                $call();
                $this->fail('Expected a configuration failure.');
            } catch (GraphMailConfigurationException $e) {
                $this->assertStringNotContainsString(self::GRAPH_SECRET, $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_the_configuration_message_names_the_setting_but_never_a_value(): void
    {
        $this->configureGraph(['client_secret' => null]);

        try {
            $this->client()->accessToken();
            $this->fail('Expected a configuration failure.');
        } catch (GraphMailConfigurationException $e) {
            $this->assertStringContainsString('GRAPH_CLIENT_SECRET', $e->getMessage());
            $this->assertStringNotContainsString(self::GRAPH_CLIENT_ID, $e->getMessage());
            $this->assertStringNotContainsString(self::GRAPH_TENANT, $e->getMessage());
        }
    }

    public function test_a_disabled_client_refuses_to_talk_to_graph(): void
    {
        $this->configureGraph(['enabled' => false]);
        Http::fake();

        try {
            $this->client()->sendMail($this->message());
            $this->fail('Expected a configuration failure.');
        } catch (GraphMailConfigurationException) {
        }

        Http::assertNothingSent();
    }

    /**
     * The values come from the environment, so a developer's own .env must not decide this test:
     * the file text is checked instead of the resolved config.
     */
    public function test_the_shipped_config_is_off_by_default_and_reads_the_documented_keys(): void
    {
        $source = file_get_contents(config_path('graph.php'));

        $this->assertStringContainsString("env('GRAPH_MAIL_ENABLED', false)", $source);
        foreach (['GRAPH_TENANT_ID', 'GRAPH_CLIENT_ID', 'GRAPH_CLIENT_SECRET', 'MAIL_GRAPH_MAILBOX'] as $key) {
            $this->assertStringContainsString("env('{$key}')", $source);
        }

        $this->assertSame('https://login.microsoftonline.com', config('graph.login_base'));
        $this->assertSame('https://graph.microsoft.com/v1.0', config('graph.graph_base'));
        $this->assertSame(10, config('graph.timeout'));
        $this->assertNotNull(config('graph.connect_timeout'));
    }
}

<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\GraphInboxReader;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * config/graph.php "inbound": strict parsing (a typo never turns anything on, and never turns
 * authentication off) and the reader's own guard.
 */
class InboundConfigTest extends TestCase
{
    use FakesGraph;

    /**
     * The config file evaluated again with the given environment, then the environment restored.
     *
     * @param  array<string, string|null>  $env
     * @return array<string, mixed>
     */
    private function inboundConfig(array $env = []): array
    {
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = getenv($key);
            $value === null ? putenv($key) : putenv("{$key}={$value}");
        }

        try {
            return (require config_path('graph.php'))['inbound'];
        } finally {
            foreach ($previous as $key => $value) {
                $value === false ? putenv($key) : putenv("{$key}={$value}");
            }
        }
    }

    public function test_the_defaults_are_off_and_conservative(): void
    {
        $this->assertSame([
            'enabled' => false,
            'folder' => 'inbox',
            'page_size' => 100,
            'max_pages' => 20,
            'max_messages_per_run' => 25,
            'overlap_minutes' => 60,
            'require_authentication' => true,
            'max_comments_per_sender_per_hour' => 20,
            'time_budget_seconds' => 200,
        ], $this->inboundConfig());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function enabledValues(): array
    {
        return [
            'off' => ['off', false], 'no' => ['no', false], 'disabled' => ['disabled', false], 'zero' => ['0', false],
            'false' => ['false', false], 'empty' => ['', false], 'space' => [' ', false], 'typo' => ['ture', false], 'two' => ['2', false],
            'true' => ['true', true], 'one' => ['1', true], 'on' => ['on', true], 'yes' => ['yes', true], 'TRUE' => ['TRUE', true],
        ];
    }

    #[DataProvider('enabledValues')]
    public function test_only_true_ish_values_enable_the_inbox(string $value, bool $expected): void
    {
        $this->assertSame($expected, $this->inboundConfig(['GRAPH_INBOUND_ENABLED' => $value])['enabled'], "[$value]");
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function authValues(): array
    {
        return [
            'false' => ['false', false], 'zero' => ['0', false], 'off' => ['off', false], 'no' => ['no', false],
            'empty' => ['', true], 'space' => [' ', true], 'typo' => ['flase', true], 'true' => ['true', true], 'one' => ['1', true], 'on' => ['on', true],
        ];
    }

    #[DataProvider('authValues')]
    public function test_authentication_is_dropped_only_by_an_explicit_false(string $value, bool $expected): void
    {
        $this->assertSame($expected, $this->inboundConfig(['GRAPH_INBOUND_REQUIRE_AUTH' => $value])['require_authentication'], "[$value]");
    }

    public function test_the_folder_comes_from_the_environment_and_an_empty_value_means_the_inbox(): void
    {
        $this->assertSame('AAMkAD=_-x', $this->inboundConfig(['GRAPH_INBOUND_FOLDER' => 'AAMkAD=_-x'])['folder']);
        $this->assertSame('inbox', $this->inboundConfig(['GRAPH_INBOUND_FOLDER' => ''])['folder']);
    }

    // --- the reader's guard ------------------------------------------------------

    public function test_is_enabled_follows_the_strict_boolean_and_makes_no_http_call(): void
    {
        $this->fakeInbox([], []);

        $this->configureInbox(['enabled' => false]);
        $this->assertFalse(app(GraphInboxReader::class)->isEnabled());

        $this->configureInbox(['enabled' => true]);
        $this->assertTrue(app(GraphInboxReader::class)->isEnabled());

        // Anything that is not the boolean true counts as off, even a truthy string that slipped into the config.
        foreach (['true', 1, 'on', null, []] as $value) {
            $this->configureInbox(['enabled' => $value]);
            $this->assertFalse(app(GraphInboxReader::class)->isEnabled(), var_export($value, true));
        }

        Http::assertNothingSent();
    }

    public function test_is_enabled_is_false_when_the_inbound_section_is_missing(): void
    {
        $this->configureGraph();
        config(['graph.inbound' => null]);

        $this->assertFalse(app(GraphInboxReader::class)->isEnabled());
    }
}

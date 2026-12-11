<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\GestionIaBridgeEvent;
use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use App\Support\GestionIa\BridgeEvents;
use App\Support\GestionIa\RequestFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Contract 1.5 (T2): `GET /api/v1/gestion-ia/bridge/changes`, the cheap route the hub's vigía polls. Bridge scope and
 * HTTPS as the other bridge routes; every cursor case (none, valid, malformed, unknown, ahead, pruned); the settle time;
 * capped counts; ETag and 304; its own limit of 10 a minute, separate from the 60 of the other bridge routes; and an
 * answer of counts and the cursor only. Invented data only.
 */
class GestionIaBridgeChangesApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://tracker.example.test/api/v1/gestion-ia/bridge';

    private const ZERO = ['marks' => 0, 'requests' => 0, 'answers' => 0, 'checks' => 0];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('gestion-ia-failed:127.0.0.1');
        config(['gestion_ia.require_https' => true]);
        $this->freezeSecond();

        [$this->token] = GestionIaToken::issueBridge('Puente del centro');
    }

    /** @param array<string, string> $headers */
    private function changes(?string $after = null, array $headers = [], ?string $token = null, bool $https = true): TestResponse
    {
        $query = $after === null ? '' : '?after='.rawurlencode($after);
        $url = ($https ? self::BASE : str_replace('https://', 'http://', self::BASE)).'/changes'.$query;

        return $this->withHeaders($headers + ['Accept' => 'application/json', 'Authorization' => 'Bearer '.($token ?? $this->token)])
            ->get($url, $https ? ['HTTPS' => 'on'] : []);
    }

    /** Writes events of these types now and returns the id of the last one. */
    private function happen(string ...$types): int
    {
        foreach ($types as $type) {
            DB::transaction(fn () => BridgeEvents::record($type));
        }

        return (int) GestionIaBridgeEvent::query()->max('id');
    }

    /** Past the settle time, so the events written so far count. */
    private function settle(): void
    {
        $this->travel(11)->seconds();
    }

    /**
     * @param  array<string, int>  $changes
     * @return array{cursor: string, reset: bool, changes: array<string, int>}
     */
    private function answer(int $cursor, bool $reset, array $changes = []): array
    {
        return ['cursor' => (string) $cursor, 'reset' => $reset, 'changes' => $changes + self::ZERO];
    }

    // ---- Access --------------------------------------------------------------------------------------------------------

    public function test_only_the_bridge_token_reaches_the_route(): void
    {
        [$project] = GestionIaToken::issueForApp(TrackedApp::factory()->create(['code' => 'APP-61']), 'Coordinador');

        $this->changes(token: $project)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->changes(token: 'trk_gia_nada')->assertStatus(401);
        $this->changes()->assertOk();
    }

    public function test_plain_http_is_refused_before_the_token_is_read(): void
    {
        $this->changes(https: false)->assertStatus(403)->assertJsonPath('error.code', 'https_required');
    }

    public function test_the_route_is_get_only(): void
    {
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->json('POST', self::BASE.'/changes', [], ['HTTPS' => 'on'])
            ->assertStatus(405);
    }

    // ---- The cursor ----------------------------------------------------------------------------------------------------

    public function test_an_empty_table_has_a_stable_cursor(): void
    {
        $this->changes()->assertOk()->assertExactJson($this->answer(0, true));
        $this->changes('0')->assertOk()->assertExactJson($this->answer(0, false));
    }

    public function test_without_after_the_current_cursor_comes_with_reset_and_zero_counts(): void
    {
        $last = $this->happen(BridgeEvents::MARKS, BridgeEvents::CHECKS);
        $this->settle();

        $this->changes()->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_a_valid_after_counts_each_type_since_it(): void
    {
        $first = $this->happen(BridgeEvents::MARKS);
        $last = $this->happen(BridgeEvents::MARKS, BridgeEvents::REQUESTS, BridgeEvents::REQUESTS, BridgeEvents::ANSWERS, BridgeEvents::CHECKS);
        $this->settle();

        $this->changes((string) $first)->assertOk()->assertExactJson($this->answer($last, false, [
            'marks' => 1, 'requests' => 2, 'answers' => 1, 'checks' => 1,
        ]));
    }

    public function test_the_current_cursor_answers_zero_counts(): void
    {
        $last = $this->happen(BridgeEvents::REQUESTS);
        $this->settle();

        $this->changes((string) $last)->assertOk()->assertExactJson($this->answer($last, false));
    }

    public function test_an_event_counts_only_after_the_settle_time(): void
    {
        $first = $this->happen(BridgeEvents::MARKS);
        $this->settle();
        $second = $this->happen(BridgeEvents::ANSWERS);

        $this->changes((string) $first)->assertOk()->assertExactJson($this->answer($first, false));

        // 10 seconds: a change 9 seconds old does not count yet; at 10 it does.
        $this->travel(9)->seconds();
        $this->changes((string) $first)->assertOk()->assertExactJson($this->answer($first, false));

        $this->travel(1)->seconds();
        $this->changes((string) $first)->assertOk()->assertExactJson($this->answer($second, false, ['answers' => 1]));
    }

    public function test_an_event_committed_late_with_a_lower_id_is_not_skipped(): void
    {
        $start = $this->happen(BridgeEvents::MARKS);
        $this->settle();

        // A slow transaction took id N+1 a moment before a quick one took N+2, and commits after the quick one is visible.
        DB::table('gestion_ia_bridge_events')->insert(['type' => BridgeEvents::CHECKS, 'created_at' => now()]);
        $this->travel(4)->seconds();
        DB::table('gestion_ia_bridge_events')->insert(['type' => BridgeEvents::ANSWERS, 'created_at' => now()]);
        $this->travel(7)->seconds();

        // Only the slow one is old enough: the cursor stops there, the quick one waits for the next call.
        $this->changes((string) $start)->assertOk()->assertExactJson($this->answer($start + 1, false, ['checks' => 1]));
        $this->settle();
        $this->changes((string) ($start + 1))->assertOk()->assertExactJson($this->answer($start + 2, false, ['answers' => 1]));
    }

    /** @return array<string, array{0: string}> */
    public static function malformedCursors(): array
    {
        return [
            'letters' => ['abc'],
            'negative' => ['-1'],
            'leading zero' => ['01'],
            'empty' => [''],
            'decimal' => ['1.5'],
            'inner space' => ['1 2'],
            'plus sign' => ['+1'],
            'too long' => ['1234567890123456789'],
            'a date' => ['2026-12-11T10:00:00Z'],
        ];
    }

    #[DataProvider('malformedCursors')]
    public function test_a_malformed_after_resets_to_the_current_cursor(string $after): void
    {
        $last = $this->happen(BridgeEvents::MARKS, BridgeEvents::REQUESTS);
        $this->settle();

        $this->changes($after)->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_an_after_given_as_a_list_resets(): void
    {
        $last = $this->happen(BridgeEvents::MARKS);
        $this->settle();

        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->get(self::BASE.'/changes?after[]=1', ['HTTPS' => 'on'])
            ->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_an_after_ahead_of_the_current_cursor_resets(): void
    {
        $last = $this->happen(BridgeEvents::MARKS);
        $this->settle();

        $this->changes((string) ($last + 1))->assertOk()->assertExactJson($this->answer($last, true));
        $this->changes('999999999')->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_an_unknown_after_resets(): void
    {
        $first = $this->happen(BridgeEvents::MARKS);
        $gap = $this->happen(BridgeEvents::REQUESTS);
        $last = $this->happen(BridgeEvents::CHECKS);
        $this->settle();
        // An id that was never handed out: a rolled-back insert leaves such a gap in the ids.
        DB::table('gestion_ia_bridge_events')->where('id', $gap)->delete();

        $this->changes((string) $gap)->assertOk()->assertExactJson($this->answer($last, true));
        $this->changes((string) $first)->assertOk()->assertExactJson($this->answer($last, false, ['checks' => 1]));
    }

    public function test_an_after_older_than_the_retention_resets(): void
    {
        $old = $this->happen(BridgeEvents::MARKS);
        $this->happen(BridgeEvents::MARKS);
        $this->travel(31)->days();
        $last = $this->happen(BridgeEvents::REQUESTS);
        $this->settle();
        BridgeEvents::prune();

        $this->changes((string) $old)->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_the_anchor_below_the_oldest_kept_event_stays_valid(): void
    {
        $this->happen(BridgeEvents::MARKS);
        $anchor = $this->happen(BridgeEvents::MARKS);
        $this->travel(31)->days();
        $last = $this->happen(BridgeEvents::REQUESTS);
        BridgeEvents::prune();

        // Within the settle time the newest event does not count yet; the cursor stays just below it.
        $this->changes()->assertOk()->assertExactJson($this->answer($anchor, true));
        $this->settle();
        $this->changes((string) $anchor)->assertOk()->assertExactJson($this->answer($last, false, ['requests' => 1]));
    }

    public function test_each_count_is_capped_at_1000(): void
    {
        $start = $this->happen(BridgeEvents::MARKS);
        DB::table('gestion_ia_bridge_events')->insert(array_fill(0, 1005, ['type' => BridgeEvents::REQUESTS, 'created_at' => now()]));
        $last = $this->happen(BridgeEvents::CHECKS);
        $this->settle();

        $this->changes((string) $start)->assertOk()->assertExactJson($this->answer($last, false, ['requests' => 1000, 'checks' => 1]));
    }

    // ---- ETag ----------------------------------------------------------------------------------------------------------

    public function test_the_etag_is_the_quoted_cursor(): void
    {
        $last = $this->happen(BridgeEvents::MARKS);
        $this->settle();

        $response = $this->changes((string) $last)->assertOk()->assertHeader('ETag', '"'.$last.'"');
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->changes()->assertOk()->assertHeader('ETag', '"'.$last.'"');
    }

    public function test_a_matching_if_none_match_gets_304_without_a_body(): void
    {
        $last = $this->happen(BridgeEvents::MARKS);
        $this->settle();

        $response = $this->changes((string) $last, ['If-None-Match' => '"'.$last.'"'])->assertStatus(304)->assertHeader('ETag', '"'.$last.'"');
        $this->assertSame('', $response->getContent());
    }

    /** @return array<string, array{0: string}> */
    public static function resettingCursors(): array
    {
        return [
            'malformed' => ['abc'],
            'unknown' => ['unknown'],
            'ahead' => ['ahead'],
        ];
    }

    #[DataProvider('resettingCursors')]
    public function test_a_reset_is_never_a_304_even_when_the_etag_matches(string $case): void
    {
        $this->happen(BridgeEvents::MARKS);
        $gap = $this->happen(BridgeEvents::REQUESTS);
        $last = $this->happen(BridgeEvents::CHECKS);
        $this->settle();
        DB::table('gestion_ia_bridge_events')->where('id', $gap)->delete();
        $after = match ($case) {
            'unknown' => (string) $gap,
            'ahead' => (string) ($last + 1),
            default => $case,
        };

        $this->changes($after, ['If-None-Match' => '"'.$last.'"'])->assertOk()
            ->assertHeader('ETag', '"'.$last.'"')
            ->assertExactJson($this->answer($last, true));

        // Without `after` the answer is a reset too: the hub must run every bridge once, whatever ETag it holds.
        $this->changes(null, ['If-None-Match' => '"'.$last.'"'])->assertOk()->assertExactJson($this->answer($last, true));
    }

    public function test_a_stale_if_none_match_gets_the_counts(): void
    {
        $first = $this->happen(BridgeEvents::MARKS);
        $last = $this->happen(BridgeEvents::ANSWERS);
        $this->settle();

        $this->changes((string) $first, ['If-None-Match' => '"'.$first.'"'])->assertOk()
            ->assertExactJson($this->answer($last, false, ['answers' => 1]));
    }

    // ---- Limits --------------------------------------------------------------------------------------------------------

    public function test_the_route_has_its_own_limit_of_10_a_minute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->changes('0')->assertOk();
        }

        $this->changes('0')->assertStatus(429)->assertHeader('Retry-After')
            ->assertExactJson(['error' => ['code' => 'too_many_requests', 'message' => 'Too many requests. Try again later.']]);

        // The other bridge routes keep their own 60 a minute.
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->get(self::BASE.'/tasks/marks', ['HTTPS' => 'on'])->assertOk();

        $this->travel(61)->seconds();
        $this->changes('0')->assertOk();
    }

    public function test_the_other_bridge_routes_do_not_spend_the_changes_limit(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
                ->get(self::BASE.'/tasks/marks', ['HTTPS' => 'on'])->assertOk();
        }
        $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token])
            ->get(self::BASE.'/tasks/marks', ['HTTPS' => 'on'])->assertStatus(429);

        $this->changes('0')->assertOk();
    }

    public function test_the_limit_comes_from_the_config(): void
    {
        config(['gestion_ia.bridge_changes.per_minute' => 2]);

        $this->changes('0')->assertOk();
        $this->changes('0')->assertOk();
        $this->changes('0')->assertStatus(429);
    }

    // ---- Privacy -------------------------------------------------------------------------------------------------------

    public function test_the_answer_carries_counts_and_the_cursor_only(): void
    {
        $request = AppRequest::factory()->for(TrackedApp::factory()->create(['code' => 'APP-61']), 'app')
            ->status(AppRequest::STATUS_TO_APPROVE)->create(['title' => 'Título privado de la solicitud', 'requester_name' => 'Persona Inventada']);
        DB::transaction(fn () => RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER));
        $this->settle();

        $response = $this->changes('0')->assertOk();
        $body = (string) $response->getContent();

        $this->assertSame(['cursor', 'reset', 'changes'], array_keys($response->json()));
        $this->assertSame(['marks', 'requests', 'answers', 'checks'], array_keys($response->json('changes')));
        $this->assertSame(1, $response->json('changes.requests'));
        foreach (['Título privado', 'Persona Inventada', $request->ref, 'APP-61', '@'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    public function test_the_route_starts_no_session(): void
    {
        $this->changes('0')->assertOk()->assertCookieMissing(config('session.cookie'));
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditTimeline;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Panel API end to end: the token, the HTTPS rule, the scope (one app), idempotent create, filters, complete and
 * reopen, the picture rules, the audit entries and the limits. Invented token and app code only.
 */
class PanelApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'trk_invented-token-for-tests-only';

    private const BASE = 'https://tracker.example.test/api/v1/panel';

    private TrackedApp $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        RateLimiter::clear('panel-api-failed:127.0.0.1');

        $this->panel = TrackedApp::factory()->create(['code' => 'APP-77', 'name' => 'Panel Consolidado']);
        config([
            'panel_api.app_code' => 'APP-77',
            'panel_api.token_hash' => hash('sha256', self::TOKEN),
            'panel_api.require_https' => true,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function api(string $method, string $path, array $data = [], ?string $token = self::TOKEN): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->withHeaders($headers)->json($method, self::BASE.$path, $data, ['HTTPS' => 'on']);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->image('captura.png', 40, 30);
    }

    /** @return array<string, mixed> */
    private function payload(string $ref = 'e10', array $extra = []): array
    {
        return array_merge(['ref' => $ref, 'kind' => 'novedad', 'title' => 'Move the logo outside the boxes', 'details' => 'See the screenshot.'], $extra);
    }

    /** Create through multipart so a file can travel with the fields. */
    private function createWithImage(string $ref, UploadedFile $file): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.self::TOKEN])
            ->post(self::BASE.'/items', array_merge($this->payload($ref), ['image' => $file]), ['HTTPS' => 'on']);
    }

    private function attachImage(string $ref, mixed $file): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.self::TOKEN])
            ->post(self::BASE.'/items/'.$ref.'/image', ['image' => $file], ['HTTPS' => 'on']);
    }

    private function stored(): Correction
    {
        return $this->panel->corrections()->where('external_ref', 'E10')->firstOrFail();
    }

    /** The audit events of the Panel's corrections, oldest first (the app's own `created` entry is left out). */
    private function events(): array
    {
        return AuditEntry::query()->where('auditable_type', (new Correction)->getMorphClass())->orderBy('id')->pluck('event')->all();
    }

    // --- authentication, HTTPS, scope -------------------------------------------------------------------------

    public function test_it_refuses_a_missing_wrong_or_disabled_token_with_the_same_answer(): void
    {
        $this->api('GET', '/items', token: null)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->api('GET', '/items', token: 'trk_wrong')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        config(['panel_api.token_hash' => '']);
        $this->api('GET', '/items')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        config(['panel_api.token_hash' => hash('sha256', self::TOKEN), 'panel_api.app_code' => 'APP-NOPE']);
        $this->api('GET', '/items')->assertStatus(401);
    }

    public function test_the_token_in_the_query_string_or_body_is_ignored(): void
    {
        $this->getJson(self::BASE.'/items?token='.self::TOKEN, ['HTTPS' => 'on'])->assertStatus(401);
        $this->postJson(self::BASE.'/items', $this->payload() + ['token' => self::TOKEN], ['HTTPS' => 'on'])->assertStatus(401);
    }

    public function test_it_refuses_a_request_that_did_not_come_over_https_before_reading_the_token(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json'])
            ->getJson('http://tracker.example.test/api/v1/panel/items')
            ->assertStatus(403)->assertJsonPath('error.code', 'https_required');

        $this->assertSame(0, Correction::query()->count());
    }

    public function test_failed_token_checks_are_limited_per_client_address(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->api('GET', '/items', token: 'trk_wrong')->assertStatus(401);
        }

        $this->api('GET', '/items', token: 'trk_wrong')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
        // Only failures are blocked: the Panel's valid token still gets in from a spoiled address.
        $this->api('GET', '/items')->assertOk();
    }

    public function test_a_wrong_method_answers_in_the_api_shape(): void
    {
        $this->api('GET', '/items/E10/complete')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
    }

    public function test_calls_with_the_token_are_limited_per_minute(): void
    {
        config(['panel_api.rate_per_minute' => 3]);
        RateLimiter::clear('panel-api-token:'.hash('sha256', hash('sha256', self::TOKEN)));

        for ($i = 0; $i < 3; $i++) {
            $this->api('GET', '/items')->assertOk();
        }

        $this->api('GET', '/items')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_it_only_touches_the_configured_app(): void
    {
        $other = TrackedApp::factory()->create(['code' => 'APP-88']);
        $foreign = Correction::factory()->for($other, 'app')->create(['external_ref' => 'E10', 'description' => 'Not yours']);
        $web = Correction::factory()->for($this->panel, 'app')->create(['description' => 'Made on the web']);

        // The same reference in another app is invisible, and creating it here does not collide with it.
        $this->api('GET', '/items/E10')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $this->api('POST', '/items/E10/complete', ['note' => 'v1'])->assertStatus(404);
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $list = $this->api('GET', '/items')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$web->id, $this->stored()->id], array_column($list, 'id'));
        $this->assertSame('pending', $foreign->fresh()->status);
        $this->assertNull(collect($list)->firstWhere('id', $web->id)['ref']);
    }

    public function test_an_item_made_on_the_web_cannot_be_reached_by_reference(): void
    {
        Correction::factory()->for($this->panel, 'app')->create(['description' => 'Made on the web']);

        $this->api('POST', '/items/1/complete', ['note' => 'v1'])->assertStatus(404);
        $this->api('GET', '/items/not%20a%20ref')->assertStatus(404);
    }

    public function test_the_web_routes_are_not_reachable_with_the_token(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN])
            ->post('/apps/APP-77/correcciones', ['description' => 'x'])->assertRedirect();
        $this->assertSame(0, Correction::query()->count());
    }

    // --- create, idempotency, validation ---------------------------------------------------------------------

    public function test_it_creates_an_item_and_reads_it_back(): void
    {
        $response = $this->api('POST', '/items', $this->payload())->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('data.ref', 'E10')
            ->assertJsonPath('data.kind', 'novedad')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.title', 'Move the logo outside the boxes')
            ->assertJsonPath('data.details', 'See the screenshot.')
            ->assertJsonPath('data.has_image', false);

        $item = $this->stored();
        $this->assertSame($this->panel->id, $item->app_id);
        $this->assertNull($item->created_by_user_id);
        $this->assertSame("Move the logo outside the boxes\n\nSee the screenshot.", $item->description);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $response->json('data.created_at'));
        $this->api('GET', '/items/e10')->assertOk()->assertJsonPath('data.id', $item->id);
    }

    public function test_kind_defaults_to_a_correction_and_details_are_optional(): void
    {
        $this->api('POST', '/items', ['ref' => 'E11', 'title' => 'Fix the total'])->assertCreated()
            ->assertJsonPath('data.kind', 'correccion')->assertJsonPath('data.details', null);
    }

    public function test_creating_the_same_reference_twice_does_not_duplicate(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();
        $this->api('POST', '/items', $this->payload('E10'))->assertOk()->assertJsonPath('created', false);

        $this->assertSame(1, $this->panel->corrections()->where('external_ref', 'E10')->count());
        $this->assertSame(['created'], $this->events());
    }

    public function test_the_same_reference_with_another_kind_or_text_is_a_conflict(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $this->api('POST', '/items', $this->payload('E10', ['kind' => 'correccion']))->assertStatus(409)->assertJsonPath('error.code', 'reference_conflict');
        $this->api('POST', '/items', $this->payload('E10', ['title' => 'Other']))->assertStatus(409);
        $this->assertSame('novedad', $this->stored()->kind);
    }

    public function test_a_replay_does_not_change_the_picture(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $this->createWithImage('E10', $this->png())->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.has_image', false);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_database_refuses_a_second_item_with_the_same_reference_in_an_app(): void
    {
        $item = Correction::factory()->for($this->panel, 'app')->create([
            'external_ref' => 'E10', 'kind' => 'novedad', 'description' => "Move the logo outside the boxes\n\nSee the screenshot.",
        ]);

        // The insert below hits the unique key exactly as a concurrent request would.
        $second = new Correction(['description' => 'x']);
        $second->app_id = $this->panel->id;
        $second->external_ref = 'E10';
        $this->expectException(UniqueConstraintViolationException::class);
        $second->save();

        $this->assertSame($item->id, $this->stored()->id);
    }

    public function test_invalid_input_is_a_422_in_the_api_shape(): void
    {
        $bad = [
            'missing ref' => [['title' => 'x'], 'ref'],
            'bad ref' => [['ref' => 'E 10', 'title' => 'x'], 'ref'],
            'long ref' => [['ref' => str_repeat('A', 65), 'title' => 'x'], 'ref'],
            'missing title' => [['ref' => 'E1'], 'title'],
            'multiline title' => [['ref' => 'E1', 'title' => "a\nb"], 'title'],
            'long title' => [['ref' => 'E1', 'title' => str_repeat('a', 151)], 'title'],
            'bad kind' => [['ref' => 'E1', 'title' => 'x', 'kind' => 'bug'], 'kind'],
            'array title' => [['ref' => 'E1', 'title' => ['x']], 'title'],
            'too long together' => [['ref' => 'E1', 'title' => 'x', 'details' => str_repeat('a', 1000)], 'details'],
        ];

        foreach ($bad as $name => [$data, $field]) {
            $response = $this->api('POST', '/items', $data)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
            $this->assertArrayHasKey($field, $response->json('error.fields'), $name);
        }

        $this->assertSame(0, Correction::query()->count());
    }

    public function test_an_app_with_the_maximum_of_items_refuses_another(): void
    {
        Correction::factory()->count(200)->for($this->panel, 'app')->create();

        $this->api('POST', '/items', $this->payload())->assertStatus(422)->assertJsonPath('error.code', 'app_full');
        $this->assertSame(0, Correction::query()->whereNotNull('external_ref')->count());
    }

    // --- list -------------------------------------------------------------------------------------------------

    public function test_the_list_filters_by_status_kind_and_reference_and_pages(): void
    {
        $this->api('POST', '/items', $this->payload('E10'))->assertCreated();
        $this->api('POST', '/items', $this->payload('E11', ['kind' => 'correccion']))->assertCreated();
        $this->api('POST', '/items', $this->payload('E12'))->assertCreated();
        $this->api('POST', '/items/E12/complete', ['note' => 'v1'])->assertOk();

        $refs = fn (string $query) => array_column($this->api('GET', '/items?'.$query)->assertOk()->json('data'), 'ref');

        $this->assertSame(['E10', 'E11', 'E12'], $refs(''));
        $this->assertSame(['E10', 'E11'], $refs('status=pending'));
        $this->assertSame(['E12'], $refs('status=done'));
        $this->assertSame(['E10', 'E12'], $refs('kind=novedad'));
        $this->assertSame(['E10'], $refs('kind=novedad&status=pending'));
        $this->assertSame(['E11'], $refs('ref=e11'));
        $this->assertSame(['E11'], $refs('per_page=1&page=2'));
        $this->api('GET', '/items?per_page=2')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 2);
        $this->api('GET', '/items?status=nope')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->api('GET', '/items?per_page=1000')->assertStatus(422);
    }

    // --- complete and reopen ----------------------------------------------------------------------------------

    public function test_it_completes_and_reopens_idempotently(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $this->api('POST', '/items/E10/complete', ['note' => 'release v1.4.2, commit abc1234'])->assertOk()
            ->assertJsonPath('changed', true)->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.completion_note', 'release v1.4.2, commit abc1234');
        $this->assertNotNull($this->stored()->completed_at);
        $this->assertNull($this->stored()->completed_by_user_id);

        // Second time: nothing changes, the first note stays.
        $this->api('POST', '/items/E10/complete', ['note' => 'other'])->assertOk()->assertJsonPath('changed', false)
            ->assertJsonPath('data.completion_note', 'release v1.4.2, commit abc1234');

        $this->api('POST', '/items/E10/reopen')->assertOk()->assertJsonPath('changed', true)
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.completion_note', null)->assertJsonPath('data.completed_at', null);
        $this->api('POST', '/items/E10/reopen')->assertOk()->assertJsonPath('changed', false);

        $this->assertSame(['created', 'completed', 'reopened'], $this->events());
    }

    public function test_completing_needs_a_short_note(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $this->api('POST', '/items/E10/complete')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->api('POST', '/items/E10/complete', ['note' => str_repeat('a', 501)])->assertStatus(422);
        $this->assertSame('pending', $this->stored()->status);
    }

    // --- pictures ---------------------------------------------------------------------------------------------

    public function test_it_creates_an_item_with_a_picture_on_the_private_disk(): void
    {
        $this->createWithImage('E10', $this->png())->assertCreated()->assertJsonPath('data.has_image', true);

        $item = $this->stored();
        $this->assertSame('image/png', $item->image_mime);
        $this->assertMatchesRegularExpression('#^corrections/'.$this->panel->id.'/[0-9a-f]{40}\.png$#', (string) $item->image_path);
        Storage::disk('local')->assertExists((string) $item->image_path);
        $this->assertStringNotContainsString('captura', (string) $item->image_path);
        // The API never serves the file or its path.
        $this->assertStringNotContainsString('corrections/', (string) json_encode($this->api('GET', '/items/E10')->json()));
    }

    public function test_it_adds_replaces_and_audits_a_picture_later(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();

        $this->attachImage('E10', $this->png())->assertOk()->assertJsonPath('data.has_image', true);
        $first = (string) $this->stored()->image_path;
        $this->attachImage('E10', $this->png())->assertOk();

        $this->assertNotSame($first, (string) $this->stored()->image_path);
        Storage::disk('local')->assertMissing($first);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(['created', 'image_added', 'image_replaced'], $this->events());
    }

    public function test_it_refuses_what_the_web_refuses_and_leaves_no_file(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';
        $bad = [
            'svg named png' => UploadedFile::fake()->createWithContent('a.png', $svg),
            'text named png' => UploadedFile::fake()->createWithContent('a.png', 'not an image'),
            'gif' => UploadedFile::fake()->createWithContent('a.gif', base64_decode('R0lGODlhAQABAAAAACw=')),
            'too big' => UploadedFile::fake()->createWithContent('a.png', str_repeat('a', CorrectionImageStore::MAX_BYTES + 1)),
        ];

        foreach ($bad as $name => $file) {
            $response = $this->createWithImage('E-'.strlen($name), $file)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
            $this->assertArrayHasKey('image', $response->json('error.fields'), $name);
        }

        $this->assertSame(0, Correction::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->api('POST', '/items', $this->payload())->assertCreated();
        $this->attachImage('E10', null)->assertStatus(422)->assertJsonPath('error.fields.image.0', CorrectionImageStore::MESSAGE_MISSING);
        $this->attachImage('E10', $bad['svg named png'])->assertStatus(422);
        $this->assertFalse($this->stored()->hasImage());
    }

    public function test_a_done_item_refuses_a_picture_until_it_is_reopened(): void
    {
        $this->api('POST', '/items', $this->payload())->assertCreated();
        $this->api('POST', '/items/E10/complete', ['note' => 'v1'])->assertOk();

        $this->attachImage('E10', $this->png())->assertStatus(409)->assertJsonPath('error.code', 'item_done');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->api('POST', '/items/E10/reopen')->assertOk();
        $this->attachImage('E10', $this->png())->assertOk();
    }

    // --- audit ------------------------------------------------------------------------------------------------

    public function test_every_write_is_audited_with_the_panel_as_actor(): void
    {
        $this->createWithImage('E10', $this->png())->assertCreated();
        $this->api('POST', '/items/E10/complete', ['note' => 'release v1.4.2, commit abc1234'])->assertOk();
        $this->api('POST', '/items/E10/reopen')->assertOk();

        $entries = AuditEntry::query()->where('auditable_type', (new Correction)->getMorphClass())->orderBy('id')->get();
        $this->assertCount(3, $entries);

        foreach ($entries as $entry) {
            $this->assertSame(AuditContext::API, $entry->channel);
            $this->assertNull($entry->user_id);
            $this->assertSame('Panel (coordinador)', $entry->actor_label);
            $this->assertSame('E10', ($entry->new_values['external_ref'] ?? $entry->old_values['external_ref'] ?? null));
        }

        $this->assertSame('release v1.4.2, commit abc1234', $entries[1]->new_values['note']);
        $this->assertTrue($entries[0]->new_values['image']);
        $this->assertSame('Panel (coordinador)', AuditTimeline::forApp($this->panel)['entries'][0]['actor']);
    }

    public function test_the_token_never_reaches_the_audit_log_or_the_responses(): void
    {
        $response = $this->api('POST', '/items', $this->payload())->assertCreated();
        $this->api('POST', '/items/E10/complete', ['note' => 'v1'])->assertOk();

        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertStringNotContainsString(hash('sha256', self::TOKEN), json_encode(AuditEntry::query()->get()->toArray()));
    }

    public function test_a_web_change_keeps_the_web_channel_and_no_label(): void
    {
        $item = Correction::factory()->for($this->panel, 'app')->create();
        $item->complete(null);

        $entry = AuditEntry::query()->where('event', 'completed')->firstOrFail();
        $this->assertNull($entry->actor_label);
        $this->assertNotSame(AuditContext::API, $entry->channel);
    }

    public function test_the_token_command_prints_a_token_and_the_hash_that_matches_it(): void
    {
        $this->assertSame(0, Artisan::call('panel-api:token'));

        $output = Artisan::output();
        preg_match('/: (trk_[A-Za-z0-9_-]{60,})/', $output, $token);
        preg_match('/PANEL_API_TOKEN_HASH=([a-f0-9]{64})/', $output, $hash);

        $this->assertSame(hash('sha256', $token[1]), $hash[1]);
    }
}

<?php

namespace Tests\Feature\Mail;

use App\Actions\SetAppPriority;
use App\Enums\UserRole;
use App\Mail\Reply\ReplyToken;
use App\Models\Company;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Feature\Tracker\TrackerSaveTest;
use Tests\Support\FakesGraph;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * The new-app e-mail is part of the transaction that creates the app, and the real queue
 * delivers it only after that transaction commits.
 *
 * DatabaseMigrations (no wrapping test transaction) makes the transaction opened by the
 * controller or by the test the outermost one, as in production. The `database` queue lets the
 * tests count queued jobs; the end-to-end tests switch to `sync` to run them.
 */
class NewAppTransactionTest extends TestCase
{
    use DatabaseMigrations;
    use FakesGraph;
    use FakesViteManifest;
    use SignsInWithIdentity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        config(['app.url' => 'https://tracker.example.test', 'queue.default' => 'database']);

        foreach (['elena.ramos@segurex.com', 'jorge.cano@segurex.com'] as $email) {
            NotificationRecipient::factory()->create(['email' => $email, 'kind' => 'new_app', 'active' => true]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function signInAdmin(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex']);
        $this->signIn(User::factory()->for($company)->create(['role' => UserRole::Admin]), $company);
    }

    public function test_a_rolled_back_creation_leaves_no_rows_and_no_jobs(): void
    {
        try {
            DB::transaction(function (): void {
                TrackedApp::factory()->create(['code' => 'APP-05']);

                $this->assertSame(2, OutboundEmail::query()->count());
                $this->assertSame(0, DB::table('jobs')->count(), 'Nothing may be queued before the commit.');

                throw new RuntimeException('the caller failed after creating the app');
            });
            $this->fail('The failure must propagate.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, TrackedApp::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_creation_that_fails_after_the_model_save_in_the_controller_leaves_nothing(): void
    {
        $this->signInAdmin();
        $this->mock(SetAppPriority::class, function (MockInterface $mock): void {
            $mock->shouldReceive('handle')->andThrow(ValidationException::withMessages(['priority_rank' => 'taken']));
        });

        $this->post(route('apps.store'), TrackerSaveTest::payload(['priority_rank' => '2']))->assertSessionHasErrors('priority_rank');

        $this->assertSame(0, TrackedApp::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_committed_creation_queues_one_job_per_recipient_after_the_commit(): void
    {
        $this->signInAdmin();

        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect();

        $this->assertSame(1, TrackedApp::query()->count());
        $this->assertSame(2, OutboundEmail::query()->count());
        $this->assertSame(2, DB::table('jobs')->count());
    }

    public function test_while_graph_is_disabled_the_rows_wait_and_nothing_is_sent(): void
    {
        config(['queue.default' => 'sync', 'graph.enabled' => false]);
        Http::fake();

        TrackedApp::factory()->create(['code' => 'APP-05']);

        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_PENDING)->count());
        Http::assertNothingSent();
    }

    public function test_with_graph_enabled_the_sender_posts_one_send_mail_per_recipient(): void
    {
        config(['queue.default' => 'sync']);
        $this->configureGraph();
        $this->fakeGraph([Http::response($this->tokenBody())], [Http::response('', 202), Http::response('', 202)]);

        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);

        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->count());
        $sends = $this->recordedTo(self::GRAPH_SEND_URL);
        $this->assertCount(2, $sends);
        $addresses = array_map(fn ($request) => $request->data()['message']['toRecipients'][0]['emailAddress']['address'], $sends);
        sort($addresses);
        $this->assertSame(['elena.ramos@segurex.com', 'jorge.cano@segurex.com'], $addresses);
        foreach ($sends as $request) {
            $message = $request->data()['message'];
            $recipient = $message['toRecipients'][0]['emailAddress']['address'];
            $this->assertSame('Nueva aplicación APP-05 · Gestor Cartera '.ReplyToken::tag($app, $recipient), $message['subject']);
            $this->assertSame('HTML', $message['body']['contentType']);
            $this->assertStringContainsString('/apps/APP-05', $message['body']['content']);
            $this->assertSame('app:'.$app->id, OutboundEmail::query()->first()->dedupe_key);
            $this->assertSame([
                ['name' => 'X-Tracker-Kind', 'value' => 'new_app'],
                ['name' => 'X-Tracker-App', 'value' => 'APP-05'],
            ], $message['internetMessageHeaders']);
        }
    }
}

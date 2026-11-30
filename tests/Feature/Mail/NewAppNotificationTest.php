<?php

namespace Tests\Feature\Mail;

use App\Enums\UserRole;
use App\Jobs\SendOutboundEmail;
use App\Mail\NewApp\NewAppNotifier;
use App\Mail\Reply\ReplyToken;
use App\Models\Comment;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Database\Seeders\TrackedAppSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Tracker\TrackerSaveTest;
use Tests\Feature\Tracker\TrackerTestCase;
use Tests\Support\FakesGraph;

/**
 * The producer: creating an app queues one e-mail per active "new_app" recipient, in the same
 * transaction as the app. (Rolled-back creations and the real queue are in NewAppTransactionTest.)
 */
class NewAppNotificationTest extends TrackerTestCase
{
    use FakesGraph;

    private const APP_URL = 'https://tracker.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
        Queue::fake();
    }

    private function recipients(string ...$emails): void
    {
        foreach ($emails as $email) {
            NotificationRecipient::factory()->create(['email' => $email, 'kind' => NotificationRecipient::KIND_NEW_APP, 'active' => true]);
        }
    }

    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    /**
     * @return list<string>
     */
    private function queuedRecipients(): array
    {
        return OutboundEmail::query()->orderBy('recipient')->pluck('recipient')->all();
    }

    public function test_creating_an_app_queues_one_email_per_active_recipient(): void
    {
        $this->recipients('elena.ramos@segurex.com', 'jorge.cano@segurex.com');

        $app = $this->makeApp();

        $this->assertSame(['elena.ramos@segurex.com', 'jorge.cano@segurex.com'], $this->queuedRecipients());
        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame('new_app', $row->kind);
            $this->assertSame('app:'.$app->id, $row->dedupe_key);
            $this->assertSame('Nueva aplicación APP-05 · Gestor Cartera '.ReplyToken::tag($app, $row->recipient), $row->subject);
            $this->assertSame(['X-Tracker-Kind' => 'new_app', 'X-Tracker-App' => 'APP-05'], $row->headers);
            $this->assertSame(OutboundEmail::STATUS_PENDING, $row->status);
            $this->assertStringContainsString('Nueva aplicación registrada', $row->body_html);
        }
        Queue::assertPushed(SendOutboundEmail::class, 2);
    }

    /**
     * @return array<string, array{0: UserRole}>
     */
    public static function creators(): array
    {
        return ['admin' => [UserRole::Admin], 'gerencia' => [UserRole::Gerencia]];
    }

    #[DataProvider('creators')]
    public function test_creating_an_app_through_the_form_queues_the_emails(UserRole $role): void
    {
        $this->recipients('elena.ramos@segurex.com', 'jorge.cano@segurex.com');
        $user = $this->signInAs($role);
        $user->forceFill(['name' => 'Ana Pérez', 'email' => 'ana.secreta@segurex.com'])->save();

        $this->post(route('apps.store'), TrackerSaveTest::payload(['code' => 'APP-90', 'name' => 'Nueva app']))->assertRedirect();

        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame(2, OutboundEmail::query()->count());
        $row = OutboundEmail::query()->firstOrFail();
        $this->assertSame('app:'.$app->id, $row->dedupe_key);
        $this->assertSame('Nueva aplicación APP-90 · Nueva app '.ReplyToken::tag($app, $row->recipient), $row->subject);
        $this->assertStringContainsString('Creada por Ana Pérez', $row->body_html);
        $this->assertStringNotContainsString('ana.secreta@segurex.com', $row->body_html);
        $this->assertStringContainsString('href="'.self::APP_URL.'/apps/APP-90"', $row->body_html);
    }

    public function test_the_link_ignores_the_host_header_of_the_request(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $this->signInAs(UserRole::Admin);

        $this->withServerVariables(['HTTP_HOST' => 'evil.example.test'])
            ->post(route('apps.store'), TrackerSaveTest::payload())
            ->assertRedirect();

        $html = OutboundEmail::query()->sole()->body_html;
        $this->assertStringNotContainsString('evil.example.test', $html);
        $this->assertStringContainsString(self::APP_URL.'/apps/APP-90', $html);
    }

    public function test_a_hostile_actor_name_is_escaped_in_the_stored_body(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $user = $this->signInAs(UserRole::Admin);
        $user->forceFill(['name' => '<script>alert(1)</script>'])->save();

        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect();

        $html = OutboundEmail::query()->sole()->body_html;
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_an_app_created_without_a_signed_in_user_is_created_by_the_system(): void
    {
        $this->recipients('elena.ramos@segurex.com');

        $this->makeApp();

        $this->assertStringContainsString('Creada por Sistema', OutboundEmail::query()->sole()->body_html);
    }

    public function test_inactive_recipients_and_the_other_kind_get_nothing(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        NotificationRecipient::factory()->create(['email' => 'off@segurex.com', 'kind' => 'new_app', 'active' => false]);
        NotificationRecipient::factory()->create(['email' => 'digest@segurex.com', 'kind' => 'daily_digest', 'active' => true]);

        $this->makeApp();

        $this->assertSame(['elena.ramos@segurex.com'], $this->queuedRecipients());
    }

    public function test_no_recipients_means_no_rows_and_no_jobs(): void
    {
        $this->makeApp();

        $this->assertSame(0, OutboundEmail::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_updates_deletes_and_comments_queue_nothing(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $app = $this->makeApp();
        OutboundEmail::query()->delete();
        Queue::fake();

        $app->forceFill(['name' => 'Renombrada', 'progress' => 90])->save();
        Comment::factory()->create(['app_id' => $app->id]);
        $app->delete();

        $this->assertSame(0, OutboundEmail::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_silent_seeder_queues_nothing(): void
    {
        $this->recipients('elena.ramos@segurex.com');

        $this->seed(TrackedAppSeeder::class);

        $this->assertGreaterThan(0, TrackedApp::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_typo_in_a_recipient_does_not_break_the_creation(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        NotificationRecipient::factory()->create(['email' => 'jorge.cano@segurex', 'kind' => 'new_app', 'active' => true]);
        NotificationRecipient::factory()->create(['email' => 'not an address', 'kind' => 'new_app', 'active' => true]);
        $logs = $this->captureLogs();

        $app = $this->makeApp();

        $this->assertModelExists($app);
        $this->assertSame(['elena.ramos@segurex.com'], $this->queuedRecipients());
        $warnings = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'warning')));
        $this->assertCount(1, $warnings);
        $this->assertStringNotContainsString('not an address', $warnings[0]);
    }

    public function test_running_the_producer_again_for_the_same_app_creates_no_duplicates(): void
    {
        $this->recipients('elena.ramos@segurex.com', 'jorge.cano@segurex.com');
        $app = $this->makeApp();

        $second = app(NewAppNotifier::class)->notify($app);

        $this->assertSame([], $second);
        $this->assertSame(2, OutboundEmail::query()->count());
        Queue::assertPushed(SendOutboundEmail::class, 2);
    }

    public function test_a_rendering_failure_never_blocks_creating_the_app(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        View::composer('emails.new-app', fn () => throw new RuntimeException('template exploded'));
        $logs = $this->captureLogs();

        $app = $this->makeApp();

        $this->assertModelExists($app);
        $this->assertSame(0, OutboundEmail::query()->count());
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('RuntimeException', $errors[0]);
        $this->assertStringContainsString('template exploded', $errors[0]);
        $this->assertStringContainsString('NewAppNotificationTest.php', $errors[0]);
        $this->assertStringNotContainsString('elena.ramos', $errors[0]);
    }

    public function test_a_long_error_message_is_cut_to_200_characters_in_the_log(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        View::composer('emails.new-app', fn () => throw new RuntimeException('x'.str_repeat('y', 500)));
        $logs = $this->captureLogs();

        $this->makeApp();

        $this->assertStringNotContainsString(str_repeat('y', 201), $logs->getArrayCopy()[0]);
        $this->assertStringContainsString(str_repeat('y', 150), $logs->getArrayCopy()[0]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function undeliverableBases(): array
    {
        return [
            'empty' => [''],
            'localhost' => ['https://localhost'],
            'localhost with port' => ['https://localhost:8000'],
            'loopback v4' => ['https://127.0.0.1'],
            'loopback v6' => ['https://[::1]'],
            'any address' => ['https://0.0.0.0'],
            'a .localhost name' => ['https://tracker.localhost'],
            'a .test name' => ['https://tracker.test'],
            'upper case .TEST' => ['https://Tracker.TEST'],
            'plain http' => ['http://tracker.example.com'],
            'no scheme' => ['tracker.example.com'],
        ];
    }

    #[DataProvider('undeliverableBases')]
    public function test_in_production_an_unusable_app_url_skips_the_email_instead_of_freezing_dead_links(string $base): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $this->app['env'] = 'production';
        config(['app.url' => $base]);
        $logs = $this->captureLogs();

        $app = $this->makeApp();

        $this->assertModelExists($app);
        $this->assertSame(0, OutboundEmail::query()->count());
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('APP_URL', $errors[0]);
        $this->assertStringNotContainsString('elena.ramos', $errors[0]);
    }

    public function test_in_production_a_public_https_app_url_sends_the_email(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $this->app['env'] = 'production';
        config(['app.url' => 'https://apps.segurex.com']);

        $this->makeApp();

        $this->assertSame(1, OutboundEmail::query()->count());
        $this->assertStringContainsString('href="https://apps.segurex.com/apps/APP-05"', OutboundEmail::query()->sole()->body_html);
    }

    #[DataProvider('undeliverableBases')]
    public function test_outside_production_any_app_url_is_used_as_it_is(string $base): void
    {
        $this->recipients('elena.ramos@segurex.com');
        config(['app.url' => $base]);

        $this->makeApp();

        $this->assertSame(1, OutboundEmail::query()->count());
    }

    public function test_a_creator_whose_name_is_an_email_address_is_shown_generically(): void
    {
        $this->recipients('elena.ramos@segurex.com');
        $user = $this->signInAs(UserRole::Admin);
        $user->forceFill(['name' => 'ana.secreta@segurex.com'])->save();

        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect();

        $html = OutboundEmail::query()->sole()->body_html;
        $this->assertStringNotContainsString('ana.secreta', $html);
        $this->assertStringContainsString('Creada por Una persona del equipo', $html);
    }
}

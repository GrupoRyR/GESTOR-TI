<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Digest\DigestEmail;
use App\Mail\Digest\DigestWindow;
use App\Mail\NewApp\NewAppEmail;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsAuditFixtures;
use Tests\Support\FakesGraph;
use Tests\TestCase;

/**
 * The line that tells people they can reply: in the new-app e-mail only, and only while the inbox is on.
 */
class ReplyFooterTest extends TestCase
{
    use BuildsAuditFixtures;
    use FakesGraph;
    use RefreshDatabase;

    private const LINE = 'Puedes responder a este correo: tu respuesta se publicará como comentario en la aplicación. No cambia el estado ni la prioridad.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        Queue::fake();
    }

    private function newAppHtml(): string
    {
        return NewAppEmail::build(TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor']), null)->html;
    }

    public function test_the_new_app_email_carries_the_line_while_the_inbox_is_enabled(): void
    {
        $this->configureInbox(['enabled' => true]);

        $html = $this->newAppHtml();

        $this->assertStringContainsString(self::LINE, $html);
        $this->assertStringContainsString('Recibes este correo porque', $html);
        $this->assertLessThan(strpos($html, self::LINE), strpos($html, 'Recibes este correo porque'), 'The line sits under the reason line.');
    }

    public function test_the_new_app_email_has_no_line_while_the_inbox_is_disabled(): void
    {
        $this->configureInbox(['enabled' => false]);

        $this->assertStringNotContainsString('Puedes responder', $this->newAppHtml());
    }

    public function test_a_value_that_is_not_the_boolean_true_does_not_show_the_line(): void
    {
        $this->configureInbox(['enabled' => 'true']);

        $this->assertStringNotContainsString('Puedes responder', $this->newAppHtml());
    }

    public function test_the_stored_email_of_a_new_app_has_the_line_and_a_tagged_subject(): void
    {
        $this->configureInbox(['enabled' => true]);
        NotificationRecipient::factory()->create(['email' => 'elena.ramos@segurex.com', 'kind' => 'new_app', 'active' => true]);

        TrackedApp::factory()->create(['code' => 'APP-24', 'name' => 'Gestor']);

        $row = OutboundEmail::query()->sole();
        $this->assertStringContainsString(self::LINE, $row->body_html);
        $this->assertStringContainsString('[#APP-24-', $row->subject);
    }

    public function test_the_digest_never_shows_the_line(): void
    {
        $this->configureInbox(['enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);

        $html = DigestEmail::build(DigestWindow::resolve(0), now())->html;

        $this->assertStringNotContainsString('Puedes responder', $html);
        $this->assertStringNotContainsString('responder a este correo', $html);
    }
}

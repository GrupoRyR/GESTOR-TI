<?php

namespace Tests\Feature\Audit;

use App\Mail\Digest\DigestWindow;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\DigestRun;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\Setting;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use App\Support\Audit\AuditTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsAuditFixtures;
use Tests\TestCase;

/**
 * Admin actions (identities, tenants) are written to audit_log without an app. The per-app timeline
 * and the daily digest must never show or count them.
 */
class AdminAuditIsolationTest extends TestCase
{
    use BuildsAuditFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
        Queue::fake();
        $this->digestRecipients('elena.ramos@segurex.com');
    }

    private function adminEntry(string $event = 'linked', ?string $type = null): AuditEntry
    {
        $company = Company::factory()->create();

        return AuditEntry::factory()->create([
            'auditable_type' => $type ?? (new Identity)->getMorphClass(),
            'auditable_id' => $company->id,
            'app_id' => null,
            'user_id' => User::factory()->admin()->create()->id,
            'event' => $event,
            'old_values' => [],
            'new_values' => ['user_id' => 1],
            'created_at' => now()->subHour(),
        ]);
    }

    public function test_the_digest_window_skips_admin_entries_even_when_they_are_the_newest(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
        $this->adminEntry('linked');
        $this->adminEntry('tenant_changed', (new Company)->getMorphClass());
        $this->adminEntry('rejected', (new IdentityRequest)->getMorphClass());

        $window = DigestWindow::resolve(60);

        $this->assertCount(1, $window->entries);
        $this->assertSame(0, $window->remaining);
    }

    public function test_only_admin_entries_means_there_is_nothing_to_report(): void
    {
        $this->adminEntry('linked');

        $this->assertNull(DigestWindow::resolve(60));

        $this->assertSame(0, Artisan::call('digest:send'));
        $this->assertSame(0, OutboundEmail::count());
        $this->assertSame(0, DigestRun::count());
    }

    public function test_the_digest_counts_and_text_ignore_admin_entries(): void
    {
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
        $this->adminEntry('linked');

        Artisan::call('digest:send');

        $email = OutboundEmail::query()->sole();
        $this->assertSame('Resumen diario · 6 nov 2026 · 1 cambio', $email->subject);
        $this->assertStringNotContainsString('Registró un cambio', (string) $email->body_html);
    }

    public function test_user_and_recipient_entries_are_ignored_by_the_digest_and_the_timeline_too(): void
    {
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
        $user = (new User)->getMorphClass();
        $recipient = (new NotificationRecipient)->getMorphClass();
        $setting = (new Setting)->getMorphClass();
        $outbound = (new OutboundEmail)->getMorphClass();
        foreach ([['setting_changed', $setting], ['outbox_retried', $outbound], ['user_created', $user], ['role_changed', $user], ['recipient_added', $recipient], ['recipient_deactivated', $recipient], ['recipient_removed', $recipient]] as [$event, $type]) {
            $this->adminEntry($event, $type);
        }

        $this->assertCount(1, DigestWindow::resolve(60)->entries);
        $this->assertCount(1, AuditTimeline::forApp($app)['entries']);

        Artisan::call('digest:send');
        $this->assertSame('Resumen diario · 6 nov 2026 · 1 cambio', OutboundEmail::query()->sole()->subject);
    }

    public function test_the_app_timeline_never_lists_admin_entries(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 10], ['progress' => 20]);
        $this->adminEntry('linked');

        $timeline = AuditTimeline::forApp($app);

        $this->assertCount(1, $timeline['entries']);
    }

    public function test_admin_entries_keep_the_audit_log_append_only(): void
    {
        $entry = $this->adminEntry();

        $this->expectException(\LogicException::class);

        $entry->delete();
    }

    public function test_the_recorder_stores_the_actor_and_channel_of_the_context(): void
    {
        $admin = User::factory()->admin()->create();
        $company = Company::factory()->create();

        AuditContext::using('web', $admin, fn () => AuditRecorder::record($company, null, 'tenant_changed', [], []));

        $entry = AuditEntry::sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }
}

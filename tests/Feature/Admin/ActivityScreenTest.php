<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\NotificationRecipient;
use App\Models\Setting;
use App\Models\TrackedApp;
use App\Models\User;

/**
 * The admin activity page: the audit entries that belong to no app, newest first, read-only.
 */
class ActivityScreenTest extends AdminTestCase
{
    private function page(): string
    {
        return $this->get(route('admin.activity.index'))->assertOk()->getContent();
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function entry(string $type, string $event, array $old = [], array $new = [], ?User $actor = null, string $channel = 'web', array $extra = []): AuditEntry
    {
        return AuditEntry::factory()->create([
            'auditable_type' => $type, 'auditable_id' => 7, 'app_id' => null, 'user_id' => $actor?->id,
            'event' => $event, 'channel' => $channel, 'old_values' => $old, 'new_values' => $new, ...$extra,
        ]);
    }

    public function test_it_lists_admin_entries_with_actor_channel_event_subject_and_summary(): void
    {
        $this->signInAsAdmin();
        $ana = User::factory()->admin()->create(['name' => 'Ana Pérez']);
        $this->entry((new User)->getMorphClass(), 'role_changed', ['role' => 'reader'], ['role' => 'gerencia'], $ana);

        $html = $this->page();

        foreach (['Ana Pérez', 'Web', 'Cambió el rol', 'Usuario', '#7', 'Rol: reader → gerencia'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_console_entries_without_an_actor_say_console(): void
    {
        $this->signInAsAdmin();
        $this->entry((new Company)->getMorphClass(), 'tenant_changed', ['tenant_id' => null], ['tenant_id' => '11111111-1111-4111-8111-111111111111'], null, 'console');

        $html = $this->page();

        $this->assertStringContainsString('Consola', $html);
        $this->assertStringContainsString('Empresa', $html);
        $this->assertStringContainsString('Tenant: vacío → 11111111-1111-4111-8111-111111111111', $html);
    }

    public function test_every_event_kind_has_a_spanish_title(): void
    {
        $this->signInAsAdmin();
        $kinds = [
            'linked', 'rejected', 'unlinked', 'tenant_changed', 'user_created', 'role_changed', 'recipient_added',
            'recipient_activated', 'recipient_deactivated', 'recipient_removed', 'setting_changed', 'outbox_retried',
        ];
        foreach ($kinds as $event) {
            $this->entry((new Company)->getMorphClass(), $event);
        }

        $html = $this->page();

        foreach ($kinds as $event) {
            $this->assertStringNotContainsString('>'.$event.'<', $html, "Event [$event] has no Spanish title.");
        }
    }

    public function test_entries_of_apps_and_comments_are_not_listed(): void
    {
        $this->signInAsAdmin();
        $app = TrackedApp::factory()->create();
        AuditEntry::factory()->create(['auditable_type' => $app->getMorphClass(), 'auditable_id' => $app->id, 'app_id' => $app->id, 'event' => 'updated', 'new_values' => ['progress' => 99]]);
        $this->entry((new Company)->getMorphClass(), 'tenant_changed');

        $html = $this->page();

        $this->assertSame(1, substr_count($html, 'data-activity-row'));
        $this->assertStringNotContainsString('Modificó la aplicación', $html);
    }

    public function test_it_lists_the_latest_hundred_newest_first_with_a_note(): void
    {
        $this->signInAsAdmin();
        for ($i = 1; $i <= 105; $i++) {
            $this->entry((new Company)->getMorphClass(), 'tenant_changed', [], ['tenant_id' => sprintf('00000000-0000-4000-8000-%012d', $i)]);
        }

        $html = $this->page();

        $this->assertSame(100, substr_count($html, 'data-activity-row'));
        $this->assertStringContainsString('Se muestran las 100 más recientes de 105', $html);
        $this->assertLessThan(strpos($html, '000000000099'), strpos($html, '000000000105'));
        $this->assertStringNotContainsString('000000000005', $html);
    }

    public function test_an_empty_log_says_so(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.activity.index'))->assertOk()->assertSee('Todavía no hay actividad de administración.');
    }

    public function test_hostile_values_are_escaped(): void
    {
        $this->signInAsAdmin();
        $actor = User::factory()->admin()->create(['name' => '<script>alert(1)</script>']);
        $this->entry((new NotificationRecipient)->getMorphClass(), 'recipient_added', [], ['email' => 'x"><img src=x onerror=1>@y.test', 'kind' => '<b>k</b>'], $actor);
        $this->entry('Evil\\<script>Type', '<i>evento</i>', [], []);

        $html = $this->page();

        foreach (['<script>alert(1)</script>', '<img src=x', '<b>k</b>', '<i>evento</i>', 'Evil\\<script>'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_only_safe_fields_are_summarised_and_secret_like_ones_never_printed(): void
    {
        $this->signInAsAdmin();
        $this->entry((new User)->getMorphClass(), 'user_created', [], [
            'name' => 'Ana', 'email' => 'ana@segurex.test', 'role' => 'reader',
            'password' => 'SECRETO-PASSWORD-1', 'remember_token' => 'SECRETO-TOKEN-2', 'api_key' => 'SECRETO-KEY-3',
            'client_secret' => 'SECRETO-CLIENT-4', 'unknown_field' => 'SECRETO-DESCONOCIDO-5',
            'nested' => ['password' => 'SECRETO-ANIDADO-6'],
        ]);

        $html = $this->page();

        $this->assertStringContainsString('ana@segurex.test', $html);
        foreach (['SECRETO-PASSWORD-1', 'SECRETO-TOKEN-2', 'SECRETO-KEY-3', 'SECRETO-CLIENT-4', 'SECRETO-DESCONOCIDO-5', 'SECRETO-ANIDADO-6'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_long_values_are_shortened(): void
    {
        $this->signInAsAdmin();
        $this->entry((new Company)->getMorphClass(), 'tenant_changed', [], ['tenant_id' => str_repeat('z', 300)]);

        $html = $this->page();

        $this->assertStringContainsString(str_repeat('z', 50), $html);
        $this->assertStringNotContainsString(str_repeat('z', 150), $html);
    }

    public function test_a_setting_change_and_a_retry_read_naturally(): void
    {
        $this->signInAsAdmin();
        $this->entry((new Setting)->getMorphClass(), 'setting_changed', ['key' => 'digest.time', 'value' => null], ['key' => 'digest.time', 'value' => '07:30']);
        $this->entry('App\\Models\\OutboundEmail', 'outbox_retried', [], ['kind' => 'daily_digest']);

        $html = $this->page();

        $this->assertStringContainsString('Cambió un ajuste', $html);
        $this->assertStringContainsString('Ajuste', $html);
        $this->assertStringContainsString('Valor: vacío → 07:30', $html);
        $this->assertStringContainsString('Reintentó un correo', $html);
        $this->assertStringContainsString('Correo en cola', $html);
        $this->assertStringContainsString('Aviso: daily_digest', $html);
    }

    public function test_the_owner_task_mark_and_the_api_channel_read_in_spanish(): void
    {
        $this->signInAsAdmin();
        $this->entry('App\\Models\\GestionIaTask', 'done', ['status' => 'pending'], ['status' => 'done']);
        $this->entry('App\\Models\\GestionIaTask', 'tasks_published', [], [], null, 'api');

        $html = $this->page();

        $this->assertStringContainsString('Marcó «Hecho» un pendiente', $html);
        $this->assertStringNotContainsString('Evento: done', $html);
        $this->assertStringContainsString('>API<', $html);
        $this->assertStringNotContainsString('Otro', $html);
    }

    public function test_the_page_is_read_only(): void
    {
        $this->signInAsAdmin();
        $this->entry((new Company)->getMorphClass(), 'tenant_changed');

        $this->assertStringNotContainsString('method="POST"', (string) preg_replace('/<form[^>]*data-logout.*?<\/form>/s', '', $this->page()));
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\NotificationRecipient;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;

/**
 * T25: every admin control that removes access or data asks a second time, with a sentence that names the target and
 * buttons that say what they do; the create-user form is folded and the role change is on demand; the result of an
 * action is one status line. The two-step confirmation is a native disclosure, so it works without JavaScript.
 */
class AdminConfirmationsTest extends AdminTestCase
{
    private const HOSTILE = '<script>alert(1)</script>';

    /**
     * The confirmation (a `<details class="t-confirm-wrap">` that holds one form) whose form posts to $url, or null.
     * A confirmation has no nested disclosure, so the first closing tag ends it.
     */
    private function confirmation(string $html, string $url): ?string
    {
        preg_match_all('#<details class="t-confirm-wrap">(.*?)</details>#s', $html, $matches);

        foreach ($matches[1] as $block) {
            if (str_contains($block, 'action="'.e($url).'"')) {
                return $block;
            }
        }

        return null;
    }

    /** The page without its confirmations: what is left is what a single click can submit. */
    private function withoutConfirmations(string $html): string
    {
        return (string) preg_replace('#<details class="t-confirm-wrap">.*?</details>#s', '', $html);
    }

    /**
     * Whether the page has a DELETE form to $url that a single click submits (outside every confirmation). The toggle
     * of a recipient and the save of the digest time post to the same URL with PUT, so the method matters.
     */
    private function hasOneClickDelete(string $html, string $url): bool
    {
        return preg_match('#<form[^>]*action="'.preg_quote(e($url), '#').'"[^>]*>(?:(?!</form>).)*?name="_method" value="DELETE"#s', $this->withoutConfirmations($html)) === 1;
    }

    private function pendingRequest(array $attributes = []): IdentityRequest
    {
        $derivados = Company::query()->where('slug', 'derivados')->first()
            ?? Company::factory()->create(['slug' => 'derivados', 'name' => 'Derivados', 'tenant_id' => self::OTHER_TENANT]);

        return IdentityRequest::factory()->create([
            'tenant_id' => self::OTHER_TENANT,
            'object_id' => self::OBJECT,
            'email' => 'ana@derivados.test',
            'name' => 'Ana Pérez',
            'company_id' => $derivados->id,
            ...$attributes,
        ]);
    }

    // --- identities: reject and unlink ----------------------------------------------------------------------------

    public function test_rejecting_a_request_asks_a_second_time_and_names_the_person(): void
    {
        $this->signInAsAdmin();
        $request = $this->pendingRequest();
        $url = route('admin.identities.reject', $request->id);

        $html = $this->get(route('admin.identities.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, $url);

        $this->assertNotNull($block, 'The reject form lives inside a confirmation.');
        $this->assertStringContainsString('Rechazar…', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $block);
        $this->assertStringContainsString('name="_token"', $block);
        $this->assertStringContainsString('¿Rechazar la solicitud de ana@derivados.test?', $block);
        $this->assertStringContainsString('Se elimina la solicitud', $block);
        $this->assertStringContainsString('>Rechazar solicitud<', preg_replace('#<span class="sr-only">.*?</span>#s', '', $block));
        $this->assertStringContainsString('data-cancel', $block);
        $this->assertStringContainsString('Conservar', $block);
        $this->assertFalse($this->hasOneClickDelete($html, $url), 'No one-click reject outside the confirmation.');
    }

    public function test_the_reject_question_escapes_what_the_person_typed(): void
    {
        $this->signInAsAdmin();
        $request = $this->pendingRequest(['email' => 'x"><img src=x onerror=alert(2)>@x.test', 'name' => self::HOSTILE]);

        $html = $this->get(route('admin.identities.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, route('admin.identities.reject', $request->id));

        $this->assertNotNull($block);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;@x.test', $block);
    }

    public function test_unlinking_an_identity_asks_a_second_time_and_says_what_happens(): void
    {
        $this->signInAsAdmin();
        $reader = User::factory()->reader()->create(['name' => 'Rosa Lector']);
        $identity = Identity::factory()->create(['user_id' => $reader->id, 'company_id' => $this->company->id, 'tenant_id' => self::TENANT, 'email' => 'rosa@segurex.test']);
        $url = route('admin.identities.unlink', $identity->id);

        $html = $this->get(route('admin.identities.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, $url);

        $this->assertNotNull($block);
        $this->assertStringContainsString('Desvincular…', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $block);
        $this->assertStringContainsString('¿Desvincular la identidad rosa@segurex.test de Rosa Lector?', $block);
        $this->assertStringContainsString('quedará pendiente', $block);
        $this->assertStringContainsString('>Desvincular identidad<', preg_replace('#<span class="sr-only">.*?</span>#s', '', $block));
        $this->assertStringContainsString('data-cancel', $block);
        $this->assertFalse($this->hasOneClickDelete($html, $url), 'No one-click delete outside the confirmation.');
    }

    public function test_approving_a_request_is_not_confirmed_because_it_grants_access_and_can_be_undone(): void
    {
        $this->signInAsAdmin();
        $request = $this->pendingRequest();

        $html = $this->get(route('admin.identities.index'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.e(route('admin.identities.approve', $request->id)).'"', $this->withoutConfirmations($html));
    }

    // --- recipients and deliveries ---------------------------------------------------------------------------------

    public function test_removing_a_recipient_asks_a_second_time_and_names_the_address_and_the_notice(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create(['kind' => 'daily_digest', 'email' => 'luis.resumen@segurex.test', 'active' => true]);
        $url = route('admin.recipients.destroy', $recipient->id);

        $html = $this->get(route('admin.recipients.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, $url);

        $this->assertNotNull($block);
        $this->assertStringContainsString('Quitar…', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $block);
        $this->assertStringContainsString('¿Quitar a luis.resumen@segurex.test de «Resumen diario»?', $block);
        $this->assertStringContainsString('ya están en cola se envían igual', $block);
        $this->assertStringContainsString('>Quitar destinatario<', preg_replace('#<span class="sr-only">.*?</span>#s', '', $block));
        $this->assertStringContainsString('data-cancel', $block);
        $this->assertFalse($this->hasOneClickDelete($html, $url), 'No one-click delete outside the confirmation.');
    }

    public function test_switching_a_recipient_on_or_off_stays_one_click_because_it_is_reversible(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create(['kind' => 'new_app', 'active' => true]);

        $html = $this->get(route('admin.recipients.index'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.e(route('admin.recipients.active.update', $recipient->id)).'"', $this->withoutConfirmations($html));
    }

    public function test_the_hostile_recipient_address_is_escaped_in_the_question(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create(['email' => 'x"><b>@y.test']);

        $html = $this->get(route('admin.recipients.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, route('admin.recipients.destroy', $recipient->id));

        $this->assertNotNull($block);
        $this->assertStringNotContainsString('<b>@y.test', $html);
        $this->assertStringContainsString('&lt;b&gt;@y.test', $block);
    }

    public function test_restoring_the_default_digest_time_asks_a_second_time_and_names_the_adjusted_time(): void
    {
        $this->signInAsAdmin();
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '07:30']);
        $url = route('admin.deliveries.digest-time.restore');

        $html = $this->get(route('admin.deliveries.index'))->assertOk()->getContent();
        $block = $this->confirmation($html, $url);

        $this->assertNotNull($block);
        $this->assertStringContainsString('Restaurar el valor por defecto…', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $block);
        $this->assertStringContainsString('hora ajustada aquí (07:30)', $block);
        $this->assertStringContainsString('>Restaurar valor por defecto<', preg_replace('#<span class="sr-only">.*?</span>#s', '', $block));
        $this->assertStringContainsString('data-cancel', $block);
        $this->assertFalse($this->hasOneClickDelete($html, $url), 'No one-click delete outside the confirmation.');
    }

    // --- one status line -------------------------------------------------------------------------------------------

    public function test_the_result_of_an_action_is_one_status_line(): void
    {
        $this->signInAsAdmin();
        $request = $this->pendingRequest();

        $html = $this->followingRedirects()->delete(route('admin.identities.reject', $request->id))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'role="status"'));
        $this->assertMatchesRegularExpression('#role="status"[^>]*>\s*Solicitud de ana@derivados.test rechazada\.#', $html);
    }
}

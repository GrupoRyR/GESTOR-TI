<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEntry;
use App\Models\NotificationRecipient;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The notification recipients screen: per kind list, add, switch on and off, remove.
 */
class RecipientScreenTest extends AdminTestCase
{
    public function test_each_kind_is_listed_with_its_recipients_and_their_state(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create(['name' => 'Ana Pérez', 'email' => 'ana@segurex.test']);
        $a = NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'ana.aviso@segurex.test', 'user_id' => $user->id]);
        $b = NotificationRecipient::factory()->create(['kind' => 'daily_digest', 'email' => 'luis.resumen@segurex.test', 'active' => false]);

        $html = $this->get(route('admin.recipients.index'))->assertOk()->getContent();

        foreach (['Aplicación nueva', 'Resumen diario', 'ana.aviso@segurex.test', 'Ana Pérez', 'luis.resumen@segurex.test', 'Sin usuario', 'Activo', 'Inactivo'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString(route('admin.recipients.active.update', $a->id), $html);
        $this->assertStringContainsString(route('admin.recipients.destroy', $b->id), $html);
    }

    public function test_a_kind_without_active_recipients_shows_a_warning_and_the_other_kind_does_not(): void
    {
        $this->signInAsAdmin();
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'active' => true]);
        NotificationRecipient::factory()->create(['kind' => 'daily_digest', 'active' => false]);

        $html = $this->get(route('admin.recipients.index'))->getContent();

        $this->assertSame(1, substr_count($html, 'Nadie recibirá este correo'));
        $this->assertMatchesRegularExpression('/Resumen diario.*Nadie recibirá este correo/s', $html);
    }

    public function test_with_no_recipients_at_all_both_kinds_warn(): void
    {
        $this->signInAsAdmin();

        $html = $this->get(route('admin.recipients.index'))->getContent();

        $this->assertSame(2, substr_count($html, 'Nadie recibirá este correo'));
    }

    public function test_hostile_linked_names_and_addresses_are_escaped(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create(['name' => '<script>alert(1)</script>']);
        NotificationRecipient::factory()->create(['user_id' => $user->id, 'email' => 'x"><b>@y.test']);

        $html = $this->get(route('admin.recipients.index'))->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>@y.test', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_form_warns_that_a_linked_user_gets_their_e_mail_replies_attributed(): void
    {
        $this->signInAsAdmin();

        $this->get(route('admin.recipients.index'))->assertSee('se registran como comentarios de ese usuario');
    }

    public function test_ids_are_unique_on_the_page(): void
    {
        $this->signInAsAdmin();
        NotificationRecipient::factory()->count(3)->create();

        $html = $this->get(route('admin.recipients.index'))->getContent();
        preg_match_all('/\sid="([^"]+)"/', $html, $matches);

        $this->assertSame(array_unique($matches[1]), $matches[1]);
    }

    public function test_add_stores_a_lower_cased_recipient_and_audits_the_actor(): void
    {
        $admin = $this->signInAsAdmin();

        $this->post(route('admin.recipients.store'), ['kind' => 'daily_digest', 'email' => ' Ana@Segurex.TEST '])
            ->assertRedirect(route('admin.recipients.index'))
            ->assertSessionHas('status');

        $recipient = NotificationRecipient::query()->sole();
        $this->assertSame(['daily_digest', 'ana@segurex.test', true, null], [$recipient->kind, $recipient->email, $recipient->active, $recipient->user_id]);
        $entry = AuditEntry::query()->where('event', 'recipient_added')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertNull($entry->app_id);
    }

    public function test_add_with_a_linked_user(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create(['email' => 'ana@segurex.test']);

        $this->post(route('admin.recipients.store'), ['kind' => 'new_app', 'email' => $user->email, 'user_id' => $user->id])->assertSessionHasNoErrors();

        $this->assertSame($user->id, NotificationRecipient::query()->sole()->user_id);
        $this->assertSame('address_matches', AuditEntry::query()->where('event', 'recipient_added')->sole()->new_values['link_check']);
    }

    public function test_linking_a_foreign_address_needs_the_confirmation_checkbox(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create(['email' => 'ana@segurex.test']);
        $payload = ['kind' => 'new_app', 'email' => 'buzon.compartido@segurex.test', 'user_id' => $user->id];

        $this->post(route('admin.recipients.store'), $payload)
            ->assertRedirect(route('admin.recipients.index').'#nuevo-destinatario')
            ->assertSessionHasErrors('confirm_link');
        $this->assertSame(0, NotificationRecipient::count());
        $this->assertSame(0, AuditEntry::query()->where('event', 'recipient_added')->count());

        $this->post(route('admin.recipients.store'), $payload + ['confirm_link' => '1'])->assertSessionHasNoErrors();

        $this->assertSame($user->id, NotificationRecipient::query()->sole()->user_id);
        $this->assertSame('confirmed', AuditEntry::query()->where('event', 'recipient_added')->sole()->new_values['link_check']);
    }

    public function test_the_form_asks_for_the_confirmation_in_plain_words_and_keeps_what_was_typed(): void
    {
        $this->signInAsAdmin();
        $user = User::factory()->create(['email' => 'ana@segurex.test']);

        $this->post(route('admin.recipients.store'), ['kind' => 'new_app', 'email' => 'buzon@segurex.test', 'user_id' => $user->id])->assertRedirect();
        $html = $this->followingRedirects()->get(route('admin.recipients.index'))->getContent();

        $this->assertStringContainsString('entiendo que cualquiera con acceso a este buzón podrá comentar como este usuario', $html);
        $this->assertStringContainsString('Confirma que entiendes', $html);
        $this->assertStringContainsString('value="buzon@segurex.test"', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$user->id.'"[^>]*selected/', $html);
    }

    public function test_an_address_already_linked_to_another_user_is_refused_with_a_message_on_the_user_field(): void
    {
        $this->signInAsAdmin();
        $first = User::factory()->create(['email' => 'ana@segurex.test']);
        $second = User::factory()->create(['email' => 'luis@segurex.test']);
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'buzon@segurex.test', 'user_id' => $first->id]);

        $this->post(route('admin.recipients.store'), ['kind' => 'daily_digest', 'email' => 'buzon@segurex.test', 'user_id' => $second->id, 'confirm_link' => '1'])
            ->assertSessionHasErrors('user_id');

        $this->assertSame(1, NotificationRecipient::count());
    }

    public function test_array_values_in_the_form_do_not_break_the_page_after_the_redirect(): void
    {
        $this->signInAsAdmin();

        $this->post(route('admin.recipients.store'), ['kind' => ['new_app'], 'email' => ['a@b.test'], 'user_id' => ['1'], 'confirm_link' => ['1']])->assertSessionHasErrors();

        $this->followingRedirects()->get(route('admin.recipients.index'))->assertOk()->assertSee('Agregar destinatario');
    }

    public function test_a_user_id_array_alone_does_not_break_the_page(): void
    {
        $this->signInAsAdmin();

        $this->post(route('admin.recipients.store'), ['kind' => 'new_app', 'email' => 'a@b.test', 'user_id' => ['1', '2']])->assertSessionHasErrors('user_id');

        $this->followingRedirects()->get(route('admin.recipients.index'))->assertOk();
    }

    public function test_add_validates_kind_email_and_user(): void
    {
        $this->signInAsAdmin();

        $cases = [
            'kind' => [['kind' => 'weekly', 'email' => 'ana@segurex.test'], 'kind'],
            'no kind' => [['email' => 'ana@segurex.test'], 'kind'],
            'array kind' => [['kind' => ['new_app'], 'email' => 'ana@segurex.test'], 'kind'],
            'email' => [['kind' => 'new_app', 'email' => 'nope'], 'email'],
            'no email' => [['kind' => 'new_app'], 'email'],
            'html' => [['kind' => 'new_app', 'email' => '<script>@x.test'], 'email'],
            'long email' => [['kind' => 'new_app', 'email' => str_repeat('a', 200).'@x.test'], 'email'],
            'user' => [['kind' => 'new_app', 'email' => 'ana@segurex.test', 'user_id' => 999], 'user_id'],
            'user text' => [['kind' => 'new_app', 'email' => 'ana@segurex.test', 'user_id' => 'abc'], 'user_id'],
        ];
        foreach ($cases as [$payload, $field]) {
            $this->post(route('admin.recipients.store'), $payload)->assertSessionHasErrors($field);
        }

        $this->assertSame(0, NotificationRecipient::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_add_refuses_a_duplicate_of_the_same_kind_but_not_of_the_other(): void
    {
        $this->signInAsAdmin();
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'ana@segurex.test']);

        $this->post(route('admin.recipients.store'), ['kind' => 'new_app', 'email' => 'ANA@segurex.test'])
            ->assertSessionHasErrors('email');
        $this->post(route('admin.recipients.store'), ['kind' => 'daily_digest', 'email' => 'ana@segurex.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, NotificationRecipient::count());
    }

    public function test_add_that_loses_a_unique_race_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();
        $armed = true;
        NotificationRecipient::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('notification_recipients')->insert(['email' => 'ana@segurex.test', 'kind' => 'new_app', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->post(route('admin.recipients.store'), ['kind' => 'new_app', 'email' => 'ana@segurex.test'])
                ->assertRedirect(route('admin.recipients.index'))
                ->assertSessionHas('admin_error');
        } finally {
            $armed = false;
        }
    }

    public function test_a_recipient_is_switched_off_and_on(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create();

        $this->put(route('admin.recipients.active.update', $recipient->id), ['active' => '0'])->assertSessionHas('status');
        $this->assertFalse($recipient->fresh()->active);
        $this->put(route('admin.recipients.active.update', $recipient->id), ['active' => '1'])->assertSessionHas('status');
        $this->assertTrue($recipient->fresh()->active);

        $this->assertSame(['recipient_deactivated', 'recipient_activated'], AuditEntry::query()->orderBy('id')->pluck('event')->all());
    }

    public function test_the_active_value_must_be_zero_or_one_and_nothing_else_is_written(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create(['email' => 'ana@segurex.test']);

        foreach (['maybe', '', ['1'], null] as $value) {
            $this->put(route('admin.recipients.active.update', $recipient->id), ['active' => $value])->assertSessionHasErrors('active');
        }
        $this->put(route('admin.recipients.active.update', $recipient->id), ['active' => '0', 'email' => 'evil@x.test', 'kind' => 'daily_digest', 'user_id' => 1]);

        $recipient->refresh();
        $this->assertSame(['ana@segurex.test', 'new_app', null], [$recipient->email, $recipient->kind, $recipient->user_id]);
    }

    public function test_switching_or_removing_a_recipient_that_no_longer_exists_is_a_friendly_error(): void
    {
        $this->signInAsAdmin();

        $this->put(route('admin.recipients.active.update', 424242), ['active' => '0'])->assertSessionHas('admin_error');
        $this->delete(route('admin.recipients.destroy', 424242))->assertSessionHas('admin_error');
    }

    public function test_remove_deletes_the_recipient_and_audits_it(): void
    {
        $admin = $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create();

        $this->delete(route('admin.recipients.destroy', $recipient->id))
            ->assertRedirect(route('admin.recipients.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('notification_recipients', ['id' => $recipient->id]);
        $this->assertSame($admin->id, AuditEntry::query()->where('event', 'recipient_removed')->sole()->user_id);
    }

    public function test_the_digest_and_new_app_mail_read_the_changed_list(): void
    {
        $this->signInAsAdmin();
        $recipient = NotificationRecipient::factory()->create(['kind' => 'new_app']);

        $this->put(route('admin.recipients.active.update', $recipient->id), ['active' => '0']);

        $this->assertSame(0, NotificationRecipient::activeFor('new_app')->count());
    }
}

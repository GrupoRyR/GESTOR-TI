<?php

namespace Tests\Feature\Admin;

use App\Actions\AddNotificationRecipient;
use App\Actions\RemoveNotificationRecipient;
use App\Actions\SetNotificationRecipientActive;
use App\Models\AuditEntry;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Support\Audit\AuditContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecipientActionsTest extends TestCase
{
    use RefreshDatabase;

    private function refusal(callable $callback): string
    {
        try {
            $callback();
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }

    // --- add ---------------------------------------------------------------

    public function test_add_stores_a_trimmed_lower_cased_active_recipient_and_audits_it(): void
    {
        $admin = User::factory()->admin()->create();

        $recipient = AuditContext::using('web', $admin, fn () => app(AddNotificationRecipient::class)
            ->handle(NotificationRecipient::KIND_DAILY_DIGEST, '  Ana.Perez@Segurex.TEST ', null));

        $stored = NotificationRecipient::query()->findOrFail($recipient->id);
        $this->assertSame('ana.perez@segurex.test', $stored->email);
        $this->assertSame('daily_digest', $stored->kind);
        $this->assertTrue($stored->active);
        $this->assertNull($stored->user_id);

        $entry = AuditEntry::sole();
        $this->assertSame('recipient_added', $entry->event);
        $this->assertSame((new NotificationRecipient)->getMorphClass(), $entry->auditable_type);
        $this->assertSame($recipient->id, $entry->auditable_id);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(['kind' => 'daily_digest', 'email' => 'ana.perez@segurex.test', 'user_id' => null, 'active' => true, 'link_check' => null], $entry->new_values);
    }

    public function test_add_links_a_user_without_confirmation_when_the_address_is_the_users_own(): void
    {
        $user = User::factory()->create(['email' => 'Ana@Segurex.test']);

        $recipient = app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_NEW_APP, 'ana@segurex.test', $user->id);

        $this->assertSame($user->id, $recipient->fresh()->user_id);
        $entry = AuditEntry::sole();
        $this->assertSame($user->id, $entry->new_values['user_id']);
        $this->assertSame('address_matches', $entry->new_values['link_check']);
    }

    public function test_add_links_a_user_without_confirmation_when_the_address_is_one_of_their_identity_emails(): void
    {
        $user = User::factory()->create(['email' => 'ana@segurex.test']);
        Identity::factory()->create(['user_id' => $user->id, 'email' => 'Ana.Perez@Derivados.test']);

        $recipient = app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_DAILY_DIGEST, 'ana.perez@derivados.test', $user->id);

        $this->assertSame($user->id, $recipient->fresh()->user_id);
        $this->assertSame('address_matches', AuditEntry::sole()->new_values['link_check']);
    }

    public function test_add_refuses_to_link_a_foreign_address_without_the_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'ana@segurex.test']);

        $this->assertSame(
            AddNotificationRecipient::LINK_UNCONFIRMED,
            $this->refusal(fn () => app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_NEW_APP, 'buzon.compartido@segurex.test', $user->id)),
        );

        $this->assertSame(0, NotificationRecipient::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_add_links_a_foreign_address_when_confirmed_and_audits_the_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'ana@segurex.test']);

        $recipient = app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_NEW_APP, 'buzon.compartido@segurex.test', $user->id, true);

        $this->assertSame($user->id, $recipient->fresh()->user_id);
        $entry = AuditEntry::sole();
        $this->assertSame('confirmed', $entry->new_values['link_check']);
        $this->assertSame($user->id, $entry->new_values['user_id']);
    }

    public function test_the_confirmation_is_not_needed_and_not_recorded_without_a_linked_user(): void
    {
        app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_NEW_APP, 'buzon@segurex.test', null, true);

        $this->assertNull(AuditEntry::sole()->new_values['link_check']);
    }

    public function test_add_refuses_an_address_already_linked_to_another_user_even_when_confirmed(): void
    {
        $first = User::factory()->create(['email' => 'ana@segurex.test']);
        $second = User::factory()->create(['email' => 'luis@segurex.test']);
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'Buzon@Segurex.test', 'user_id' => $first->id]);

        // Another kind, another user: the address would resolve as ambiguous_sender.
        $this->assertSame(
            AddNotificationRecipient::ADDRESS_LINKED_TO_OTHER,
            $this->refusal(fn () => app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_DAILY_DIGEST, 'buzon@segurex.test', $second->id, true)),
        );

        $this->assertSame(1, NotificationRecipient::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_the_same_address_may_be_linked_to_the_same_user_for_the_other_kind_or_stay_unlinked(): void
    {
        $user = User::factory()->create(['email' => 'ana@segurex.test']);
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'ana@segurex.test', 'user_id' => $user->id]);

        app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_DAILY_DIGEST, 'ana@segurex.test', $user->id);

        $this->assertSame(2, NotificationRecipient::where('user_id', $user->id)->count());

        $other = User::factory()->create();
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'otra@segurex.test', 'user_id' => $other->id]);
        // A row without a user never takes part in resolving a sender, so it cannot make the address ambiguous.
        app(AddNotificationRecipient::class)->handle(NotificationRecipient::KIND_DAILY_DIGEST, 'otra@segurex.test', null);
        $this->assertSame(4, NotificationRecipient::count());
    }

    public function test_add_refuses_an_unknown_kind_an_invalid_address_and_an_unknown_user(): void
    {
        $this->assertSame(AddNotificationRecipient::INVALID_KIND, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('weekly', 'ana@segurex.test', null)));
        $this->assertSame(AddNotificationRecipient::INVALID_EMAIL, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('new_app', 'nope', null)));
        $this->assertSame(AddNotificationRecipient::INVALID_EMAIL, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('new_app', str_repeat('a', 200).'@segurex.test', null)));
        $this->assertSame(AddNotificationRecipient::USER_GONE, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('new_app', 'ana@segurex.test', 999)));

        $this->assertSame(0, NotificationRecipient::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_add_refuses_a_duplicate_of_the_same_kind_ignoring_case_but_allows_the_other_kind(): void
    {
        NotificationRecipient::factory()->create(['kind' => 'new_app', 'email' => 'Ana@Segurex.test']);

        $this->assertSame(AddNotificationRecipient::DUPLICATE, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('new_app', 'ana@segurex.test', null)));
        app(AddNotificationRecipient::class)->handle('daily_digest', 'ana@segurex.test', null);

        $this->assertSame(2, NotificationRecipient::count());
        $this->assertSame(1, AuditEntry::count());
    }

    public function test_add_turns_a_unique_key_race_into_a_refusal(): void
    {
        $armed = true;
        NotificationRecipient::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('notification_recipients')->insert(['email' => 'ana@segurex.test', 'kind' => 'new_app', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->assertSame(AddNotificationRecipient::DUPLICATE, $this->refusal(fn () => app(AddNotificationRecipient::class)->handle('new_app', 'ana@segurex.test', null)));
        } finally {
            $armed = false;
        }

        $this->assertSame(0, AuditEntry::count());
    }

    // --- set active ----------------------------------------------------------

    public function test_a_recipient_can_be_switched_off_and_on_and_each_change_is_audited(): void
    {
        $admin = User::factory()->admin()->create();
        $recipient = NotificationRecipient::factory()->create(['email' => 'ana@segurex.test']);

        AuditContext::using('web', $admin, fn () => app(SetNotificationRecipientActive::class)->handle($recipient->id, false));
        $this->assertFalse($recipient->fresh()->active);
        AuditContext::using('web', $admin, fn () => app(SetNotificationRecipientActive::class)->handle($recipient->id, true));
        $this->assertTrue($recipient->fresh()->active);

        $entries = AuditEntry::query()->orderBy('id')->get();
        $this->assertSame(['recipient_deactivated', 'recipient_activated'], $entries->pluck('event')->all());
        $this->assertSame([['active' => true], ['active' => false]], $entries->pluck('old_values')->all());
        $this->assertSame([['active' => false], ['active' => true]], $entries->pluck('new_values')->all());
        $this->assertSame($admin->id, $entries[0]->user_id);
        $this->assertNull($entries[0]->app_id);
    }

    public function test_setting_the_state_it_already_has_records_nothing(): void
    {
        $recipient = NotificationRecipient::factory()->create();

        app(SetNotificationRecipientActive::class)->handle($recipient->id, true);

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_switching_a_recipient_that_no_longer_exists_is_refused(): void
    {
        $this->assertSame(SetNotificationRecipientActive::RECIPIENT_GONE, $this->refusal(fn () => app(SetNotificationRecipientActive::class)->handle(999, false)));
    }

    // --- remove --------------------------------------------------------------

    public function test_remove_deletes_the_recipient_and_audits_what_was_removed(): void
    {
        $admin = User::factory()->admin()->create();
        $recipient = NotificationRecipient::factory()->create(['email' => 'ana@segurex.test', 'kind' => 'daily_digest']);

        AuditContext::using('web', $admin, fn () => app(RemoveNotificationRecipient::class)->handle($recipient->id));

        $this->assertDatabaseMissing('notification_recipients', ['id' => $recipient->id]);
        $entry = AuditEntry::sole();
        $this->assertSame('recipient_removed', $entry->event);
        $this->assertSame($recipient->id, $entry->auditable_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(['kind' => 'daily_digest', 'email' => 'ana@segurex.test', 'user_id' => null, 'active' => true], $entry->old_values);
    }

    public function test_removing_a_recipient_that_no_longer_exists_is_refused(): void
    {
        $this->assertSame(RemoveNotificationRecipient::RECIPIENT_GONE, $this->refusal(fn () => app(RemoveNotificationRecipient::class)->handle(999)));
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_messages_already_in_the_outbox_are_unaffected_by_switching_off_or_removing_a_recipient(): void
    {
        // The outbox stores its own copy of the address when a message is queued.
        $recipient = NotificationRecipient::factory()->create(['email' => 'ana@segurex.test']);
        $queued = OutboundEmail::factory()->create(['recipient' => 'ana@segurex.test', 'status' => OutboundEmail::STATUS_PENDING]);

        app(SetNotificationRecipientActive::class)->handle($recipient->id, false);
        app(RemoveNotificationRecipient::class)->handle($recipient->id);

        $queued->refresh();
        $this->assertSame('ana@segurex.test', $queued->recipient);
        $this->assertSame(OutboundEmail::STATUS_PENDING, $queued->status);
    }
}

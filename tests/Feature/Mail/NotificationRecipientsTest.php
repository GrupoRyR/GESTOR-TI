<?php

namespace Tests\Feature\Mail;

use App\Models\NotificationRecipient;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\NotificationRecipientSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class NotificationRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private const EMAILS = ['elena.ramos@segurex.com', 'jorge.cano@segurex.com'];

    public function test_the_seeder_creates_both_people_for_both_kinds(): void
    {
        $this->seed(NotificationRecipientSeeder::class);

        $this->assertSame(4, NotificationRecipient::query()->count());
        foreach ([NotificationRecipient::KIND_NEW_APP, NotificationRecipient::KIND_DAILY_DIGEST] as $kind) {
            $this->assertEqualsCanonicalizing(
                self::EMAILS,
                NotificationRecipient::query()->where('kind', $kind)->where('active', true)->pluck('email')->all(),
                $kind,
            );
        }
    }

    public function test_the_seeder_is_idempotent(): void
    {
        $this->seed(NotificationRecipientSeeder::class);
        $this->seed(NotificationRecipientSeeder::class);

        $this->assertSame(4, NotificationRecipient::query()->count());
    }

    public function test_reseeding_does_not_reactivate_a_recipient_an_operator_turned_off(): void
    {
        $this->seed(NotificationRecipientSeeder::class);
        NotificationRecipient::query()
            ->where('email', 'jorge.cano@segurex.com')
            ->where('kind', NotificationRecipient::KIND_DAILY_DIGEST)
            ->update(['active' => false]);

        $this->seed(NotificationRecipientSeeder::class);

        $this->assertSame(4, NotificationRecipient::query()->count());
        $this->assertFalse(NotificationRecipient::query()
            ->where('email', 'jorge.cano@segurex.com')
            ->where('kind', NotificationRecipient::KIND_DAILY_DIGEST)
            ->value('active'));
    }

    public function test_the_database_seeder_includes_the_recipients_and_stays_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(4, NotificationRecipient::query()->count());
    }

    public function test_the_scope_selects_only_active_recipients_of_the_kind(): void
    {
        NotificationRecipient::factory()->create(['email' => 'a@example.test', 'kind' => 'new_app', 'active' => true]);
        NotificationRecipient::factory()->create(['email' => 'b@example.test', 'kind' => 'new_app', 'active' => false]);
        NotificationRecipient::factory()->create(['email' => 'c@example.test', 'kind' => 'daily_digest', 'active' => true]);

        $this->assertSame(['a@example.test'], NotificationRecipient::activeFor('new_app')->pluck('email')->all());
        $this->assertSame(['c@example.test'], NotificationRecipient::activeFor('daily_digest')->pluck('email')->all());
        $this->assertSame([], NotificationRecipient::activeFor('unknown')->pluck('email')->all());
    }

    public function test_recipients_list_prints_what_is_configured(): void
    {
        $this->seed(NotificationRecipientSeeder::class);
        NotificationRecipient::query()
            ->where('email', 'jorge.cano@segurex.com')
            ->where('kind', NotificationRecipient::KIND_DAILY_DIGEST)
            ->update(['active' => false]);

        $this->assertSame(0, Artisan::call('recipients:list'));

        $output = Artisan::output();
        $this->assertSame(4, preg_match_all('/segurex\.com/', $output));
        $this->assertMatchesRegularExpression('/daily_digest\s*\|\s*elena\.ramos@segurex\.com\s*\|\s*yes/', $output);
        $this->assertMatchesRegularExpression('/daily_digest\s*\|\s*jorge.cano@segurex\.com\s*\|\s*no/', $output);
        $this->assertMatchesRegularExpression('/new_app\s*\|\s*jorge.cano@segurex\.com\s*\|\s*yes/', $output);
    }

    public function test_recipients_list_says_so_when_nothing_is_configured(): void
    {
        $this->artisan('recipients:list')
            ->expectsOutputToContain('No notification recipients are configured')
            ->assertExitCode(0);
    }

    public function test_recipients_list_is_read_only(): void
    {
        $this->seed(NotificationRecipientSeeder::class);
        $before = NotificationRecipient::query()->orderBy('id')->get()->toArray();

        $this->artisan('recipients:list')->assertExitCode(0);

        $this->assertSame($before, NotificationRecipient::query()->orderBy('id')->get()->toArray());
    }
}

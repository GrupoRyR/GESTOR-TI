<?php

namespace Tests\Feature\Admin;

use App\Actions\AdminAccess;
use App\Actions\ChangeSetting;
use App\Mail\Digest\DigestSchedule;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Settings;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The generic settings store (one whitelisted key today) and the action that changes it.
 */
class SettingsTest extends TestCase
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

    // --- the store -------------------------------------------------------------

    public function test_nothing_is_stored_until_an_admin_changes_it(): void
    {
        $this->assertNull(Settings::get(Settings::DIGEST_TIME));
        $this->assertSame('06:00', DigestSchedule::effectiveTime());
        $this->assertSame(DigestSchedule::SOURCE_DEFAULT, DigestSchedule::timeSource());
    }

    public function test_a_stored_time_wins_over_the_configured_one(): void
    {
        config(['digest.time' => '05:00']);
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '07:30']);

        $this->assertSame('07:30', Settings::get(Settings::DIGEST_TIME));
        $this->assertSame('07:30', DigestSchedule::effectiveTime());
        $this->assertSame(DigestSchedule::SOURCE_STORED, DigestSchedule::timeSource());
    }

    public function test_a_stored_value_that_is_not_a_time_is_ignored(): void
    {
        config(['digest.time' => '05:00']);
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => "07:30\n"]);

        $this->assertSame('05:00', DigestSchedule::effectiveTime());
        $this->assertSame(DigestSchedule::SOURCE_DEFAULT, DigestSchedule::timeSource());
    }

    public function test_a_missing_table_falls_back_to_the_configuration_without_throwing(): void
    {
        Schema::drop('settings');
        config(['digest.time' => '05:00']);

        $this->assertNull(Settings::get(Settings::DIGEST_TIME));
        $this->assertSame('05:00', DigestSchedule::effectiveTime());
    }

    // --- "nothing stored" is not the same as "could not read" ---------------------------------

    private function breakSettingsReads(): void
    {
        DB::connection()->beforeExecuting(function (string $query) {
            if (str_contains($query, 'from "settings"')) {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });
    }

    public function test_lookup_tells_nothing_stored_from_a_stored_value(): void
    {
        $none = Settings::lookup(Settings::DIGEST_TIME);
        $this->assertNull($none->value);
        $this->assertFalse($none->failed);

        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '18:00']);
        $stored = Settings::lookup(Settings::DIGEST_TIME);
        $this->assertSame('18:00', $stored->value);
        $this->assertFalse($stored->failed);
    }

    public function test_a_stored_value_that_is_not_valid_counts_as_nothing_stored_not_as_an_error(): void
    {
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => 'banana']);

        $lookup = Settings::lookup(Settings::DIGEST_TIME);

        $this->assertNull($lookup->value);
        $this->assertFalse($lookup->failed);
    }

    public function test_a_missing_table_counts_as_nothing_stored_so_booting_before_migrate_works(): void
    {
        Schema::drop('settings');

        $lookup = Settings::lookup(Settings::DIGEST_TIME);

        $this->assertNull($lookup->value);
        $this->assertFalse($lookup->failed);
    }

    public function test_a_read_error_is_reported_as_failed_and_get_still_does_not_throw(): void
    {
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '18:00']);
        $this->breakSettingsReads();

        $lookup = Settings::lookup(Settings::DIGEST_TIME);

        $this->assertTrue($lookup->failed);
        $this->assertNull($lookup->value);
        $this->assertNull(Settings::get(Settings::DIGEST_TIME), 'Display pages keep working.');
        $this->assertSame('06:00', DigestSchedule::effectiveTime(), 'The display falls back; the scheduler does not (see DigestDueTest).');
    }

    public function test_only_whitelisted_keys_can_be_read(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Settings::get('app.key');
    }

    public function test_the_key_is_unique(): void
    {
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '07:00']);

        $this->expectException(UniqueConstraintViolationException::class);

        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => '08:00']);
    }

    // --- the action ------------------------------------------------------------

    public function test_the_action_stores_the_time_and_audits_before_and_after_with_the_actor(): void
    {
        $admin = User::factory()->admin()->create();

        AuditContext::using('web', $admin, fn () => app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30'));

        $this->assertSame('07:30', Setting::query()->where('key', 'digest.time')->value('value'));
        $entry = AuditEntry::sole();
        $this->assertSame('setting_changed', $entry->event);
        $this->assertSame((new Setting)->getMorphClass(), $entry->auditable_type);
        $this->assertNull($entry->app_id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame(['key' => 'digest.time', 'value' => null], $entry->old_values);
        $this->assertSame(['key' => 'digest.time', 'value' => '07:30'], $entry->new_values);
    }

    public function test_changing_it_again_records_the_previous_value(): void
    {
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '08:15');

        $this->assertSame(1, Setting::count());
        $last = AuditEntry::query()->orderByDesc('id')->first();
        $this->assertSame('07:30', $last->old_values['value']);
        $this->assertSame('08:15', $last->new_values['value']);
    }

    public function test_the_same_value_writes_and_records_nothing(): void
    {
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');

        $this->assertSame(1, AuditEntry::count());
    }

    public function test_restoring_the_default_deletes_the_row_and_audits_it(): void
    {
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');

        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, null);

        $this->assertSame(0, Setting::count());
        $entry = AuditEntry::query()->orderByDesc('id')->first();
        $this->assertSame('setting_changed', $entry->event);
        $this->assertSame('07:30', $entry->old_values['value']);
        $this->assertNull($entry->new_values['value']);
        $this->assertSame('06:00', DigestSchedule::effectiveTime());
    }

    public function test_restoring_when_nothing_is_stored_records_nothing(): void
    {
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, null);

        $this->assertSame(0, AuditEntry::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTimes(): array
    {
        return [
            'hour 24' => ['24:00'],
            'minute 60' => ['07:60'],
            'one digit' => ['7:30'],
            'seconds' => ['07:30:00'],
            'text' => ['whenever'],
            'empty' => [''],
            'spaces' => [' 07:30'],
            'trailing newline' => ["07:30\n"],
            'embedded newline' => ["07\n:30"],
            'am pm' => ['07:30 PM'],
            'comma' => ['07,30'],
        ];
    }

    #[DataProvider('invalidTimes')]
    public function test_the_action_refuses_anything_that_is_not_exactly_hh_mm(string $value): void
    {
        $this->assertSame(ChangeSetting::INVALID_VALUE, $this->refusal(fn () => app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, $value)));

        $this->assertSame(0, Setting::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_the_action_refuses_a_key_that_is_not_whitelisted(): void
    {
        $this->assertSame(ChangeSetting::UNKNOWN_KEY, $this->refusal(fn () => app(ChangeSetting::class)->handle('app.key', 'x')));

        $this->assertSame(0, Setting::count());
    }

    public function test_a_first_write_that_loses_a_unique_race_is_a_refusal(): void
    {
        $armed = true;
        Setting::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('settings')->insert(['key' => 'digest.time', 'value' => '09:00', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->assertSame(ChangeSetting::CONFLICT, $this->refusal(fn () => app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30')));
        } finally {
            $armed = false;
        }

        $this->assertSame(0, AuditEntry::count());
    }

    public function test_the_settings_row_is_read_with_a_lock_inside_the_action(): void
    {
        // SQLite omits `for update`; the spy records the lock flag the builder has once it ran.
        $spy = new SpyAdminAccess;
        $this->app->instance(AdminAccess::class, $spy);
        $base = DB::transactionLevel();
        $selects = 0;
        DB::listen(function ($query) use (&$selects, $base) {
            if (DB::transactionLevel() > $base && preg_match('/^select .* from "settings"/i', $query->sql) === 1) {
                $selects++;
            }
        });

        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, null);

        $this->assertSame([['settings', true], ['settings', true]], $spy->seen);
        $this->assertSame(2, $selects, 'No plain SELECT of the settings row inside the transaction.');
    }
}

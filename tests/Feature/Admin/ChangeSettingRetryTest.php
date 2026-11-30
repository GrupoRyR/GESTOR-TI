<?php

namespace Tests\Feature\Admin;

use App\Actions\ChangeSetting;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Support\Settings;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

/**
 * On MariaDB two admins writing a key for the first time can deadlock (a gap lock on the missing unique key, then two
 * inserts). The action retries and, when the deadlock persists, answers with the friendly CONFLICT refusal instead of a
 * 500. DatabaseMigrations, not RefreshDatabase: Laravel never retries a nested transaction (same reason as
 * UnlinkIdentityRetryTest).
 */
class ChangeSettingRetryTest extends TestCase
{
    use DatabaseMigrations;

    private function deadlock(): DeadlockException
    {
        return new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
    }

    public function test_a_deadlock_is_retried_and_succeeds_on_the_second_attempt(): void
    {
        $calls = 0;
        $armed = true;
        Setting::creating(function () use (&$calls, &$armed) {
            if ($armed && ++$calls === 1) {
                throw $this->deadlock();
            }
        });

        try {
            app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        } finally {
            $armed = false;
        }

        $this->assertSame(2, $calls);
        $this->assertSame('07:30', Setting::query()->where('key', 'digest.time')->value('value'));
        $this->assertSame(1, AuditEntry::query()->where('event', 'setting_changed')->count(), 'The failed attempt left no audit entry.');
    }

    public function test_a_deadlock_that_keeps_happening_becomes_the_friendly_refusal(): void
    {
        $armed = true;
        Setting::creating(function () use (&$armed) {
            if ($armed) {
                throw $this->deadlock();
            }
        });

        try {
            $this->assertSame(ChangeSetting::CONFLICT, $this->refusal());
        } finally {
            $armed = false;
        }

        $this->assertSame(0, Setting::count());
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_a_raw_driver_deadlock_error_also_becomes_the_refusal(): void
    {
        $armed = true;
        Setting::creating(function () use (&$armed) {
            if ($armed) {
                $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
                $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

                throw new QueryException('mysql', 'insert into settings', [], $pdo);
            }
        });

        try {
            $this->assertSame(ChangeSetting::CONFLICT, $this->refusal());
        } finally {
            $armed = false;
        }
    }

    public function test_an_error_that_is_not_a_deadlock_is_not_hidden(): void
    {
        $armed = true;
        Setting::creating(function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('boom');
            }
        });

        try {
            $this->expectException(\RuntimeException::class);
            app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        } finally {
            $armed = false;
        }
    }

    public function test_a_unique_key_hit_is_the_same_refusal(): void
    {
        $armed = true;
        Setting::creating(function () use (&$armed) {
            if ($armed) {
                DB::table('settings')->insert(['key' => 'digest.time', 'value' => '09:00', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        try {
            $this->assertSame(ChangeSetting::CONFLICT, $this->refusal());
        } finally {
            $armed = false;
        }
    }

    private function refusal(): string
    {
        try {
            app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, '07:30');
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected the action to refuse.');
    }
}

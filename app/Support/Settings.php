<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Read access to the whitelisted settings: the digest time (changed on screen) and the Gestión IA owner (console only).
 *
 * Reading never throws: the scheduler asks every minute and the application boots with this table missing (for
 * example while `migrate` runs) and during a database outage, so any failure is the same as "nothing stored" and the
 * caller falls back to its config value. Writing is App\Actions\ChangeSetting, which validates and audits.
 */
final class Settings
{
    /** Time of day (HH:MM, America/Bogota) at which the daily digest is due. */
    public const DIGEST_TIME = 'digest.time';

    /**
     * Gestión IA G4b: the id of the one Tracker account that owns «Mis pendientes». Written only by the console
     * (`php artisan gestion-ia:owner`), never on screen; read on every request by App\Support\GestionIa\Owner.
     */
    public const GESTION_IA_OWNER = 'gestion_ia.owner';

    /** @var list<string> */
    public const KEYS = [self::DIGEST_TIME, self::GESTION_IA_OWNER];

    /** Strictly HH:MM, 24 hours, the whole text: no spaces, no trailing line break (\z, not $). */
    private const TIME = '/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    /** A positive user id, the whole text: no sign, no leading zero, no spaces. */
    private const USER_ID = '/\A[1-9][0-9]{0,18}\z/';

    /**
     * The stored value, or null when nothing is stored, the stored text is not valid for the key, or the database
     * cannot be read. Never throws on a database problem: for display pages and for callers that only need a default.
     * A caller that must not guess when the read fails (the scheduler) uses lookup() instead.
     *
     * @throws InvalidArgumentException for a key that is not whitelisted
     */
    public static function get(string $key): ?string
    {
        return self::lookup($key)->value;
    }

    /**
     * Like get(), but says whether the read FAILED, so "nothing stored" (use the default) and "could not read" (do not
     * guess) are not the same answer. A missing settings table counts as nothing stored, so the application boots and
     * runs before the migration has been applied; any other database error is a failed read.
     *
     * @throws InvalidArgumentException for a key that is not whitelisted
     */
    public static function lookup(string $key): SettingsLookup
    {
        self::assertKnown($key);

        try {
            $value = Setting::query()->where('key', $key)->value('value');
        } catch (Throwable) {
            return self::tableIsMissing() ? SettingsLookup::notStored() : SettingsLookup::failed();
        }

        return is_string($value) && self::isValid($key, $value) ? SettingsLookup::stored($value) : SettingsLookup::notStored();
    }

    /**
     * True only when the database answers and the table is not there. If asking fails too, the database is down:
     * not "missing".
     */
    private static function tableIsMissing(): bool
    {
        try {
            return ! Schema::hasTable('settings');
        } catch (Throwable) {
            return false;
        }
    }

    public static function isKnown(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /**
     * Whether $value is acceptable for $key. Exact: surrounding spaces or a trailing newline make it invalid.
     */
    public static function isValid(string $key, string $value): bool
    {
        return match ($key) {
            self::DIGEST_TIME => preg_match(self::TIME, $value) === 1,
            self::GESTION_IA_OWNER => preg_match(self::USER_ID, $value) === 1,
            default => false,
        };
    }

    /** The pattern for forms (same rule as isValid). */
    public static function timePattern(): string
    {
        return self::TIME;
    }

    private static function assertKnown(string $key): void
    {
        if (! self::isKnown($key)) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }
    }
}

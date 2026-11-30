<?php

namespace App\Support;

/**
 * The answer to "what is stored for this setting?", telling three cases apart that a bare null would blur:
 *
 * - a valid value is stored: `value` is set, `failed` is false;
 * - nothing usable is stored (no row, a stored text that is not valid for the key, or no settings table yet):
 *   `value` is null, `failed` is false, and the caller uses its configured default;
 * - the read itself failed (the database is down or erroring): `failed` is true and the caller must NOT guess a
 *   default, because the stored value may be different.
 */
final class SettingsLookup
{
    private function __construct(
        public readonly ?string $value,
        public readonly bool $failed,
    ) {}

    public static function stored(string $value): self
    {
        return new self($value, false);
    }

    public static function notStored(): self
    {
        return new self(null, false);
    }

    public static function failed(): self
    {
        return new self(null, true);
    }
}

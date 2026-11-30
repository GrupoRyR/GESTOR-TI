<?php

namespace App\Models;

use Database\Factories\PersonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One person who can be named as the responsible of an app or of a correction.
 *
 * The catalog is only a list of choices: apps and corrections store the responsible by name (plain text), so
 * a name that is later removed from the catalog, or that never was in it (old data), keeps showing everywhere.
 * `name_key` is the lower-case form of the name, set whenever the name is set, and carries the "unique, any case" index.
 */
#[Fillable(['name'])]
class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory;

    /** Longest name, in characters (the same limit as `apps.owner_name` in the form). */
    public const MAX_NAME = 150;

    /** The most people the catalog holds, so the dropdowns stay small. */
    public const MAX = 200;

    protected $table = 'people';

    /**
     * Setting the name also sets its comparison key. A mutator, not a model event: the seeder runs with events off
     * (TrackedApp::withoutEvents switches them off for every model).
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value): array => ['name' => $value, 'name_key' => self::keyFor($value)]);
    }

    /** The comparison form of a name: lower case, so "Jorge Cano" and "jorge cano" are the same person. */
    public static function keyFor(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * The catalog spelling of a name, or null when the catalog has nobody with that name (any case).
     */
    public static function canonical(string $name): ?string
    {
        $found = self::query()->where('name_key', self::keyFor($name))->value('name');

        return $found === null ? null : (string) $found;
    }

    /**
     * The name to store for a chosen responsible: the catalog's spelling, or the value already stored (old data that
     * is not in the catalog never blocks a save), or null when the choice is refused.
     */
    public static function resolve(string $chosen, ?string $stored = null): ?string
    {
        return self::canonical($chosen) ?? ($stored !== null && $stored === $chosen ? $chosen : null);
    }

    /**
     * Adds the name when the catalog does not have it yet (any case) and returns the catalog spelling. For seeders.
     */
    public static function ensure(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return self::canonical($name) ?? self::query()->create(['name' => $name])->name;
    }

    /**
     * Every name, alphabetical, for the dropdowns.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return self::query()->orderBy('name_key')->pluck('name')->map(fn ($n) => (string) $n)->all();
    }
}

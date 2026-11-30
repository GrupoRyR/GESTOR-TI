<?php

namespace App\Support\Audit;

use App\Models\TrackedApp;
use BackedEnum;
use DateTimeInterface;

/**
 * Reads the audited columns of an app in a stable, JSON-friendly shape.
 *
 * Values come from the raw attributes, never through the casts, so a stored
 * value outside an enum (legacy data) is recorded as it is and cannot throw.
 * Enums become their value, dates `Y-m-d`, the area list an array, flags booleans
 * and empty text null, so the same data always compares equal.
 */
final class AuditedFields
{
    private const INTEGERS = ['progress', 'priority_rank', 'owner_user_id'];

    private const BOOLEANS = ['possible_duplicate'];

    private const DATES = ['target_date'];

    private const LISTS = ['areas'];

    /**
     * The audited values as stored now (before the change is saved, the pending ones).
     *
     * @param  list<string>|null  $only  limit to these columns
     * @return array<string, mixed>
     */
    public static function current(TrackedApp $app, ?array $only = null): array
    {
        return self::read(fn (string $column) => $app->getAttributes()[$column] ?? null, $only);
    }

    /**
     * The audited values as they were last loaded or saved.
     *
     * @param  list<string>|null  $only
     * @return array<string, mixed>
     */
    public static function original(TrackedApp $app, ?array $only = null): array
    {
        return self::read(fn (string $column) => $app->getRawOriginal($column), $only);
    }

    /**
     * @param  callable(string): mixed  $get
     * @param  list<string>|null  $only
     * @return array<string, mixed>
     */
    private static function read(callable $get, ?array $only): array
    {
        $values = [];
        foreach (TrackedApp::AUDITED_COLUMNS as $column) {
            if ($only === null || in_array($column, $only, true)) {
                $values[$column] = self::normalise($column, $get($column));
            }
        }

        return $values;
    }

    public static function normalise(string $column, mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }
        if ($value === null || $value === '') {
            return null;
        }

        return match (true) {
            in_array($column, self::INTEGERS, true) => is_numeric($value) ? (int) $value : (string) $value,
            in_array($column, self::BOOLEANS, true) => (bool) $value,
            in_array($column, self::DATES, true) => self::date($value),
            in_array($column, self::LISTS, true) => self::list($value) ?: null,
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    private static function date(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_string($value) ? (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : $value) : null;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }

        return is_array($value) ? array_values($value) : [];
    }
}

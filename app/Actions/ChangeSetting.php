<?php

namespace App\Actions;

use App\Models\Setting;
use App\Support\Audit\AuditRecorder;
use App\Support\Settings;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sets, or restores to its default, one whitelisted setting (see App\Support\Settings). Today that is the time of the
 * daily digest.
 *
 * - UNKNOWN_KEY: only whitelisted keys can be written;
 * - INVALID_VALUE: the value must be exactly valid for the key. For `digest.time`, HH:MM in 24 hours, the whole
 *   text: surrounding spaces or a trailing line break are refused here (an HTTP form field has them trimmed by the
 *   framework before it gets here);
 * - a null value restores the default: the row is deleted and the config value applies again;
 * - the row is read with a locking read inside the transaction (AdminAccess::first) so two admins cannot both decide
 *   from the same old value; a first write that loses a unique-key race is refused (CONFLICT);
 * - the unit is retried up to DEADLOCK_ATTEMPTS times on a deadlock (MariaDB can deadlock two first writes of the same
 *   key) and a deadlock that persists, like a unique-key hit, is the friendly CONFLICT refusal;
 * - a change is recorded in the audit log (`setting_changed`, key and value before and after, no app) in the same
 *   transaction; writing the value that is already stored, or restoring when nothing is stored, writes nothing.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
class ChangeSetting
{
    public const UNKNOWN_KEY = 'unknown_key';

    public const INVALID_VALUE = 'invalid_value';

    /** Another admin stored the key at the same instant. */
    public const CONFLICT = 'conflict';

    /** Attempts of the unit when the database reports a deadlock (same as SetAppPriority). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * @throws DomainException
     */
    public function handle(string $key, ?string $value): void
    {
        if (! Settings::isKnown($key)) {
            throw new DomainException(self::UNKNOWN_KEY);
        }

        if ($value !== null && ! Settings::isValid($key, $value)) {
            throw new DomainException(self::INVALID_VALUE);
        }

        try {
            DB::transaction(fn () => $this->write($key, $value), self::DEADLOCK_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(self::CONFLICT);
        } catch (DeadlockException|QueryException $e) {
            // Two admins writing a key for the first time can deadlock on MariaDB (a gap lock on the missing unique key,
            // then two inserts). The attempts above are used up: answer like any other lost race instead of a 500.
            if ($e instanceof DeadlockException || preg_match('/deadlock|lock wait timeout/i', $e->getMessage()) === 1) {
                throw new DomainException(self::CONFLICT);
            }

            throw $e;
        }
    }

    private function write(string $key, ?string $value): void
    {
        $row = $this->access->first(Setting::query()->where('key', $key));
        $previous = $row instanceof Setting ? (string) $row->value : null;

        if ($previous === $value) {
            return;
        }

        if ($value === null) {
            AuditRecorder::record($row, null, 'setting_changed', ['key' => $key, 'value' => $previous], ['key' => $key, 'value' => null]);
            $row->delete();

            return;
        }

        if (! $row instanceof Setting) {
            $row = new Setting;
            $row->key = $key;
        }

        $row->value = $value;
        $row->save();

        AuditRecorder::record($row, null, 'setting_changed', ['key' => $key, 'value' => $previous], ['key' => $key, 'value' => $value]);
    }
}

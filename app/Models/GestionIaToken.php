<?php

namespace App\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditRecorder;
use Database\Factories\GestionIaTokenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bearer token of the Gestión IA API. Only its SHA-256 is stored; the token is printed once by
 * `php artisan gestion-ia:token` and never again.
 *
 * - Format: `trk_gia_` + 48 random bytes in base64url (64 characters), so it cannot be mistaken for a Panel token (`trk_`
 *   without `gia_`), and the middleware refuses anything without the prefix before looking it up.
 * - `project` tokens belong to one app; `bridge` (G3) to none.
 * - Creating and revoking are written to the audit log (name and scope, never the hash).
 * - Contract 1.5: the bridge token also keeps when it last called `GET /bridge/changes` (`changes_seen_at`) and when the
 *   owners were last told that the hub stopped calling (`silence_alerted_at`); see BridgeSilenceNotifier.
 */
class GestionIaToken extends Model
{
    use Auditable;

    /** @use HasFactory<GestionIaTokenFactory> */
    use HasFactory;

    public const PREFIX = 'trk_gia_';

    public const SCOPE_PROJECT = 'project';

    public const SCOPE_BRIDGE = 'bridge';

    public const MAX_NAME = 60;

    /** `last_used_at` is written at most this often, so every call does not become a write. */
    public const TOUCH_EVERY_SECONDS = 60;

    protected $table = 'gestion_ia_tokens';

    protected $guarded = ['*'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'changes_seen_at' => 'datetime',
            'silence_alerted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn (self $token) => AuditRecorder::record($token, $token->app_id === null ? null : (int) $token->app_id, 'created', [], $token->auditValues()));

        static::updated(function (self $token): void {
            if ($token->wasChanged('revoked_at') && $token->revoked_at !== null) {
                AuditRecorder::record($token, $token->app_id === null ? null : (int) $token->app_id, 'revoked', [], $token->auditValues());
            }
        });
    }

    /** A new random token. The caller shows it once and stores only hashFor() of it. */
    public static function generate(): string
    {
        return self::PREFIX.rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function hashFor(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Makes a project token for the app and returns the plain token (shown once) with its row.
     *
     * @return array{0: string, 1: self}
     */
    public static function issueForApp(TrackedApp $app, string $name): array
    {
        $plain = self::generate();

        $token = new self;
        $token->scope = self::SCOPE_PROJECT;
        $token->app_id = $app->getKey();
        $token->name = mb_substr(trim($name), 0, self::MAX_NAME);
        $token->token_hash = self::hashFor($plain);
        $token->save();

        return [$plain, $token];
    }

    /**
     * Makes the hub's bridge token (G3, no app) and returns the plain token (shown once) with its row. The caller makes
     * sure there is no other active bridge token.
     *
     * @return array{0: string, 1: self}
     */
    public static function issueBridge(string $name): array
    {
        $plain = self::generate();

        $token = new self;
        $token->scope = self::SCOPE_BRIDGE;
        $token->app_id = null;
        $token->name = mb_substr(trim($name), 0, self::MAX_NAME);
        $token->token_hash = self::hashFor($plain);
        $token->save();

        return [$plain, $token];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function revoke(): void
    {
        if ($this->revoked_at === null) {
            $this->revoked_at = now();
            $this->save();
        }
    }

    /** Records the use, at most once every TOUCH_EVERY_SECONDS. A plain query: it is not an audited change. */
    public function touchUsed(): void
    {
        $now = now();
        if ($this->last_used_at !== null && $this->last_used_at->gt($now->copy()->subSeconds(self::TOUCH_EVERY_SECONDS))) {
            return;
        }

        self::query()->whereKey($this->getKey())->update(['last_used_at' => $now]);
        $this->last_used_at = $now;
        $this->syncOriginalAttribute('last_used_at');
    }

    /**
     * Records a call of `GET /bridge/changes` (contract 1.5), at most once every TOUCH_EVERY_SECONDS: the heartbeat that
     * BridgeSilenceNotifier watches. A plain query: it is not an audited change.
     */
    public function touchChanges(): void
    {
        $now = now();
        if ($this->changes_seen_at !== null && $this->changes_seen_at->gt($now->copy()->subSeconds(self::TOUCH_EVERY_SECONDS))) {
            return;
        }

        self::query()->whereKey($this->getKey())->update(['changes_seen_at' => $now]);
        $this->changes_seen_at = $now;
        $this->syncOriginalAttribute('changes_seen_at');
    }

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /** @return array<string, mixed> */
    private function auditValues(): array
    {
        return ['token' => $this->name, 'scope' => $this->scope];
    }
}

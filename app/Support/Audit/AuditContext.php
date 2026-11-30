<?php

namespace App\Support\Audit;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Who is changing data, and through which channel, for the audit log.
 *
 * Without a context the actor is the signed-in user (none in the console) and
 * the channel is `web` for a routed HTTP request, `console` otherwise. Code that
 * writes outside a web session, such as the inbound-email job that turns a
 * reply into a comment, states both explicitly:
 *
 *     AuditContext::using('email', $sender, fn () => Comment::create([...]));
 *
 * A caller that is not a user (the API) passes a label that is stored next to the entry instead of a user:
 *
 *     AuditContext::using('api', null, fn () => $correction->complete(null), 'Panel (coordinador)');
 *
 * The previous context is restored when the callback returns or throws.
 */
final class AuditContext
{
    public const WEB = 'web';

    public const CONSOLE = 'console';

    public const EMAIL = 'email';

    /** A machine caller of the HTTP API (the Panel); it has no user, so it names itself with a label. */
    public const API = 'api';

    /** @var list<string> */
    public const CHANNELS = [self::WEB, self::CONSOLE, self::EMAIL, self::API];

    /** The most characters of an actor label (the `actor_label` column is a varchar(60)). */
    public const MAX_LABEL = 60;

    /** @var list<array{channel: string, actor: ?int, label: ?string}> */
    private static array $stack = [];

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function using(string $channel, ?User $actor, callable $callback, ?string $label = null): mixed
    {
        // The `channel` column is a varchar(16): refuse anything else before it reaches the database.
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException("Unknown audit channel [{$channel}]: use one of ".implode(', ', self::CHANNELS).'.');
        }

        self::$stack[] = [
            'channel' => $channel,
            'actor' => $actor?->getKey(),
            'label' => $label === null ? null : mb_substr(trim($label), 0, self::MAX_LABEL),
        ];

        try {
            return $callback();
        } finally {
            array_pop(self::$stack);
        }
    }

    public static function channel(): string
    {
        if (self::$stack !== []) {
            return self::$stack[array_key_last(self::$stack)]['channel'];
        }

        // `runningInConsole()` is also true while a test drives the HTTP kernel, so a
        // routed request counts as web.
        return app()->runningInConsole() && request()->route() === null ? self::CONSOLE : self::WEB;
    }

    public static function actorId(): ?int
    {
        if (self::$stack !== []) {
            return self::$stack[array_key_last(self::$stack)]['actor'];
        }

        $id = Auth::id();

        return $id === null ? null : (int) $id;
    }

    /** The label of a caller that is not a user, or null (a user, the console and the email job have none). */
    public static function actorLabel(): ?string
    {
        if (self::$stack === []) {
            return null;
        }

        $label = self::$stack[array_key_last(self::$stack)]['label'];

        return $label === '' ? null : $label;
    }
}

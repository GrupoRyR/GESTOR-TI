<?php

namespace App\Mail\Reply;

use App\Mail\Support\MailAddress;
use App\Models\TrackedApp;
use InvalidArgumentException;

/**
 * The reply tag of an e-mail: `[#APP-24-0123456789abcdef]`, the app code plus a token that binds
 * the app to ONE recipient address.
 *
 * token = first 16 hex characters of HMAC-SHA256("<app id>|<address, lower-cased>|reply-v1"), keyed with
 * a key derived (HKDF) from APP_KEY for this purpose only. Every recipient of the same e-mail gets a
 * different tag, so a reply is matched to the app AND to the address the e-mail was sent to.
 *
 * The token is not a credential. Anybody who sees the e-mail sees its tag, and anybody can write
 * a tag into a subject. All it proves is "this address was given this app's e-mail"; it lets that
 * exact address comment, and only together with the other gates of the inbound flow (a sender that
 * resolves to a known user, and a passing authentication verdict on the message headers).
 *
 * Rotating APP_KEY invalidates every outstanding tag: replies to e-mails sent before the rotation
 * are ignored (they find no valid token). That is the accepted cost; there is no second key.
 */
final class ReplyToken
{
    private const LENGTH = 16;

    private const VERSION = 'reply-v1';

    private const KEY_CONTEXT = 'tracker-reply-token';

    /** What an app code looks like (the same rule the create form enforces). */
    private const CODE = '[A-Z]{2,4}-\d{1,3}';

    /**
     * @param  TrackedApp|int  $app  the app, or its numeric id
     *
     * @throws ReplyTokenConfigurationException when APP_KEY is missing or unusable
     */
    public static function for(TrackedApp|int $app, string $email): string
    {
        $appId = $app instanceof TrackedApp ? (int) $app->getKey() : $app;

        return substr(
            hash_hmac('sha256', $appId.'|'.self::normalize($email).'|'.self::VERSION, self::key()),
            0,
            self::LENGTH,
        );
    }

    /**
     * Whether a code can be written into a tag and read back by parse().
     */
    public static function canTag(string $code): bool
    {
        return preg_match('/\A'.self::CODE.'\z/', $code) === 1;
    }

    /**
     * `[#<CODE>-<token>]` for this app and this address.
     *
     * @throws InvalidArgumentException when the app code has a shape parse() could not read back
     * @throws ReplyTokenConfigurationException when APP_KEY is missing or unusable
     */
    public static function tag(TrackedApp $app, string $email): string
    {
        return self::tagFor((string) ($app->getAttributes()['code'] ?? ''), (int) $app->getKey(), $email);
    }

    /**
     * tag() from the values it needs, for callers that hold a snapshot instead of the model.
     *
     * @throws InvalidArgumentException
     * @throws ReplyTokenConfigurationException
     */
    public static function tagFor(string $code, int $appId, string $email): string
    {
        if (! self::canTag($code)) {
            throw new InvalidArgumentException('The app code cannot be used in a reply tag.');
        }

        return '[#'.$code.'-'.self::for($appId, $email).']';
    }

    /**
     * The LAST well-formed tag in a subject, as [code, token], or null. It tolerates "RE:", "RV:", "FW:"
     * and any other text around it, and needs no key: it only reads, it does not verify.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $subject): ?array
    {
        $count = preg_match_all('/\[#('.self::CODE.')-([0-9a-f]{16})\]/', $subject, $matches, PREG_SET_ORDER);

        if ($count === false || $count === 0) {
            return null;
        }

        $last = $matches[$count - 1];

        return [$last[1], $last[2]];
    }

    /**
     * Whether $token is the token of this app for this address. Constant-time.
     *
     * @throws ReplyTokenConfigurationException when APP_KEY is missing or unusable
     */
    public static function verify(int $appId, string $email, string $token): bool
    {
        return hash_equals(self::for($appId, $email), $token);
    }

    private static function normalize(string $email): string
    {
        return MailAddress::normalize($email);
    }

    /**
     * The HMAC key: HKDF of APP_KEY (decoded when it has the `base64:` prefix) for this one purpose.
     *
     * @throws ReplyTokenConfigurationException
     */
    private static function key(): string
    {
        $appKey = config('app.key');
        $appKey = is_string($appKey) ? trim($appKey) : '';

        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7), true);
        }

        if (! is_string($appKey) || $appKey === '') {
            throw new ReplyTokenConfigurationException('The reply token cannot be computed: APP_KEY is missing or not valid.');
        }

        return hash_hkdf('sha256', $appKey, 32, self::KEY_CONTEXT);
    }
}

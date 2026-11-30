<?php

namespace App\Mail\Reply;

use App\Mail\Support\MailAddress;

/**
 * Did the receiving server vouch for the sender? The From header is just text anyone can forge, so a
 * reply is accepted only if the mail platform's own verdict in the headers says so. Two signals can accept,
 * and the rest of the rules only ever make the check STRICTER:
 *
 *  - `X-MS-Exchange-Organization-AuthAs`: every value present is `Internal` (sent from inside the tenant).
 *  - DMARC: the FIRST `Authentication-Results` header (the one the receiving server prepends) has a
 *    `dmarc=pass` clause whose `header.from=` is the domain of the From address; and no
 *    `Authentication-Results` header anywhere has a `dmarc=` clause that is not a pass, or one that is a pass
 *    for another domain, or text this code cannot read with certainty.
 *
 * `compauth` is NOT accepted (it includes implicit passes, reasons 701-704 and PTR-based ones), and neither
 * are SPF or DKIM alone, which can pass for the attacker's own domain.
 *
 * Reading a header: quoted strings and (nested, escapable) comments are removed first by a small scanner;
 * a header whose quotes or parentheses do not balance is refused outright. A verdict counts only at the
 * START of a clause (clauses are separated by ";"), so a value the sender influences, like `smtp.mailfrom`
 * or `header.d`, cannot supply one. `header.from=` must be present and equal the From domain.
 *
 * Internal mail is accepted without a DMARC verdict: a domain without a DMARC record gives `dmarc=none`.
 *
 * check() tells ONE verdict apart from the rest: `dmarc=temperror`, which the receiving server writes when it could not
 * look the policy up just now (a DNS timeout). It is not a pass and never accepts, but it is not a final answer about
 * the sender either, so the caller may leave the message for a later run. Every other non-pass verdict (fail, none,
 * permerror, bestguesspass, quarantine, an unreadable header...) is a FAIL. A header that mixes a temperror with anything
 * that is a failure is a FAIL; one that mixes it with a pass is a TEMPERROR (never a pass).
 *
 * UNVERIFIED against real Exchange Online headers: the exact names, which header is topmost in Graph's list
 * and whether Exchange strips a forged `X-MS-Exchange-Organization-*` header from outside mail have to be
 * confirmed with a real message before this is trusted (see the README's checklist).
 */
final class HeaderAuthentication
{
    /** The receiving server vouches for the sender. */
    public const PASS = 'pass';

    /** Not vouched for, for good (or for a reason this code cannot tell from that). */
    public const FAIL = 'fail';

    /** The receiving server could not check just now: not accepted, but not final either. */
    public const TEMPERROR = 'temperror';

    /**
     * @param  array<string, list<string>>  $headers  lower-cased name => values, in message order
     * @param  string|null  $fromAddress  the validated From address a DMARC pass has to be about
     */
    public static function passes(array $headers, ?string $fromAddress): bool
    {
        return self::check($headers, $fromAddress) === self::PASS;
    }

    /**
     * @param  array<string, list<string>>  $headers  lower-cased name => values, in message order
     * @param  string|null  $fromAddress  the validated From address a DMARC pass has to be about
     * @return string PASS, FAIL or TEMPERROR; only PASS accepts a message
     */
    public static function check(array $headers, ?string $fromAddress): string
    {
        $authAs = $headers['x-ms-exchange-organization-authas'] ?? [];

        if ($authAs !== [] && self::allInternal($authAs)) {
            return self::PASS;
        }

        $results = $headers['authentication-results'] ?? [];
        $domain = $fromAddress === null ? '' : self::domainOf($fromAddress);

        if ($results === [] || $domain === '') {
            return self::FAIL;
        }

        // Every header must be clean: a failure, a "none" or an unreadable text ANYWHERE rejects. A temperror, with
        // nothing worse next to it, is the only thing that is not final.
        $verdicts = array_map(fn (string $value) => self::verdict($value, $domain), $results);

        if (in_array('reject', $verdicts, true)) {
            return self::FAIL;
        }

        if (in_array('temperror', $verdicts, true)) {
            return self::TEMPERROR;
        }

        return $verdicts[0] === 'pass' ? self::PASS : self::FAIL;
    }

    /**
     * @param  list<string>  $values
     */
    private static function allInternal(array $values): bool
    {
        foreach ($values as $value) {
            if (strtolower(trim($value)) !== 'internal') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string `pass` (at least one DMARC clause and all of them aligned passes), `none` (no DMARC clause),
     *                `temperror` (a DMARC clause says temperror and every other one is a pass), or `reject`
     */
    private static function verdict(string $header, string $domain): string
    {
        $clean = self::withoutQuotesAndComments($header);

        if ($clean === null || strpbrk($clean, '"()') !== false) {
            return 'reject';
        }

        $passes = 0;
        $temporary = false;

        foreach (explode(';', $clean) as $clause) {
            if (preg_match('/^\s*dmarc=([^\s;]*)/i', $clause, $result) !== 1) {
                continue;
            }

            $value = strtolower($result[1]);

            // Keep reading: a fail or a foreign pass further on still rejects.
            if ($value === 'temperror') {
                $temporary = true;

                continue;
            }

            if ($value !== 'pass' || ! self::alignedWith($clause, $domain)) {
                return 'reject';
            }

            $passes++;
        }

        if ($temporary) {
            return 'temperror';
        }

        return $passes > 0 ? 'pass' : 'none';
    }

    /**
     * Every `header.from=` property of the clause (as a whole property name) is the From domain, and there is one.
     */
    private static function alignedWith(string $clause, string $domain): bool
    {
        if (preg_match_all('/(?<![\w.-])header\.from=([^\s;]+)/i', $clause, $matches) < 1) {
            return false;
        }

        foreach ($matches[1] as $value) {
            if (strtolower(rtrim($value, '.')) !== $domain) {
                return false;
            }
        }

        return true;
    }

    /**
     * The header with every quoted string and every comment replaced by a space, or null when they do not balance.
     * Comments nest and both kinds honour a backslash escape. One pass, no recursion, no backtracking.
     */
    private static function withoutQuotesAndComments(string $header): ?string
    {
        $out = '';
        $depth = 0;
        $quoted = false;
        $length = strlen($header);

        for ($i = 0; $i < $length; $i++) {
            $char = $header[$i];

            if ($char === '\\' && ($quoted || $depth > 0)) {
                $i++;   // the next character is escaped, whatever it is

                continue;
            }

            if ($quoted) {
                if ($char === '"') {
                    $quoted = false;
                    $out .= ' ';
                }

                continue;
            }

            if ($depth > 0) {
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')' && --$depth === 0) {
                    $out .= ' ';
                }

                continue;
            }

            if ($char === '"') {
                $quoted = true;
            } elseif ($char === '(') {
                $depth = 1;
            } elseif ($char === ')') {
                return null;   // a closing parenthesis nobody opened
            } else {
                $out .= $char;
            }
        }

        return $quoted || $depth > 0 ? null : $out;
    }

    private static function domainOf(string $address): string
    {
        $address = MailAddress::normalize($address);
        $at = strrpos($address, '@');

        return $at === false ? '' : substr($address, $at + 1);
    }
}

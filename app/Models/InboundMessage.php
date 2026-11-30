<?php

namespace App\Models;

use App\Mail\Support\PlainText;
use Carbon\CarbonInterface;
use Database\Factories\InboundMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * The inbound ledger: one row per message of the service mailbox that was looked at, whatever the
 * outcome. The poller never marks a message as read (the app holds Mail.Read only), so this table
 * is what keeps an overlapping poll from handling a message twice.
 *
 * It holds no message body, only the Message-ID, the sender address, a sanitized subject and the
 * outcome, which is enough to explain why a mail was ignored.
 */
#[Fillable(['internet_message_id', 'graph_id', 'received_at', 'sender', 'subject', 'outcome', 'reason', 'comment_id'])]
class InboundMessage extends Model
{
    /** @use HasFactory<InboundMessageFactory> */
    use HasFactory;

    public const OUTCOME_COMMENTED = 'commented';

    public const OUTCOME_IGNORED = 'ignored';

    public const OUTCOME_ERROR = 'error';

    public const OUTCOMES = [self::OUTCOME_COMMENTED, self::OUTCOME_IGNORED, self::OUTCOME_ERROR];

    private const MAX_ID = 500;

    private const MAX_SENDER = 190;

    private const MAX_SUBJECT = 255;

    private const MAX_REASON = 64;

    /**
     * Records a message once. Returns false (and writes nothing) when it was already recorded.
     *
     * The row is filed under keyFor($internetMessageId, $graphId), so a Message-ID that is useless (missing, or
     * only angle brackets and blanks) falls back to the Graph id instead of failing. Pass the RAW Message-ID, never
     * a key that keyFor() already made.
     *
     * Safe under concurrency: the unique key decides, so two pollers that overlap cannot both win.
     *
     * @throws InvalidArgumentException for an outcome that is not one of OUTCOMES, or a message with neither a usable Message-ID nor a Graph id
     */
    public static function remember(
        ?string $internetMessageId,
        CarbonInterface $receivedAt,
        string $outcome,
        ?string $reason = null,
        ?string $sender = null,
        ?string $subject = null,
        ?string $graphId = null,
        ?int $commentId = null,
    ): bool {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException("Unknown inbound outcome \"{$outcome}\".");
        }

        $id = self::keyFor($internetMessageId, $graphId);
        if ($id === '') {
            throw new InvalidArgumentException('An inbound message needs a Message-ID or a Graph id.');
        }

        $row = new self([
            'internet_message_id' => $id,
            'graph_id' => $graphId === null || $graphId === '' ? null : mb_substr($graphId, 0, 255),
            // Stored in the application timezone like every other timestamp of the app, so it reads back as the same instant.
            'received_at' => $receivedAt->copy()->setTimezone((string) config('app.timezone')),
            'sender' => self::cleanSender($sender),
            'subject' => self::cleanSubject($subject),
            'outcome' => $outcome,
            'reason' => $reason === null || $reason === '' ? null : mb_substr($reason, 0, self::MAX_REASON),
            'comment_id' => $commentId,
        ]);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * The ledger key of a message: its normalized Message-ID, or, when that is empty (missing, or nothing but angle
     * brackets and blanks, like `<>`), its Graph id. Never the empty string unless the message has neither.
     *
     * The Graph id is case-sensitive (two messages can differ only in case), so the fallback keeps its case.
     */
    public static function keyFor(?string $internetMessageId, ?string $graphId): string
    {
        $key = self::normalizeMessageId((string) $internetMessageId);

        if ($key !== '') {
            return $key;
        }

        $graphId = trim((string) $graphId);

        return $graphId === '' ? '' : self::bounded('graph:'.$graphId);
    }

    /**
     * The form used to compare Message-IDs: trimmed, without the angle brackets, ASCII letters lower-cased, then
     * bounded (see bounded()). Only ASCII letters are folded: a non-ASCII letter that a Unicode fold would map onto an
     * ASCII one (the Kelvin sign U+212A folds to `k`) must not be able to alias another id. May be empty (`<>`): see keyFor().
     */
    public static function normalizeMessageId(string $id): string
    {
        $id = trim(trim($id), " \t\r\n<>");

        // strtolower() is byte-wise and ASCII-only since PHP 8, so it never touches a multibyte letter.
        return self::bounded(strtolower($id));
    }

    /**
     * An id that would not fit the column, or that is not made only of printable ASCII, is replaced by its SHA-256: the
     * ledger compares keys byte for byte (a binary collation), and a key that carried an accent, a zero-width or an
     * otherwise look-alike character could never be confused with another one that way. The empty string stays empty.
     */
    private static function bounded(string $id): string
    {
        if (strlen($id) > self::MAX_ID - 8 || preg_match('/[^\x20-\x7E]/', $id) === 1) {
            return 'sha256:'.hash('sha256', $id);
        }

        return $id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'comment_id' => 'integer',
        ];
    }

    private static function cleanSender(?string $sender): ?string
    {
        $sender = mb_strtolower(PlainText::line((string) $sender));

        return $sender === '' ? null : mb_substr($sender, 0, self::MAX_SENDER);
    }

    private static function cleanSubject(?string $subject): ?string
    {
        // The subject of a reply carries the recipient's reply tag: it would sit in the ledger for months, so the
        // token is masked and only the code stays.
        $subject = (string) preg_replace('/\[#([A-Z]{2,4}-\d{1,3})-[0-9a-f]{16}\]/', '[#$1-…]', (string) $subject);
        $subject = PlainText::line($subject);

        return $subject === '' ? null : mb_substr($subject, 0, self::MAX_SUBJECT);
    }
}

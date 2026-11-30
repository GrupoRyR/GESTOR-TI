<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a request's thread: a question of the office coordinator (through the bridge) or an answer of the
 * requester (from the panel). The coordinator's side has no author name: the hub never sends people.
 */
class AppRequestMessage extends Model
{
    public const SIDE_REQUESTER = 'requester';

    public const SIDE_COORDINATOR = 'coordinator';

    protected $table = 'app_request_messages';

    protected $guarded = ['*'];

    /**
     * @return BelongsTo<AppRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AppRequest::class, 'app_request_id');
    }

    public function isFromRequester(): bool
    {
        return $this->side === self::SIDE_REQUESTER;
    }
}

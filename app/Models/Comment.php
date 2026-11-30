<?php

namespace App\Models;

use App\Observers\CommentObserver;
use App\Support\Audit\Auditable;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on an app. `kind` is `comment` or `email` (a reply received by mail).
 */
#[Fillable(['app_id', 'user_id', 'kind', 'body', 'source_message_id'])]
#[ObservedBy(CommentObserver::class)]
class Comment extends Model
{
    use Auditable;

    /** @use HasFactory<CommentFactory> */
    use HasFactory;

    public const KIND_COMMENT = 'comment';

    public const KIND_EMAIL = 'email';

    /**
     * @return BelongsTo<TrackedApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(TrackedApp::class, 'app_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

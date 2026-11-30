<?php

namespace App\Observers;

use App\Models\Comment;
use App\Support\Audit\AuditRecorder;

/**
 * Records every new comment. Comments are append-only, so creation is the only
 * event; the body is stored whole because the daily digest reads it from here.
 */
class CommentObserver
{
    public function created(Comment $comment): void
    {
        AuditRecorder::record($comment, (int) $comment->app_id, 'created', [], [
            'comment_id' => $comment->getKey(),
            'kind' => $comment->kind ?? Comment::KIND_COMMENT,
            'body' => (string) $comment->body,
        ]);
    }
}

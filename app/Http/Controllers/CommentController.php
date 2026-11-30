<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCommentRequest;
use App\Models\Comment;
use App\Models\TrackedApp;
use Illuminate\Http\RedirectResponse;

class CommentController extends Controller
{
    /**
     * Comments are append-only: there is no edit or delete route.
     */
    public function store(StoreCommentRequest $request, TrackedApp $app): RedirectResponse
    {
        $comment = new Comment(['body' => $request->validated('body')]);
        // Assigned explicitly, never from input.
        $comment->app_id = $app->getKey();
        $comment->user_id = $request->user()->getKey();
        $comment->kind = Comment::KIND_COMMENT;
        $comment->save();

        return redirect(route('apps.show', $app).'#comentarios')->with('status', 'Comentario agregado.');
    }
}

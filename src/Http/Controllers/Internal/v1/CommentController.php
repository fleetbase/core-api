<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Http\Requests\Internal\BulkDeleteRequest;
use Fleetbase\Models\Comment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentController extends FleetbaseController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'comments';

    /**
     * Only its author changes a comment (the resource says so to the console as `editable`).
     */
    public function onBeforeUpdate(Request $request, Comment $comment): ?JsonResponse
    {
        return $this->refuseUnlessAuthor($comment);
    }

    /**
     * Only its author deletes a comment.
     */
    public function deleteRecord($id, Request $request)
    {
        $comment = Comment::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->first();

        return ($comment ? $this->refuseUnlessAuthor($comment) : null) ?? parent::deleteRecord($id, $request);
    }

    /**
     * Refuses all of them when one is not the user's own.
     */
    public function bulkDelete(BulkDeleteRequest $request)
    {
        $ids      = (array) $request->input('ids', []);
        $ofOthers = Comment::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))
            ->get()
            ->first(fn (Comment $comment) => !$this->isAuthor($comment));

        return ($ofOthers ? $this->refuseUnlessAuthor($ofOthers) : null) ?? parent::bulkDelete($request);
    }

    private function isAuthor(Comment $comment): bool
    {
        return $comment->author_uuid !== null && $comment->author_uuid === session('user');
    }

    private function refuseUnlessAuthor(Comment $comment): ?JsonResponse
    {
        return $this->isAuthor($comment) ? null : response()->error('Only the author of a comment can change or delete it.', 403);
    }
}

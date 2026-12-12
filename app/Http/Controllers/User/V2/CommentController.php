<?php

namespace App\Http\Controllers\User\V2;

use App\Models\Comment;
use App\Models\Site;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController as BaseController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class CommentController extends BaseController
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'commentable_type' => 'required|string',
            'commentable_id' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $data = getData($request->commentable_id, $request->commentable_type);

        // A site's comments only where the site itself may be opened
        // (Site::visibleTo) — refused as a missing one is, as on getSite.
        if ($data instanceof Site && !Site::visibleTo(auth()->id())->whereKey($data->getKey())->exists()) {
            $data = null;
        }

        if (!$data) {
            return $this->sendError($request->commentable_type . ' Not Exist..!', '', 400);
        }

        $comments = $data->comment()
            ->where('status', true)
            ->with([
                'users:id,name,email,profile_picture',
                'comments' => function ($query) {
                    $query->where('status', true)
                        ->select('id', 'parent_id', 'user_id', 'comment', 'commentable_type', 'commentable_id')
                        ->limit(5);
                },
                'comments.users' => function ($query) {
                    $query->select('id', 'name', 'email', 'profile_picture');
                },
            ])
            ->latest()
            ->paginateSafe();


        return $this->sendResponse($comments, 'Comments successfully Retrieved...!');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'parent_id' => 'nullable|numeric|exists:comments,id',
            'comment' => 'required|string',
            'commentable_type' => 'required|string',
            'commentable_id' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $data = getData($request->commentable_id, $request->commentable_type);

        if (!$data) {
            return $this->sendError($request->commentable_type . ' Not Exist..!', '', 400);
        }

        $commentableType = "App\\Models\\" . $request->commentable_type;

        $existingComment = $data->comment()
            ->where([
                'user_id' => auth()->id(),
                'comment' => $request->comment
            ])
            ->whereHasMorph('commentable', $commentableType, function ($subquery) use ($request) {
                $subquery->where('id', $request->commentable_id);
            })->first();

        if ($existingComment) {
            return $this->sendResponse(null, 'Same comment is not allowed');
        } else {
            $comment = [
                'user_id' => auth()->id(),
                'comment' => $request->comment,
                'parent_id' => $request->parent_id,
                'status' => false,
            ];

            $data->comment()->create(array_filter($comment, fn($v) => $v !== null));
        }

        return $this->sendResponse(['pending' => true], 'Comment submitted and awaiting approval.');
    }

    /**
     * Display the specified resource.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function getComment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:comments,id',
        ], [
            'id.exists' => 'Invalid record'
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $comment = Comment::where('user_id', auth()->id())
            ->find($request->id);

        return $this->sendResponse($comment, 'Comment successfully Retrieved...!');
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function updateComment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:comments,id',
            'comment' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $comment = Comment::where('id', $request->id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$comment) {
            return $this->sendError('Comment not found or you are not authorized to edit it.', '', 403);
        }

        $comment->update([
            'comment' => $request->comment,
            'status'  => false,
        ]);

        return $this->sendResponse(['pending' => true], 'Comment updated and awaiting approval.');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function deleteComment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:comments,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $comment = Comment::where('id', $request->id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$comment) {
            return $this->sendError('Comment not found or you are not authorized to delete it.', '', 403);
        }

        $comment->delete();

        return $this->sendResponse(null, 'Comment deleted successfully.');
    }
}

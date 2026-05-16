<?php

namespace App\Http\Controllers\API\Forum;

use App\Events\CommentCreated;
use App\Http\Controllers\Controller;
use App\Models\{ForumTopic, ForumComment};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Helpers\ApiResponse;
use App\Http\Resources\ForumCommentResource;
use App\Http\Resources\ForumTopicListResource;
use Illuminate\Validation\ValidationException;
use App\Services\TranslationService;
use App\Services\Storage\S3StorageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\ForumTopicShowResource;

class ForumCommentController extends Controller
{
    public function __construct(
        protected TranslationService $translationService,
        protected S3StorageService $storage
    ) {}

    /**
     * Store a newly created forum comment or reply.
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */

    public function store(Request $request)
    {
        Log::info('Forum comment creation started');

        try {
            DB::beginTransaction();

            $user = auth()->user();
            if (!$user) {
                return ApiResponse::error(__('messages.unauthenticated'), 401);
            }

            $data = $request->validate([
                'topic_id' => 'required|uuid|exists:forum_topics,id',
                'body'     => 'required|string|max:2000',
                'parent_id' => 'nullable|uuid|exists:forum_comments,id', // optional for reply
            ]);

            // Ensure topic is approved
            $topic = ForumTopic::where('id', $data['topic_id'])
                ->where('status', 'approved')
                ->first();

            if (!$topic) {
                return ApiResponse::error(__('messages.forum_topic_not_approved'), 403);
            }

            // Optional: validate parent comment belongs to same topic
            if (!empty($data['parent_id'])) {
                $parent = ForumComment::where('id', $data['parent_id'])
                    ->where('topic_id', $data['topic_id'])
                    ->first();
                if (!$parent) {
                    return ApiResponse::error(__('messages.invalid_parent_comment'), 422);
                }
            }

            $comment = ForumComment::create([
                'topic_id'   => $topic->id,
                'user_id'    => $user->id,
                'body'       => $data['body'],
                'is_hidden'  => false,
                'is_flagged' => false,
                'parent_id'  => $data['parent_id'] ?? null,
            ]);

            // Only increment topic comment count for top-level comments
            if (empty($data['parent_id'])) {
                $topic->increment('comment_count');
            }

            DB::commit();

            // user badge evaluation
            event(new CommentCreated($comment->user_id));

            $comment->load('author:id,name,avatar');

            return ApiResponse::success(
                new ForumCommentResource($comment),
                __('messages.forum_comment_created')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Forum comment creation failed: ' . $e->getMessage());
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    /**
     * Display a listing of the forum comments for a topic.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $topicId
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request, string $topicId)
    {
        Log::info('Fetching forum comments', ['topic_id' => $topicId]);

        try {
            $topic = ForumTopic::where('id', $topicId)
                ->where('status', 'approved')
                ->first();

            if (!$topic) {
                return ApiResponse::error(__('messages.forum_topic_not_found'), 404);
            }

            // Fetch top-level comments only
            $comments = ForumComment::where('topic_id', $topicId)
                ->whereNull('parent_id')
                ->where('is_hidden', false)
                ->with([
                    'author:id,name,avatar',
                    'votes:id,user_id,vote,votable_id',
                    'author.badges',
                    'replies' => function ($q) {
                        $q->with([
                            'author:id,name,avatar',
                            'votes:id,user_id,vote,votable_id',
                            'author.badges'
                        ]);
                    }
                ])
                ->latest()
                ->paginate($request->get('per_page', 10));

            return ForumCommentResource::collection($comments);
        } catch (\Exception $e) {
            Log::error('Fetch forum comments failed: ' . $e->getMessage());
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }
}

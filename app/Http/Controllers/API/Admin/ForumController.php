<?php

namespace App\Http\Controllers\API\Admin;

use App\Constants\Role;
use App\Events\NotifyForumFlagged;
use App\Events\NotifyTopicApproved;
use App\Events\TopicApproved;
use App\Http\Controllers\Controller;
use App\Models\{ForumTopic, AdminActionLog, ForumComment, ForumFlag};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Helpers\ApiResponse;
use App\Http\Resources\ForumFlagResource;
use Illuminate\Validation\ValidationException;
use App\Services\TranslationService;
use App\Services\OpenAIService;
use App\Services\Storage\S3StorageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\ForumTopicListResource;

class ForumController extends Controller
{
    public function __construct(
        protected TranslationService $translationService,
        protected OpenAIService $openAIService,
        protected S3StorageService $storage,
    ) {}

    public function list(Request $request)
    {
        try {
            $locale = app()->getLocale();
            // Dropdown Mode (Lightweight)
            if ($request->boolean('dropdown')) {
                $topics = ForumTopic::approved()
                    ->forLocale($locale)
                    ->select('id', 'title')
                    ->orderBy('title', 'asc')
                    ->get()
                    ->map(function ($topic) {
                        return [
                            'id' => $topic->id,
                            'title' => $topic->title ?? 'Untitled',
                        ];
                    });

                return ApiResponse::success(
                    $topics,
                    $this->translationService->getTranslationForApiResponse('forum_topics_dropdown_fetched', 'messages')
                );
            }
            // Allowed filters
            $allowedStatuses = ['pending', 'approved', 'rejected'];

            // Defaults
            $status = $request->get('status', 'pending');
            $locale = $request->get('locale', app()->getLocale());

            // Validate status
            if (!in_array($status, $allowedStatuses)) {
                return ApiResponse::error(
                    'Invalid status. Allowed values: pending, approved, rejected.',
                    422
                );
            }

            Log::info('Admin fetching forum topics', [
                'status' => $status,
                'locale' => $locale
            ]);

            $topics = ForumTopic::where('status', $status)
                ->where('locale', $locale)
                ->with('author', 'images', 'author.badges', 'flags')
                ->latest()
                ->paginate($request->get('per_page', 20));

            return ForumTopicListResource::collection($topics);
        } catch (\Exception $e) {
            Log::error('Fetch forum topics failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Unable to fetch forum topics.',
                500
            );
        }
    }

    public function moderate(Request $request, string $id)
    {
        Log::info('Admin moderating forum topic', ['topic_id' => $id]);

        try {
            DB::beginTransaction();

            // Validate input
            $data = $request->validate([
                'action'            => 'required|in:approve,reject',
                'rejection_reason'  => 'required_if:action,reject|string|max:500',
            ]);

            // Fetch only pending topics
            $topic = ForumTopic::where('id', $id)
                ->where('status', 'pending')
                ->firstOrFail();

            // Handle APPROVE
            if ($data['action'] === 'approve') {
                $topic->update([
                    'status'      => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                ]);

                AdminActionLog::create([
                    'admin_id'    => auth()->id(),
                    'action'      => 'topic_approved',
                    'target_type' => 'topic',
                    'target_id'   => $topic->id,
                ]);
            }

            // Handle REJECT
            if ($data['action'] === 'reject') {
                $topic->update([
                    'status'           => 'rejected',
                    'rejection_reason' => $data['rejection_reason'],
                ]);

                AdminActionLog::create([
                    'admin_id'    => auth()->id(),
                    'action'      => 'topic_rejected',
                    'target_type' => 'topic',
                    'target_id'   => $topic->id,
                    'metadata'    => [
                        'reason' => $data['rejection_reason']
                    ]
                ]);
            }

            DB::commit();

            if ($data['action'] === 'approve') {
                // user badge evaluation
                event(new TopicApproved($topic->user_id));

                // topic approved event
                event(new NotifyTopicApproved($topic->user_id, [
                    'topic_id' => $topic->id,
                    'title'    => $topic->title,
                    'slug'     => $topic->slug,
                ]));
            }

            Log::info('Forum topic moderated successfully', [
                'topic_id' => $id,
                'action'   => $data['action']
            ]);

            return ApiResponse::success(
                $topic,
                'Topic ' . $data['action'] . 'd successfully.'
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            return ApiResponse::error(
                'Topic not found or already processed',
                404
            );
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Moderate topic failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Unable to process topic moderation.',
                500
            );
        }
    }

    public function toggleVisibility(string $id)
    {
        Log::info('Toggling forum comment visibility', [
            'comment_id' => $id
        ]);

        try {
            $user = auth()->user('sanctum');
            $user->loadMissing('roles');

            if (!$user || !$user->hasRole('Super Admin')) {
                return ApiResponse::error(
                    __('messages.unauthorized_action'),
                    403
                );
            }

            $comment = ForumComment::find($id);

            if (!$comment) {
                return ApiResponse::error(
                    __('messages.forum_comment_not_found'),
                    404
                );
            }

            $comment->update([
                'is_hidden' => !$comment->is_hidden
            ]);

            return ApiResponse::success(
                $comment,
                __('messages.forum_comment_visibility_updated')
            );
        } catch (\Exception $e) {
            Log::error('Toggle comment visibility failed: ' . $e->getMessage());
            return ApiResponse::error(
                __('messages.something_went_wrong'),
                500
            );
        }
    }

    public function destroy(string $id)
    {
        Log::info('Forum comment deletion started', [
            'comment_id' => $id
        ]);

        try {
            $user = auth()->user('sanctum');
            $user->loadMissing('roles');

            if (!$user) {
                return ApiResponse::error(
                    __('messages.unauthenticated'),
                    401
                );
            }

            $comment = ForumComment::find($id);
            $topic = ForumTopic::find($comment->topic_id);

            if (!$comment) {
                return ApiResponse::error(
                    __('messages.forum_comment_not_found'),
                    404
                );
            }

            if ($comment->user_id !== $user->id && !$user->hasRole(Role::SUPER_ADMIN)) {
                return ApiResponse::error(
                    __('messages.unauthorized_action'),
                    403
                );
            }

            $comment->delete();
            $topic->decrement('comment_count');

            Log::info('Forum comment deleted', [
                'comment_id' => $id,
                'deleted_by' => $user->id
            ]);

            return ApiResponse::success(
                null,
                __('messages.forum_comment_deleted')
            );
        } catch (\Exception $e) {
            Log::error('Delete forum comment failed: ' . $e->getMessage());
            return ApiResponse::error(
                __('messages.something_went_wrong'),
                500
            );
        }
    }

    /**
     * Flag a topic or comment
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     * 
     * Request:
     * {
     *    "type": "topic" | "comment",
     *    "id": "UUID of topic or comment",
     *    "reason": "optional reason string"
     * }
     */
    public function flag(Request $request)
    {
        Log::info('Forum flag started', ['request' => $request->all()]);

        try {
            DB::beginTransaction();

            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error(__('messages.unauthenticated'), 401);
            }

            $data = $request->validate([
                'type' => 'required|in:topic,comment',
                'id' => 'required|uuid',
                'reason' => 'nullable|string',
            ]);

            // Fetch entity
            if ($data['type'] === 'topic') {
                $entity = ForumTopic::where('id', $data['id'])
                    ->where('is_hidden', false)
                    ->first();
            } else {
                $entity = ForumComment::where('id', $data['id'])
                    ->where('is_hidden', false)
                    ->first();
            }

            if (!$entity) {
                return ApiResponse::error(
                    $data['type'] === 'topic'
                        ? __('messages.forum_topic_not_found')
                        : __('messages.forum_comment_not_found'),
                    404
                );
            }

            // Create flag
            ForumFlag::create([
                'user_id' => $user->id,
                'flagged_type' => $data['type'],
                'flagged_id' => $entity->id,
                'reason' => $data['reason'] ?? null,
            ]);

            $entity->is_flagged = true;
            $entity->save();

            DB::commit();
            // Notify content owner
            if ($data['type'] === 'topic') {
                event(new NotifyForumFlagged($entity->user_id, [
                    'flagged_type' => $data['type'],
                    'entity'   => $entity,
                    'reason' => $data['reason'] ?? null,
                ]));
            }


            Log::info('Forum flagged successfully', [
                'user_id' => $user->id,
                'type' => $data['type'],
                'id' => $entity->id,
            ]);

            return ApiResponse::success([
                'flagged_type' => $data['type'],
                'flagged_id' => $entity->id,
                'reason' => $data['reason'] ?? null,
            ], __('messages.forum_flagged'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Forum flag failed: ' . $e->getMessage(), ['request' => $request->all()]);
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    /**
     * List forum flags with filters
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function flagList(Request $request)
    {
        Log::info('Admin fetching forum flags', [
            'filters' => $request->all()
        ]);

        try {
            $query = ForumFlag::query()
                ->with([
                    'user:id,name,email',
                    'flagged' => function ($morph) {
                        $morph->morphWith([
                            ForumTopic::class => [
                                'author:id,name,email'
                            ],
                            ForumComment::class => [
                                'author:id,name,email',
                                'topic:id,title,slug'
                            ],
                        ]);
                    }
                ]);

            // Filters
            if ($request->filled('type')) {
                $query->where('flagged_type', $request->type); // topic | comment
            }

            if ($request->filled('flagged_id')) {
                $query->where('flagged_id', $request->flagged_id);
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            if ($request->filled('confidence_min')) {
                $query->where('confidence_score', '>=', $request->confidence_min);
            }

            if ($request->filled('confidence_max')) {
                $query->where('confidence_score', '<=', $request->confidence_max);
            }

            $flags = $query
                ->latest()
                ->paginate($request->get('per_page', 20));

            return ForumFlagResource::collection($flags);
        } catch (\Exception $e) {
            Log::error('Admin fetch forum flags failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                __('messages.something_went_wrong'),
                500
            );
        }
    }

    public function aiReview(Request $request, $id)
    {
        Log::info('Manual AI review of forum topic started for topic ID: ' . $id);

        // Fetch topic
        $topic = ForumTopic::find($id);
        if (!$topic) {
            return ApiResponse::error(
                __('messages.forum_topic_not_found'),
                404
            );
        }
        // Drafts should not be auto-moderated unless admin wants
        if ($topic->status === 'draft') {
            return ApiResponse::error(
                __('Draft topics must be published before AI review.'),
                422
            );
        }

        try {
            $topic->load('tags');

            $tagNames = $topic->tags->pluck('name')->toArray();

            $moderation = $this->openAIService->moderateContent(
                $topic->title,
                $topic->body,
                $tagNames
            );

            $newStatus = match ($moderation['decision']) {
                'approved'       => 'approved',
                'pending_review' => 'pending',
                'rejected'       => 'rejected',
            };

            $topic->update([
                'ai_decision' => $moderation['decision'],
                'ai_reason'   => $moderation['reason'],
                'status'      => $newStatus,
            ]);

            return ApiResponse::success([
                'topic_id'   => $topic->id,
                'decision'   => $moderation['decision'],
                'reason'     => $moderation['reason'],
                'status'     => $newStatus,
            ], __('AI moderation review completed'));
        } catch (\Throwable $e) {
            Log::error('Manual AI Review Failed', [
                'topic_id' => $topic->id,
                'error'    => $e->getMessage(),
            ]);

            return ApiResponse::error(
                __('AI moderation failed. Please try again later.'),
                500
            );
        }
    }
}

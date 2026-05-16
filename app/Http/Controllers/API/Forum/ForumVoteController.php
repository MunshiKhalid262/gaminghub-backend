<?php

namespace App\Http\Controllers\API\Forum;

use App\Events\VoteReceived;
use App\Http\Controllers\Controller;
use App\Models\{ForumComment, ForumVote, ForumTopic};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Helpers\ApiResponse;
use Illuminate\Validation\ValidationException;
use App\Services\TranslationService;
use App\Services\Storage\S3StorageService;

class ForumVoteController extends Controller
{
    public function __construct(
        protected TranslationService $translationService,
        protected S3StorageService $storage
    ) {}

    public function commentVote(Request $request, string $commentId)
    {
        Log::info('Forum comment vote started', ['comment_id' => $commentId]);

        try {
            DB::beginTransaction();

            $user = auth()->user();
            if (!$user) {
                return ApiResponse::error(__('messages.unauthenticated'), 401);
            }

            $data = $request->validate([
                'vote' => 'required|in:up,down',
            ]);

            $comment = ForumComment::where('id', $commentId)
                ->where('is_hidden', false)
                ->lockForUpdate()
                ->first();

            if (!$comment) {
                return ApiResponse::error(__('messages.forum_comment_not_found'), 404);
            }

            $existingVote = ForumVote::where([
                'user_id'      => $user->id,
                'votable_id'   => $comment->id,
                'votable_type' => 'comment',
            ])->first();

            // SAME vote → remove
            if ($existingVote && $existingVote->vote === $data['vote']) {

                if ($data['vote'] === 'up' && $comment->upvote_count > 0) {
                    $comment->decrement('upvote_count');
                }

                if ($data['vote'] === 'down' && $comment->downvote_count > 0) {
                    $comment->decrement('downvote_count');
                }

                $existingVote->delete();

                DB::commit();

                return ApiResponse::success([
                    'action' => 'removed'
                ], __('messages.forum_vote_removed'));
            }

            // CHANGE vote
            if ($existingVote) {
                if ($existingVote->vote === 'up') {
                    $comment->decrement('upvote_count');
                    $comment->increment('downvote_count');
                } else {
                    $comment->decrement('downvote_count');
                    $comment->increment('upvote_count');
                }

                $existingVote->update(['vote' => $data['vote']]);

                DB::commit();

                return ApiResponse::success([
                    'action' => 'updated',
                    'vote'   => $data['vote'],
                    'upvote_count' => $comment->upvote_count,
                    'downvote_count' => $comment->downvote_count,
                ], __('messages.forum_vote_updated'));
            }

            // NEW vote
            ForumVote::create([
                'user_id'      => $user->id,
                'votable_id'   => $comment->id,
                'votable_type' => 'comment',
                'vote'         => $data['vote'],
            ]);

            $data['vote'] === 'up'
                ? $comment->increment('upvote_count')
                : $comment->increment('downvote_count');

            DB::commit();

            return ApiResponse::success([
                'action' => 'created',
                'vote'   => $data['vote'],
                'upvote_count' => $comment->upvote_count,
                'downvote_count' => $comment->downvote_count,
            ], __('messages.forum_vote_created'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Forum comment vote failed: ' . $e->getMessage());
            return ApiResponse::error(__('messages.something_went_wrong'), 500);
        }
    }

    public function topicVote(Request $request, string $topicId)
    {
        Log::info('Forum topic vote started', ['topic_id' => $topicId]);

        try {
            DB::beginTransaction();

            $user = auth('sanctum')->user();
            if (!$user) {
                return ApiResponse::error(__('messages.unauthenticated'), 401);
            }

            $data = $request->validate([
                'vote' => 'required|in:up,down',
            ]);

            $topic = ForumTopic::where('id', $topicId)
                ->where('status', 'approved')
                ->lockForUpdate()
                ->first();

            if (!$topic) {
                return ApiResponse::error(
                    __('messages.forum_topic_not_found'),
                    404
                );
            }

            $existingVote = ForumVote::where([
                'user_id'      => $user->id,
                'votable_id'   => $topic->id,
                'votable_type' => 'topic',
            ])->lockForUpdate()->first();

            // 🔁 SAME vote → remove
            if ($existingVote && $existingVote->vote === $data['vote']) {

                if ($data['vote'] === 'up') {
                    DB::table('forum_topics')
                        ->where('id', $topic->id)
                        ->update(['upvote_count' => DB::raw('GREATEST(upvote_count - 1, 0)')]);
                } else {
                    DB::table('forum_topics')
                        ->where('id', $topic->id)
                        ->update(['downvote_count' => DB::raw('GREATEST(downvote_count - 1, 0)')]);
                }

                $existingVote->delete();

                DB::commit();

                $topic->refresh();

                return ApiResponse::success(
                    [
                        'action'         => 'removed',
                        'upvote_count'   => (int) $topic->upvote_count,
                        'downvote_count' => (int) $topic->downvote_count,
                    ],
                    __('messages.forum_vote_removed')
                );
            }

            // 🔄 CHANGE vote
            if ($existingVote) {

                if ($existingVote->vote === 'up') {
                    DB::table('forum_topics')
                        ->where('id', $topic->id)
                        ->update([
                            'upvote_count'   => DB::raw('GREATEST(upvote_count - 1, 0)'),
                            'downvote_count' => DB::raw('downvote_count + 1'),
                        ]);
                } else {
                    DB::table('forum_topics')
                        ->where('id', $topic->id)
                        ->update([
                            'downvote_count' => DB::raw('GREATEST(downvote_count - 1, 0)'),
                            'upvote_count'   => DB::raw('upvote_count + 1'),
                        ]);
                }

                $existingVote->update(['vote' => $data['vote']]);

                DB::commit();

                $topic->refresh();

                return ApiResponse::success(
                    [
                        'action'         => 'updated',
                        'vote'           => $data['vote'],
                        'upvote_count'   => (int) $topic->upvote_count,
                        'downvote_count' => (int) $topic->downvote_count,
                    ],
                    __('messages.forum_vote_updated')
                );
            }

            // ➕ NEW vote
            ForumVote::create([
                'user_id'      => $user->id,
                'votable_id'   => $topic->id,
                'votable_type' => 'topic',
                'vote'         => $data['vote'],
            ]);

            if ($data['vote'] === 'up') {
                DB::table('forum_topics')
                    ->where('id', $topic->id)
                    ->update(['upvote_count' => DB::raw('upvote_count + 1')]);
            } else {
                DB::table('forum_topics')
                    ->where('id', $topic->id)
                    ->update(['downvote_count' => DB::raw('downvote_count + 1')]);
            }

            DB::commit();

            event(new VoteReceived($topic->user_id));

            $topic->refresh();

            return ApiResponse::success(
                [
                    'action'         => 'created',
                    'vote'           => $data['vote'],
                    'upvote_count'   => (int) $topic->upvote_count,
                    'downvote_count' => (int) $topic->downvote_count,
                ],
                __('messages.forum_vote_created')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Forum topic vote failed: ' . $e->getMessage());
            return ApiResponse::error(
                __('messages.something_went_wrong'),
                500
            );
        }
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\{SocialAccount, Stream, StreamComment, StreamReaction, StreamPoll, StreamPollOption, StreamPollVote};
use App\Helpers\ApiResponse;
use App\Services\Twitch\TwitchService;
use App\Events\{
    StreamCommentCreated,
    StreamReactionCreated,
    StreamPollCreated,
    StreamPollVoteCreated
};
use App\Helpers\DbHelper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;

class LiveStreamController extends Controller
{
    protected S3StorageService $storage;
    protected TwitchService $twitch;
    protected TranslationService $translationService;

    public function __construct(TwitchService $twitch, S3StorageService $storage, TranslationService $translationService)
    {
        $this->twitch = $twitch;
        $this->storage = $storage;
        $this->translationService = $translationService;
    }
    /**
     * Toggle user live status on Twitch
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function toggleLive(Request $request)
    {
        $request->validate([
            'go_live' => 'required|boolean',
        ]);

        $user = Auth::user();

        $twitchAccount = SocialAccount::where('user_id', $user->id)
            ->where('provider', 'twitch')
            ->first();

        if (!$twitchAccount || !$twitchAccount->username) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('connect_twitch_account', 'messages'), 400);
        }

        // Provide Twitch Go Live Stream Dashboard URL
        $goLiveUrl = "https://dashboard.twitch.tv/u/{$twitchAccount->username}/stream-manager";


        // Update user live status
        $user->is_live = $request->go_live;
        $user->save();

        // Call internal Twitch-like event
        $eventType = $request->go_live ? 'stream.online' : 'stream.offline';

        $payload = [
            'broadcaster_user_id' => $twitchAccount->provider_id,
            'id' => uniqid() // optional stream id for 'online'
        ];

        $this->twitch->handleEvent($request, $eventType, $payload);

        $message = $user->is_live
            ? $this->translationService->getTranslationForApiResponse('you_are_now_live', 'messages')
            : $this->translationService->getTranslationForApiResponse('live_stream_ended', 'messages');

        return ApiResponse::success([
            'success' => true,
            'is_live' => $user->is_live,
            'go_live_url' => $user->is_live ? $goLiveUrl : null,
        ], $message);
    }

    /**
     * Retrieve all active live streams with comments, polls, and reactions
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function streams(Request $request)
    {
        try {
            $authUserId = $request->query('auth_user_id');
            $userId     = $request->query('user_id');

            // ----------------------------------------------
            // 1. Fetch all currently live streams from DB
            //    (Webhook created/updated these, so list API
            //     only needs to read)
            // ----------------------------------------------
            $streams = Stream::whereNull('ended_at')
                ->when($userId, fn($q) => $q->where('user_id', $userId))
                ->with([
                    'user:id,name,username,avatar,cover',

                    // Comments + comment owner
                    'comments.user:id,name,username,avatar',

                    // Poll with options + votes
                    'poll.options.votes',
                ])
                ->orderBy('started_at', 'desc')
                ->get();

            if ($streams->isEmpty()) {
                return ApiResponse::success(['streams' => []]);
            }

            // Prepare AWS presigned expiry
            $expiry = config('app.aws_temp_url_expires');

            // ----------------------------------------------
            // 2. Preload reaction counts (grouped)
            // ----------------------------------------------
            $reactionCounts = StreamReaction::whereIn('stream_id', $streams->pluck('id'))
                ->select('stream_id', 'reaction_type', DB::raw('COUNT(*) as count'))
                ->groupBy('stream_id', 'reaction_type')
                ->get()
                ->groupBy('stream_id');

            // ----------------------------------------------
            // 3. Preload user reactions
            // ----------------------------------------------
            $userReactions = [];
            if ($authUserId) {
                $userReactions = StreamReaction::whereIn('stream_id', $streams->pluck('id'))
                    ->where('user_id', $authUserId)
                    ->get()
                    ->keyBy('stream_id');
            }

            // ----------------------------------------------
            // 4. Build Final Response
            // ----------------------------------------------
            $response = $streams->map(function ($stream) use ($reactionCounts, $userReactions, $authUserId, $expiry) {

                // USER (creator)
                $user = $stream->user;
                if ($user) {
                    if ($user->avatar) {
                        $user->avatar_url = $this->storage->presignedDownloadUrl($user->avatar, $expiry);
                    }
                    if ($user->cover) {
                        $user->cover_url = $this->storage->presignedDownloadUrl($user->cover, $expiry);
                    }
                }

                // COMMENTS
                $comments = $stream->comments->map(function ($c) use ($expiry) {
                    if ($c->user && $c->user->avatar) {
                        $c->user->avatar_url = $this->storage->presignedDownloadUrl($c->user->avatar, $expiry);
                    }
                    return [
                        'id'         => $c->id,
                        'comment'    => $c->message,
                        'created_at' => $c->created_at->toDateTimeString(),
                        'user' => $c->user ? [
                            'id'         => $c->user->id,
                            'name'       => $c->user->name,
                            'username'   => $c->user->username,
                            'avatar_url' => $c->user->avatar_url ?? null,
                        ] : null
                    ];
                });

                // REACTIONS
                $counts = $reactionCounts[$stream->id] ?? collect([]);

                $reactionData = [
                    'like'  => $counts->firstWhere('reaction_type', 'like')->count ?? 0,
                    'love'  => $counts->firstWhere('reaction_type', 'love')->count ?? 0,
                    'laugh' => $counts->firstWhere('reaction_type', 'laugh')->count ?? 0,
                    'angry' => $counts->firstWhere('reaction_type', 'angry')->count ?? 0,
                    'sad'   => $counts->firstWhere('reaction_type', 'sad')->count ?? 0,
                ];
                $reactionData['total'] = array_sum($reactionData);

                // User Reaction
                $userReaction = $userReactions[$stream->id]->reaction_type ?? null;

                // POLL
                $pollData = null;
                if ($stream->poll) {
                    $result = DbHelper::calculatePollResults($stream->poll);

                    $userVote = null;
                    if ($authUserId) {
                        $userVote = StreamPollVote::whereHas('option', function ($q) use ($stream) {
                            $q->where('poll_id', $stream->poll->id);
                        })
                            ->where('user_id', $authUserId)
                            ->first();
                    }

                    $pollData = array_merge($result, [
                        'already_voted'     => $userVote !== null,
                        'selected_option_id' => $userVote?->poll_option_id,
                        'created_at'        => $stream->poll->created_at,
                    ]);
                }

                return [
                    'id'              => $stream->id,
                    'session_id'      => $stream->session_id,
                    'user_id'         => $stream->user_id,
                    'provider_id'     => $stream->provider_id,
                    'username'        => $stream->username,
                    'title'           => $stream->title,
                    'game_name'       => $stream->game_name,
                    'viewer_count'    => $stream->viewer_count,
                    'thumbnail_url'   => $stream->thumbnail_url,
                    'embed_url'       => $stream->embed_url,
                    'stream_page_url' => $stream->stream_page_url,
                    'started_at'      => $stream->started_at,
                    'stream_owner'    => $authUserId && $authUserId == $stream->user_id,

                    'user' => $user ? [
                        'id'         => $user->id,
                        'name'       => $user->name,
                        'username'   => $user->username,
                        'avatar_url' => $user->avatar_url,
                        'cover_url'  => $user->cover_url,
                    ] : null,

                    'comments'  => $comments,
                    'poll'      => $pollData,

                    'reactions' => [
                        'counts'         => $reactionData,
                        'user_reaction'  => $userReaction,
                    ],
                ];
            });

            return ApiResponse::success(['streams' => $response]);
        } catch (\Exception $e) {
            Log::error("Error fetching streams", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('failed_to_fetch_streams', 'messages'),
                500
            );
        }
    }


    /**
     * Retrieve paginated comments for a specific stream
     *
     * @param int $streamId
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getComments($streamId, Request $request)
    {
        Log::info(__METHOD__ . ": Fetching comments for stream {$streamId}");

        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
            ]);
            // -----------------------------------------
            // 1. Fetch comments with user relation
            // -----------------------------------------
            $comments = StreamComment::where('stream_id', $streamId)
                ->with([
                    'user:id,name,username,avatar'
                ])
                ->orderBy('created_at', 'asc')
                ->paginate($request->get('per_page', 10));

            if ($comments->isEmpty()) {
                return ApiResponse::success(['comments' => []]);
            }

            // -----------------------------------------
            // 2. Add S3 presigned URLs to users
            // -----------------------------------------
            $comments->transform(function ($comment) {

                if ($comment->user) {

                    // Avatar
                    if ($comment->user->avatar) {
                        $comment->user->avatar_url = app('storage')->presignedDownloadUrl(
                            $comment->user->avatar,
                            config('app.aws_temp_url_expires')
                        );
                    }
                }

                return [
                    'id'          => $comment->id,
                    'stream_id'   => $comment->stream_id,
                    'user_id'     => $comment->user_id,
                    'comment'     => $comment->comment,
                    'created_at'  => $comment->created_at,

                    // User data
                    'user' => $comment->user ? [
                        'id'         => $comment->user->id,
                        'name'       => $comment->user->name,
                        'username'   => $comment->user->username,
                        'avatar_url' => $comment->user->avatar_url ?? null,
                        'cover_url'  => $comment->user->cover_url ?? null,
                    ] : null,
                ];
            });

            return ApiResponse::success(['comments' => $comments]);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Error fetching comments", [
                'stream_id' => $streamId,
                'error' => $e->getMessage()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_fetch_comments', 'messages'), 500);
        }
    }

    /**
     * Create a new comment on a stream
     *
     * @param Request $request
     * @param int $streamId
     * @return \Illuminate\Http\JsonResponse
     */
    public function postComment(Request $request, $streamId)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        try {
            $user = $request->user('sanctum');
            $stream = Stream::findOrFail($streamId);

            // Create comment
            $comment = StreamComment::create([
                'stream_id'  => $stream->id,
                'user_id'    => $user->id,
                'message'    => $request->message,
            ]);

            // Load user details
            $comment->load('user:id,name,username,avatar');

            // Attach S3 avatar URL
            if ($comment->user?->avatar) {
                $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                    $comment->user->avatar,
                    config('app.aws_temp_url_expires')
                );
            }
            $comment->comment = $request->message;

            Log::info("User {$user->id} commented on stream {$stream->id}");

            // Broadcast full comment payload to frontend
            event(new StreamCommentCreated($comment));

            // Return same payload in API response
            return ApiResponse::success([
                'comment' => [
                    'id'         => $comment->id,
                    'comment'    => $comment->message,
                    'created_at' => $comment->created_at->toDateTimeString(),
                    'user'       => [
                        'id'         => $comment->user->id,
                        'name'       => $comment->user->name,
                        'username'   => $comment->user->username,
                        'avatar_url' => $comment->user->avatar_url ?? null,
                    ]
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error("Error posting comment: " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_post_comment', 'messages'), 500);
        }
    }

    /**
     * Create a reaction on a stream (like, love, laugh, angry, sad)
     *
     * @param Request $request
     * @param int $streamId
     * @return \Illuminate\Http\JsonResponse
     */
    public function postReaction(Request $request, $streamId)
    {
        $request->validate([
            'reaction_type' => 'required|in:like,love,laugh,angry,sad',
        ]);

        try {
            $user = $request->user('sanctum');
            $stream = Stream::findOrFail($streamId);

            $reaction = DB::transaction(function () use ($stream, $user, $request) {
                return StreamReaction::create([
                    'stream_id' => $stream->id,
                    'user_id' => $user->id,
                    'reaction_type' => $request->reaction_type,
                ]);
            });

            Log::info("User {$user->id} reacted '{$request->reaction_type}' on stream {$stream->id}");

            // Broadcast event
            event(new StreamReactionCreated($reaction));

            return ApiResponse::success(['reaction' => $reaction]);
        } catch (\Exception $e) {
            Log::error("Error posting reaction: " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_post_reaction', 'messages'), 500);
        }
    }

    /**
     * Create a poll for a stream (stream owner only)
     *
     * @param Request $request
     * @param int $streamId
     * @return \Illuminate\Http\JsonResponse
     */
    public function createPoll(Request $request, $streamId)
    {
        $request->validate([
            'question' => 'required|string|max:500',
            'options' => 'required|array|min:2|max:4',
            'options.*' => 'required|string|max:200',
        ]);

        try {
            $user = $request->user('sanctum');
            $stream = Stream::findOrFail($streamId);
            // check if the user owns the stream
            if ($stream->user_id !== $user->id) {
                return ApiResponse::error('You do not have permission to create a poll for this stream.', 403);
            }

            $poll = DB::transaction(function () use ($stream, $request) {
                $poll = StreamPoll::create([
                    'stream_id' => $stream->id,
                    'question' => $request->question,
                    'starts_at' => now(),
                    'ends_at' => now()->addHours(1), // default 1 hour
                ]);

                foreach ($request->options as $optionText) {
                    StreamPollOption::create([
                        'poll_id' => $poll->id,
                        'option_text' => $optionText,
                    ]);
                }

                return $poll->load('options');
            });

            Log::info("Poll {$poll->id} created for stream {$stream->id} by user {$user->id}");

            // Broadcast event
            event(new StreamPollCreated($poll));

            return ApiResponse::success(['poll' => $poll]);
        } catch (\Exception $e) {
            Log::error("Error creating poll: " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_create_poll', 'messages'), 500);
        }
    }

    /**
     * Submit a vote on a poll option
     *
     * @param Request $request
     * @param int $streamId
     * @param int $pollId
     * @return \Illuminate\Http\JsonResponse
     */
    public function votePoll(Request $request, $streamId, $pollId)
    {
        $request->validate([
            'option_id' => 'required|string|exists:stream_poll_options,id',
        ]);

        try {
            $user = $request->user('sanctum');
            $stream = Stream::findOrFail($streamId);
            $poll = StreamPoll::where('stream_id', $stream->id)->findOrFail($pollId);

            $option = StreamPollOption::where('poll_id', $poll->id)
                ->where('id', $request->option_id)
                ->firstOrFail();

            $vote = DB::transaction(function () use ($option, $user) {
                return StreamPollVote::updateOrCreate(
                    ['poll_option_id' => $option->id, 'user_id' => $user->id],
                    []
                );
            });

            Log::info("User {$user->id} voted option {$option->id} on poll {$poll->id}");

            // Recalculate poll percentages
            $results = DbHelper::calculatePollResults($poll);

            // Broadcast event
            event(new StreamPollVoteCreated($results));

            return ApiResponse::success(['vote' => $vote]);
        } catch (\Exception $e) {
            Log::error("Error voting on poll: " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_vote_on_poll', 'messages'), 500);
        }
    }

    /**
     * Get poll details with user's selected option & vote status
     *
     * @param Request $request
     * @param int $streamId
     * @return \Illuminate\Http\JsonResponse
     */
    public function getPoll(Request $request, $streamId)
    {
        try {
            $userId = $request->user('sanctum')->id;
            $stream = Stream::findOrFail($streamId);

            // Fetch the latest active poll for this stream
            $poll = StreamPoll::with('options.votes')
                ->where('stream_id', $stream->id)
                ->latest()
                ->first();

            if (!$poll) {
                return ApiResponse::success(['poll' => null]);  // no poll found
            }

            // Calculate poll results
            $results = DbHelper::calculatePollResults($poll);

            // Find if the current user has voted
            $userVote = StreamPollVote::whereHas(
                'option',
                fn($q) => $q->where('poll_id', $poll->id)
            )
                ->where('user_id', $userId)
                ->first();

            // Prepare final payload
            $results['already_voted'] = $userVote ? true : false;
            $results['selected_option_id'] = $userVote?->poll_option_id ?? null;

            return ApiResponse::success([
                'poll' => $results
            ]);
        } catch (\Exception $e) {
            Log::error("Error fetching poll: " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_load_poll', 'messages'), 500);
        }
    }
}

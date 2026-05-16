<?php

namespace App\Observers;

use App\Models\Stream;
use App\Services\QuestVerificationService;
use App\Services\StreamService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class StreamObserver
{
    protected QuestVerificationService $questService;
    protected StreamService $streamService;

    public function __construct(QuestVerificationService $questService, StreamService $streamService)
    {
        $this->questService = $questService;
        $this->streamService = $streamService;
    }

    public function created(Stream $stream): void
    {
        try {
            // User’s FIRST stream
            $user = $stream->user;
            $this->questService->checkFirstStreamQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Stream quest check failed for user {$stream->user_id}: {$e->getMessage()}");
        }

        try {
            $wasSet = DB::table('streams')
                ->where('id', $stream->id)
                ->where('notified_live', false)
                ->update(['notified_live' => true, 'updated_at' => now()]);
            if (!$wasSet) {
                Log::info("Stream {$stream->id} has already been processed for live notifications.");
                return;
            }
            // Fetch followers of streamer
            $followers = $stream->user->followers()->distinct()->pluck('users.id');

            foreach ($followers as $followerId) {
                $this->streamService->streamStarted($stream, $followerId);
            }
            $stream->update(['notified_live' => true]);
        } catch (\Throwable $e) {
            Log::error("Stream started notification failed for stream {$stream->id}: {$e->getMessage()}");
        }
    }
}

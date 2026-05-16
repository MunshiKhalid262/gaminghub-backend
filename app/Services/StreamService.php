<?php

namespace App\Services;

use App;
use App\Models\{User, Stream};
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Events\NotifyStreamStarted;

class StreamService
{

    public function streamStarted(Stream $stream, string $followerId): void
    {
        try {
            $user = User::find($followerId);
            if (!$user) {
                Log::warning("Follower with ID {$followerId} not found.");
                return;
            }
            // send notification
            $this->notifyUser($user, $stream);
        } catch (Throwable $e) {
            Log::error("Error processing stream started for follower {$followerId}: {$e->getMessage()}");
        }
    }

    private function notifyUser($user, $stream)
    {
        try {
            $streamData = [
                'id'          => $stream->id,
                'streamer_name' => $stream->user->name,
                'user_id'     => $stream->user_id,
            ];
            $exists = DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $user->id)
                ->where('reference_type', 'stream')
                ->where('reference_id', $stream->id)
                ->where('type', 'stream.started')
                ->exists();

            if ($exists) {
                Log::info("Duplicate notification prevented for stream {$stream->id} and user {$user->id}");
                return;
            }
            DB::table('notifications')->insert([
                'id' => Str::uuid(),
                'type' => 'stream.started',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'reference_type' => 'stream',
                'reference_id' => $stream->id,
                'data' => json_encode([
                    'message' => "Your followed streamer {$stream->user->name} has started a new stream!",
                    'stream' => $streamData,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            event(new NotifyStreamStarted($user->id, $streamData));
        } catch (Throwable $e) {
            Log::info("Notification for stream {$stream->id} to user {$user->id} already exists or failed: " . $e->getMessage());
        }
    }
}

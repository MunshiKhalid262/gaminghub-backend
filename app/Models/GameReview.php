<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use App\Services\OpenAIService;
use Illuminate\Support\Facades\Log;

class GameReview extends Model
{
    use HasUuid;

    protected $table = 'game_reviews';

    protected $fillable = [
        'id',
        'game_id',
        'user_id',
        'guest_name',
        'rating',
        'comment',
        'status',
        'moderator_note',
        'ai_rejection_comment',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (GameReview $review) {
            // Only run AI moderation if status not explicitly set
            if (!empty($review->status)) {
                return;
            }

            try {
                /** @var OpenAIService $ai */
                $ai = app(OpenAIService::class);

                $title = 'Game review';
                $bodyParts = [];

                if ($review->guest_name) {
                    $bodyParts[] = 'Guest: ' . $review->guest_name;
                }

                if ($review->user_id) {
                    $bodyParts[] = 'User ID: ' . $review->user_id;
                }

                $bodyParts[] = 'Rating: ' . $review->rating . '/5';

                if ($review->comment) {
                    $bodyParts[] = 'Comment: ' . $review->comment;
                }

                $body = implode("\n", $bodyParts);

                $moderation = $ai->moderateContent($title, $body, []);

                $reason = $moderation['reason'] ?? null;

                // Append AI rejection reason into comment field (for visibility)
                if (!empty($reason)) {
                    $prefix = 'AI Comment: ' . $reason;
                    $review->ai_rejection_comment = $review->comment
                        ? $prefix . "\n\n" . $review->comment
                        : $prefix;
                }

                $review->status = match ($moderation['decision'] ?? 'pending_review') {
                    'approved'       => 'verified',
                    'pending_review' => 'inreview',
                    'rejected'       => 'rejected',
                    default          => 'inreview',
                };
            } catch (\Throwable $e) {
                Log::error('GameReview AI moderation failed', [
                    'error' => $e->getMessage(),
                ]);

                // Fail-safe: never auto-verify on error
                if (empty($review->status)) {
                    $review->status = 'inreview';
                }
            }
        });
    }

    public function game()
    {
        return $this->belongsTo(Game::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}


<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Quest;
use App\Models\GameReview;
use App\Services\QuestVerificationService;

class BackfillGameReviewQuests extends Command
{
    protected $signature = 'quests:backfill-game-reviews';

    protected $description = 'Backfill game review quests for existing users';

    public function handle(
        QuestVerificationService $questService
    ) {

        $quests = Quest::query()
            ->where('config->type', 'game_review')
            ->where('is_active', true)
            ->get();

        foreach ($quests as $quest) {

            $config = $quest->config ?? [];

            $minRating = $config['min_rating'] ?? 5;

            $target = $config['target_count'] ?? 1;

            $eligibleUsers = GameReview::query()
                ->select('user_id')
                ->whereNotNull('user_id')
                ->where('status', 'verified')
                ->where('rating', '>=', $minRating)
                ->groupBy('user_id')
                ->havingRaw(
                    'COUNT(DISTINCT game_id) >= ?',
                    [$target]
                )
                ->pluck('user_id');

            foreach ($eligibleUsers as $userId) {

                $existing = $quest->completions()
                    ->where('user_id', $userId)
                    ->exists();

                if ($existing) {
                    continue;
                }

                $quest->completions()->create([
                    'user_id' => $userId,
                    'status' => 'ready_to_claim',
                ]);

                $this->info(
                    "Created completion for user {$userId} quest {$quest->id}"
                );
            }
        }

        $this->info('Backfill completed.');
    }
}

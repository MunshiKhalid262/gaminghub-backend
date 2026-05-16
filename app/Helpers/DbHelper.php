<?php

namespace App\Helpers;

use App\Events\UserRewarded;
use App\Models\Interaction;
use Illuminate\Database\Eloquent\Model;
use App\Models\QuestCompletion;
use App\Models\RewardPointsHistory;
use App\Models\User;
use App\Models\StreamPoll;
use App\Models\Level;
use App\Models\Quest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DbHelper
{
    /**
     * Log interaction and update counter on the main table.
     *
     * @param Model $model Instance of the model (e.g., Game)
     * @param string $type 'list_view' | 'detail_view' | 'download' | 'like'
     * @param int|null $userId ID of the authenticated user
     * @return void
     */
    public static function logAndIncrement(Model $model, string $type, ?string $userId = null): void
    {
        // Only increment once per user
        $exists = $userId
            ? Interaction::where('user_id', $userId)
            ->where('interactionable_type', get_class($model))
            ->where('interactionable_id', $model->id)
            ->where('type', $type)
            ->exists()
            : false;

        if (!$exists) {
            // Increment main table counter
            $model->increment($type);

            // Log historical interaction
            Interaction::create([
                'user_id' => $userId,
                'interactionable_type' => get_class($model),
                'interactionable_id' => $model->id,
                'type' => $type,
            ]);
        }
    }

    public static function calculatePollResults(StreamPoll $poll): array
    {
        $poll->load('options.votes');

        // Count total votes for the poll
        $totalVotes = $poll->options->sum(function ($opt) {
            return $opt->votes->count();
        });

        // Prepare formatted results
        $options = $poll->options->map(function ($opt) use ($totalVotes) {
            $voteCount = $opt->votes->count();
            $percentage = $totalVotes > 0
                ? round(($voteCount / $totalVotes) * 100, 2)
                : 0;

            return [
                'id' => $opt->id,
                'option_text' => $opt->option_text,
                'votes' => $voteCount,
                'percentage' => $percentage,
            ];
        });

        return [
            'id' => $poll->id,
            'stream_id' => $poll->stream_id,
            'question' => $poll->question,
            'total_votes' => $totalVotes,
            'options' => $options,
        ];
    }

    public static function createQuestCompletion($user, $questId, $status = 'completed', $proofPath = null, $proofUrl = null)
    {
        return QuestCompletion::create([
            'user_id' => $user->id,
            'quest_id' => $questId,
            'status' => $status,
            'proof_screenshot' => $proofPath,
            'proof_url' => $proofUrl,
            'claimed_at' => now(),
        ]);
    }

    /**
     * Re-usable: award points to a user (creates history, fires event, increments reward_points).
     * Use for quest rewards or custom rewards (e.g. referral).
     *
     * @param User|object $user User model (must have ->id)
     * @param int $points Points to award (must be > 0 to do anything)
     * @param string|null $source Optional label for the reward (e.g. 'referral', or quest title)
     * @param string|null $questId Optional quest UUID for reward_points_history.quest_id
     * @param string $type DB type: 'earn' | 'redeem'
     * @param string $rewardSource DB source: 'quest' | 'referral' (default: quest)
     * @return RewardPointsHistory|null The created record, or null if points <= 0
     */
    public static function rewardUserWithPoints($user, int $points, ?string $source = null, ?string $questId = null, string $type = 'earn', string $rewardSource = 'quest'): ?RewardPointsHistory
    {
        if ($points <= 0) {
            return null;
        }

        $reward = RewardPointsHistory::create([
            'user_id'     => $user->id,
            'quest_id'    => $rewardSource === 'quest' ? $questId : null,
            'source_type'  => $rewardSource === 'quest' ? Quest::class : null,
            'source_id'    => $rewardSource === 'quest' ? $questId : null,
            'points'      => $points,
            'type'        => $type,
            'source'      => $rewardSource,
            'points_left' => $points,
            'points_used' => 0,
        ]);

        event(new UserRewarded(
            $user->id,
            $reward->id,
            $points,
            $source
        ));

        User::where('id', $user->id)->increment('reward_points', $points);

        return $reward;
    }

    public static function rewardUser($user, $quest)
    {
        self::rewardUserWithPoints(
            $user,
            (int) $quest->points,
            $quest->title ?? null,
            $quest->id ?? null
        );
    }

    public static function fixUserLevels(bool $dryRun = false): void
    {
        Log::info('Starting user level correction...');

        // Cache levels once
        $levels = Level::orderBy('level')->get();

        if ($levels->isEmpty()) {
            Log::warning('No levels found. Aborting user level fix.');
            return;
        }

        $lowestLevel = $levels->first();

        User::chunkById(500, function ($users) use ($levels, $lowestLevel, $dryRun) {

            foreach ($users as $user) {

                // Check if current level_id is valid
                $hasValidLevel = $user->level_id
                    && $levels->contains('id', $user->level_id);

                // Skip if already valid AND correct
                if ($hasValidLevel) {
                    $correctLevel = $levels->first(function ($lvl) use ($user) {
                        return $user->reward_points >= $lvl->from_points
                            && $user->reward_points < $lvl->to_points;
                    });

                    if ($correctLevel && $correctLevel->id === $user->level_id) {
                        continue; // already correct
                    }
                }

                // Find correct level
                $correctLevel = $levels->first(function ($lvl) use ($user) {
                    return $user->reward_points >= $lvl->from_points
                        && $user->reward_points < $lvl->to_points;
                });

                $finalLevel = $correctLevel ?? $lowestLevel;

                if (!$dryRun) {
                    $user->update([
                        'level_id' => $finalLevel->id
                    ]);
                    DB::table('user_level_histories')->insertOrIgnore([
                        'id'          => (string) \Illuminate\Support\Str::uuid(),
                        'user_id'     => $user->id,
                        'level_id'    => $finalLevel->id,
                        'achieved_at' => now(),
                    ]);
                }
            }
        });

        Log::info('User level correction completed.');
    }

    /**
     * --------------------------------------------------------------------------
     * Cleanup related data before permanent deletion
     * --------------------------------------------------------------------------
     */
    public static function cleanupUserRelations(User $user): void
    {
        /**
         * Direct relations
         */
        $user->socialAccounts()->forceDelete();
        $user->posts()->forceDelete();
        $user->streams()->forceDelete();
        $user->comments()->forceDelete();
        $user->forumTopics()->forceDelete();
        $user->forumComments()->forceDelete();
        $user->forumVotes()->forceDelete();
        $user->leagueGroups()->forceDelete();
        $user->leagueHistories()->forceDelete();
        $user->rewardPoints()->forceDelete();
        $user->authorRequests()->forceDelete();

        /**
         * Referral relations
         */
        $user->referralCodes()->forceDelete();
        $user->referralsGiven()->forceDelete();
        $user->referralsReceived()->forceDelete();

        /**
         * Team relations
         */
        $user->managedTeams()->detach();
        $user->followedTeams()->detach();
        $user->followedTournaments()->detach();

        $user->teamMemberships()->forceDelete();

        /**
         * Followers / Following pivot cleanup
         */
        $user->following()->detach();
        $user->followers()->detach();

        /**
         * Roles & badges pivot cleanup
         */
        $user->roles()->detach();
        $user->badges()->detach();
        $user->tags()->detach();

        /**
         * Podcast relations
         */
        $user->podcasts()->forceDelete();
        $user->podcastLikes()->forceDelete();
        $user->podcastComments()->forceDelete();
        $user->podcastCommentLikes()->forceDelete();
        $user->podcastApprovalLogs()->forceDelete();

        /**
         * Sanctum tokens
         */
        $user->tokens()->delete();

        /**
         * Optional manual cleanup tables
         * (if models/relations do not exist)
         */

        DB::table('notifications')
            ->where('notifiable_id', $user->id)
            ->where('notifiable_type', User::class)
            ->delete();
        DB::table('quests_completions')
            ->where('user_id', $user->id)
            ->delete();
        DB::table('reward_points_history')
            ->where('user_id', $user->id)
            ->delete();
    }
}

<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CleanupSoftDeletedUsersSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {

            $users = User::onlyTrashed()->get();

            $this->command->info(
                'Total soft deleted users found: ' . $users->count()
            );

            foreach ($users as $user) {

                $this->command->warn(
                    "Cleaning user: {$user->email}"
                );

                /**
                 * Cleanup relations
                 */
                $this->cleanupUserRelations($user);

                /**
                 * Permanent delete user
                 */
                $user->forceDelete();

                $this->command->info(
                    "Deleted user: {$user->email}"
                );
            }
        });

        $this->command->info(
            'Soft deleted users cleanup completed.'
        );
    }

    /**
     * Cleanup related data before permanent deletion
     */
    private function cleanupUserRelations(User $user): void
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
         * Followers / Following
         */
        $user->following()->detach();
        $user->followers()->detach();

        /**
         * Roles / badges / tags
         */
        $user->roles()->detach();
        $user->badges()->detach();
        $user->tags()->detach();

        /**
         * Podcasts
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
         * Direct DB table cleanups for relations without defined Eloquent relationships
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {

            // Clear existing badge data
            DB::table('user_badges')->delete();
            DB::table('badges')->delete();

            // Insert standard badges
            $now = now();

            $badges = [

                // Topic Approved
                [
                    'id' => Str::uuid(),
                    'code' => 'discussion_starter',
                    'name' => 'Discussion Starter',
                    'description' => 'Created 5 approved topics',
                    'trigger' => 'topic_approved',
                    'rules' => json_encode(['count' => 5]),
                ],
                [
                    'id' => Str::uuid(),
                    'code' => 'discussion_master',
                    'name' => 'Discussion Master',
                    'description' => 'Created 15 approved topics',
                    'trigger' => 'topic_approved',
                    'rules' => json_encode(['count' => 15]),
                ],

                // Comment Created
                [
                    'id' => Str::uuid(),
                    'code' => 'active_commenter',
                    'name' => 'Active Commenter',
                    'description' => 'Posted 10 comments',
                    'trigger' => 'comment_created',
                    'rules' => json_encode(['count' => 10]),
                ],
                [
                    'id' => Str::uuid(),
                    'code' => 'discussion_contributor',
                    'name' => 'Discussion Contributor',
                    'description' => 'Posted 50 comments',
                    'trigger' => 'comment_created',
                    'rules' => json_encode(['count' => 50]),
                ],

                // Vote Received,
                [
                    'id' => Str::uuid(),
                    'code' => 'community_favorite',
                    'name' => 'Community Favorite',
                    'description' => 'Received 10 net votes',
                    'trigger' => 'vote_received',
                    'rules' => json_encode(['votes' => 10]),
                ],
                [
                    'id' => Str::uuid(),
                    'code' => 'crowd_pleaser',
                    'name' => 'Crowd Pleaser',
                    'description' => 'Received 50 net votes',
                    'trigger' => 'vote_received',
                    'rules' => json_encode(['votes' => 50]),
                ],
            ];

            foreach ($badges as $badge) {
                DB::table('badges')->insert([
                    ...$badge,
                    'is_auto' => true,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::table('user_badges')->delete();
            DB::table('badges')->delete();
        });
    }
};

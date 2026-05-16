<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Achievement;
use Illuminate\Support\Str;

class AchievementSeeder extends Seeder
{
    /**
     * All seed definitions.
     * Each entry maps directly to the achievements table columns.
     * ref_id is left null here — wire up real UUIDs after seeding leagues/levels.
     */
    private function definitions(): array
    {
        return [

            // -----------------------------------------------------------------
            // MODULE: creator
            // -----------------------------------------------------------------

            [
                'code'        => 'creator_post_1',
                'name'        => 'First Post',
                'description' => 'Publish your very first post as a creator.',
                'module'      => 'creator',
                'action_type' => 'post',
                'threshold'   => 1,
                'points'      => 10,
            ],
            [
                'code'        => 'creator_post_10',
                'name'        => 'Content Machine',
                'description' => 'Publish 10 posts as a creator.',
                'module'      => 'creator',
                'action_type' => 'post',
                'threshold'   => 10,
                'points'      => 50,
            ],
            [
                'code'        => 'creator_post_50',
                'name'        => 'Prolific Creator',
                'description' => 'Publish 50 posts as a creator.',
                'module'      => 'creator',
                'action_type' => 'post',
                'threshold'   => 50,
                'points'      => 200,
            ],
            [
                'code'        => 'creator_view_100',
                'name'        => 'Rising Star',
                'description' => 'Accumulate 100 views on your content.',
                'module'      => 'creator',
                'action_type' => 'view',
                'threshold'   => 100,
                'points'      => 20,
            ],
            [
                'code'        => 'creator_view_1000',
                'name'        => 'Crowd Puller',
                'description' => 'Accumulate 1,000 views on your content.',
                'module'      => 'creator',
                'action_type' => 'view',
                'threshold'   => 1000,
                'points'      => 100,
            ],
            [
                'code'        => 'creator_like_given_10',
                'name'        => 'Generous Liker',
                'description' => 'Give 10 likes to other creators\' content.',
                'module'      => 'creator',
                'action_type' => 'like_given',
                'threshold'   => 10,
                'points'      => 10,
            ],
            [
                'code'        => 'creator_got_like_50',
                'name'        => 'Liked Creator',
                'description' => 'Receive 50 likes on your content.',
                'module'      => 'creator',
                'action_type' => 'got_like',
                'threshold'   => 50,
                'points'      => 30,
            ],
            [
                'code'        => 'creator_got_like_500',
                'name'        => 'Fan Favourite',
                'description' => 'Receive 500 likes on your content.',
                'module'      => 'creator',
                'action_type' => 'got_like',
                'threshold'   => 500,
                'points'      => 150,
            ],
            [
                'code'        => 'creator_comment_given_10',
                'name'        => 'Conversation Starter',
                'description' => 'Leave 10 comments on other posts.',
                'module'      => 'creator',
                'action_type' => 'comment_given',
                'threshold'   => 10,
                'points'      => 15,
            ],
            [
                'code'        => 'creator_got_comment_25',
                'name'        => 'Comment Magnet',
                'description' => 'Receive 25 comments on your posts.',
                'module'      => 'creator',
                'action_type' => 'got_comment',
                'threshold'   => 25,
                'points'      => 40,
            ],
            [
                'code'        => 'creator_follower_10',
                'name'        => 'Gaining Ground',
                'description' => 'Reach 10 followers as a creator.',
                'module'      => 'creator',
                'action_type' => 'follower',
                'threshold'   => 10,
                'points'      => 20,
            ],
            [
                'code'        => 'creator_follower_100',
                'name'        => 'Influencer',
                'description' => 'Reach 100 followers as a creator.',
                'module'      => 'creator',
                'action_type' => 'follower',
                'threshold'   => 100,
                'points'      => 100,
            ],
            [
                'code'        => 'creator_award_win_1',
                'name'        => 'Award Winner',
                'description' => 'Win your first award as a creator.',
                'module'      => 'creator',
                'action_type' => 'award_win',
                'threshold'   => 1,
                'points'      => 75,
            ],
            [
                'code'        => 'creator_award_win_5',
                'name'        => 'Serial Winner',
                'description' => 'Win 5 awards as a creator.',
                'module'      => 'creator',
                'action_type' => 'award_win',
                'threshold'   => 5,
                'points'      => 300,
            ],

            // -----------------------------------------------------------------
            // MODULE: podcast
            // -----------------------------------------------------------------

            [
                'code'        => 'podcast_post_1',
                'name'        => 'On Air',
                'description' => 'Publish your first podcast episode.',
                'module'      => 'podcast',
                'action_type' => 'post',
                'threshold'   => 1,
                'points'      => 10,
            ],
            [
                'code'        => 'podcast_post_10',
                'name'        => 'Regular Broadcaster',
                'description' => 'Publish 10 podcast episodes.',
                'module'      => 'podcast',
                'action_type' => 'post',
                'threshold'   => 10,
                'points'      => 60,
            ],
            [
                'code'        => 'podcast_like_given_10',
                'name'        => 'Podcast Supporter',
                'description' => 'Like 10 podcast episodes.',
                'module'      => 'podcast',
                'action_type' => 'like_given',
                'threshold'   => 10,
                'points'      => 10,
            ],
            [
                'code'        => 'podcast_got_like_50',
                'name'        => 'Popular Podcast',
                'description' => 'Receive 50 likes across your podcast episodes.',
                'module'      => 'podcast',
                'action_type' => 'got_like',
                'threshold'   => 50,
                'points'      => 40,
            ],
            [
                'code'        => 'podcast_comment_given_5',
                'name'        => 'Podcast Commentator',
                'description' => 'Leave 5 comments on podcast episodes.',
                'module'      => 'podcast',
                'action_type' => 'comment_given',
                'threshold'   => 5,
                'points'      => 10,
            ],
            [
                'code'        => 'podcast_got_comment_10',
                'name'        => 'Listener Engagement',
                'description' => 'Receive 10 comments across your podcast episodes.',
                'module'      => 'podcast',
                'action_type' => 'got_comment',
                'threshold'   => 10,
                'points'      => 25,
            ],

            // -----------------------------------------------------------------
            // MODULE: author
            // -----------------------------------------------------------------

            [
                'code'        => 'author_post_1',
                'name'        => 'First Chapter',
                'description' => 'Publish your first post as an author.',
                'module'      => 'author',
                'action_type' => 'post',
                'threshold'   => 1,
                'points'      => 10,
            ],
            [
                'code'        => 'author_post_5',
                'name'        => 'Budding Author',
                'description' => 'Publish 5 posts as an author.',
                'module'      => 'author',
                'action_type' => 'post',
                'threshold'   => 5,
                'points'      => 40,
            ],
            [
                'code'        => 'author_post_25',
                'name'        => 'Established Author',
                'description' => 'Publish 25 posts as an author.',
                'module'      => 'author',
                'action_type' => 'post',
                'threshold'   => 25,
                'points'      => 150,
            ],

            // -----------------------------------------------------------------
            // MODULE: mission
            // -----------------------------------------------------------------

            [
                'code'        => 'mission_complete_1',
                'name'        => 'Mission Accomplished',
                'description' => 'Complete your first mission.',
                'module'      => 'mission',
                'action_type' => 'mission_complete',
                'threshold'   => 1,
                'points'      => 25,
            ],
            [
                'code'        => 'mission_complete_5',
                'name'        => 'Mission Veteran',
                'description' => 'Complete 5 missions.',
                'module'      => 'mission',
                'action_type' => 'mission_complete',
                'threshold'   => 5,
                'points'      => 100,
            ],
            [
                'code'        => 'mission_complete_20',
                'name'        => 'Mission Elite',
                'description' => 'Complete 20 missions.',
                'module'      => 'mission',
                'action_type' => 'mission_complete',
                'threshold'   => 20,
                'points'      => 350,
            ],

            // =================================================================
            // MODULE: league
            // ref_key must EXACTLY match the 'name' column in leagues table
            // =================================================================

            [
                'code'        => 'league_reach_bronze',
                'name'        => 'Bronze League',
                'description' => 'Reached the Bronze League. Your journey begins!',
                'module'      => 'league',
                'action_type' => 'league_reach',
                'ref_type'    => 'league',
                'ref_key'     => 'Bronze',       // ← matches leagues.name exactly
                'points'      => 50,
            ],
            [
                'code'        => 'league_reach_silver',
                'name'        => 'Silver League',
                'description' => 'Reached the Silver League. Climbing higher!',
                'module'      => 'league',
                'action_type' => 'league_reach',
                'ref_type'    => 'league',
                'ref_key'     => 'Silver',       // ← matches leagues.name exactly
                'points'      => 100,
            ],
            [
                'code'        => 'league_reach_gold',
                'name'        => 'Gold League',
                'description' => 'Reached the Gold League. You are among the best!',
                'module'      => 'league',
                'action_type' => 'league_reach',
                'ref_type'    => 'league',
                'ref_key'     => 'Gold',         // ← matches leagues.name exactly
                'points'      => 200,
            ],
            [
                'code'        => 'league_reach_obsidian',
                'name'        => 'Obsidian League',
                'description' => 'Reached the Obsidian League. Elite territory!',
                'module'      => 'league',
                'action_type' => 'league_reach',
                'ref_type'    => 'league',
                'ref_key'     => 'Obsidian',     // ← matches leagues.name exactly
                'points'      => 350,
            ],
            [
                'code'        => 'league_reach_diamond',
                'name'        => 'Diamond League',
                'description' => 'Reached the Diamond League. The pinnacle of achievement!',
                'module'      => 'league',
                'action_type' => 'league_reach',
                'ref_type'    => 'league',
                'ref_key'     => 'Diamond',      // ← matches leagues.name exactly
                'points'      => 500,
            ],

            // =================================================================
            // MODULE: level
            // ref_key must EXACTLY match the 'level' column in levels table
            // which stores integers: 1, 2, 3, 5, 10, 20 etc.
            // =================================================================
            [
                'code'        => 'level_reach_2',
                'name'        => 'Level 2',
                'description' => 'Reached Level 2. You are on your way!',
                'module'      => 'level',
                'action_type' => 'level_reach',
                'ref_type'    => 'level',
                'ref_key'     => 2,              // ← integer
                'points'      => 10,
            ],
            [
                'code'        => 'level_reach_5',
                'name'        => 'Level 5',
                'description' => 'Reached Level 5. You are getting the hang of it!',
                'module'      => 'level',
                'action_type' => 'level_reach',
                'ref_type'    => 'level',
                'ref_key'     => 5,              // ← integer
                'points'      => 20,
            ],
            [
                'code'        => 'level_reach_8',
                'name'        => 'Level 8',
                'description' => 'Reached Level 8. Making good progress!',
                'module'      => 'level',
                'action_type' => 'level_reach',
                'ref_type'    => 'level',
                'ref_key'     => 8,              // ← integer
                'points'      => 200,
            ],
            [
                'code'        => 'level_reach_10',
                'name'        => 'Level 10',
                'description' => 'Reached Level 10. Double digits!',
                'module'      => 'level',
                'action_type' => 'level_reach',
                'ref_type'    => 'level',
                'ref_key'     => 10,             // ← integer
                'points'      => 500,
            ],
        ];
    }

    public function run(): void
    {
        // ------------------------------------------------------------------
        // Resolve ref_ids for league and level records.
        // Adjust the model names / slug columns to match your actual schema.
        // ------------------------------------------------------------------

        $leagueRefs = \App\Models\League::pluck('id', 'name')->toArray();  // ['bronze' => uuid, ...]
        $levelRefs  = \App\Models\Level::pluck('id', 'level')->toArray();   // ['level_5' => uuid, ...]

        Achievement::query()->delete(); // Clear existing records to avoid duplicates

        foreach ($this->definitions() as $definition) {
            $refKey  = $definition['ref_key'] ?? null;
            $refType = $definition['ref_type'] ?? null;

            unset($definition['ref_key']); // not a real column

            // Resolve ref_id from the appropriate lookup map
            if ($refKey && $refType === 'league') {
                $definition['ref_id'] = $leagueRefs[$refKey] ?? null;
            } elseif ($refKey && $refType === 'level') {
                $definition['ref_id'] = $levelRefs[$refKey] ?? null;
            }

            Achievement::updateOrCreate(
                ['code' => $definition['code']],
                array_merge($definition, ['is_active' => true])
            );
        }

        $this->command->info('✅  Achievements seeded: ' . count($this->definitions()) . ' records.');
    }
}

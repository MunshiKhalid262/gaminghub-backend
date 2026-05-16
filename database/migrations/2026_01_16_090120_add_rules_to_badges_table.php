<?php

use App\Models\Badge;
use Illuminate\Support\Str;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // make default null for 'body' column in "forum_topics" table
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->text('body')->nullable()->change();
        });

        Schema::table('badges', function (Blueprint $table) {
            $table->string('trigger')->after('description');
            // topic_approved | comment_created | vote_received

            $table->json('rules')->after('trigger');
            // e.g. { "count": 5 }

            $table->boolean('is_active')->default(true)->after('is_auto');
        });

        // Optionally, you can add indexes if needed
        Schema::table('badges', function (Blueprint $table) {
            $table->index('trigger');
            $table->index('is_active');
        });

        Badge::insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'first_topic',
                'name' => 'First Topic',
                'description' => 'Created your first topic',
                'trigger' => 'topic_created',
                'rules' => json_encode(['count' => 1]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'first_comment',
                'name' => 'First Comment',
                'description' => 'Posted your first comment',
                'trigger' => 'comment_created',
                'rules' => json_encode(['count' => 1]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'first_vote',
                'name' => 'First Vote',
                'description' => 'Cast your first vote',
                'trigger' => 'vote_cast',
                'rules' => json_encode(['count' => 1]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'discussion_starter',
                'name' => 'Discussion Starter',
                'description' => '5 approved topics',
                'trigger' => 'topic_approved',
                'rules' => json_encode(['count' => 5]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'active_commenter',
                'name' => 'Active Commenter',
                'description' => '25 comments posted',
                'trigger' => 'comment_created',
                'rules' => json_encode(['count' => 25]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'conversation_addict',
                'name' => 'Conversation Addict',
                'description' => '100 comments posted',
                'trigger' => 'comment_created',
                'rules' => json_encode(['count' => 100]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'popular_voice',
                'name' => 'Popular Voice',
                'description' => 'Received 50 votes',
                'trigger' => 'vote_received',
                'rules' => json_encode(['votes' => 50]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'community_favorite',
                'name' => 'Community Favorite',
                'description' => 'Received 200 votes',
                'trigger' => 'vote_received',
                'rules' => json_encode(['votes' => 200]),
                'is_auto' => true,
                'is_active' => true,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'top_contributor',
                'name' => 'Top Contributor',
                'description' => '1000 total votes received',
                'trigger' => 'vote_received',
                'rules' => json_encode(['votes' => 1000]),
                'is_auto' => true,
                'is_active' => true,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('badges', function (Blueprint $table) {
            $table->dropIndex(['trigger']);
            $table->dropIndex(['is_active']);
        });

        Schema::table('badges', function (Blueprint $table) {
            $table->dropColumn('rules');
            $table->dropColumn('is_active');
        });

        Badge::whereIn('code', [
            'first_topic',
            'first_comment',
            'first_vote',
            'discussion_starter',
            'active_commenter',
            'conversation_addict',
            'popular_voice',
            'community_favorite',
            'top_contributor',
        ])->delete();
    }
};

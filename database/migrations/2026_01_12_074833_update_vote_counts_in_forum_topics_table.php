<?php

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
        Schema::table('forum_topics', function (Blueprint $table) {
            if (Schema::hasColumn('forum_topics', 'vote_count')) {
                $table->dropColumn('vote_count');
            }

            $table->unsignedInteger('upvote_count')->default(0)->after('status');
            $table->unsignedInteger('downvote_count')->default(0)->after('upvote_count');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->dropColumn(['upvote_count', 'downvote_count']);
            $table->unsignedInteger('vote_count')->default(0);
        });
    }
};

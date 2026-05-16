<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('achievements', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();

            // Scope
            $table->string('module');       // creator, podcast, author, mission, league, level
            $table->string('action_type'); // post, view, like_given, got_like, comment_given,
            // got_comment, follower, mission_complete,
            // league_reach, level_reach, award_win

            // Criteria — structured and explicit
            $table->unsignedInteger('threshold')->nullable(); // replaces ambiguous "count"
            $table->uuid('ref_id')->nullable();               // league_id or level_id (FK-like ref)
            $table->string('ref_type')->nullable();           // 'league' | 'level' (for clarity)

            // Keep JSON only for future extensibility / edge cases
            $table->json('extra_criteria')->nullable();

            $table->integer('points')->default(0);
            $table->string('icon')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->index(['module', 'action_type']);
            $table->index(['ref_type', 'ref_id']); // useful when querying by league/level
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('achievements');
    }
};

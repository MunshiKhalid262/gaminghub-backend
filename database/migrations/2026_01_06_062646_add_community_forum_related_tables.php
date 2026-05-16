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
        Schema::create('forum_topics', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id');
            $table->string('locale', 10);
            $table->string('title', 255);
            $table->string('slug', 255)->unique();
            $table->text('body');

            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');

            $table->integer('vote_count')->default(0);
            $table->integer('comment_count')->default(0);

            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->text('rejection_reason')->nullable();
            $table->boolean('is_hidden')->default(false);

            $table->timestamps();

            $table->index(['locale']);
            $table->index(['status']);
            $table->index(['created_at']);

            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('approved_by')->references('id')->on('users');
        });

        Schema::create('forum_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('topic_id');
            $table->uuid('user_id');

            $table->text('body');
            $table->integer('vote_count')->default(0);

            $table->boolean('is_hidden')->default(false);
            $table->boolean('is_flagged')->default(false);

            $table->timestamps();

            $table->index(['topic_id']);
            $table->index(['created_at']);

            $table->foreign('topic_id')->references('id')->on('forum_topics')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users');
        });

        Schema::create('forum_votes', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id');
            $table->enum('votable_type', ['topic', 'comment']);
            $table->uuid('votable_id');

            $table->enum('vote', ['up', 'down']);

            $table->timestamps();

            $table->unique(['user_id', 'votable_type', 'votable_id']);

            $table->index(['votable_type', 'votable_id']);

            $table->foreign('user_id')->references('id')->on('users');
        });

        Schema::create('forum_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->enum('flagged_type', ['topic', 'comment']);
            $table->uuid('flagged_id');

            $table->enum('reason', ['spam', 'toxic', 'gibberish', 'manual']);
            $table->decimal('confidence_score', 5, 2)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['flagged_type', 'flagged_id']);
        });

        Schema::create('badges', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();

            $table->boolean('is_auto')->default(true);

            $table->timestamps();
        });

        Schema::create('user_badges', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id');
            $table->uuid('badge_id');
            $table->uuid('assigned_by')->nullable();

            $table->timestamp('assigned_at')->useCurrent();

            $table->unique(['user_id', 'badge_id']);

            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign('badge_id')->references('id')->on('badges');
            $table->foreign('assigned_by')->references('id')->on('users');
        });

        Schema::create('admin_action_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('admin_id');
            $table->string('action', 100);
            $table->enum('target_type', ['topic', 'comment', 'badge']);
            $table->uuid('target_id');

            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['target_type', 'target_id']);

            $table->foreign('admin_id')->references('id')->on('users');
        });

        Schema::create('rate_limits', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id');
            $table->string('action', 50);

            $table->integer('attempts')->default(0);
            $table->timestamp('window_start');

            $table->timestamps();

            $table->index(['user_id', 'action']);

            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('forum_topics');
        Schema::dropIfExists('rate_limits');
        Schema::dropIfExists('admin_action_logs');
        Schema::dropIfExists('user_badges');
        Schema::dropIfExists('badges');
        Schema::dropIfExists('forum_flags');
        Schema::dropIfExists('forum_votes');
        Schema::dropIfExists('forum_comments');
    }
};

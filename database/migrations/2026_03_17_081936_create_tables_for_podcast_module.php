<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('podcast_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('podcasts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('youtube_url');
            $table->enum('type', ['video', 'livestream'])->default('video');
            $table->string('thumbnail_url')->nullable();

            // Approval workflow status
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');

            // Visibility toggle — separate from status so admin can hide without re-reviewing
            $table->boolean('is_active')->default(false);

            // Featured flag — only settable on approved + active podcasts
            $table->boolean('is_featured')->default(false);

            // Optional flag to highlight a currently live stream
            $table->boolean('is_live')->default(false);

            // FK to users — matches your existing UUID users table
            $table->uuid('created_by');
            $table->foreign('created_by')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('podcast_category_pivot', function (Blueprint $table) {
            $table->id();

            $table->uuid('podcast_id');
            $table->foreign('podcast_id')
                ->references('id')
                ->on('podcasts')
                ->cascadeOnDelete();

            $table->uuid('category_id');
            $table->foreign('category_id')
                ->references('id')
                ->on('podcast_categories')
                ->cascadeOnDelete();

            // Prevent assigning the same category to a podcast twice
            $table->unique(['podcast_id', 'category_id']);

            $table->timestamps();
        });

        Schema::create('podcast_approval_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('podcast_id');
            $table->foreign('podcast_id')
                ->references('id')
                ->on('podcasts')
                ->cascadeOnDelete();

            $table->enum('action', ['approved', 'rejected']);

            // Optional note from the Super Admin explaining the decision
            $table->text('note')->nullable();

            // The Super Admin who reviewed
            $table->uuid('reviewed_by');
            $table->foreign('reviewed_by')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->timestamp('reviewed_at')->useCurrent();

            $table->timestamps();
        });

        Schema::create('podcast_likes', function (Blueprint $table) {
            $table->id();

            $table->uuid('podcast_id');
            $table->foreign('podcast_id')
                ->references('id')
                ->on('podcasts')
                ->cascadeOnDelete();

            $table->uuid('user_id');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            // A user can only like a podcast once
            $table->unique(['podcast_id', 'user_id']);

            $table->timestamps();
        });

        Schema::create('podcast_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('podcast_id');
            $table->foreign('podcast_id')
                ->references('id')
                ->on('podcasts')
                ->cascadeOnDelete();

            $table->uuid('user_id');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->text('body');

            $table->softDeletes();
            $table->timestamps();

            // Index for fast lookup of all comments on a podcast
            $table->index('podcast_id');
        });

        Schema::create('podcast_comment_likes', function (Blueprint $table) {
            $table->id();

            $table->uuid('comment_id');
            $table->foreign('comment_id')
                ->references('id')
                ->on('podcast_comments')
                ->cascadeOnDelete();

            $table->uuid('user_id');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            // A user can only like a given comment once
            $table->unique(['comment_id', 'user_id']);

            $table->timestamps();
        });

        $exists = DB::table('roles')->where('name', 'Podcast Creator')->exists();

        if (!$exists) {
            DB::table('roles')->insert([
                'name'       => 'Podcast Creator',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('podcast_comment_likes');
        Schema::dropIfExists('podcast_comments');
        Schema::dropIfExists('podcast_likes');
        Schema::dropIfExists('podcast_approval_logs');
        Schema::dropIfExists('podcast_category_pivot');
        Schema::dropIfExists('podcasts');
        Schema::dropIfExists('podcast_categories');
        DB::table('roles')->where('name', 'Podcast Creator')->delete();
    }
};

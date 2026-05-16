<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Main leagues table
        Schema::create('leagues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->unsignedInteger('level')->index(); // hierarchy order
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('level');
        });
        // Rules for each league
        Schema::create('league_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('league_id');
            $table->unsignedInteger('promote_count')->default(7);
            $table->unsignedInteger('demote_count')->default(5);
            $table->unsignedInteger('group_size')->default(30);
            $table->unsignedInteger('min_weekly_points')->default(0);
            $table->timestamps();

            $table->foreign('league_id')
                ->references('id')
                ->on('leagues')
                ->onDelete('cascade');

            $table->unique('league_id');
        });
        // Groups within leagues for weekly competitions
        Schema::create('league_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('league_id');
            $table->enum('season_type', ['weekly'])->default('weekly');
            $table->date('week_start');
            $table->date('week_end');
            $table->unsignedInteger('max_users')->default(30);
            $table->enum('status', ['active', 'completed', 'archived'])->default('active');
            $table->timestamps();

            $table->foreign('league_id')
                ->references('id')
                ->on('leagues')
                ->onDelete('cascade');

            $table->index(['league_id', 'week_start']);
            $table->index(['season_type', 'week_start']);
        });
        // Pivot table to associate users with league groups
        Schema::create('league_group_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('league_group_id');
            $table->uuid('league_id');
            $table->uuid('user_id');

            $table->unsignedInteger('weekly_points')->default(0);
            $table->unsignedInteger('final_rank')->nullable();

            $table->enum('status', ['promoted', 'stayed', 'demoted'])->nullable();

            $table->timestamps();

            $table->foreign('league_group_id')
                ->references('id')
                ->on('league_groups')
                ->onDelete('cascade');
            $table->foreign('league_id')
                ->references('id')
                ->on('leagues')
                ->onDelete('cascade');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');

            $table->unique(['league_group_id', 'user_id']);
            $table->index(['user_id']);
            $table->index(['league_group_id', 'weekly_points']);
        });
        // History table to track user performance in leagues over time
        Schema::create('user_league_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('league_id');

            $table->date('week_start');
            $table->date('week_end');

            $table->unsignedInteger('final_rank');
            $table->unsignedInteger('weekly_points');

            $table->enum('result', ['promoted', 'stayed', 'demoted']);

            $table->timestamps();

            $table->foreign('league_id')
                ->references('id')
                ->on('leagues')
                ->onDelete('cascade');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');
            $table->index(['user_id', 'league_id']);
            $table->unique(['user_id', 'league_id', 'week_start']);
        });

        // Insert default leagues
        $leagues = [
            'Bronze',
            'Silver',
            'Gold',
            'Sapphire',
            'Ruby',
            'Emerald',
            'Amethyst',
            'Pearl',
            'Obsidian',
            'Diamond',
        ];

        foreach ($leagues as $index => $name) {
            DB::table('leagues')->insert([
                'id' => Str::uuid(),
                'name' => $name,
                'level' => $index + 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Insert default league rules
        $leagues = DB::table('leagues')->get();

        foreach ($leagues as $league) {
            DB::table('league_rules')->insert([
                'id' => Str::uuid(),
                'league_id' => $league->id,
                'promote_count' => 7,
                'demote_count' => $league->name === 'Bronze' ? 0 : 5,
                'group_size' => 30,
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
        Schema::dropIfExists('user_league_histories');
        Schema::dropIfExists('league_group_users');
        Schema::dropIfExists('league_groups');
        Schema::dropIfExists('league_rules');
        Schema::dropIfExists('leagues');
    }
};

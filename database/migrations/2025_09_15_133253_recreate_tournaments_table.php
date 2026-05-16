<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Drop old tables if they exist
        Schema::dropIfExists('tournament_images');
        Schema::dropIfExists('tournament_rules');
        Schema::dropIfExists('tournaments');
        Schema::dropIfExists('tournament_statuses');
        Schema::dropIfExists('tournament_bracket_types');

        // Tournament Statuses
        Schema::create('tournament_statuses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        // Bracket Types
        Schema::create('tournament_bracket_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        // Tournaments Table
        Schema::create('tournaments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('alias', 50);
            $table->enum('tournament_status', [
                'DRAFT',
                'NEW',
                'LIVE',
                'FINISHED',
                'FINALIZED',
                'COMPLETE',
                'DELETED'
            ])->default('NEW');
            $table->uuid('bracket_type_id')->nullable(); // FK to bracket types if you want
            $table->dateTime('deadline');
            $table->string('name', 255);
            $table->string('currency', 10);
            $table->uuid('game_id')->nullable(); // FK to games
            $table->string('tournament_link', 255)->nullable();
            $table->string('thumbnail', 255)->nullable();
            $table->decimal('prize_pool_target', 12, 2)->default(0);
            $table->integer('team_size');
            $table->integer('max_teams');
            $table->string('country', 100)->nullable();
            $table->uuid('imported_game_id')->nullable();
            $table->timestamps();

            // Foreign Keys
            $table->foreign('game_id')->references('id')->on('games')->onDelete('cascade');
            $table->foreign('bracket_type_id')->references('id')->on('tournament_bracket_types')->onDelete('set null');
        });

        Schema::create('tournament_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tournament_id');
            $table->string('image_path');
            $table->boolean('is_primary')->default(false);

            $table->foreign('tournament_id')->references('id')->on('tournaments')->onDelete('cascade');

            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('tournament_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tournament_id');
            $table->text('rule_text');

            $table->foreign('tournament_id')->references('id')->on('tournaments')->onDelete('cascade');

            $table->softDeletes();
            $table->timestamps();
        });

        // Insert Default Statuses
        $statuses = [
            ['name' => 'DRAFT', 'display_name' => 'Draft', 'description' => 'Tournament is in draft mode'],
            ['name' => 'NEW', 'display_name' => 'New', 'description' => 'Newly created tournament'],
            ['name' => 'LIVE', 'display_name' => 'Live', 'description' => 'Tournament is currently live'],
            ['name' => 'FINISHED', 'display_name' => 'Finished', 'description' => 'Tournament has finished'],
            ['name' => 'FINALIZED', 'display_name' => 'Finalized', 'description' => 'Tournament has been finalized'],
            ['name' => 'COMPLETE', 'display_name' => 'Complete', 'description' => 'Tournament is complete'],
            ['name' => 'DELETED', 'display_name' => 'Deleted', 'description' => 'Tournament has been deleted'],
        ];
        foreach ($statuses as $status) {
            DB::table('tournament_statuses')->insert(array_merge($status, [
                'id' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

        // Insert Default Bracket Types
        $bracketTypes = [
            ['name' => 'SINGLE_ELIMINATION', 'display_name' => 'Single Elimination', 'description' => 'Tournament with single elimination format'],
            ['name' => 'BATTLE_ROYALE', 'display_name' => 'Battle Royale', 'description' => 'Battle royale format tournament'],
            ['name' => 'DOUBLE_ELIMINATION', 'display_name' => 'Double Elimination', 'description' => 'Tournament with double elimination format'],
            ['name' => 'ROUND_ROBIN', 'display_name' => 'Round Robin', 'description' => 'Round robin tournament format'],
            ['name' => 'SWISS', 'display_name' => 'Swiss', 'description' => 'Swiss tournament format'],
        ];
        foreach ($bracketTypes as $type) {
            DB::table('tournament_bracket_types')->insert(array_merge($type, [
                'id' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_images');
        Schema::dropIfExists('tournament_rules');
        Schema::dropIfExists('tournaments');
        Schema::dropIfExists('tournament_statuses');
        Schema::dropIfExists('tournament_bracket_types');
    }
};

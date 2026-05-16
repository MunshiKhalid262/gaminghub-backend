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
        Schema::create('tournaments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('game_id');
            $table->string('category');
            $table->enum('status', [
                'draft',
                'new',
                'live',
                'finished',
                'finalized',
                'completed',
                'deleted'
            ])->default('draft');
            $table->string('title');
            $table->date('start_date');
            $table->date('end_date');
            $table->date('max_showable_date');
            $table->integer('team_size');
            $table->integer('max_teams');
            $table->string('prize_summary')->nullable();
            $table->string('thumbnail', 255)->nullable();
            $table->decimal('prize_pool_target', 12, 2)->default(0);
            $table->string('tournament_link');
            $table->text('description')->nullable();
            $table->string('format')->nullable();

            // Organizer details
            $table->string('organizer_name');
            $table->string('organizer_email')->nullable();
            $table->text('organizer_description')->nullable();

            $table->foreign('game_id')->references('id')->on('games')->onDelete('cascade');

            $table->softDeletes();
            $table->timestamps();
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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournaments');
        Schema::dropIfExists('tournament_images');
        Schema::dropIfExists('tournament_rules');
    }
};

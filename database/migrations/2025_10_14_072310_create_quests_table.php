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
        Schema::create('quests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->string('slug')->unique();
            $table->enum('category', ['Social Media', 'Engagement', 'Daily Challenge', 'Community', 'Gameplay']);
            $table->text('description')->nullable();
            $table->string('type')->default('simple'); // simple | subtask
            $table->integer('points')->default(0);
            $table->string('platform')->nullable(); // e.g. Twitter, Discord, Ethereum, Google
            $table->string('action_type')->nullable(); // oauth | wallet_connect | api_check | manual_proof | api_action
            $table->string('button_text')->nullable(); // e.g. "Link", "Follow", "Join", etc.
            $table->boolean('streak_enabled')->default(false);
            $table->unsignedInteger('required_days')->nullable();
            $table->unsignedInteger('bonus_points')->nullable();
            $table->json('config')->nullable(); // for OAuth URLs, API keys, etc.
            $table->boolean('is_active')->default(true);
            $table->enum('status', ['draft', 'published', 'archived', 'deleted', 'expired'])->default('draft');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quests');
    }
};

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
        Schema::create('quest_subtasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('quest_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->integer('points')->default(0);
            $table->string('platform')->nullable(); // optional per-subtask platform
            $table->string('action_type')->nullable(); // optional per-subtask action_type
            $table->string('button_text')->nullable();
            $table->json('config')->nullable(); // e.g. hashtags, URLs, etc.
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('quest_id')->references('id')->on('quests')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('quest_subtasks');
    }
};

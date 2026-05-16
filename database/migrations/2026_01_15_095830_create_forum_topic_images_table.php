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
        Schema::create('forum_topic_images', function (Blueprint $table) {
            $table->id();
            $table->uuid('topic_id');
            $table->string('title')->nullable();
            $table->string('image');
            $table->timestamps();

            $table->foreign('topic_id')
                ->references('id')
                ->on('forum_topics')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('forum_topic_images');
    }
};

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
        Schema::create('forum_topic_tags', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('forum_topic_id');
            $table->uuid('forum_tag_id');

            $table->timestamps();

            /**
             * CONSTRAINTS
             */
            $table->unique(['forum_topic_id', 'forum_tag_id']);

            /**
             * INDEXES (BOTH DIRECTIONS)
             */
            $table->index(['forum_topic_id', 'forum_tag_id']); // topic → tags
            $table->index(['forum_tag_id', 'forum_topic_id']); // tag → topics

            $table->foreign('forum_topic_id')
                ->references('id')
                ->on('forum_topics')
                ->cascadeOnDelete();

            $table->foreign('forum_tag_id')
                ->references('id')
                ->on('forum_tags')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('forum_topic_tags');
    }
};

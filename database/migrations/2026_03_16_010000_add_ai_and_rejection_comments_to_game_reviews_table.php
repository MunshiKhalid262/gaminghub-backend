<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_reviews', function (Blueprint $table) {
            // AI-generated rejection comment (from OpenAI moderation)
            $table->text('ai_rejection_comment')->nullable()->after('moderator_note');

            // Manual rejection comment set by admin/moderator
            $table->text('rejection_comment')->nullable()->after('ai_rejection_comment');
        });
    }

    public function down(): void
    {
        Schema::table('game_reviews', function (Blueprint $table) {
            $table->dropColumn(['ai_rejection_comment', 'rejection_comment']);
        });
    }
};


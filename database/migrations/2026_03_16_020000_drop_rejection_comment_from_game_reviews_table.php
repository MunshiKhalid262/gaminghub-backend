<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_reviews', function (Blueprint $table) {
            if (Schema::hasColumn('game_reviews', 'rejection_comment')) {
                $table->dropColumn('rejection_comment');
            }
        });
    }

    public function down(): void
    {
        Schema::table('game_reviews', function (Blueprint $table) {
            $table->text('rejection_comment')->nullable()->after('ai_rejection_comment');
        });
    }
};


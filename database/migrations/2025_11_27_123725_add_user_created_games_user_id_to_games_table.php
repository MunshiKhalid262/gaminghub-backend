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
        Schema::table('games', function (Blueprint $table) {
            $table->uuid('user_created_games_user_id')->nullable()->after('user_created_games_rejection_remarks');
            
            // Add foreign key constraint
            $table->foreign('user_created_games_user_id')
                  ->references('id')
                  ->on('users')
                  ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Drop foreign key constraint
            $table->dropForeign(['user_created_games_user_id']);
            // Drop the column
            $table->dropColumn('user_created_games_user_id');
        });
    }
};

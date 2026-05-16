<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Drop the enum column (we'll use status_id instead)
            if (Schema::hasColumn('games', 'user_created_games_request_status')) {
                $table->dropColumn('user_created_games_request_status');
            }
            // Drop user_created_games_request_status_id if it exists
            if (Schema::hasColumn('games', 'user_created_games_request_status_id')) {
                $table->dropForeign(['user_created_games_request_status_id']);
                $table->dropColumn('user_created_games_request_status_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Restore the enum column
            $table->enum('user_created_games_request_status', ['approved', 'pending_review', 'rejected', 'under_review'])
                  ->nullable()
                  ->after('user_created_games_category');
        });
    }
};

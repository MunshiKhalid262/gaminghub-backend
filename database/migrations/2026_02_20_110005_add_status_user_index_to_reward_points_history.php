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
        Schema::table('reward_points_history', function (Blueprint $table) {
            $table->index(['status', 'user_id'], 'rph_status_user_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reward_points_history', function (Blueprint $table) {
            $table->dropIndex('rph_status_user_idx');
        });
    }
};

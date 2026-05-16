<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reward_points_history', function (Blueprint $table) {

            // 1. Add polymorphic columns
            $table->string('source_type')->nullable()->after('source');
            $table->uuid('source_id')->nullable()->after('source_type');
        });

        // 2. Modify ENUM (MySQL specific)
        DB::statement("
            ALTER TABLE reward_points_history 
            MODIFY source ENUM('quest', 'referral', 'achievement') 
            NOT NULL DEFAULT 'quest'
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reward_points_history', function (Blueprint $table) {

            $table->dropColumn(['source_type', 'source_id']);
        });

        DB::statement("
            ALTER TABLE reward_points_history 
            MODIFY source ENUM('quest', 'referral') 
            NOT NULL DEFAULT 'quest'
        ");
    }
};

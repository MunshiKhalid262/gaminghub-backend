<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Add 'referral' to reward_points_history.type enum (earn | redeem | referral).
     */
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (strtolower($driver) === 'mysql') {
            DB::statement(
                "ALTER TABLE reward_points_history MODIFY COLUMN type ENUM('earn', 'redeem', 'referral') NOT NULL DEFAULT 'earn'"
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (strtolower($driver) === 'mysql') {
            DB::statement(
                "ALTER TABLE reward_points_history MODIFY COLUMN type ENUM('earn', 'redeem') NOT NULL DEFAULT 'earn'"
            );
        }
    }
};

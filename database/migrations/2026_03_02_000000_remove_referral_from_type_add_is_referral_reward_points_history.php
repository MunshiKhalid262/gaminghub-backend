<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Remove 'referral' from type enum and add boolean is_referral column.
     */
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (strtolower($driver) === 'mysql') {
            // 1. Add new boolean column (default false)
            Schema::table('reward_points_history', function (Blueprint $table) {
                $table->boolean('is_referral')->default(false)->after('type');
            });

            // 2. For existing rows with type='referral', set is_referral=true and type='earn'
            DB::table('reward_points_history')
                ->where('type', 'referral')
                ->update(['is_referral' => true, 'type' => 'earn']);

            // 3. Remove 'referral' from type enum
            DB::statement(
                "ALTER TABLE reward_points_history MODIFY COLUMN type ENUM('earn', 'redeem') NOT NULL DEFAULT 'earn'"
            );
        } else {
            Schema::table('reward_points_history', function (Blueprint $table) {
                $table->boolean('is_referral')->default(false)->after('type');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (strtolower($driver) === 'mysql') {
            // Restore enum with 'referral'; set type='referral' where is_referral was true
            DB::statement(
                "ALTER TABLE reward_points_history MODIFY COLUMN type ENUM('earn', 'redeem', 'referral') NOT NULL DEFAULT 'earn'"
            );
            DB::table('reward_points_history')
                ->where('is_referral', true)
                ->update(['type' => 'referral']);
        }

        Schema::table('reward_points_history', function (Blueprint $table) {
            $table->dropColumn('is_referral');
        });
    }
};

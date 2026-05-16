<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Replace boolean is_referral with source enum (quest | referral). Default source = quest.
     */
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (strtolower($driver) === 'mysql') {
            // 1. Add source column: enum('quest', 'referral'), default 'quest'
            Schema::table('reward_points_history', function (Blueprint $table) {
                $table->string('source', 20)->default('quest')->after('type');
            });
            DB::statement(
                "ALTER TABLE reward_points_history MODIFY COLUMN source ENUM('quest', 'referral') NOT NULL DEFAULT 'quest'"
            );

            // 2. Migrate: where is_referral = true set source = 'referral'
            if (Schema::hasColumn('reward_points_history', 'is_referral')) {
                DB::table('reward_points_history')
                    ->where('is_referral', true)
                    ->update(['source' => 'referral']);
            }

            // 3. Drop is_referral if it exists
            if (Schema::hasColumn('reward_points_history', 'is_referral')) {
                Schema::table('reward_points_history', function (Blueprint $table) {
                    $table->dropColumn('is_referral');
                });
            }
        } else {
            Schema::table('reward_points_history', function (Blueprint $table) {
                if (Schema::hasColumn('reward_points_history', 'is_referral')) {
                    $table->dropColumn('is_referral');
                }
                $table->string('source', 20)->default('quest')->after('type');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reward_points_history', function (Blueprint $table) {
            $table->boolean('is_referral')->default(false)->after('type');
        });
        DB::table('reward_points_history')->where('source', 'referral')->update(['is_referral' => true]);
        Schema::table('reward_points_history', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};

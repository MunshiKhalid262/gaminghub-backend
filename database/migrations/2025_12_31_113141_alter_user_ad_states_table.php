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
        Schema::table('user_ad_states', function (Blueprint $table) {
            // Nullable because interstitials do not use position
            $table->string('position', 50)
                ->nullable()
                ->after('ad_type');

            $table->index('position', 'user_ad_states_position_idx');
        });

        /**
         * Backfill banner states
         *
         * We intentionally DO NOT guess position here.
         * Defaulting to 'top' keeps behavior backward-compatible.
         * Banner resolution will now be position-aware going forward.
         */
        DB::table('user_ad_states')
            ->where('ad_type', 'banner')
            ->update([
                'position' => 'top',
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_ad_states', function (Blueprint $table) {
            $table->dropIndex('user_ad_states_position_idx');
            $table->dropColumn('position');
        });
    }
};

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
        DB::table('ad_clicks')->delete();
        DB::table('ad_impressions')->delete();

        Schema::table('ad_impressions', function (Blueprint $table) {
            $table->string('language', 5)->after('visitor_id')->index();
        });

        /**
         * Reset ads metrics
         */
        DB::table('ads')->update([
            'clicks' => 0,
            'impressions' => 0,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_impressions', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};

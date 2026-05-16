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
        /**
         * 1. Empty ad_clicks table
         * Using delete instead of truncate to avoid FK issues
         */
        DB::table('ad_clicks')->delete();

        /**
         * 2. Add language column
         */
        Schema::table('ad_clicks', function (Blueprint $table) {
            if (!Schema::hasColumn('ad_clicks', 'language')) {
                $table->string('language', 5)
                    ->default('en')
                    ->index()
                    ->after('visitor_id');
            }
        });

        /**
         * 3. Reset ads metrics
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
        //
    }
};

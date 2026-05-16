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
        Schema::table('user_league_histories', function (Blueprint $table) {
            $table->uuid('league_group_id')->nullable()->after('league_id');

            $table->index('league_group_id');
            $table->index(['league_group_id', 'week_start', 'week_end']);

            $table->foreign('league_group_id')
                ->references('id')
                ->on('league_groups')
                ->onDelete('cascade');
        });
        Schema::table('user_league_histories', function (Blueprint $table) {
            $table->index([
                'league_group_id',
                'week_start',
                'week_end',
                'final_rank'
            ], 'hist_group_week_rank_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_league_histories', function (Blueprint $table) {
            $table->dropForeign(['league_group_id']);
            $table->dropIndex('hist_group_week_rank_index');
            $table->dropIndex(['league_group_id', 'week_start', 'week_end']);
            $table->dropIndex(['league_group_id']);
            $table->dropColumn('league_group_id');
        });
    }
};

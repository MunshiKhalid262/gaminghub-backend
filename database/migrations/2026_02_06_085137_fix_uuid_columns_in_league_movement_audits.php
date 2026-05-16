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
        Schema::table('league_movement_audits', function (Blueprint $table) {

            // 1️⃣ Drop old indexes created by foreignId()
            $table->dropIndex(['user_id']);
            $table->dropIndex(['league_id']);

            // league_group_id already UUID, but may also have index
            $table->dropIndex(['league_group_id']);
        });

        Schema::table('league_movement_audits', function (Blueprint $table) {

            // 2️⃣ Change column types
            $table->uuid('user_id')->change();
            $table->uuid('league_id')->change();
            $table->uuid('league_group_id')->nullable()->change();

            // 3️⃣ Re-add indexes
            $table->index('user_id');
            $table->index('league_id');
            $table->index('league_group_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('league_movement_audits', function (Blueprint $table) {

            $table->dropIndex(['user_id']);
            $table->dropIndex(['league_id']);
            $table->dropIndex(['league_group_id']);

            $table->unsignedBigInteger('user_id')->change();
            $table->unsignedBigInteger('league_id')->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Clear dependent data first to avoid foreign key conflicts
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::table('tournament_rules')->truncate();
        DB::table('tournament_images')->truncate();
        DB::table('tournaments')->truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        Schema::table('tournaments', function (Blueprint $table) {
            if (Schema::hasColumn('tournaments', 'bracket_type_id')) {
                $table->dropForeign(['bracket_type_id']);
                $table->dropColumn('bracket_type_id');
            }

            if (Schema::hasColumn('tournaments', 'tournament_status')) {
                $table->dropColumn('tournament_status');
            }

            // Add new fields
            $table->string('organizer_name')->after('tournament_link');
            $table->string('organizer_email')->nullable()->after('organizer_name');
            $table->text('organizer_description')->nullable()->after('organizer_email');
            $table->string('prize')->nullable()->after('prize_pool_target');
            $table->uuid('tournament_status_id')->nullable()->after('game_id');
            $table->string('organizer_avatar')->nullable()->after('organizer_email');
            $table->string('tagline')->nullable()->after('organizer_avatar');

            $table->foreign('tournament_status_id')->references('id')->on('tournament_statuses')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            if (Schema::hasColumn('tournaments', 'prize')) {
                $table->dropColumn('prize');
            }
            if (Schema::hasColumn('tournaments', 'tournament_status_id')) {
                $table->dropForeign(['tournament_status_id']);
                $table->dropColumn('tournament_status_id');
            }
            if (Schema::hasColumn('tournaments', 'organizer_avatar')) {
                $table->dropColumn('organizer_avatar');
            }
            if (Schema::hasColumn('tournaments', 'tagline')) {
                $table->dropColumn('tagline');
            }

            // Restore old fields (optional if needed)
            $table->uuid('bracket_type_id')->nullable();
            $table->string('tournament_status')->nullable();
        });
    }
};

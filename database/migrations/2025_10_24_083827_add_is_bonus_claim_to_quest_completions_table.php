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
        Schema::table('quests_completions', function (Blueprint $table) {
            // Add a boolean column for tracking bonus claims
            $table->boolean('is_bonus_claim')
                ->default(false)
                ->after('claimed_at')
                ->comment('Indicates if this completion is a streak bonus claim');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quests_completions', function (Blueprint $table) {
            $table->dropColumn('is_bonus_claim');
        });
    }
};

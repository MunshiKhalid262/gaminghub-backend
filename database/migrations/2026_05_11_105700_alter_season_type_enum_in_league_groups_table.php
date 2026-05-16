<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("
            ALTER TABLE league_groups
            MODIFY COLUMN season_type 
            ENUM('weekly', 'monthly')
            NOT NULL
            DEFAULT 'weekly'
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("
            ALTER TABLE league_groups
            MODIFY COLUMN season_type 
            ENUM('weekly')
            NOT NULL
            DEFAULT 'weekly'
        ");
    }
};

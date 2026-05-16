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
        // Use raw SQL to safely drop the column if it exists
        // Check if column exists using information_schema
        $columnExists = DB::selectOne("
            SELECT COUNT(*) as count 
            FROM information_schema.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
            AND TABLE_NAME = 'tournaments' 
            AND COLUMN_NAME = 'deadline'
        ");

        if ($columnExists && $columnExists->count > 0) {
            DB::statement('ALTER TABLE tournaments DROP COLUMN deadline');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Re-add deadline column if rolling back
        if (!Schema::hasColumn('tournaments', 'deadline')) {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->date('deadline')->nullable()->after('tournament_status_id');
            });
        }
    }
};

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
        // Check if column exists before trying to modify it
        $columnExists = DB::selectOne("
            SELECT COUNT(*) as count 
            FROM information_schema.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
            AND TABLE_NAME = 'tournaments' 
            AND COLUMN_NAME = 'deadline'
        ");

        if ($columnExists && $columnExists->count > 0) {
            // Make deadline nullable with default null using raw SQL for MySQL
            DB::statement('ALTER TABLE tournaments MODIFY COLUMN deadline DATE NULL DEFAULT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Check if column exists before trying to modify it
        $columnExists = DB::selectOne("
            SELECT COUNT(*) as count 
            FROM information_schema.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
            AND TABLE_NAME = 'tournaments' 
            AND COLUMN_NAME = 'deadline'
        ");

        if ($columnExists && $columnExists->count > 0) {
            // Revert deadline to not nullable (if needed)
            // Note: This will fail if there are NULL values in the column
            DB::statement('ALTER TABLE tournaments MODIFY COLUMN deadline DATE NOT NULL');
        }
    }
};

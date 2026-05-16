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
        Schema::table('tournaments', function (Blueprint $table) {
            // Drop the column if it exists
            if (Schema::hasColumn('tournaments', 'registration_start_date')) {
                $table->dropColumn('registration_start_date');
            }
            // Add registration_start_date after registration_end_date
            $table->date('registration_start_date')->nullable()->after('registration_end_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            if (Schema::hasColumn('tournaments', 'registration_start_date')) {
                $table->dropColumn('registration_start_date');
            }
        });
    }
};

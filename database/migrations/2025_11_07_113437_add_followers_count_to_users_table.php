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
        Schema::table('users', function (Blueprint $table) {
            // Add followers_count column with default value 0
            if (!Schema::hasColumn('users', 'followers_count')) {
                $table->unsignedBigInteger('followers_count')
                    ->default(0)
                    ->after('updated_at')
                    ->comment('Number of followers the user has');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'followers_count')) {
                $table->dropColumn('followers_count');
            }
        });
    }
};

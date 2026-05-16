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
        Schema::table('league_groups', function (Blueprint $table) {
            $table->enum('status', ['active', 'completed', 'archived', 'processing'])->default('active')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('league_groups', function (Blueprint $table) {
            $table->enum('status', ['active', 'completed', 'archived'])->default('active')->change();
        });
    }
};

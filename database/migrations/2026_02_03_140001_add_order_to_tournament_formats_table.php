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
        Schema::table('tournament_formats', function (Blueprint $table) {
            $table->unsignedInteger('order')->default(1)->comment('Format count: 1 = format 1, 2 = format 2, etc.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_formats', function (Blueprint $table) {
            $table->dropColumn('order');
        });
    }
};

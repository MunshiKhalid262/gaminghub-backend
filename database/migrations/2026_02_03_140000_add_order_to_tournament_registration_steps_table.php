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
        Schema::table('tournament_registration_steps', function (Blueprint $table) {
            $table->unsignedInteger('order')->default(1)->comment('Step count: 1 = step 1, 2 = step 2, etc.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_registration_steps', function (Blueprint $table) {
            $table->dropColumn('order');
        });
    }
};

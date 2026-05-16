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
        Schema::create('award_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('module_type'); // e.g., 'Games', 'Creators', 'Community'
            
            // Timestamps for display and voting logic
            $table->timestamp('visibility_start_date')->nullable();
            $table->timestamp('visibility_end_date')->nullable();
            $table->timestamp('voting_start_date')->nullable();
            $table->timestamp('voting_end_date')->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('award_categories');
    }
};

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
        Schema::create('award_votes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Assuming the users table also uses UUIDs
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete(); 
            $table->foreignUuid('category_id')->constrained('award_categories')->cascadeOnDelete();
            $table->foreignUuid('nominee_id')->constrained('award_nominees')->cascadeOnDelete();
            
            $table->timestamps();

            // UNIQUE CONSTRAINT: A user can only vote once per category
            $table->unique(['user_id', 'category_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('award_votes');
    }
};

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
        Schema::create('award_nominees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('category_id')->constrained('award_categories')->cascadeOnDelete();
            
            // Switched to UUID to match the target module's primary key
            $table->uuidMorphs('reference'); 
            
            $table->unsignedInteger('vote_count')->default(0);
            $table->boolean('is_winner')->default(false);
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('award_nominies');
    }
};

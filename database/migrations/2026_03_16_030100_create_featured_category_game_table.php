<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('featured_category_game', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('featured_category_id')
                ->constrained('featured_categories')
                ->cascadeOnDelete();

            $table->foreignUuid('game_id')
                ->constrained('games')
                ->cascadeOnDelete();

            $table->timestamps();

            $table->unique(['featured_category_id', 'game_id'], 'featured_category_game_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('featured_category_game');
    }
};


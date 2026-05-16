<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Game being reviewed
            $table->foreignUuid('game_id')
                ->constrained('games')
                ->cascadeOnDelete();

            // If logged-in user: user_id set; otherwise guest_name is used
            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('guest_name')->nullable();

            // Rating out of 5 with decimal
            $table->decimal('rating', 2, 1);

            // Review body
            $table->text('comment')->nullable();

            // Review status
            $table->enum('status', ['verified', 'inreview', 'rejected'])
                ->default('inreview');

            // Admin/mod note for e.g. rejection reason
            $table->text('moderator_note')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_reviews');
    }
};


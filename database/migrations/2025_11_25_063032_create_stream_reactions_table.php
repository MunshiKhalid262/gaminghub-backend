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
        Schema::create('stream_reactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('stream_id');
            $table->uuid('user_id');
            $table->enum('reaction_type', ['like','love','laugh','angry','sad']);
            $table->timestamps();

            $table->foreign('stream_id')->references('id')->on('streams')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stream_reactions');
    }
};

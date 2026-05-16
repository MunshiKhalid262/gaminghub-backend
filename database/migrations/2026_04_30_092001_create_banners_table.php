<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->enum('module', [
                'games',
                'tournaments',
                'podcast',
                'creator',
                'news',
                'community',
                'missions',
                'leaderboard',
            ]);

            $table->text('image');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};

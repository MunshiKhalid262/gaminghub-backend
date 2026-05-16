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
        Schema::create('super_ad_clicks', function (Blueprint $table) {

            $table->uuid('id')->primary();

            $table->uuid('ad_id');
            $table->uuid('user_id')->nullable();
            $table->string('visitor_id')->nullable();

            $table->string('language', 5)->nullable();

            $table->string('context_type')->nullable();
            $table->uuid('context_id')->nullable();

            $table->string('ip')->nullable();
            $table->text('user_agent')->nullable();

            $table->timestamps();

            $table->foreign('ad_id')
                ->references('id')
                ->on('ads')
                ->cascadeOnDelete();

            $table->index(['ad_id']);
            $table->index(['user_id']);
            $table->index(['visitor_id']);
            $table->index(['language']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('super_ad_clicks');
    }
};

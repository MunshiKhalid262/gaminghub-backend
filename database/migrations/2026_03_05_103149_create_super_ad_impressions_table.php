<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('super_ad_impressions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('ad_id');
            $table->uuid('user_id')->nullable();
            $table->string('visitor_id')->nullable();

            $table->string('context_type')->nullable();
            $table->uuid('context_id')->nullable();

            $table->string('device_type')->nullable();

            $table->timestamps();

            $table->foreign('ad_id')->references('id')->on('ads')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('super_ad_impressions');
    }
};

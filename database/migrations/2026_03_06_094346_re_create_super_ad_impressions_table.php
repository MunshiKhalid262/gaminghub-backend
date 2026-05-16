<?php

use Illuminate\Container\Attributes\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB as FacadesDB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        FacadesDB::statement('DROP TABLE IF EXISTS super_ad_impressions');
        Schema::create('super_ad_impressions', function (Blueprint $table) {

            $table->uuid('id')->primary();

            $table->uuid('ad_id');

            $table->uuid('user_id')->nullable();
            $table->string('visitor_id')->nullable();

            $table->string('language', 5)->nullable();

            $table->string('context_type')->nullable();
            $table->uuid('context_id')->nullable();

            $table->string('device_type')->nullable();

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
        Schema::dropIfExists('super_ad_impressions');
    }
};

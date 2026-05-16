<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Store base URLs for referral link generation (admin-managed, e.g. http://localhost:3000).
     */
    public function up(): void
    {
        Schema::create('referral_share_base_urls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('base_url', 500);
            $table->string('label', 100)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('referral_share_base_urls');
    }
};

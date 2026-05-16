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
        Schema::create('admin_referral_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_earn_xp_per_referral')->default(0)->comment('XP earned by user per referral');
            $table->unsignedInteger('influencer_earn_xp_per_referral')->default(0)->comment('XP earned by influencer per referral');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_referral_settings');
    }
};

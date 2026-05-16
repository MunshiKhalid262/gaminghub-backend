<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * XP given to the user who signs up using a referral code.
     */
    public function up(): void
    {
        Schema::table('admin_referral_settings', function (Blueprint $table) {
            $table->unsignedInteger('referred_user_earn_xp')->default(0)->after('influencer_earn_xp_per_referral')
                ->comment('XP earned by the new user when they sign up using a referral code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('admin_referral_settings', function (Blueprint $table) {
            $table->dropColumn('referred_user_earn_xp');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Change type enum to only: user, influencer.
     */
    public function up(): void
    {
        // Map existing 'creator' and 'campaign' to 'influencer' before changing enum
        DB::table('referral_codes')->whereIn('type', ['creator', 'campaign'])->update(['type' => 'influencer']);

        DB::statement("ALTER TABLE referral_codes MODIFY COLUMN type ENUM('user', 'influencer') NOT NULL DEFAULT 'user'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE referral_codes MODIFY COLUMN type ENUM('user', 'creator', 'campaign') NOT NULL DEFAULT 'user'");
    }
};

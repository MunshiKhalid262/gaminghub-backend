<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Rename event_type 'signed_up' to 'signup_completed'.
     */
    public function up(): void
    {
        DB::table('referral_events')->where('event_type', 'signed_up')->update(['event_type' => 'signup_completed']);
        DB::statement("ALTER TABLE referral_events MODIFY COLUMN event_type ENUM('clicked', 'signup_completed', 'activated', 'purchased', 'rewarded') NOT NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('referral_events')->where('event_type', 'signup_completed')->update(['event_type' => 'signed_up']);
        DB::statement("ALTER TABLE referral_events MODIFY COLUMN event_type ENUM('clicked', 'signed_up', 'activated', 'purchased', 'rewarded') NOT NULL");
    }
};

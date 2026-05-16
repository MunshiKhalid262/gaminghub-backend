<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Allow referral_id to be null (e.g. for 'clicked' events before a referral record exists).
     */
    public function up(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropForeign(['referral_id']);
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->uuid('referral_id')->nullable()->change();
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->foreign('referral_id')->references('id')->on('referrals')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropForeign(['referral_id']);
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->uuid('referral_id')->nullable(false)->change();
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->foreign('referral_id')->references('id')->on('referrals')->onDelete('cascade');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Replace referral_id with referral_code_id so events are tied to the code, not the referral row.
     */
    public function up(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropForeign(['referral_id']);
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->uuid('referral_code_id')->nullable()->after('id');
            $table->foreign('referral_code_id')->references('id')->on('referral_codes')->onDelete('cascade');
            $table->index('referral_code_id');
        });

        DB::statement('
            UPDATE referral_events e
            INNER JOIN referrals r ON r.id = e.referral_id
            SET e.referral_code_id = r.referral_code_id
        ');

        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropColumn('referral_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->uuid('referral_id')->nullable()->after('id');
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropForeign(['referral_code_id']);
            $table->dropIndex(['referral_code_id']);
            $table->dropColumn('referral_code_id');
        });

        Schema::table('referral_events', function (Blueprint $table) {
            $table->foreign('referral_id')->references('id')->on('referrals')->onDelete('cascade');
            $table->index('referral_id');
        });
    }
};

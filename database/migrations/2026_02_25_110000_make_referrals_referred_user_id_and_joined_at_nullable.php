<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Allow null referred_user_id and joined_at for "click-only" referrals (guest clicked link).
     */
    public function up(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropForeign(['referred_user_id']);
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->uuid('referred_user_id')->nullable()->change();
            $table->timestamp('joined_at')->nullable()->change();
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->foreign('referred_user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropForeign(['referred_user_id']);
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->uuid('referred_user_id')->nullable(false)->change();
            $table->timestamp('joined_at')->nullable(false)->change();
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->foreign('referred_user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }
};

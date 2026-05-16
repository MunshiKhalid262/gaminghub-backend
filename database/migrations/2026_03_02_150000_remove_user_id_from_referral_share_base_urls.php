<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Remove user_id from referral_share_base_urls (table is admin-managed, no per-user).
     */
    public function up(): void
    {
        if (!Schema::hasTable('referral_share_base_urls') || !Schema::hasColumn('referral_share_base_urls', 'user_id')) {
            return;
        }

        Schema::table('referral_share_base_urls', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('referral_share_base_urls')) {
            return;
        }

        Schema::table('referral_share_base_urls', function (Blueprint $table) {
            if (!Schema::hasColumn('referral_share_base_urls', 'user_id')) {
                $table->uuid('user_id')->nullable()->after('id');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->index('user_id');
            }
        });
    }
};

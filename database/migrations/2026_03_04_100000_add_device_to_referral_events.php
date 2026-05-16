<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Device: unknown, web, android, ios - where the referral event originated.
     */
    public function up(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->enum('device', ['unknown', 'web', 'android', 'ios'])->default('unknown')->after('event_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('referral_events', function (Blueprint $table) {
            $table->dropColumn('device');
        });
    }
};

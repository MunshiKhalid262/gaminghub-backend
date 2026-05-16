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
        Schema::create('referral_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('referral_id');
            $table->enum('event_type', ['clicked', 'signed_up', 'activated', 'purchased', 'rewarded']);
            $table->json('meta_json')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->foreign('referral_id')->references('id')->on('referrals')->onDelete('cascade');
            $table->index('referral_id');
            $table->index('event_type');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('referral_events');
    }
};

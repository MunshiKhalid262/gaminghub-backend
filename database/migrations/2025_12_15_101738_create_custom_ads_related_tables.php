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
        Schema::create('ads', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->enum('type', ['banner', 'interstitial'])->index();

            $table->string('title');
            $table->text('description')->nullable();

            $table->string('media_url');
            $table->enum('media_type', ['image', 'video'])->nullable();

            // Interval (seconds)
            $table->unsignedInteger('ad_interval')
                ->comment('Time after which next ad is shown');

            // Interstitial only
            $table->unsignedInteger('skip_interval')
                ->nullable()
                ->comment('Seconds after which skip button appears');

            $table->boolean('status')->default(true);

            $table->timestamps();
        });
        Schema::create('ad_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('ad_id');
            $table->uuid('mappable_id');
            $table->string('mappable_type');

            $table->unsignedInteger('sequence')
                ->comment('Sequence order of ad for this module');

            // Optional overrides per module
            $table->unsignedInteger('custom_ad_interval')->nullable();
            $table->unsignedInteger('custom_skip_interval')->nullable();

            // Skip behaviour (Interstitial only)
            $table->enum('skip_behavior', ['immediate_next', 'deferred_next'])
                ->nullable();

            $table->timestamps();

            $table->foreign('ad_id')
                ->references('id')
                ->on('ads')
                ->cascadeOnDelete();

            $table->unique(['ad_id', 'mappable_id', 'mappable_type'], 'ad_mapping_unique');

            $table->index(['mappable_id', 'mappable_type']);
            $table->index(['mappable_type', 'sequence']);
        });
        Schema::create('user_ad_states', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id')->nullable();
            $table->string('visitor_id')->nullable();

            $table->uuid('mappable_id');
            $table->string('mappable_type');

            $table->enum('ad_type', ['banner', 'interstitial']);

            $table->unsignedInteger('current_sequence')->default(1);

            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('skipped_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'mappable_id', 'ad_type']);
            $table->index(['visitor_id', 'mappable_id', 'ad_type']);
            $table->index(['mappable_id', 'mappable_type']);
        });
        Schema::create('ad_impressions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('ad_id');

            $table->uuid('mappable_id');
            $table->string('mappable_type');

            $table->uuid('user_id')->nullable();
            $table->string('visitor_id')->nullable();

            $table->enum('action', ['view', 'skip', 'click']);

            $table->timestamps();

            $table->foreign('ad_id')
                ->references('id')
                ->on('ads')
                ->cascadeOnDelete();

            $table->index(['ad_id', 'action']);
            $table->index(['mappable_id', 'mappable_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ad_impressions');
        Schema::dropIfExists('user_ad_states');
        Schema::dropIfExists('ad_mappings');
        Schema::dropIfExists('ads');
    }
};

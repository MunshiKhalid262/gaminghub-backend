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
        Schema::create('award_winner_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Optional relations (nullable to preserve history even if deleted)
            $table->uuid('category_id')->nullable()->index();
            $table->uuid('nominee_id')->nullable()->index();

            // SNAPSHOT DATA (IMPORTANT)
            $table->string('category_name');
            $table->string('module_type')->nullable();

            $table->string('nominee_title');
            $table->string('reference_type');
            $table->uuid('reference_id')->nullable();

            // Audit fields
            $table->timestamp('declared_at')->index();
            $table->timestamp('removed_at')->nullable()->index();

            $table->uuid('declared_by')->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('award_winner_histories');
    }
};

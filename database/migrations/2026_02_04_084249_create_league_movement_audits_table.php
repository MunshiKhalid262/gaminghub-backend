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
        Schema::create('league_movement_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('user_id')->index();
            $table->foreignId('league_id')->index();
            $table->uuid('league_group_id')->nullable()->index();

            $table->string('week_start')->index();
            $table->string('week_end')->index();

            $table->integer('rank');
            $table->string('intended_action'); // promoted | demoted | stayed
            $table->string('final_action');    // promoted | stayed | demoted | blocked

            // XP context
            $table->integer('weekly_points')->default(0);
            $table->bigInteger('lifetime_points')->default(0);
            $table->bigInteger('required_lifetime_points')->default(0);

            // Reasoning
            $table->string('block_reason')->nullable(); // XP_NOT_MET
            $table->json('meta')->nullable();            // future-proof

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('league_movement_audits');
    }
};

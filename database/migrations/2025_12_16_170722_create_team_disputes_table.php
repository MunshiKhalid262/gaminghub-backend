<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('team_disputes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('reported_by'); // user_id who reported the dispute
            $table->uuid('team_id');
            $table->uuid('status_id'); // FK to team_dispute_statuses
            $table->enum('state', ['open', 'closed'])->default('open');
            $table->string('subject'); // title/subject of the dispute
            $table->text('description')->nullable(); // textarea box - details of the dispute
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('reported_by')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('team_id')->references('id')->on('teams')->onDelete('cascade');
            $table->foreign('status_id')->references('id')->on('team_dispute_statuses')->onDelete('restrict');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_disputes');
    }
};


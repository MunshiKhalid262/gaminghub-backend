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
        Schema::create('forum_tags', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('name');
            $table->string('slug')->unique();

            $table->text('description')->nullable();

            $table->uuid('created_by')->nullable();
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            /**
             * INDEXES (Performance Critical)
             */
            $table->index(['is_active', 'name']);   // tag suggestions
            $table->index('created_by');             // admin / audit
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('forum_tags');
    }
};

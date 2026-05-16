<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('league_seasons', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('name');

            // weekly | monthly | custom
            $table->enum('type', [
                'weekly',
                'monthly',
                'custom'
            ]);

            $table->dateTime('start_at');
            $table->dateTime('end_at');

            // Only for custom seasons
            $table->boolean('auto_reset')->default(false);

            // draft | active | completed | closed
            $table->enum('status', [
                'draft',
                'active',
                'completed',
                'closed'
            ])->default('draft');

            $table->boolean('is_active')->default(false);

            $table->timestamp('activated_at')->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_seasons');
    }
};

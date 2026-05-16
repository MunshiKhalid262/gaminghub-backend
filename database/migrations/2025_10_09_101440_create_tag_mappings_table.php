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
        Schema::create('tag_mappings', function (Blueprint $table) {
            $table->foreignUuid('tag_id')->constrained('tags')->onDelete('cascade');
            $table->uuid('taggable_id');
            $table->string('taggable_type');

            // Adding indexes is crucial for performance on a polymorphic relation.
            $table->index(['taggable_id', 'taggable_type']);
            // A primary key to prevent duplicate tag entries per item.
            $table->primary(['tag_id', 'taggable_id', 'taggable_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tag_mappings');
    }
};

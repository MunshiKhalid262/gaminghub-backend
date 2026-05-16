<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_media', function (Blueprint $table) {
            // UUID primary key
            $table->uuid('id')->primary();

            // FK to content_items (assumes content_items.id is UUID)
            $table->uuid('content_id')->index();

            // file path stored in S3 or local storage
            $table->string('file_path');

            // media type: image, video
            $table->enum('type', ['image', 'video']);

            // timestamps + soft deletes
            $table->timestamps();
            $table->softDeletes();

            // Foreign key constraint (cascade on delete)
            $table->foreign('content_id')
                ->references('id')
                ->on('content_items')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('content_media', function (Blueprint $table) {
            // drop FK first (safer)
            $table->dropForeign(['content_id']);
        });

        Schema::dropIfExists('content_media');
    }
};

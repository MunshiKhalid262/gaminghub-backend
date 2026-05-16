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
        Schema::table('content_items', function (Blueprint $table) {
            // Drop old columns if they exist
            if (Schema::hasColumn('content_items', 'likes_count')) {
                $table->dropColumn('likes_count');
            }
            if (Schema::hasColumn('content_items', 'is_liked')) {
                $table->dropColumn('is_liked');
            }

            // Add new count columns
            $table->unsignedBigInteger('list_view')->default(0)->after('status');
            $table->unsignedBigInteger('detail_view')->default(0)->after('list_view');
            $table->unsignedBigInteger('like')->default(0)->after('detail_view');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            // Recreate dropped columns
            $table->unsignedBigInteger('likes_count')->default(0)->after('status');
            $table->boolean('is_liked')->default(false)->after('likes_count');

            // Drop new columns
            $table->dropColumn(['list_view', 'detail_view', 'like']);
        });
    }
};

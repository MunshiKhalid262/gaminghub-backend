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
        Schema::table('user_tag_mappings', function (Blueprint $table) {
            // Drop foreign key constraints before modifying columns
            $table->dropForeign(['user_id']);
            $table->dropForeign(['tag_id']);
        });

        Schema::table('user_tag_mappings', function (Blueprint $table) {
            // Drop the 'id' column if it exists
            if (Schema::hasColumn('user_tag_mappings', 'id')) {
                $table->dropColumn('id');
            }

            // Recreate the foreign keys
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('tag_id')->references('id')->on('tags')->onDelete('cascade');

            // Add composite primary key
            $table->primary(['user_id', 'tag_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_tag_mappings', function (Blueprint $table) {
            // Drop composite primary key
            $table->dropPrimary(['user_id', 'tag_id']);

            // Re-add 'id' column if you rollback
            $table->uuid('id')->primary();
        });
    }
};

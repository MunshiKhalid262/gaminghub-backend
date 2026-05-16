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
        Schema::table('content_items', function (Blueprint $table) {


            if (Schema::hasColumn('content_items', 'title')) {
                $table->dropColumn('title');
            }
            if (Schema::hasColumn('content_items', 'category')) {
                $table->dropColumn('category');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->string('title')->nullable();
            $table->string('category')->nullable(); // restore as string, or enum if needed
        });
    }
};

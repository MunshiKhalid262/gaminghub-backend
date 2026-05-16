<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            // fast read column for total likes
            $table->unsignedInteger('likes_count')->default(0)->after('status')->index();
            $table->boolean('is_liked')->default(false)->after('likes_count');
        });
    }

    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->dropColumn('likes_count');
            $table->dropColumn('is_liked');
        });
    }
};

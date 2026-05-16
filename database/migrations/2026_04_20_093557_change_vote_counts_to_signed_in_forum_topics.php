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
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->bigInteger('upvote_count')->default(0)->change();
            $table->bigInteger('downvote_count')->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->unsignedBigInteger('upvote_count')->default(0)->change();
            $table->unsignedBigInteger('downvote_count')->default(0)->change();
        });
    }
};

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
            $table->boolean('is_flagged')->default(false)->after('is_hidden');
        });

        Schema::table('forum_flags', function (Blueprint $table) {
            $table->text('reason')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->dropColumn('is_flagged');
        });

        Schema::table('forum_flags', function (Blueprint $table) {
            $table->string('reason', 255)->change();
        });
    }
};

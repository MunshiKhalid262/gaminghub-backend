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
        if (Schema::hasColumn('tournaments', 'stream_link')) {
            return;
        }
        Schema::table('tournaments', function (Blueprint $table) {
            $table->string('stream_link', 500)->nullable()->after('stream_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('tournaments', 'stream_link')) {
            return;
        }
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('stream_link');
        });
    }
};

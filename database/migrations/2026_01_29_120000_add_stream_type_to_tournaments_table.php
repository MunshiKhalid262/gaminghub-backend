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
        if (Schema::hasColumn('tournaments', 'stream_type')) {
            return;
        }
        Schema::table('tournaments', function (Blueprint $table) {
            $table->string('stream_type', 50)->nullable()->after('tournament_link');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('tournaments', 'stream_type')) {
            return;
        }
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('stream_type');
        });
    }
};

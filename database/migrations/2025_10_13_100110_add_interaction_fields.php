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
        Schema::table('games', function (Blueprint $table) {
            $table->unsignedBigInteger('list_view')->default(0)->after('active');
            $table->unsignedBigInteger('detail_view')->default(0)->after('list_view');
            $table->unsignedBigInteger('download')->default(0)->after('detail_view');
            $table->unsignedBigInteger('like')->default(0)->after('download');
        });

        Schema::table('tournaments', function (Blueprint $table) {
            $table->unsignedBigInteger('list_view')->default(0)->after('max_teams');
            $table->unsignedBigInteger('detail_view')->default(0)->after('list_view');
            $table->unsignedBigInteger('like')->default(0)->after('detail_view');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['list_view', 'detail_view', 'download', 'like']);
        });
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['list_view', 'detail_view', 'like']);
        });
    }
};

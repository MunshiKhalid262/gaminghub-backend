<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('badges', 'icon')) {
            Schema::table('badges', function (Blueprint $table) {
                $table->string('icon', 500)->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('badges', 'icon')) {
            Schema::table('badges', function (Blueprint $table) {
                $table->dropColumn('icon');
            });
        }
    }
};

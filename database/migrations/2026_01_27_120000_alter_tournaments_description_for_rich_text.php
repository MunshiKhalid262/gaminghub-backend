<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tournaments', 'description')) {
            DB::statement('ALTER TABLE tournaments MODIFY description LONGTEXT NULL');
        } else {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->longText('description')->nullable()->after('tagline');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('tournaments', 'description')) {
            return;
        }
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};

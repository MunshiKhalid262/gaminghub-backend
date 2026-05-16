<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;


return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('levels', 'level')) {
            Schema::table('levels', function (Blueprint $table) {
                $table->integer('level')->nullable()->after('id');
            });
        }

        // Drop old name column (since we're standardizing on numeric levels)
        if (Schema::hasColumn('levels', 'name')) {
            Schema::table('levels', function (Blueprint $table) {
                $table->dropColumn('name');
            });
        }

        // Clear old rows
        DB::table('levels')->delete();

        $levels = [
            [1, 0, 999],
            [2, 1000, 1999],
            [3, 2000, 3999],
            [4, 4000, 6999],
            [5, 7000, 11999],
            [6, 12000, 19999],
            [7, 20000, 34999],
            [8, 35000, 59999],
            [9, 60000, 99999],
            [10, 100000, 999999999],
        ];

        foreach ($levels as $l) {
            DB::table('levels')->insert([
                'id' => Str::uuid(),
                'level' => $l[0],
                'from_points' => $l[1],
                'to_points' => $l[2],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('levels', function (Blueprint $table) {
            if (!Schema::hasColumn('levels', 'name')) {
                $table->string('name')->nullable();
            }

            if (Schema::hasColumn('levels', 'level')) {
                $table->dropColumn('level');
            }
        });
    }
};

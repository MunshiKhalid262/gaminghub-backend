<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->integer('following_count')->default(0)->after('followers_count');
        });
        // ---- Backfill following_count for existing users ----
        $followingCounts = DB::table('user_follows')
            ->select('user_id', DB::raw('COUNT(*) as total'))
            ->groupBy('user_id')
            ->get();

        foreach ($followingCounts as $row) {
            DB::table('users')
                ->where('id', $row->user_id)
                ->update(['following_count' => $row->total]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('following_count');
        });
    }
};

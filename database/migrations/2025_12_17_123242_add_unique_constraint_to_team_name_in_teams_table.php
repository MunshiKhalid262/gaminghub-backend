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
        // First, remove any duplicate team_names (keep the oldest one)
        $duplicates = DB::table('teams')
            ->select('team_name', DB::raw('COUNT(*) as count'))
            ->whereNull('deleted_at')
            ->groupBy('team_name')
            ->having('count', '>', 1)
            ->get();

        foreach ($duplicates as $duplicate) {
            $teams = DB::table('teams')
                ->where('team_name', $duplicate->team_name)
                ->whereNull('deleted_at')
                ->orderBy('created_at', 'asc')
                ->get();

            // Keep the first one, update others with a suffix
            $keepFirst = true;
            foreach ($teams as $team) {
                if ($keepFirst) {
                    $keepFirst = false;
                    continue;
                }
                // Add suffix to make it unique
                $newName = $team->team_name . ' (' . $team->id . ')';
                DB::table('teams')
                    ->where('id', $team->id)
                    ->update(['team_name' => $newName]);
            }
        }

        // Add unique constraint to team_name
        Schema::table('teams', function (Blueprint $table) {
            $table->unique('team_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropUnique(['team_name']);
        });
    }
};

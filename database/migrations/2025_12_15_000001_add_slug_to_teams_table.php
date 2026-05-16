<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('teams', function (Blueprint $table) {
      $table->string('slug')->nullable()->unique()->after('team_name');
    });

    // Backfill slugs for existing teams
    $teams = DB::table('teams')->select('id', 'team_name')->get();
    $used = [];
    foreach ($teams as $team) {
      $base = Str::slug((string) $team->team_name);
      $slug = $base ?: (string) Str::uuid();
      $counter = 1;
      while (in_array($slug, $used, true) || DB::table('teams')->where('slug', $slug)->where('id', '!=', $team->id)->exists()) {
        $slug = $base . '-' . $counter++;
      }
      DB::table('teams')->where('id', $team->id)->update(['slug' => $slug]);
      $used[] = $slug;
    }
  }

  public function down(): void
  {
    Schema::table('teams', function (Blueprint $table) {
      $table->dropColumn('slug');
    });
  }
};

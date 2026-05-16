<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\Quest;

class RewardPointsHistorySeeder extends Seeder
{
    public function run(): void
    {
        DB::table('reward_points_history')
            ->whereNotNull('quest_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {

                foreach ($rows as $row) {

                    DB::table('reward_points_history')
                        ->where('id', $row->id)
                        ->update([
                            'source_type' => Quest::class,
                            'source_id'   => $row->quest_id,
                            'source'      => 'quest',
                        ]);
                }
            });

        // After migration, drop quest_id
        // Schema::table('reward_points_history', function ($table) {
        //     $table->dropColumn('quest_id');
        // });
    }
}

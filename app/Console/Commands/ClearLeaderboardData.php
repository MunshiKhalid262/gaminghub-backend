<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ClearLeaderboardData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leaderboard:clear {--keep-quests : Keep quests and subtasks intact} {--force : Force delete without confirmation}';
    // php artisan leaderboard:clear --keep-quests --force
    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clear leaderboard, quest completions, reward history, and reset user points.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('⚠️  You are about to delete leaderboard, quest completions, and reward history data!');
        $this->warn('This will also reset all users\' reward_points to 0.');

        if (!$this->option('force') && !$this->confirm('Are you sure you want to continue?')) {
            $this->info('❌ Operation cancelled.');
            return;
        }

        try {
            DB::beginTransaction();

            // --- Clear leaderboard data ---
            DB::table('leaderboard')->truncate();
            $this->line('🧹 Leaderboard table cleared.');

            // --- Clear reward points history ---
            DB::table('reward_points_history')->truncate();
            $this->line('🧾 Reward points history cleared.');

            // --- Clear quest completion data ---
            DB::table('quests_completions')->truncate();
            $this->line('🎯 Quest completions cleared.');

            // --- Optionally clear quests & subtasks ---
            if (!$this->option('keep-quests')) {
                DB::table('quest_subtasks')->truncate();
                DB::table('quests')->truncate();
                $this->line('🔥 Quests and subtasks cleared.');
            } else {
                $this->line('🛡️ Quests and subtasks kept intact (use without --keep-quests to clear).');
            }

            // --- Reset user reward points ---
            DB::table('users')->update(['reward_points' => 0]);
            $this->line('👤 All users\' reward_points reset to 0.');

            DB::commit();

            Log::info(__METHOD__ . ': Leaderboard, quest completions, and reward points reset successfully.');

            $this->info('✅ All data cleared successfully.');

        } catch (\Throwable $e) {
            // check if rollback is possible
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error(__METHOD__ . ': Failed to clear leaderboard and quest data.', [
                'error' => $e->getMessage(),
            ]);

            $this->error('❌ Failed to clear leaderboard and quest data. Check logs for details.');
        }
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use App\Helpers\DBhelper;

class FixUserLevels extends Command
{
    /**
     * The name and signature of the console command.
     *
     * Usage:
     * php artisan fix:user-levels
     */
    protected $signature = 'fix:user-levels {--dry-run : Run without updating data}';

    /**
     * The console command description.
     */
    protected $description = 'Fix users level_id based on reward_points';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('🚀 Starting user level correction...');

        try {
            $dryRun = $this->option('dry-run');

            if ($dryRun) {
                $this->warn('⚠️ Running in DRY-RUN mode (no DB updates)');
            }

            // Call your helper
            // Make sure your method supports $dryRun (optional enhancement)
            DBhelper::fixUserLevels($dryRun);

            $this->info('✅ User level correction completed successfully.');
            Log::info('Artisan: User level correction completed.');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('❌ Error: ' . $e->getMessage());

            Log::error('Artisan: Fix user levels failed.', [
                'error' => $e->getMessage()
            ]);

            return Command::FAILURE;
        }
    }
}

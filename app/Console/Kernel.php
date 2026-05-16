<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule)
    {
        // Schedule your log archive daily at 2 AM
        $schedule->command('logs:archive')
            ->dailyAt('02:00')
            ->withoutOverlapping()
            ->runInBackground();

        // Schedule the leaderboard sync every 15 minutes
        $schedule->command('leaderboard:sync')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->runInBackground();

        // Schedule Twitch stream checks every minutes
        $schedule->command('streams:check')
            ->everyTenMinutes()
            ->withoutOverlapping()
            ->runInBackground();

        // Schedule league group generation
        Schedule::command('league:generate-groups')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground()
            ->onOneServer();

        // Weekly points sync hourly
        Schedule::command('league:sync-points')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground()
            ->onOneServer();

        // Schedule rank calculation
        $schedule
            ->command('league:calculate-rank')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground();

        // Schedule achievement checks every 5 minutes
        $schedule->command('achievements:backfill')->everyFiveMinutes()->withoutOverlapping()->runInBackground();

        // Schedule user level fixes every five minutes
        $schedule->command('fix:user-levels')->everyFiveMinutes()->withoutOverlapping()->runInBackground();
    }

    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}

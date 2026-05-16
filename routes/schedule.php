<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Application Scheduled Tasks
|--------------------------------------------------------------------------
| Centralized scheduler file for all cron jobs.
| Keeps console.php clean and improves maintainability.
*/

// Leaderboard sync every 15 minutes
Schedule::command('leaderboard:sync')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// Log archive daily at 2 AM
Schedule::command('logs:archive')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// Twitch stream checks every 10 minutes
Schedule::command('streams:check')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// league group generation

$schedule = Schedule::command('league:generate-groups')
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

// league leaderboard rank calculation hourly
Schedule::command('league:calculate-rank')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// achievement backfill every 5 minutes
Schedule::command('achievements:backfill')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// Schedule user level fixes every five minutes
Schedule::command('fix:user-levels')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

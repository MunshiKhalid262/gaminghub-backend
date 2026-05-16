<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\Achievement;
use App\Models\UserAchievement;
use App\Models\RewardPointsHistory;
use App\Models\User;
use App\Services\Achievements\Resolvers\AchievementResolverInterface;
use App\Services\Achievements\Resolvers\CreatorResolver;
use App\Services\Achievements\Resolvers\PodcastResolver;
use App\Services\Achievements\Resolvers\AuthorResolver;
use App\Services\Achievements\Resolvers\MissionResolver;
use App\Services\Achievements\Resolvers\LeagueResolver;
use App\Services\Achievements\Resolvers\LevelResolver;

class BackfillUserAchievements extends Command
{
    protected $signature = 'achievements:backfill
                            {--module=   : Only backfill a specific module e.g. creator}
                            {--user=     : Only backfill a specific user UUID}
                            {--dry-run   : Preview what would be unlocked without writing}
                            {--chunk=100 : Users per chunk}';

    protected $description = 'Backfill user_achievements for all existing users based on historical data.';

    private array $resolvers = [
        'creator' => CreatorResolver::class,
        'podcast' => PodcastResolver::class,
        'author'  => AuthorResolver::class,
        'mission' => MissionResolver::class,
        'league'  => LeagueResolver::class,
        'level'   => LevelResolver::class,
    ];

    private int  $totalUnlocked     = 0;
    private int  $totalSkipped      = 0;
    private int  $totalPointsAwarded = 0;
    private bool $dryRun            = false;

    // -------------------------------------------------------------------------
    // ENTRY POINT
    // -------------------------------------------------------------------------

    public function handle(): int
    {
        $this->dryRun    = (bool) $this->option('dry-run');
        $moduleFilter    = $this->option('module');
        $userFilter      = $this->option('user');
        $chunkSize       = (int) $this->option('chunk');

        $this->info('');
        $this->info('╔══════════════════════════════════════════╗');
        $this->info('║     Achievement Backfill Command         ║');
        $this->info('╚══════════════════════════════════════════╝');

        if ($this->dryRun) {
            $this->warn('  🔍  DRY RUN — nothing will be written to the database.');
        }

        $this->info('');

        // --- Validate module filter ---
        if ($moduleFilter && !array_key_exists($moduleFilter, $this->resolvers)) {
            $this->error("Unknown module: [{$moduleFilter}]. Valid modules: " . implode(', ', array_keys($this->resolvers)));
            return self::FAILURE;
        }

        // --- Load active achievements grouped by module::action_type ---
        $achievementGroups = Achievement::active()
            ->when($moduleFilter, fn($q) => $q->where('module', $moduleFilter))
            ->get()
            ->groupBy(fn(Achievement $a) => $a->module . '::' . $a->action_type);

        if ($achievementGroups->isEmpty()) {
            $this->warn('  No active achievements found for the given filters.');
            return self::SUCCESS;
        }

        $this->line("  📋  Achievement groups to process : <fg=cyan>{$achievementGroups->count()}</>");
        foreach ($achievementGroups as $groupKey => $groupAchievements) {
            $this->line("       • {$groupKey} ({$groupAchievements->count()} achievement(s))");
        }

        $this->info('');

        // --- Build user query ---
        $userQuery  = User::query()
            ->when($userFilter, fn($q) => $q->where('id', $userFilter))
            ->select('id');

        $totalUsers = $userQuery->count();

        if ($totalUsers === 0) {
            $this->warn('  No users found for the given filters.');
            return self::SUCCESS;
        }

        $this->line("  👥  Total users to process : <fg=cyan>{$totalUsers}</>");
        $this->line("  📦  Chunk size             : <fg=cyan>{$chunkSize}</>");
        $this->info('');

        $bar = $this->output->createProgressBar($totalUsers);
        $bar->setFormat(" %current%/%max% [%bar%] %percent:3s%% — Elapsed: %elapsed:6s%");
        $bar->start();

        // --- Chunk through users ---
        $userQuery->chunkById($chunkSize, function ($users) use ($achievementGroups, $bar) {
            $userIds = $users->pluck('id')->toArray();

            foreach ($achievementGroups as $groupKey => $groupAchievements) {
                [$module, $actionType] = explode('::', $groupKey);
                $this->processGroup($userIds, $module, $actionType, $groupAchievements->all());
            }

            $bar->advance(count($userIds));
        });

        $bar->finish();
        $this->info('');
        $this->info('');

        // --- Summary ---
        $this->info('  ┌─────────────────────────────────────────────┐');
        if ($this->dryRun) {
            $this->info("  │  [DRY RUN] Would unlock      : <fg=green>{$this->totalUnlocked}</>  │");
            $this->info("  │  [DRY RUN] Would award pts   : <fg=green>{$this->totalPointsAwarded}</>  │");
        } else {
            $this->info("  │  ✅  Unlocked                 : <fg=green>{$this->totalUnlocked}</>  │");
            $this->info("  │  🏆  Total points awarded     : <fg=green>{$this->totalPointsAwarded}</>  │");
        }
        $this->info("  │  ⏭️   Already existed          : <fg=yellow>{$this->totalSkipped}</>  │");
        $this->info('  └─────────────────────────────────────────────┘');
        $this->info('');

        return self::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // PROCESS ONE module::action_type GROUP FOR A BATCH OF USERS
    // -------------------------------------------------------------------------

    private function processGroup(
        array  $userIds,
        string $module,
        string $actionType,
        array  $achievements
    ): void {
        $resolverClass = $this->resolvers[$module] ?? null;
        if (!$resolverClass) {
            return;
        }

        /** @var AchievementResolverInterface $resolver */
        $resolver = app($resolverClass);

        $achievementIds = array_map(fn(Achievement $a) => $a->id, $achievements);

        $alreadyEarned = UserAchievement::whereIn('user_id', $userIds)
            ->whereIn('achievement_id', $achievementIds)
            ->get(['user_id', 'achievement_id'])
            ->groupBy('user_id')
            ->map(fn($rows) => $rows->pluck('achievement_id')->flip());

        $toInsert = [];

        $now = now();

        if (in_array($module, Achievement::REF_BASED_MODULES)) {
            $toInsert = $this->processRefBasedGroup(
                $resolver,
                $userIds,
                $actionType,
                $achievements,
                $alreadyEarned,
                $now
            );
        } else {
            $toInsert = $this->processThresholdGroup(
                $resolver,
                $userIds,
                $actionType,
                $achievements,
                $alreadyEarned,
                $now
            );
        }

        if (empty($toInsert) || $this->dryRun) {
            return;
        }

        // Build achievement lookup map for points [achievement_id => points]
        $achievementPointsMap = collect($achievements)
            ->pluck('points', 'id')
            ->toArray();

        DB::transaction(function () use ($toInsert, $achievementPointsMap) {

            // 1. Insert user_achievements in 500-row sub-chunks
            foreach (array_chunk($toInsert, 500) as $chunk) {
                DB::table('user_achievements')->insertOrIgnore($chunk);
            }

            // 2. Group inserted rows by user_id to calculate per-user points
            $byUser = collect($toInsert)->groupBy('user_id');

            $userPointTotals    = [];   // [user_id => total_points]
            $historyRows        = [];   // flat list for bulk insert

            foreach ($byUser as $userId => $rows) {
                $userTotal = 0;

                foreach ($rows as $row) {
                    $points = $achievementPointsMap[$row['achievement_id']] ?? 0;

                    if ($points <= 0) {
                        continue;
                    }

                    $userTotal += $points;

                    $historyRows[] = [
                        'id'           => Str::uuid()->toString(),
                        'user_id'      => $userId,
                        'points'       => $points,
                        'type'         => 'earn',
                        'points_left'  => $points,
                        'points_used'  => 0,
                        'status'       => 'active',
                        'source_type'  => Achievement::class,
                        'source'       => 'achievement',
                        'source_id'    => $row['achievement_id'],
                        'created_at'   => $row['earned_at'],
                        'updated_at'   => $row['earned_at'],
                    ];
                }

                if ($userTotal > 0) {
                    $userPointTotals[$userId] = $userTotal;
                }
            }

            // 3. Bulk insert reward_points_histories
            if (!empty($historyRows)) {
                foreach (array_chunk($historyRows, 500) as $chunk) {
                    DB::table('reward_points_history')->insertOrIgnore($chunk);
                }
            }

            // 4. Increment users.reward_points per user in one query each
            //    Using individual increments to avoid race conditions with
            //    other concurrent reward sources
            foreach ($userPointTotals as $userId => $totalPoints) {
                DB::table('users')
                    ->where('id', $userId)
                    ->increment('reward_points', $totalPoints);
            }
        });

        // Update running totals for summary display
        $this->totalPointsAwarded += collect($toInsert)->sum(
            fn($row) => $achievementPointsMap[$row['achievement_id']] ?? 0
        );
    }

    // -------------------------------------------------------------------------
    // THRESHOLD-BASED  (creator, podcast, author, mission)
    // -------------------------------------------------------------------------

    private function processThresholdGroup(
        AchievementResolverInterface $resolver,
        array  $userIds,
        string $actionType,
        array  $achievements,
        object $alreadyEarned,
        object $now
    ): array {
        $userCounts = $this->bulkResolveThreshold($resolver, $userIds, $actionType);

        if (empty($userCounts)) {
            return [];
        }

        $toInsert = [];

        foreach ($userCounts as $userId => $count) {
            $userEarned = $alreadyEarned->get($userId);

            foreach ($achievements as $achievement) {
                if ($userEarned && isset($userEarned[$achievement->id])) {
                    $this->totalSkipped++;
                    continue;
                }

                if (!$achievement->isSatisfiedByCount((int) $count)) {
                    continue;
                }

                $toInsert[] = $this->buildRow($userId, $achievement->id, $now);
                $this->totalUnlocked++;
            }
        }

        return $toInsert;
    }

    // -------------------------------------------------------------------------
    // REF-BASED  (league, level)
    // -------------------------------------------------------------------------

    private function processRefBasedGroup(
        AchievementResolverInterface $resolver,
        array  $userIds,
        string $actionType,
        array  $achievements,
        object $alreadyEarned,
        object $now
    ): array {
        if (!method_exists($resolver, 'bulkResolve')) {
            $this->warn("\n  ⚠️  Skipped ref-based [" . $resolver::class . "] — no bulkResolve() method.");
            return [];
        }

        $userRefMap = $resolver->bulkResolve($userIds, $actionType);

        if (empty($userRefMap)) {
            return [];
        }

        $toInsert = [];

        foreach ($userRefMap as $userId => $refIds) {
            $userEarned = $alreadyEarned->get($userId);

            foreach ($achievements as $achievement) {
                if ($userEarned && isset($userEarned[$achievement->id])) {
                    $this->totalSkipped++;
                    continue;
                }

                $satisfied = collect($refIds)->contains(
                    fn($refId) => $achievement->isSatisfiedByRef($refId)
                );

                if (!$satisfied) {
                    continue;
                }

                $toInsert[] = $this->buildRow($userId, $achievement->id, $now);
                $this->totalUnlocked++;
            }
        }

        return $toInsert;
    }

    // -------------------------------------------------------------------------
    // BULK RESOLVE
    // -------------------------------------------------------------------------

    private function bulkResolveThreshold(
        AchievementResolverInterface $resolver,
        array  $userIds,
        string $actionType
    ): array {
        if (method_exists($resolver, 'bulkResolve')) {
            return $resolver->bulkResolve($userIds, $actionType);
        }

        $results = [];
        foreach ($userIds as $userId) {
            $value = $resolver->resolve($userId, $actionType);
            if ($value !== null) {
                $results[$userId] = $value;
            }
        }

        return $results;
    }

    // -------------------------------------------------------------------------
    // HELPERS
    // -------------------------------------------------------------------------

    private function buildRow(string $userId, string $achievementId, $now): array
    {
        return [
            'id'             => Str::uuid()->toString(),
            'user_id'        => $userId,
            'achievement_id' => $achievementId,
            'earned_at'      => $now,
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
    }
}

<?php

namespace Database\Seeders;

use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Always seed essential sample data
        $this->call(CoreDataSeeder::class);

        // Only seed fake/testing data in non-production
        if (!app()->environment('production')) {
            $this->call(FakeDataSeeder::class);
            $this->call(QuestSeeder::class);
            $this->call(TeamTournamentOwnSeeder::class);
            $this->call(TeamTrophyOwnSeeder::class);
            $this->call(LeagueWeeklyArchitectureSeeder::class);
            $this->call(ClearLeagueRuntimeDataSeeder::class);
            $this->call(ClearLeagueTestDataSeeder::class);
            $this->call(ReplaceFakeNamesSeeder::class);
            $this->call(UserRoleSyncSeeder::class);
            $this->call(AchievementSeeder::class);
            $this->call(AchievementTranslationSeeder::class);
            $this->call(PublisherRoleSeeder::class);
            $this->call(CleanupSoftDeletedUsersSeeder::class); // cleanup soft-deleted users and their relational data
        }
        // create a super admin user if none exists
        $this->call(CreateSuperAdmin::class);
        // create default email templates
        $this->call(EmailTemplateSeeder::class);
        // create blog categories
        $this->call(BlogCategorySeeder::class);
        // create podcast categories
        $this->call(PodcastCategorySeeder::class);
    }
}

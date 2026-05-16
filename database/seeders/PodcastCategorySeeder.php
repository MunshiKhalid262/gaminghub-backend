<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PodcastCategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $categories = [
            [
                'name' => 'Game Reviews & Commentary',
                'slug' => 'game-reviews-commentary',
            ],
            [
                'name' => 'Esports & Competitive Gaming',
                'slug' => 'esports-competitive-gaming',
            ],
            [
                'name' => 'Gaming News & Updates',
                'slug' => 'gaming-news-updates',
            ],
            [
                'name' => 'Game Development & Industry',
                'slug' => 'game-development-industry',
            ],
        ];

        foreach ($categories as $category) {
            // Skip if already exists to make it safely re-runnable
            $exists = DB::table('podcast_categories')
                ->where('slug', $category['slug'])
                ->exists();

            if ($exists) {
                $this->command->warn("Skipping — already exists: {$category['name']}");
                continue;
            }

            DB::table('podcast_categories')->insert([
                'id'         => (string) Str::uuid(),
                'name'       => $category['name'],
                'slug'       => $category['slug'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->command->info("Inserted: {$category['name']}");
        }
    }
}

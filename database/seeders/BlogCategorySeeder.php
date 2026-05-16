<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class BlogCategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $categories = [
            // Gaming
            ['name' => 'Best of VR Games',          'description' => 'Top-rated and must-play virtual reality games.'],
            ['name' => 'Game Reviews',               'description' => 'In-depth reviews of the latest games across all platforms.'],
            ['name' => 'Esports & Competitive',      'description' => 'News, results, and analysis from the esports world.'],
            ['name' => 'Game Updates & Patches',     'description' => 'Latest patch notes, updates, and changelogs.'],
            ['name' => 'Upcoming Releases',          'description' => 'Previews and announcements for upcoming game titles.'],
            ['name' => 'Game Guides & Tips',         'description' => 'Walkthroughs, tips, and strategies for popular games.'],
            ['name' => 'Indie Games',                'description' => 'Spotlight on independent game developers and their titles.'],

            // Streaming & Tournaments
            ['name' => 'Streaming & Live Events',   'description' => 'Highlights and recaps from live gaming streams and events.'],
            ['name' => 'Tournaments & Events',       'description' => 'Coverage of gaming tournaments and community events.'],
        ];

        $rows = array_map(fn($cat) => [
            'id'          => (string) Str::uuid(),
            'name'        => $cat['name'],
            'slug'        => Str::slug($cat['name']),
            'description' => $cat['description'],
            'is_active'   => true,
            'created_at'  => $now,
            'updated_at'  => $now,
        ], $categories);

        // Upsert — safe to re-run, won't duplicate
        DB::table('blog_categories')->upsert(
            $rows,
            ['slug'],                                   // unique key to check against
            ['name', 'description', 'updated_at']       // columns to update if exists
        );

        $this->command->info('✅ ' . count($rows) . ' blog categories seeded.');
    }
}

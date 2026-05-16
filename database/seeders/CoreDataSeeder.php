<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\{Status, Genre, Level, Network, Platform};

class CoreDataSeeder extends Seeder
{
    public function run(): void
    {
        // ✅ Statuses
        $statuses = [
            ['name' => 'Admin Approval Required'],
            ['name' => 'Under Review'],
            ['name' => 'Rejected'],
            ['name' => 'Approved'],
            ['name' => 'Active'],
            ['name' => 'Pending'],
            ['name' => 'Coming Soon'],
            ['name' => 'Early Access'],
            ['name' => 'Released'],
            ['name' => 'Beta'],
            ['name' => 'Alpha'],
            ['name' => 'Development'],
            ['name' => 'Discontinued'],
        ];
        foreach ($statuses as $status) {
            Status::firstOrCreate(['name' => $status['name']], $status);
        }

        // ✅ Genres
        $genres = [
            'Multiplayer',
            'MMORPG',
            'Metaverse',
            'Action',
            'Adventure',
            'RPG',
            'Strategy',
            'Simulation',
            'Sports',
            'Racing',
            'Battle Royale',
            'Card Game',
            'Fighting',
            'Puzzle',
            'Shooter',
            'Survival'
        ];
        foreach ($genres as $genre) {
            Genre::firstOrCreate(['name' => $genre], ['image' => null]);
        }

        // ✅ Levels
        $levels = [
            ['level' => 1, 'from_points' => 0, 'to_points' => 1099],
            ['level' => 2, 'from_points' => 1100, 'to_points' => 2249],
            ['level' => 3, 'from_points' => 2250, 'to_points' => 6249],
            ['level' => 4, 'from_points' => 6250, 'to_points' => 124999],
            ['level' => 5, 'from_points' => 125000, 'to_points' => 199999],
            ['level' => 6, 'from_points' => 200000, 'to_points' => 999999999],
        ];
        foreach ($levels as $level) {
            Level::firstOrCreate(['level' => $level['level']], $level);
        }

        // ✅ Networks
        $networks = [
            ['name' => 'Steam', 'image' => 'networks/steam.png'],
            ['name' => 'Epic Games', 'image' => 'networks/epic.png'],
            ['name' => 'PlayStation Network', 'image' => 'networks/psn.png'],
            ['name' => 'Xbox Live', 'image' => 'networks/xbox.png'],
            ['name' => 'Nintendo Network', 'image' => 'networks/nintendo.png'],
            ['name' => 'Battle.net', 'image' => 'networks/battlenet.png'],
            ['name' => 'GOG', 'image' => 'networks/gog.png'],
            ['name' => 'Origin', 'image' => 'networks/origin.png'],
        ];
        foreach ($networks as $network) {
            Network::firstOrCreate(['name' => $network['name']], $network);
        }

        // ✅ Platforms
        $platforms = [
            ['name' => 'PC'],
            ['name' => 'PlayStation 5'],
            ['name' => 'PlayStation 4'],
            ['name' => 'Xbox Series X|S'],
            ['name' => 'Xbox One'],
            ['name' => 'Nintendo Switch'],
            ['name' => 'iOS'],
            ['name' => 'Android'],
            ['name' => 'Web Browser'],
            ['name' => 'Steam'],
            ['name' => 'Epic Games Store'],
            ['name' => 'GOG'],
        ];
        foreach ($platforms as $platform) {
            Platform::firstOrCreate(['name' => $platform['name']], $platform);
        }
    }
}

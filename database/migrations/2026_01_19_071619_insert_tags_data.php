<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use App\Models\Tag;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tags = [
            'Action',
            'Adventure',
            'RPG',
            'Strategy',
            'Shooter',
            'Racing',
            'Sports',
            'Fighting',
            'Puzzle',
            'Simulation',
            'Battle Royale',
            'MMORPG',
            'MOBA',
            'FPS',
            'TPS',
            'Indie',
            'Casual',
            'Competitive',
            'Esports',
            'Multiplayer',
            'Single Player',
            'Co-op',
            'PvP',
            'PvE',
            'Free to Play',
            'Early Access',
            'Beta',
            'Cross-Platform',
            'Mobile',
            'PC',
            'Console',
        ];

        foreach ($tags as $tagName) {
            Tag::firstOrCreate(['name' => $tagName]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tags = [
            'Action',
            'Adventure',
            'RPG',
            'Strategy',
            'Shooter',
            'Racing',
            'Sports',
            'Fighting',
            'Puzzle',
            'Simulation',
            'Battle Royale',
            'MMORPG',
            'MOBA',
            'FPS',
            'TPS',
            'Indie',
            'Casual',
            'Competitive',
            'Esports',
            'Multiplayer',
            'Single Player',
            'Co-op',
            'PvP',
            'PvE',
            'Free to Play',
            'Early Access',
            'Beta',
            'Cross-Platform',
            'Mobile',
            'PC',
            'Console',
        ];

        Tag::whereIn('name', $tags)->delete();
    }
};

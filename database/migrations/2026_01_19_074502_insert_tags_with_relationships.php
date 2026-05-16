<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use App\Models\{Tag, Game, Tournament, Status, TournamentStatus};

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Create new tags that will be associated with games/tournaments
        $newTags = [
            'Pro Gamer',
            'Beginner Friendly',
            'Championship',
            'Weekly Tournament',
            'Monthly League',
            'Ranked Match',
            'Casual Play',
            'Hardcore',
            'Streaming',
            'Community Event',
        ];

        $createdTags = [];
        foreach ($newTags as $tagName) {
            $tag = Tag::firstOrCreate(['name' => $tagName]);
            $createdTags[] = $tag;
        }

        // Get or create a status for games
        $gameStatus = Status::firstOrCreate(['name' => 'Active']);

        // Get or create a status for tournaments
        $tournamentStatus = TournamentStatus::firstOrCreate(
            ['name' => 'NEW'],
            ['display_name' => 'New', 'description' => 'New tournament']
        );

        // Get existing games or create a minimal one
        $games = Game::limit(5)->get();
        if ($games->isEmpty()) {
            $game = Game::create([
                'title' => 'Sample Game for Tags',
                'description' => 'A sample game created for tag associations',
                'status_id' => $gameStatus->id,
                'active' => true,
                'release_date' => now(),
            ]);
            $games = collect([$game]);
        }

        // Get existing tournaments or create a minimal one
        $tournaments = Tournament::limit(5)->get();
        if ($tournaments->isEmpty()) {
            $firstGame = $games->first();
            $tournament = Tournament::create([
                'name' => 'Sample Tournament for Tags',
                'game_id' => $firstGame->id,
                'tournament_status_id' => $tournamentStatus->id,
                'team_size' => 1,
                'max_teams' => 10,
                'currency' => 'USD',
                'alias' => 'sample-tournament',
                'deadline' => now()->addDays(13),
                'start_date' => now()->addDays(7),
                'end_date' => now()->addDays(14),
                'registration_end_date' => now()->addDays(6),
                'organizer_name' => 'Sample Organizer',
            ]);
            $tournaments = collect([$tournament]);
        }

        // Attach tags to games (first half of tags)
        $gameTags = array_slice($createdTags, 0, ceil(count($createdTags) / 2));
        foreach ($games as $game) {
            foreach ($gameTags as $tag) {
                if (!$game->tags()->where('tags.id', $tag->id)->exists()) {
                    $game->tags()->attach($tag->id);
                }
            }
        }

        // Attach tags to tournaments (remaining tags)
        $tournamentTags = array_slice($createdTags, ceil(count($createdTags) / 2));
        foreach ($tournaments as $tournament) {
            foreach ($tournamentTags as $tag) {
                if (!$tournament->tags()->where('tags.id', $tag->id)->exists()) {
                    $tournament->tags()->attach($tag->id);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tagsToRemove = [
            'Pro Gamer',
            'Beginner Friendly',
            'Championship',
            'Weekly Tournament',
            'Monthly League',
            'Ranked Match',
            'Casual Play',
            'Hardcore',
            'Streaming',
            'Community Event',
        ];

        // Remove tag associations first
        $tags = Tag::whereIn('name', $tagsToRemove)->get();
        foreach ($tags as $tag) {
            $tag->games()->detach();
            $tag->tournaments()->detach();
        }

        // Delete the tags
        Tag::whereIn('name', $tagsToRemove)->delete();

        // Optionally remove sample game/tournament if they were created by this migration
        // (We'll check by title/name to be safe)
        $sampleGame = Game::where('title', 'Sample Game for Tags')->first();
        if ($sampleGame && $sampleGame->tags()->count() === 0) {
            $sampleGame->delete();
        }

        $sampleTournament = Tournament::where('name', 'Sample Tournament for Tags')->first();
        if ($sampleTournament && $sampleTournament->tags()->count() === 0) {
            $sampleTournament->delete();
        }
    }
};

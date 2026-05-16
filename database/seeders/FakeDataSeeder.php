<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\{Game, Genre, Network, Platform};

class FakeDataSeeder extends Seeder
{
    public function run(): void
    {
        // Extra genres, networks, and platforms for testing
        // Genre::factory()->count(5)->create();
        // Network::factory()->count(5)->create();
        // Platform::factory()->count(5)->create();

        // Create 20 games with related data
        Game::factory(20)->create()->each(function ($game) {
            $genres = Genre::inRandomOrder()->take(2)->pluck('id');
            $networks = Network::inRandomOrder()->take(2)->pluck('id');
            $platforms = Platform::inRandomOrder()->take(2)->get();

            $game->genres()->attach($genres);
            $game->networks()->attach($networks);

            $platforms->each(function ($platform) use ($game) {
                $game->platforms()->attach($platform->id, ['url' => fake()->url()]);
            });

            // Add 3 features per game
            $game->features()->createMany(
                \Database\Factories\GameFeatureFactory::new()->count(3)->make()->toArray()
            );

            // Add 2 images per game
            $game->images()->createMany(
                \Database\Factories\GameImageFactory::new()->count(2)->make()->toArray()
            );
        });
    }
}

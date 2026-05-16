<?php

namespace Database\Factories;

use App\Models\{Game, Status};
use Illuminate\Database\Eloquent\Factories\Factory;

class GameFactory extends Factory
{
    protected $model = Game::class;

    public function definition(): array
    {
        return [
            // Pick an existing status randomly; if none exist yet, create one
            'status_id' => Status::query()->inRandomOrder()->value('id')
                ?? Status::factory()->create()->id,

            'title' => $this->faker->words(3, true),
            'description' => $this->faker->paragraph(),
            'release_date' => $this->faker->date(),
            'download_count' => $this->faker->numberBetween(1000, 100000),
            'developer' => $this->faker->company(),
            'active' => $this->faker->boolean(90),
        ];
    }
}

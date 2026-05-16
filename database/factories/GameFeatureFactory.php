<?php

namespace Database\Factories;

use App\Models\GameFeature;
use Illuminate\Database\Eloquent\Factories\Factory;

class GameFeatureFactory extends Factory
{
    protected $model = GameFeature::class;

    public function definition(): array
    {
        return [
            'title' => $this->faker->sentence(3),
            'description' => $this->faker->paragraph(),
        ];
    }
}

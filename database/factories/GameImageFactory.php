<?php

namespace Database\Factories;

use App\Models\GameImage;
use Illuminate\Database\Eloquent\Factories\Factory;

class GameImageFactory extends Factory
{
    protected $model = GameImage::class;

    public function definition(): array
    {
        return [
            'image_path' => $this->faker->imageUrl(640, 480, 'games'),
            'is_primary' => $this->faker->boolean(20),
        ];
    }
}

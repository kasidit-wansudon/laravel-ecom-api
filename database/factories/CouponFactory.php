<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class CouponFactory extends Factory
{
    public function definition(): array
    {
        return ['code' => fake()->unique()->bothify('CODE-####'), 'percent' => 10];
    }
}
